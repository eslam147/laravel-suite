<?php

namespace LaravelSuite\Services;

use Illuminate\Database\Eloquent\Builder;
use LaravelSuite\Models\Attendance;
use LaravelSuite\Models\Course;
use LaravelSuite\Models\Enrollment;
use LaravelSuite\Models\Invoice;
use LaravelSuite\Models\Schedule;

class AnalyticsService
{
    public function __construct(
        private readonly AccountingService $accounting,
    ) {}

    public function for(string $modelClass): ModelAnalyticsQuery
    {
        return new ModelAnalyticsQuery($modelClass);
    }

    /**
     * @return array{
     *     revenue: float,
     *     expenses: float,
     *     net_income: float,
     *     total_invoiced: float,
     *     total_collected: float,
     *     outstanding_balance: float
     * }
     */
    public function financialSummary(?string $from = null, ?string $to = null): array
    {
        $income = $this->accounting->incomeStatement($from, $to);

        $invoiceQuery = Invoice::query()->where('status', '!=', 'void');
        if ($from) {
            $invoiceQuery->whereDate('issue_date', '>=', $from);
        }
        if ($to) {
            $invoiceQuery->whereDate('issue_date', '<=', $to);
        }

        $totalInvoiced = (float) $invoiceQuery->sum('total');
        $totalCollected = (float) $invoiceQuery->sum('paid_amount');

        return [
            ...$income,
            'total_invoiced' => round($totalInvoiced, 2),
            'total_collected' => round($totalCollected, 2),
            'outstanding_balance' => round(max(0.0, $totalInvoiced - $totalCollected), 2),
        ];
    }

    /**
     * @return array{
     *     total_courses: int,
     *     active_enrollments: int,
     *     attendance_rate: float
     * }
     */
    public function educationSummary(): array
    {
        $totalAttendance = Attendance::query()->count();
        $presentCount = Attendance::query()->whereIn('status', ['present', 'late'])->count();

        return [
            'total_courses' => Course::query()->count(),
            'active_enrollments' => Enrollment::query()->where('status', 'active')->count(),
            'attendance_rate' => $totalAttendance > 0 ? round(($presentCount / $totalAttendance) * 100, 2) : 0.0,
        ];
    }

    /**
     * @return array{total: int, scheduled: int, completed: int, cancelled: int, upcoming: int}
     */
    public function scheduleSummary(): array
    {
        return [
            'total' => Schedule::query()->count(),
            'scheduled' => Schedule::query()->where('status', 'scheduled')->count(),
            'completed' => Schedule::query()->where('status', 'completed')->count(),
            'cancelled' => Schedule::query()->where('status', 'cancelled')->count(),
            'upcoming' => Schedule::query()->where('status', 'scheduled')->where('starts_at', '>=', now())->count(),
        ];
    }

    /**
     * بيانات جاهزة للرسوم البيانية (الاتجاه اليومي للإيرادات والمصروفات وتوزيع الفواتير).
     *
     * @return array{
     *     daily_trend: list<array{date: string, label: string, sales: float, purchases: float}>,
     *     invoice_status: list<array{label: string, value: int, key: string}>,
     *     payment_types: list<array{label: string, value: int, key: string}>
     * }
     */
    public function financialCharts(int $days = 7): array
    {
        $dailyTrend = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $date = now()->subDays($i)->toDateString();
            $sales = (float) Invoice::query()
                ->where('invoice_type', 'sale')
                ->whereDate('issue_date', $date)
                ->sum('total');
            $purchases = (float) Invoice::query()
                ->where('invoice_type', 'purchase')
                ->whereDate('issue_date', $date)
                ->sum('total');

            $dailyTrend[] = [
                'date' => $date,
                'label' => now()->subDays($i)->format('m/d'),
                'sales' => round($sales, 2),
                'purchases' => round($purchases, 2),
            ];
        }

        return [
            'daily_trend' => $dailyTrend,
            'invoice_status' => [
                ['key' => 'paid', 'label' => 'مدفوعة', 'value' => Invoice::query()->where('status', 'paid')->count()],
                ['key' => 'partial', 'label' => 'مدفوعة جزئياً', 'value' => Invoice::query()->where('status', 'partial')->count()],
                ['key' => 'issued', 'label' => 'صادرة (غير مدفوعة)', 'value' => Invoice::query()->where('status', 'issued')->count()],
            ],
            'payment_types' => [
                ['key' => 'cash', 'label' => 'كاش', 'value' => Invoice::query()->where('payment_type', 'cash')->count()],
                ['key' => 'credit', 'label' => 'آجل', 'value' => Invoice::query()->where('payment_type', 'credit')->count()],
                ['key' => 'mixed', 'label' => 'متنوع', 'value' => Invoice::query()->where('payment_type', 'mixed')->count()],
            ],
        ];
    }
}

class ModelAnalyticsQuery
{
    private Builder $query;

    private string $dateColumn = 'created_at';

    public function __construct(string $modelClass)
    {
        $this->query = $modelClass::query();
    }

    public function dateColumn(string $column): self
    {
        $this->dateColumn = $column;

        return $this;
    }

    public function between(string $from, string $to): self
    {
        $this->query
            ->whereDate($this->dateColumn, '>=', $from)
            ->whereDate($this->dateColumn, '<=', $to);

        return $this;
    }

    public function where(string $column, mixed $operatorOrValue, mixed $value = null): self
    {
        func_num_args() === 2
            ? $this->query->where($column, $operatorOrValue)
            : $this->query->where($column, $operatorOrValue, $value);

        return $this;
    }

    public function count(): int
    {
        return (clone $this->query)->count();
    }

    public function sum(string $column): float
    {
        return round((float) (clone $this->query)->sum($column), 2);
    }

    public function avg(string $column): float
    {
        return round((float) (clone $this->query)->avg($column), 2);
    }

    /**
     * @return array<string, int>
     */
    public function groupByCount(string $column): array
    {
        return (clone $this->query)
            ->selectRaw("{$column} as group_key, COUNT(*) as aggregate_count")
            ->groupBy($column)
            ->pluck('aggregate_count', 'group_key')
            ->map(fn ($count) => (int) $count)
            ->all();
    }
}
