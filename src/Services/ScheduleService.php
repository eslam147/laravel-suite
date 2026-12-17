<?php

namespace LaravelSuite\Services;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use LaravelSuite\Models\Schedule;

class ScheduleService
{
    public function hasConflict(
        Model $host,
        CarbonInterface $startsAt,
        CarbonInterface $endsAt,
        ?int $ignoreScheduleId = null,
    ): bool {
        return Schedule::query()
            ->where('host_type', $host->getMorphClass())
            ->where('host_id', $host->getKey())
            ->where('status', 'scheduled')
            ->when($ignoreScheduleId, fn ($q) => $q->where('id', '!=', $ignoreScheduleId))
            ->where('starts_at', '<', $endsAt)
            ->where('ends_at', '>', $startsAt)
            ->exists();
    }

    public function schedule(array $data): Schedule
    {
        $startsAt = $data['starts_at'];
        $endsAt = $data['ends_at'];

        if ($endsAt <= $startsAt) {
            throw new InvalidArgumentException('Schedule end time must be after start time.');
        }

        $host = $data['host'] ?? null;
        if ($host instanceof Model && $this->hasConflict($host, $startsAt, $endsAt)) {
            throw new InvalidArgumentException('Schedule conflicts with an existing session for this host.');
        }

        $schedulable = $data['schedulable'] ?? null;

        return Schedule::query()->create([
            'schedulable_type' => $schedulable ? $schedulable->getMorphClass() : ($data['schedulable_type'] ?? null),
            'schedulable_id' => $schedulable ? $schedulable->getKey() : ($data['schedulable_id'] ?? null),
            'host_type' => $host ? $host->getMorphClass() : ($data['host_type'] ?? null),
            'host_id' => $host ? $host->getKey() : ($data['host_id'] ?? null),
            'title' => $data['title'],
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'recurrence' => $data['recurrence'] ?? 'none',
            'status' => $data['status'] ?? 'scheduled',
            'location' => $data['location'] ?? null,
            'notes' => $data['notes'] ?? null,
        ]);
    }

    public function upcoming(int $limit = 10): Collection
    {
        return Schedule::query()
            ->where('status', 'scheduled')
            ->where('starts_at', '>=', now())
            ->orderBy('starts_at')
            ->limit($limit)
            ->get();
    }

    public function forRange(CarbonInterface $from, CarbonInterface $to): Collection
    {
        return Schedule::query()
            ->where('starts_at', '<=', $to)
            ->where('ends_at', '>=', $from)
            ->orderBy('starts_at')
            ->get();
    }

    public function cancel(Schedule $schedule): Schedule
    {
        $schedule->update(['status' => 'cancelled']);

        return $schedule;
    }

    public function complete(Schedule $schedule): Schedule
    {
        $schedule->update(['status' => 'completed']);

        return $schedule;
    }
}
