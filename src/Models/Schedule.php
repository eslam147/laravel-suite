<?php

namespace LaravelSuite\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class Schedule extends Model
{
    protected $table = 'suite_schedules';

    protected $fillable = [
        'schedulable_type',
        'schedulable_id',
        'host_type',
        'host_id',
        'title',
        'starts_at',
        'ends_at',
        'recurrence',
        'status',
        'location',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }

    public function schedulable(): MorphTo
    {
        return $this->morphTo();
    }

    public function host(): MorphTo
    {
        return $this->morphTo();
    }
}
