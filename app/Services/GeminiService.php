<?php

namespace App\Services;

use App\Models\Conversation;
use App\Models\Course;
use App\Models\Message;
use App\Models\Offer;
use App\Models\Setting;
use App\Models\Student;
use App\Models\User;
use App\Support\Eyal;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * المساعد التفاعلي الذكي لمعهد آيلا (Gemini Text + Deterministic Intent Cards)
 * - يعتمد على استيعاب القصد وإظهار أزرار تفاعلية (رفع واجب بمادة محددة، طلب إجازة، حضور، درجات، دورات وعروض).
 * - لا يستهلك موارد Gemini Vision لتحليل الصور ولا يخمن توزيع المواد بالنيابة عن المستخدم.
 * - معزول تماماً: ولي الأمر يرى بيانات أبنائه فقط، والطالب يرى بياناته هو فقط، إضافةً لمعلومات الدورات والعروض العامة.
 */
class GeminiService
{
    public static function apiKey(): string
    {
        $key = trim((string) Setting::get('ai.gemini_api_key', ''));
        if ($key === '') {
            $key = trim((string) env('GEMINI_API_KEY', ''));
        }

        return $key;
    }

    public static function model(): string
    {
        return trim((string) Setting::get('ai.model', 'gemini-2.5-flash')) ?: 'gemini-2.5-flash';
    }

    public static function isEnabled(): bool
    {
        return (bool) Setting::get('features.ai_enabled', true);
    }

    public static function hasApiKey(): bool
    {
        return self::apiKey() !== '';
    }

    public static function isAutoHomeworkEnabled(): bool
    {
        return self::isEnabled() && (bool) Setting::get('features.ai_auto_homework', true);
    }

    public static function isAutoReplyEnabled(): bool
    {
        return self::isEnabled() && (bool) Setting::get('features.ai_auto_reply', true);
    }

    /**
     * لم يعد يفحص المحادثات القديمة بالذكاء الاصطناعي في الخلفية لتفادي استهلاك الموارد أو التخمين الخاطئ.
     */
    public function processUncheckedRecentMessages(int $limit = 25): int
    {
        return 0;
    }

    /**
     * معالجة رسالة ولي الأمر أو الطالب في المحادثة الفردية وإرجاع رد ذكي مع أزرار تفاعلية.
     */
    public function processParentChatMessage(
        Message $parentMessage,
        Conversation $conversation,
        User $user,
        bool $forceManual = false,
        bool $isHistoricalScan = false
    ): ?Message {
        if ($isHistoricalScan) {
            return null;
        }

        if (! $forceManual && (! self::isEnabled() || (! $user->isParent() && ! $user->isStudent()))) {
            return null;
        }

        $currentMeta = is_array($parentMessage->metadata) ? $parentMessage->metadata : [];
        if (! $forceManual && ! empty($currentMeta['ai_hw_scanned_v5'])) {
            return null;
        }

        $body = trim((string) $parentMessage->body);
        $hasAttachment = ! empty($parentMessage->attachment_path);

        if ($body === '' && ! $hasAttachment) {
            $this->markMessageScanned($parentMessage);

            return null;
        }

        if (! $forceManual && ! $hasAttachment && ($this->isTrivialCasualGreeting($body) || mb_strlen($body) < 2)) {
            $this->markMessageScanned($parentMessage);

            return null;
        }

        $context = $this->buildScopedContext($user, $conversation->student_id);

        // 1) إذا أرسل صورة في المحادثة أو طلب رفع واجب صراحةً: نظهر له مباشرة بطاقة أزرار تفاعلية (بدون استهلاك Gemini Vision)
        $localIntent = $this->detectLocalIntent($body, $hasAttachment);
        $intent = $localIntent;
        $replyText = '';
        $focusStudentId = $this->resolveFocusStudentId($context);

        if ($localIntent === 'homework_upload') {
            $replyText = $this->buildHomeworkGuidanceReply($context, $hasAttachment);
        } elseif ($localIntent === 'leave_request') {
            $replyText = $this->buildLeaveGuidanceReply($context);
        } elseif (self::isAutoReplyEnabled() || $forceManual) {
            if (self::hasApiKey()) {
                $aiResult = $this->callGeminiTextOnly($body, $context);
                if (is_array($aiResult)) {
                    $intent = (string) ($aiResult['intent'] ?? $localIntent);
                    $replyText = trim((string) ($aiResult['reply_text'] ?? ''));
                    if (! empty($aiResult['focus_student_id'])) {
                        $candidateId = (int) $aiResult['focus_student_id'];
                        if ($this->studentExistsInContext($context, $candidateId)) {
                            $focusStudentId = $candidateId;
                        }
                    }
                }
            }

            if ($replyText === '') {
                $replyText = $this->buildDeterministicReply($intent, $context, $focusStudentId);
            }
        }

        if ($replyText === '') {
            $this->markMessageScanned($parentMessage);

            return null;
        }

        $metadata = $this->buildInteractiveCardMetadata($intent, $context, $focusStudentId, $body);
        $this->markMessageScanned($parentMessage);

        $botSenderId = $this->resolveResponderUserId($conversation, (int) $user->id);

        $aiMessage = Message::create([
            'conversation_id' => $conversation->id,
            'sender_id' => $botSenderId,
            'body' => '🤖 المساعد الذكي: '."\n".$replyText,
            'metadata' => $metadata,
        ]);

        $conversation->update(['last_message_at' => now()]);
        Cache::forget('chat_conv_fp.'.$conversation->id);

        return $aiMessage;
    }

