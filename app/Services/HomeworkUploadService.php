<?php

namespace App\Services;

use App\Models\Course;
use App\Models\HomeworkSubmission;
use App\Models\HomeworkTask;
use App\Models\Student;
use App\Models\User;
use App\Services\WhatsAppService;
use App\Support\Eyal;
use App\Support\HomeworkStorage;
use App\Support\Notifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * الخدمة الموحدة لرفع الواجبات الدراسية من ولي الأمر والطالب:
 * - تمنع رفع الواجب إذا لم يكن الطالب مشتركاً في دورة فعلية.
 * - تدعم النص مع/أو عدة صور وملفات (حتى 8 مرفقات دفعة واحدة).
 * - توجه الواجب حصرياً إلى المدرس المختص بالمادة والمرحلة داخل الدورة.
 */
class HomeworkUploadService
{
    /**
     * @return array{task: HomeworkTask, files_count: int}
     */
    public function upload(Request $request, User $uploader, Student $student): array
    {
        $enrolledCourses = $student->courses()
            ->where('is_active', true)
            ->with('subjects')
            ->get();

        if ($enrolledCourses->isEmpty()) {
            $enrolledCourses = $student->courses()->with('subjects')->get();
        }

        if ($enrolledCourses->isEmpty()) {
            throw ValidationException::withMessages([
                'course_id' => ['عذراً، لا يمكن رفع واجب لطالب غير مشترك في أي دورة دراسية حالياً.'],
            ]);
        }

        $validated = $request->validate([
            'course_id' => ['required', 'integer', 'exists:courses,id'],
            'subject_id' => ['nullable', 'integer', 'exists:subjects,id'],
            'title' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'due_date' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:2000'],
            'file' => HomeworkStorage::fileRules(false),
            'files' => HomeworkStorage::multipleRules(false),
            'files.*' => HomeworkStorage::fileRules(false),
        ], [
            'course_id.required' => 'يرجى اختيار الدورة المشترك بها الطالب.',
            'file.max' => 'حجم الملف يجب أن لا يتجاوز 10 ميغابايت.',
            'file.mimes' => 'يُسمح فقط بالصور وملفات PDF وWord.',
            'files.*.max' => 'حجم كل ملف يجب أن لا يتجاوز 10 ميغابايت.',
            'files.*.mimes' => 'يُسمح فقط بالصور وملفات PDF وWord.',
        ]);

        /** @var Course|null $course */
        $course = $enrolledCourses->firstWhere('id', (int) $validated['course_id']);
        if (! $course) {
            throw ValidationException::withMessages([
                'course_id' => ['الطالب غير مشترك في الدورة المختارة؛ يرجى اختيار دورة مشترك بها.'],
            ]);
        }

        $uploadedFiles = [];
        if ($request->hasFile('files')) {
            foreach ((array) $request->file('files') as $f) {
                if ($f) {
                    $uploadedFiles[] = $f;
                }
            }
        }
        if ($request->hasFile('file')) {
            $uploadedFiles[] = $request->file('file');
        }

        $rawTitle = trim((string) ($validated['title'] ?? ''));
        $rawDesc = trim((string) ($validated['description'] ?? ''));
        $rawNote = trim((string) ($validated['note'] ?? ''));

        if ($rawTitle === '' && $rawDesc === '' && $rawNote === '' && empty($uploadedFiles)) {
            throw ValidationException::withMessages([
                'title' => ['يرجى كتابة نص الواجب أو إرفاق صورة/ملف واحد على الأقل.'],
            ]);
        }

        Eyal::ensureCurriculumTables();

        $subjectId = ! empty($validated['subject_id']) ? (int) $validated['subject_id'] : null;
        if ($subjectId && $course->subjects->isNotEmpty() && ! $course->subjects->contains('id', $subjectId)) {
            $subjectId = null;
        }
        if (! $subjectId && $course->subjects->count() === 1) {
            $subjectId = (int) $course->subjects->first()->id;
        }

        $subjectModel = $subjectId ? $course->subjects->firstWhere('id', $subjectId) : null;
        $subjectName = $subjectModel?->name ?? '';

        $finalTitle = $rawTitle !== ''
            ? $rawTitle
            : ($rawNote !== ''
                ? ($subjectName !== '' ? "واجب $subjectName: " : '').mb_strimwidth($rawNote, 0, 80, '...')
                : ($rawDesc !== ''
                    ? ($subjectName !== '' ? "واجب $subjectName: " : '').mb_strimwidth($rawDesc, 0, 80, '...')
                    : ($subjectName !== '' ? "واجب $subjectName (مرفق مصوّر)" : 'واجب مدرسي مرفق')));

        $teacherId = $this->resolveTeacherForCourseSubject(
            $course,
            $subjectId,
            $student->stage_id ? (int) $student->stage_id : ($course->stage_id ? (int) $course->stage_id : null)
        );

        $task = DB::transaction(function () use (
            $validated,
            $student,
            $course,
            $subjectId,
            $teacherId,
            $uploader,
            $finalTitle,
            $rawDesc,
            $rawNote,
            $uploadedFiles
        ) {
            $task = HomeworkTask::create([
                'course_id' => $course->id,
                'subject_id' => $subjectId,
                'teacher_id' => $teacherId,
                'student_id' => $student->id,
                'title' => $finalTitle,
                'description' => $rawDesc !== '' ? $rawDesc : ($rawNote !== '' ? $rawNote : null),
                'due_date' => $validated['due_date'] ?? null,
                'source' => $uploader->isStudent() ? 'student' : 'parent',
                'is_class_task' => false,
                'status' => 'submitted',
                'created_by' => $uploader->id,
                'color' => 'violet',
            ]);

            $submission = HomeworkSubmission::create([
                'homework_task_id' => $task->id,
                'student_id' => $student->id,
                'submitted_by' => $uploader->id,
                'note' => $rawNote !== '' ? $rawNote : null,
                'status' => 'submitted',
            ]);

            foreach ($uploadedFiles as $file) {
                HomeworkStorage::store($file, $task, $submission, $uploader);
            }

            return $task;
        });

        $this->notifyAssignedTeacher($task, $student, $uploader, count($uploadedFiles));
        Eyal::flushCache();

        return [
            'task' => $task,
            'files_count' => count($uploadedFiles),
        ];
    }

