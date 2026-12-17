<?php

namespace LaravelSuite\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class Enrollment extends Model
{
    protected $table = 'suite_enrollments';

    protected $fillable = [
        'course_id',
        'student_type',
        'student_id',
        'status',
        'enrolled_at',
        'invoice_id',
    ];

    protected function casts(): array
    {
        return [
            'enrolled_at' => 'datetime',
        ];
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class, 'course_id');
    }

    public function student(): MorphTo
    {
        return $this->morphTo();
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'invoice_id');
    }

    public function attendances(): HasMany
    {
        return $this->hasMany(Attendance::class, 'enrollment_id');
    }
}