    private function markMessageScanned(Message $message): void
    {
        $meta = is_array($message->metadata) ? $message->metadata : [];
        $meta['ai_checked'] = true;
        $meta['ai_hw_scanned_v5'] = true;
        $message->forceFill(['metadata' => $meta])->saveQuietly();
    }

    private function isTrivialCasualGreeting(string $rawText): bool
    {
        $norm = $this->normalizeArabic($rawText);
        $trivial = [
            'شكرا', 'شكراً', 'تمام', 'اوكي', 'ok', 'نعم', 'لا', 'ماشي', 'حاضر',
            'عاشت ايدك', 'عاشت الايادي', 'بارك الله بيك', 'جزاك الله خير',
            'احسنت', 'ممنون', 'تسلم', 'ان شاء الله',
        ];

        return in_array($norm, $trivial, true);
    }

    /**
     * بناء سياق معزول تماماً للمستخدم الحالي + كتالوج الدورات والعروض العامة فقط.
     *
     * @return array<string, mixed>
     */
    private function buildScopedContext(User $user, ?int $preferredStudentId = null): array
    {
        Eyal::ensureCurriculumTables();

        $withRelations = [
            'stage:id,name',
            'courses' => fn ($q) => $q->where('is_active', true)->with(['stage:id,name', 'teacher:id,name', 'subjects:id,stage_id,name', 'subjectTeachers:id,name']),
        ];

        $students = collect();

        if ($user->isParent()) {
            $students = $user->children()->with($withRelations)->get();

            if ($students->isEmpty() && $user->phone) {
                $digits = substr(preg_replace('/\D+/', '', $user->phone) ?? '', -9);
                if (strlen($digits) >= 7) {
                    $phoneMatches = Student::query()
                        ->where('guardian_phone', 'like', '%'.$digits.'%')
                        ->orWhere('phone', 'like', '%'.$digits.'%')
                        ->pluck('id');
                    foreach ($phoneMatches as $sid) {
                        $user->children()->syncWithoutDetaching([(int) $sid => ['relation' => 'ولي أمر', 'is_primary' => true]]);
                    }
                    if ($phoneMatches->isNotEmpty()) {
                        $students = $user->children()->with($withRelations)->get();
                    }
                }
            }
        } elseif ($user->isStudent()) {
            $students = Student::with($withRelations)
                ->where(function ($q) use ($user) {
                    $q->where('user_id', $user->id)
                        ->orWhere('student_no', $user->username);
                })
                ->get();
        }

        $studentsData = [];
        foreach ($students as $student) {
            $enrolledCourses = $student->courses;
            $isEnrolled = $enrolledCourses->isNotEmpty();

            $coursesList = [];
            foreach ($enrolledCourses as $course) {
                $teachersById = $course->subjectTeachers->keyBy('id');
                $subjectsList = [];

                foreach ($course->subjects as $sub) {
                    $tId = $sub->pivot?->teacher_id ?: $course->teacher_id;
                    $tName = $tId ? ($teachersById->get($tId)?->name ?? $course->teacher?->name ?? 'مدرس المادة') : ($course->teacher?->name ?? 'مدرس المادة');
                    $subjectsList[] = [
                        'subject_id' => (int) $sub->id,
                        'subject_name' => $sub->name,
                        'teacher_name' => $tName,
                    ];
                }

                $coursesList[] = [
                    'course_id' => (int) $course->id,
                    'course_name' => $course->name,
                    'stage_name' => $course->stage?->name ?? $student->stage?->name ?? '—',
                    'subjects' => $subjectsList,
                ];
            }

            $grades = Eyal::gradesFor($student->student_no)->take(6)->values()->all();
            $attendance = Eyal::attendanceFor($student->student_no)->take(6)->values()->all();
            $homeworks = Eyal::homeworkFor(null, $student->student_no)->take(6)->map(fn ($h) => [
                'title' => $h['title'],
                'course' => $h['course'],
                'subject' => $h['subject_name'] ?? '',
                'teacher' => $h['teacher'],
                'status' => $h['submission_label'] ?? 'لم يُسلَّم',
            ])->values()->all();

            $financial = null;
            if ($isEnrolled) {
                $payments = Eyal::paymentsFor($student->student_no);
                $totalPaid = (int) $payments->sum('amount');
                $totalFee = (int) $student->total_fees;
                if ($totalFee === 0) {
                    $totalFee = (int) $enrolledCourses->sum(fn ($c) => (int) ($c->pivot?->fee ?? $c->price ?? 0));
                }
                $financial = [
                    'total_fee_iqd' => $totalFee,
                    'total_paid_iqd' => $totalPaid,
                    'remaining_iqd' => max(0, $totalFee - $totalPaid),
                ];
            }

            $studentsData[] = [
                'student_id' => (int) $student->id,
                'student_no' => $student->student_no,
                'name' => $student->name,
                'is_conversation_focus' => $preferredStudentId ? ((int) $student->id === (int) $preferredStudentId) : false,
                'stage_name' => $student->stage?->name ?? '—',
                'is_enrolled' => $isEnrolled,
                'attendance_rate' => $student->attendance_rate.'%',
                'financial' => $financial,
                'enrolled_courses' => $coursesList,
                'recent_grades' => $grades,
                'recent_attendance' => $attendance,
                'current_homeworks' => $homeworks,
            ];
        }

        $institute = Eyal::institute();

        $publicCourses = Course::with(['stage:id,name'])
            ->where('is_active', true)
            ->orderByDesc('id')
            ->limit(25)
            ->get()
            ->map(fn (Course $c) => [
                'id' => (int) $c->id,
                'name' => $c->name,
                'stage_name' => $c->stage?->name ?? 'عام',
                'subject' => $c->subject ?? '',
                'price_iqd' => (int) $c->price,
                'schedule_text' => $c->schedule_text ?? '',
            ])
            ->values()
            ->all();

        $publicOffers = Offer::query()
            ->where('is_active', true)
            ->orderByDesc('id')
            ->limit(10)
            ->get()
            ->map(fn (Offer $o) => [
                'title' => $o->title,
                'subtitle' => $o->subtitle ?? '',
                'discount_text' => $o->discount_text ?? '',
            ])
            ->values()
            ->all();

        return [
            'user_role' => $user->role,
            'user_name' => $user->name,
            'today_date' => now()->toDateString(),
            'institute' => [
                'name' => $institute['name'] ?? 'معهد آيلا التعليمي',
                'work_hours' => $institute['work_hours'] ?? '',
                'phone' => $institute['phone'] ?? '',
                'address' => $institute['address'] ?? '',
            ],
            'students' => $studentsData,
            'public_courses' => $publicCourses,
            'public_offers' => $publicOffers,
        ];
    }