    private function resolveTeacherForCourseSubject(Course $course, ?int $subjectId, ?int $stageId): ?int
    {
        if ($subjectId) {
            $courseSubjectTeacher = DB::table('course_subject')
                ->where('course_id', $course->id)
                ->where('subject_id', $subjectId)
                ->whereNotNull('teacher_id')
                ->value('teacher_id');
            if ($courseSubjectTeacher) {
                return (int) $courseSubjectTeacher;
            }

            if ($stageId) {
                $stageSpecific = DB::table('subject_teacher')
                    ->where('subject_id', $subjectId)
                    ->where('stage_id', $stageId)
                    ->value('teacher_id');
                if ($stageSpecific) {
                    return (int) $stageSpecific;
                }
            }

            $subjectTeacher = DB::table('subject_teacher')
                ->where('subject_id', $subjectId)
                ->value('teacher_id');
            if ($subjectTeacher) {
                return (int) $subjectTeacher;
            }
        }

        $firstCourseTeacher = DB::table('course_subject')
            ->where('course_id', $course->id)
            ->whereNotNull('teacher_id')
            ->value('teacher_id');

        return $firstCourseTeacher ? (int) $firstCourseTeacher : ($course->teacher_id ? (int) $course->teacher_id : null);
    }

    private function notifyAssignedTeacher(HomeworkTask $task, Student $student, User $uploader, int $filesCount): void
    {
        $task->loadMissing(['course', 'subject']);
        $recipients = $task->teacher_id ? collect([$task->teacher_id]) : User::where('role', 'admin')->pluck('id');
        if ($recipients->isEmpty()) {
            return;
        }

        $subjectLabel = $task->subject ? ' (مادة '.$task->subject->name.')' : '';
        $filesLabel = $filesCount > 0 ? " ($filesCount مرفق)" : '';
        $senderRole = $uploader->isStudent() ? 'الطالب' : 'ولي الأمر '.$uploader->name;

        Notifier::send(
            $recipients,
            'واجب جديد للمراجعة — '.$student->name,
            'رفع '.$senderRole.' واجب «'.$task->title.'»'.$subjectLabel.$filesLabel.' في دورة '.($task->course?->name ?? '—').'.',
            [
                'audience_type' => 'user',
                'course_id' => $task->course_id,
                'created_by' => $uploader->id,
                'push_url' => '/teacher/homework/'.$task->id,
            ]
        );

        if ($task->teacher_id) {
            $teacher = User::with('staff')->find($task->teacher_id);
            $teacherPhone = $teacher?->phone ?: $teacher?->staff?->phone;
            if ($teacherPhone) {
                WhatsAppService::sendText(
                    $teacherPhone,
                    "مرحباً أ. {$teacher->name}،\nلديك *واجب جديد* من الطالب *{$student->name}*{$subjectLabel}:\n• العنوان: {$task->title}\n• الدورة: ".($task->course?->name ?? '—'),
                    'hw-upload-'.$task->id.'-'.$teacher->id
                );
            }
        }
    }
}
