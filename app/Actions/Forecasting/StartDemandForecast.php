<?php

namespace App\Actions\Forecasting;

use App\Jobs\RunDemandForecast;
use App\Models\User;
use App\Services\Forecasting\DemandDataset;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class StartDemandForecast
{
    /**
     * Where uploaded datasets are kept on the local disk. Only the latest is kept.
     */
    public const string DATASET_FOLDER = 'ml/datasets';

    public function __construct(protected DemandDataset $dataset) {}

    /**
     * An administrator asks for a fresh forecast: the LSTM retrains in the
     * background on CarHub's booking history, or on a public dataset they
     * uploaded. A dataset is read once here, so a wrong column name is
     * reported at once instead of after the run.
     *
     * @return array{rows: int, skipped_dates: int, skipped_types: int, first_day: string|null, last_day: string|null, shifted_days: int}|null What was read from the dataset, if one was given.
     *
     * @throws ValidationException
     */
    public function handle(User $admin, ?UploadedFile $file = null, string $dateColumn = 'date', ?string $typeColumn = null, ?string $countColumn = null): ?array
    {
        if (! $admin->isAdmin()) {
            throw ValidationException::withMessages(['forecast' => __('Only administrators can run the demand forecast.')]);
        }

        if (self::isRunning()) {
            throw ValidationException::withMessages(['forecast' => __('A forecast is already training. Wait for it to finish.')]);
        }

        $dataset = null;
        $summary = null;

        if ($file !== null) {
            $name = Str::limit(basename($file->getClientOriginalName()), 100, '');
            $path = $file->storeAs(self::DATASET_FOLDER, now()->format('Ymd-His').'-'.Str::slug(pathinfo($name, PATHINFO_FILENAME)).'.csv', 'local');

            if ($path === false) {
                throw ValidationException::withMessages(['dataset' => __('The dataset could not be saved. Please try again.')]);
            }

            try {
                $this->dataset->load(Storage::disk('local')->path($path), CarbonImmutable::yesterday(), $dateColumn, $typeColumn, $countColumn);
            } catch (InvalidArgumentException $exception) {
                Storage::disk('local')->delete($path);

                throw ValidationException::withMessages(['dataset' => $exception->getMessage()]);
            }

            $summary = $this->dataset->summary;
            $dataset = ['path' => $path, 'name' => $name, 'date_column' => $dateColumn, 'type_column' => $typeColumn, 'count_column' => $countColumn];

            foreach (Storage::disk('local')->files(self::DATASET_FOLDER) as $older) {
                if ($older !== $path) {
                    Storage::disk('local')->delete($older);
                }
            }
        }

        // Marked before dispatching: on the sync queue the job runs (and clears it) right away.
        Cache::put(RunDemandForecast::RUNNING_KEY, ['started_at' => now()->toIso8601String(), 'source' => $dataset['name'] ?? null], now()->addMinutes(20));

        RunDemandForecast::dispatch($admin->id, $dataset);

        return $summary;
    }

    /**
     * Whether a run is waiting or training, and when it started.
     *
     * @return array{started_at: string, source: string|null}|null
     */
    public static function running(): ?array
    {
        $running = Cache::get(RunDemandForecast::RUNNING_KEY);

        if (! is_array($running) || ! is_string($running['started_at'] ?? null)) {
            return null;
        }

        return [
            'started_at' => $running['started_at'],
            'source' => is_string($running['source'] ?? null) ? $running['source'] : null,
        ];
    }

    /**
     * Whether a run is waiting or training.
     */
    public static function isRunning(): bool
    {
        return self::running() !== null;
    }
}