    private function detectLocalIntent(string $body, bool $hasAttachment): string
    {
        $norm = $this->normalizeArabic($body);

        if ($hasAttachment) {
            return 'homework_upload';
        }

        if ($this->containsAny($norm, ['واجب', 'واجبات', 'تحضير', 'تحظير', 'ارفع واجب', 'رفع واجب', 'احل', 'حل تمرين', 'دفتر', 'كتاب'])) {
            return 'homework_upload';
        }

        if ($this->containsAny($norm, ['اجازه', 'اجازة', 'اعذار', 'عذر', 'مريض', 'تغيب', 'لن يحضر', 'ما يكدر يداوم', 'اعتذر عن الحضور'])) {
            return 'leave_request';
        }

        if ($this->containsAny($norm, ['حضور', 'حظور', 'غياب', 'تأخر', 'تاخر', 'دوام الطالب'])) {
            return 'attendance_inquiry';
        }

        if ($this->containsAny($norm, ['درجه', 'درجات', 'امتحان', 'امتحانات', 'نتائج', 'نتيجه', 'معدل'])) {
            return 'grades_inquiry';
        }

        if ($this->containsAny($norm, ['قسط', 'اقساط', 'دفعات', 'فلوس', 'سعر الاشتراك', 'متبقي', 'مبلغ', 'واصل'])) {
            return 'financial_inquiry';
        }

        if ($this->containsAny($norm, ['جدول', 'محاضرات', 'وقت المحاضره', 'اوقات الدوام'])) {
            return 'schedule_inquiry';
        }

        if ($this->containsAny($norm, ['دوره', 'دورات', 'كورس', 'كورسات', 'عرض', 'عروض', 'تسجيل', 'خصم'])) {
            return 'courses_offers_inquiry';
        }

        return 'general_inquiry';
    }

