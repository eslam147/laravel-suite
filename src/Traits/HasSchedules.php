<?php

namespace LaravelSuite\Traits;

use Illuminate\Database\Eloquent\Relations\MorphMany;
use LaravelSuite\Models\Schedule;

trait HasSchedules
{
    public function schedules(): MorphMany
    {
        return $this->morphMany(Schedule::class, 'schedulable');
    }

    public function hostedSchedules(): MorphMany
    {
        return $this->morphMany(Schedule::class, 'host');
    }
}
