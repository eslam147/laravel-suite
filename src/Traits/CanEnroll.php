<?php

namespace LaravelSuite\Traits;

use Illuminate\Database\Eloquent\Relations\MorphMany;
use LaravelSuite\Models\Enrollment;

trait CanEnroll
{
    public function enrollments(): MorphMany
    {
        return $this->morphMany(Enrollment::class, 'student');
    }
}