    /**
     * استدعاء Gemini API النصي الخفيف (بدون إرسال صور) لفهم القصد والرد من السياق فقط.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>|null
     */
    private function callGeminiTextOnly(string $messageText, array $context): ?array
    {
        $apiKey = self::apiKey();
        $model = self::model();

        $systemInstruction = <<<'PROMPT'
أنت المساعد الذكي الرسمي في معهد آيلا التعليمي. مهمتك الرد بدقة واختصار ولطف باللغة العربية على استفسارات أولياء الأمور والطلاب.
قواعد صارمة جداً:
1. العزل والخصوصية: أجب فقط عن الطلاب الموجودين داخل `students` في السياق المرفق (أبناء ولي الأمر فقط أو الطالب نفسه). إذا كانت قائمة `students` فارغة، لا تذكر أي بيانات طلاب آخرين واعتذر بلطف ووجّهه للتواصل مع الإدارة.
2. الدورات والعروض العامة: يمكنك الإجابة عن تفاصيل وأسعار الدورات والعروض وأوقات الدوام من `public_courses` و`public_offers` و`institute`.
3. الواجبات والإجازة: لا تطلب من المستخدم وصف الصورة بالذكاء الاصطناعي؛ إذا أراد رفع واجب فأخبره باختصار أن يختار المادة من الأزرار التفاعلية أدناه ويرفق الصور أو النص مباشرة (بشرط أن يكون مشتركاً بكورس `is_enrolled = true`). وإذا أراد إجازة فأخبره أن يضغط زر طلب الإجازة أدناه.
4. الأقساط: لا تذكر أي مبالغ مالية إذا كان `is_enrolled = false` أو `financial = null`.
أرجع JSON فقط مطابقاً للـ Schema.
PROMPT;

        $payload = [
            'system_instruction' => [
                'parts' => [['text' => $systemInstruction]],
            ],
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => [[
                        'text' => "السياق المتاح (JSON):\n".json_encode($context, JSON_UNESCAPED_UNICODE)."\n\nرسالة المستخدم:\n".$messageText,
                    ]],
                ],
            ],
            'generationConfig' => [
                'temperature' => 0.15,
                'responseMimeType' => 'application/json',
                'responseSchema' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'intent' => [
                            'type' => 'STRING',
                            'enum' => [
                                'homework_upload',
                                'leave_request',
                                'attendance_inquiry',
                                'grades_inquiry',
                                'courses_offers_inquiry',
                                'schedule_inquiry',
                                'financial_inquiry',
                                'general_inquiry',
                            ],
                        ],
                        'focus_student_id' => ['type' => 'INTEGER', 'nullable' => true],
                        'reply_text' => ['type' => 'STRING'],
                    ],
                    'required' => ['intent', 'reply_text'],
                ],
            ],
        ];

        try {
            $modelsToTry = array_values(array_unique([$model, 'gemini-2.5-flash', 'gemini-2.0-flash']));
            foreach ($modelsToTry as $tryModel) {
                $url = "https://generativelanguage.googleapis.com/v1beta/models/{$tryModel}:generateContent?key={$apiKey}";
                $response = Http::timeout(12)->acceptJson()->post($url, $payload);

                if (! $response->successful() && $response->status() === 400) {
                    $fallbackPayload = $payload;
                    unset($fallbackPayload['generationConfig']['responseSchema']);
                    $response = Http::timeout(12)->acceptJson()->post($url, $fallbackPayload);
                }

                if ($response->successful()) {
                    $rawText = $response->json('candidates.0.content.parts.0.text');
                    if (is_string($rawText) && trim($rawText) !== '') {
                        $clean = trim((string) preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($rawText)));
                        $decoded = json_decode($clean, true);
                        if (is_array($decoded)) {
                            return $decoded;
                        }
                    }
                    break;
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Gemini text API exception: '.$e->getMessage());
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function resolveFocusStudentId(array $context): ?int
    {
        $students = $context['students'] ?? [];
        foreach ($students as $st) {
            if (! empty($st['is_conversation_focus'])) {
                return (int) $st['student_id'];
            }
        }

        return ! empty($students[0]['student_id']) ? (int) $students[0]['student_id'] : null;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function studentExistsInContext(array $context, int $studentId): bool
    {
        foreach ($context['students'] ?? [] as $st) {
            if ((int) ($st['student_id'] ?? 0) === $studentId) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>|null
     */
    private function getStudentFromContext(array $context, ?int $studentId): ?array
    {
        foreach ($context['students'] ?? [] as $st) {
            if ($studentId === null || (int) $st['student_id'] === $studentId) {
                return $st;
            }
        }

        return $context['students'][0] ?? null;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function buildHomeworkGuidanceReply(array $context, bool $hasAttachment): string
    {
        $st = $this->getStudentFromContext($context, $this->resolveFocusStudentId($context));
        if (! $st) {
            return 'لم يتم ربط طالب بهذا الحساب بعد. يمكنك تصفح الدورات والتواصل مع الإدارة للاشتراك أولاً.';
        }

        if (empty($st['is_enrolled'])) {
            return "عذراً، الطالب ({$st['name']}) غير مشترك في أي دورة حالياً، ولا يمكن رفع الواجبات إلا بعد الاشتراك بدورة دراسية.";
        }

        return $hasAttachment
            ? "لإرسال واجب ({$st['name']}) بدقة لمدرس المادة بدون أخطاء، اختر المادة من الأزرار بالأسفل ثم أرفق الصورة أو النص وأرسله مباشرةً للمدرس المختص:"
            : "يمكنك رفع واجب ({$st['name']}) الآن؛ اختر المادة من الأزرار بالأسفل لتفتح لك شاشة الرفع وتتمكن من تصوير الدفتر بالكاميرا أو اختيار عدة صور وكتابة ملاحظاتك:";
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function buildLeaveGuidanceReply(array $context): string
    {
        $st = $this->getStudentFromContext($context, $this->resolveFocusStudentId($context));
        if (! $st) {
            return 'لإرسال طلب إجازة، يرجى اختيار الطالب أو التواصل مع الإدارة عبر المحادثة.';
        }

        return "لتسجيل طلب إجازة رسمي للطالب ({$st['name']}) مع التاريخ والسبب، اضغط زر «إرسال طلب إجازة» بالأسفل:";
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function buildDeterministicReply(string $intent, array $context, ?int $focusStudentId): string
    {
        $st = $this->getStudentFromContext($context, $focusStudentId);

        if ($intent === 'courses_offers_inquiry') {
            $coursesCount = count($context['public_courses'] ?? []);
            $offersCount = count($context['public_offers'] ?? []);

            return "يتوفر لدينا حالياً ($coursesCount) دورة نشطة و($offersCount) عرض متاح في {$context['institute']['name']}. يمكنك استعراض التفاصيل والأسعار من الأزرار أدناه.";
        }

        if (! $st) {
            return "أهلاً بك في {$context['institute']['name']}. يمكنك السؤال عن الدورات والعروض المتاحة، أو التواصل مع الإدارة لربط بيانات الطالب.";
        }

        return match ($intent) {
            'attendance_inquiry' => "نسبة التزام وحضور الطالب ({$st['name']}) الحالية هي {$st['attendance_rate']}. يمكنك عرض السجل اليومي أو تقديم طلب إجازة من الأزرار بالأسفل.",
            'grades_inquiry' => empty($st['recent_grades'])
                ? "لا توجد درجات امتحانات مسجلة حتى الآن للطالب ({$st['name']})."
                : "آخر امتحان مسجل للطالب ({$st['name']}) هو «{$st['recent_grades'][0]['exam']}» بدرجة {$st['recent_grades'][0]['score']} / {$st['recent_grades'][0]['max']}.",
            'financial_inquiry' => empty($st['is_enrolled']) || empty($st['financial'])
                ? "الطالب ({$st['name']}) غير مشترك في أي دورة حالياً، ولا توجد التزامات مالية عليه."
                : 'المبلغ المسدد: '.number_format((int) $st['financial']['total_paid_iqd']).' د.ع • المتبقي: '.number_format((int) $st['financial']['remaining_iqd']).' د.ع.',
            'schedule_inquiry' => 'يمكنك استعراض جدول المحاضرات الأسبوعي والأوقات من الزر المخصص أدناه.',
            default => "أهلاً بك في {$context['institute']['name']}. كيف أساعدك بخصوص ({$st['name']}) أو الدورات المتاحة؟",
        };
    }

    /**
     * بناء بطاقة تفاعلية منظمة بالـ actions ليستخدمها التطبيق والويب مباشرة.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function buildInteractiveCardMetadata(string $intent, array $context, ?int $focusStudentId, string $body): array
    {
        $st = $this->getStudentFromContext($context, $focusStudentId);
        $actions = [];
        $items = [];
        $title = 'مساعد آيلا التفاعلي';
        $badge = 'اختصار سريع';
        $tone = 'primary';

        if ($intent === 'homework_upload') {
            $title = 'رفع واجب مدرسي للمدرس المختص';
            if (! $st || empty($st['is_enrolled'])) {
                $badge = 'غير مشترك بدورة';
                $tone = 'warning';
                $actions[] = [
                    'type' => 'open_section',
                    'target' => 'courses',
                    'label' => '📚 استعراض الدورات المتاحة',
                ];
            } else {
                $badge = $st['name'];
                $tone = 'success';
                foreach ($st['enrolled_courses'] ?? [] as $course) {
                    $courseId = (int) $course['course_id'];
                    $subjects = $course['subjects'] ?? [];
                    if (empty($subjects)) {
                        $actions[] = [
                            'type' => 'open_homework_upload',
                            'label' => '📤 رفع واجب: '.$course['course_name'],
                            'student_id' => (int) $st['student_id'],
                            'course_id' => $courseId,
                            'hint_text' => $body,
                        ];
                    } else {
                        foreach ($subjects as $sub) {
                            $actions[] = [
                                'type' => 'open_homework_upload',
                                'label' => '📤 '.$sub['subject_name'].' — '.$sub['teacher_name'],
                                'student_id' => (int) $st['student_id'],
                                'course_id' => $courseId,
                                'subject_id' => (int) $sub['subject_id'],
                                'hint_text' => $body,
                            ];
                            if (count($actions) >= 6) {
                                break 2;
                            }
                        }
                    }
                }
                $actions[] = [
                    'type' => 'open_homework_upload',
                    'label' => '📷 فتح صفحة رفع الواجب (كاميرا / صور / نص)',
                    'student_id' => (int) $st['student_id'],
                    'hint_text' => $body,
                ];
            }
        } elseif ($intent === 'leave_request' || $intent === 'attendance_inquiry') {
            $title = $st ? "الحضور والإجازات — {$st['name']}" : 'متابعة الحضور والإجازات';
            $badge = $st ? ($st['attendance_rate'].' التزام') : 'الحضور';
            $tone = 'primary';
            $actions[] = [
                'type' => 'open_leave_request',
                'label' => '📋 إرسال طلب إجازة الآن',
                'student_id' => $st ? (int) $st['student_id'] : null,
            ];
            $actions[] = [
                'type' => 'open_service',
                'target' => 'attendance',
                'label' => '📊 عرض سجل الحضور والغياب',
            ];
        } elseif ($intent === 'grades_inquiry') {
            $title = $st ? "الدرجات — {$st['name']}" : 'سجل الدرجات';
            $badge = 'التقييمات';
            $actions[] = [
                'type' => 'open_tab',
                'target' => 'grades',
                'label' => '🎓 عرض سجل الدرجات الكامل',
            ];
        } elseif ($intent === 'financial_inquiry') {
            $title = 'الحالة المالية والأقساط';
            $badge = $st && ! empty($st['is_enrolled']) ? 'مشترك' : 'غير مشترك';
            $actions[] = [
                'type' => 'open_service',
                'target' => 'payments',
                'label' => '💳 فتح كشف الأقساط',
            ];
        } elseif ($intent === 'schedule_inquiry') {
            $title = 'جدول المحاضرات الأسبوعي';
            $badge = 'الجدول';
            $actions[] = [
                'type' => 'open_section',
                'target' => 'schedule',
                'label' => '📅 عرض الجدول الأسبوعي',
            ];
        } else {
            $title = 'خدمات آيلا السريعة';
            $badge = 'إرشاد ذكي';
            if ($st && ! empty($st['is_enrolled'])) {
                $actions[] = [
                    'type' => 'open_homework_upload',
                    'label' => '📤 رفع واجب مدرسي',
                    'student_id' => (int) $st['student_id'],
                ];
                $actions[] = [
                    'type' => 'open_leave_request',
                    'label' => '📋 طلب إجازة',
                    'student_id' => (int) $st['student_id'],
                ];
            }
            $actions[] = [
                'type' => 'open_section',
                'target' => 'courses',
                'label' => '📚 الدورات المتاحة',
            ];
            $actions[] = [
                'type' => 'open_section',
                'target' => 'offers',
                'label' => '🎁 العروض والخصومات',
            ];
        }

        return [
            'card_type' => 'ai_assistant_actions',
            'intent' => $intent,
            'title' => $title,
            'badge' => $badge,
            'badge_tone' => $tone,
            'items' => $items,
            'actions' => $actions,
        ];
    }

    private function containsAny(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (Str::contains($haystack, $this->normalizeArabic($needle))) {
                return true;
            }
        }

        return false;
    }

    private function normalizeArabic(string $text): string
    {
        $text = trim(mb_strtolower($text));
        $text = str_replace(['أ', 'إ', 'آ'], 'ا', $text);
        $text = str_replace('ة', 'ه', $text);
        $text = str_replace('ى', 'ي', $text);
        $text = str_replace(['َ', 'ً', 'ُ', 'ٌ', 'ِ', 'ٍ', 'ْ', 'ّ', 'ـ'], '', $text);

        return (string) preg_replace('/\s+/u', ' ', $text);
    }

    private function resolveResponderUserId(Conversation $conversation, int $senderId): int
    {
        $otherId = $conversation->participants()
            ->where('user_id', '!=', $senderId)
            ->value('user_id');

        if ($otherId) {
            return (int) $otherId;
        }

        $adminId = User::where('role', 'admin')->orderBy('id')->value('id');

        return $adminId ? (int) $adminId : $senderId;
    }
}
