<?php

namespace App\Console\Commands;

use App\Actions\Forecasting\ForecastDemand;
use App\Services\Forecasting\DemandDataset;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use InvalidArgumentException;

#[Signature('demand:forecast
    {--dataset= : Train on a public bookings CSV (e.g. from Kaggle) instead of CarHub\'s own history}
    {--date-column=date : The dataset column holding each booking\'s pickup or booking date}
    {--type-column= : The dataset column holding the car class or body type (optional)}
    {--count-column= : The dataset column holding a count per row, when rows are already totals (optional)}')]
#[Description('Forecast booking demand per body type with the LSTM model (seasonal fallback where it cannot run).')]
class ForecastDemandCommand extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(ForecastDemand $forecastDemand, DemandDataset $dataset): int
    {
        $history = null;
        $source = null;

        if ($path = $this->option('dataset')) {
            try {
                $history = $dataset->load(
                    $path,
                    CarbonImmutable::yesterday(),
                    (string) $this->option('date-column'),
                    $this->option('type-column') ?: null,
                    $this->option('count-column') ?: null,
                );
            } catch (InvalidArgumentException $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }

            $source = basename($path);
            $summary = $dataset->summary;

            $this->info(__('Training on :file: :rows rows from :first to :last (:days days, moved :shift days forward so weekdays line up).', [
                'file' => $source,
                'rows' => number_format($summary['rows']),
                'first' => $summary['first_day'],
                'last' => $summary['last_day'],
                'days' => count($history),
                'shift' => number_format($summary['shifted_days']),
            ]));

            if ($summary['skipped_dates'] + $summary['skipped_types'] > 0) {
                $this->warn(__('Skipped :dates rows without a readable date and :types rows whose car class matches no CarHub body type.', [
                    'dates' => $summary['skipped_dates'],
                    'types' => $summary['skipped_types'],
                ]));
            }
        }

        $this->info('Training and forecasting… this can take a minute.');

        $result = $forecastDemand->handle($history, $source);

        $this->table(
            ['Body type', 'Method', 'Note'],
            collect($result['types'])->map(fn (array $type, string $name) => [$name, $type['method'], $type['note'] ?? ''])->values()->all(),
        );

        if ($result['error']) {
            $this->warn($result['error']);
        }

        $this->info("Forecast run {$result['run_id']} saved.");

        return self::SUCCESS;
    }
}
