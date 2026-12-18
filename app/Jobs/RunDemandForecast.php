<?php

namespace App\Jobs;

use App\Actions\Forecasting\ForecastDemand;
use App\Models\User;
use App\Services\Forecasting\DemandDataset;
use App\Support\ActivityLogger;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Throwable;

/**
 * Trains the LSTM and stores a new forecast in the background, for the admin
 * Demand forecast page. It learns from CarHub's own booking history, or from
 * a public dataset the administrator uploaded.
 */
class RunDemandForecast implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /**
     * The cache key that says a run is waiting or training, with when it started.
     */
    public const string RUNNING_KEY = 'demand-forecast:running';

    /**
     * Training can take several minutes; longer than the Python run's own limit (carhub.forecasting.timeout).
     */
    public int $timeout = 1200;

    /**
     * A failed run is not retried: the administrator can start another.
     */
    public int $tries = 1;

    /**
     * Release the unique lock even if a worker dies mid-run.
     */
    public int $uniqueFor = 1800;

    /**
     * @param  array{path: string, name: string, date_column: string, type_column: string|null, count_column: string|null}|null  $dataset  A dataset on the local disk to learn from instead of CarHub's history.
     */
    public function __construct(public ?int $requestedBy = null, public ?array $dataset = null) {}

    /**
     * Execute the job.
     */
    public function handle(ForecastDemand $forecastDemand, DemandDataset $demandDataset): void
    {
        $actor = $this->requestedBy === null ? null : User::find($this->requestedBy);

        try {
            $history = null;
            $source = null;

            if ($this->dataset !== null) {
                try {
                    $history = $demandDataset->load(
                        Storage::disk('local')->path($this->dataset['path']),
                        CarbonImmutable::yesterday(),
                        $this->dataset['date_column'],
                        $this->dataset['type_column'],
                        $this->dataset['count_column'],
                    );
                } catch (InvalidArgumentException $exception) {
                    ActivityLogger::record('forecast.failed', __('Demand forecast not run: :error', ['error' => $exception->getMessage()]), actor: $actor);

                    return;
                }

                $source = $this->dataset['name'];
            }

            $forecastDemand->handle($history, $source, $actor);
        } finally {
            Cache::forget(self::RUNNING_KEY);
        }
    }

    /**
     * Let the administrator start another run when this one crashed.
     */
    public function failed(?Throwable $exception): void
    {
        Cache::forget(self::RUNNING_KEY);
    }
}
