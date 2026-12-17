<?php

namespace LaravelSuite\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LaravelSuite\Models\Attendance;
use LaravelSuite\Models\Course;
use LaravelSuite\Models\Enrollment;

class EducationService
{
    public function __construct(
        private readonly AccountingService $accounting,
    ) {}

    public function createCourse(array $data): Course
    {
        return Course::query()->create([
            'code' => $data['code'],
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'price' => $data['price'] ?? 0,
            'capacity' => $data['capacity'] ?? null,
            'is_active' => $data['is_active'] ?? true,
        ]);
    }

    /**
     * Enroll a student model into a course and optionally generate a tuition invoice.
     */
    public function enroll(Course $course, Model $student, bool $createInvoice = true): Enrollment
    {
        if (! $course->is_active) {
            throw new InvalidArgumentException('Cannot enroll in an inactive course.');
        }

        if ($course->capacity !== null) {
            $activeCount = $course->enrollments()->where('status', 'active')->count();
            if ($activeCount >= $course->capacity) {
                throw new InvalidArgumentException('Course capacity has been reached.');
            }
        }

        return DB::transaction(function () use ($course, $student, $createInvoice): Enrollment {
            $invoiceId = null;

            if ($createInvoice && (float) $course->price > 0) {
                $invoice = $this->accounting->createInvoice([
                    'billable' => $student,
                    'items' => [
                        [
                            'description' => "Course Enrollment: {$course->title}",
                            'quantity' => 1,
                            'unit_price' => (float) $course->price,
                        ],
                    ],
                ]);
                $invoiceId = $invoice->id;
            }

            return Enrollment::query()->create([
                'course_id' => $course->id,
                'student_type' => $student->getMorphClass(),
                'student_id' => $student->getKey(),
                'status' => 'active',
                'enrolled_at' => now(),
                'invoice_id' => $invoiceId,
            ]);
        });
    }

    public function recordAttendance(
        Enrollment $enrollment,
        string $date,
        string $status = 'present',
        ?string $notes = null,
    ): Attendance {
        return Attendance::query()->updateOrCreate(
            [
                'enrollment_id' => $enrollment->id,
                'date' => $date,
            ],
            [
                'status' => $status,
                'notes' => $notes,
            ],
        );
    }

    public function attendanceRate(Course $course): float
    {
        $enrollmentIds = $course->enrollments()->pluck('id');
        if ($enrollmentIds->isEmpty()) {
            return 0.0;
        }

        $total = Attendance::query()->whereIn('enrollment_id', $enrollmentIds)->count();
        if ($total === 0) {
            return 0.0;
        }

        $present = Attendance::query()
            ->whereIn('enrollment_id', $enrollmentIds)
            ->whereIn('status', ['present', 'late'])
            ->count();

        return round(($present / $total) * 100, 2);
    }
}
