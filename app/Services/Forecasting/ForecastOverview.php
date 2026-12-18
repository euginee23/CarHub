<?php

namespace App\Services\Forecasting;

use App\Enums\VehicleType;
use App\Models\ActivityLog;
use App\Models\DemandForecast;
use App\Services\Reports\RentalReports;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\File;

/**
 * What the admin Demand forecast page shows: the latest stored forecast per
 * body type (which method made it, how accurate the LSTM was, what it expects),
 * the recent booking requests it learned from, and the last runs.
 */
class ForecastOverview
{
    /**
     * How far back "recent demand" looks, in days.
     */
    public const int RECENT_DAYS = 56;

    protected CarbonImmutable $today;

    /**
     * @var array<string, array<string, int>>|null
     */
    protected ?array $recent = null;

    public function __construct(?CarbonImmutable $today = null)
    {
        $this->today = $today ?? CarbonImmutable::today();
    }

    /**
     * The latest forecast from today on, or null when there is none ahead.
     *
     * @return array{runId: string, trainedAt: CarbonImmutable, source: string, backend: string|null, lstmTypes: int, daily: array<string, float>, types: array<string, array{type: VehicleType, method: string, meta: array<string, mixed>, daily: array<string, float>, next7: float, next30: float, perDay: float, recentPerDay: float, change: float|null}>}|null
     */
    public function latest(): ?array
    {
        $runId = DemandForecast::query()->latest('id')->value('run_id');

        if ($runId === null) {
            return null;
        }

        $rows = DemandForecast::query()
            ->where('run_id', $runId)
            ->where('date', '>=', $this->today->toDateString())
            ->orderBy('date')
            ->get();

        if ($rows->isEmpty()) {
            return null;
        }

        $recent = $this->recentByType();
        $types = [];

        foreach (VehicleType::cases() as $type) {
            $typeRows = $rows->filter(fn (DemandForecast $row) => $row->vehicle_type === $type);

            if ($typeRows->isEmpty()) {
                continue;
            }

            $daily = $typeRows->mapWithKeys(fn (DemandForecast $row) => [$row->date->toDateString() => round($row->predicted_requests, 3)])->all();
            $perDay = array_sum($daily) / count($daily);
            $recentPerDay = $recent[$type->value];

            $types[$type->value] = [
                'type' => $type,
                'method' => (string) $typeRows->first()->method,
                'meta' => $typeRows->first()->meta ?? [],
                'daily' => $daily,
                'next7' => round(array_sum(array_slice($daily, 0, 7)), 2),
                'next30' => round(array_sum(array_slice($daily, 0, 30)), 2),
                'perDay' => round($perDay, 3),
                'recentPerDay' => round($recentPerDay, 3),
                'change' => $recentPerDay > 0 ? round(($perDay - $recentPerDay) / $recentPerDay, 3) : null,
            ];
        }

        $first = $rows->first();
        $daily = [];

        foreach ($types as $type) {
            foreach ($type['daily'] as $date => $value) {
                $daily[$date] = round(($daily[$date] ?? 0) + $value, 3);
            }
        }

        $lstm = collect($types)->firstWhere('method', DemandForecast::METHOD_LSTM);

        return [
            'runId' => (string) $runId,
            'trainedAt' => CarbonImmutable::parse($first->created_at),
            'source' => (string) ($first->meta['source'] ?? 'carhub'),
            'backend' => $lstm['meta']['backend'] ?? null,
            'lstmTypes' => collect($types)->where('method', DemandForecast::METHOD_LSTM)->count(),
            'daily' => $daily,
            'types' => $types,
        ];
    }

    /**
     * Booking requests per day over the last RECENT_DAYS days, for one body type or all of them.
     *
     * @return array<string, int>
     */
    public function recentDaily(?VehicleType $type = null): array
    {
        return array_map(
            fn (array $types) => $type === null ? (int) array_sum($types) : (int) ($types[$type->value] ?? 0),
            $this->recentHistory(),
        );
    }

    /**
     * Average booking requests per day over the last RECENT_DAYS days, per body type.
     *
     * @return array<string, float>
     */
    public function recentByType(): array
    {
        $history = $this->recentHistory();

        return collect(VehicleType::cases())->mapWithKeys(fn (VehicleType $type) => [
            $type->value => array_sum(array_column($history, $type->value)) / max(1, count($history)),
        ])->all();
    }

    /**
     * The last forecast runs, newest first, from the activity log.
     *
     * @return Collection<int, ActivityLog>
     */
    public function runs(int $limit = 6): Collection
    {
        return ActivityLog::query()
            ->with('actor')
            ->whereIn('action', ['forecast.generated', 'forecast.failed'])
            ->latest('id')
            ->limit($limit)
            ->get();
    }

    /**
     * Why the latest run could not use the LSTM at all, if it could not.
     */
    public function lastError(): ?string
    {
        $last = ActivityLog::query()->whereIn('action', ['forecast.generated', 'forecast.failed'])->latest('id')->first();

        if ($last === null) {
            return null;
        }

        return $last->action === 'forecast.failed' ? $last->description : ($last->properties['error'] ?? null);
    }

    /**
     * Whether the Python environment the LSTM runs in is installed on this server.
     */
    public function engineInstalled(): bool
    {
        return is_executable((string) config('carhub.forecasting.python')) && File::exists((string) config('carhub.forecasting.script'));
    }

    /**
     * Requests per day and body type for the last RECENT_DAYS days, ending yesterday.
     *
     * @return array<string, array<string, int>>
     */
    protected function recentHistory(): array
    {
        return $this->recent ??= (new RentalReports($this->today->subDays(self::RECENT_DAYS), $this->today->subDay()))->dailyDemandByType();
    }
}
