<?php

use App\Actions\Forecasting\ForecastDemand;
use App\Actions\Forecasting\StartDemandForecast;
use App\Enums\VehicleType;
use App\Jobs\RunDemandForecast;
use App\Models\ActivityLog;
use App\Models\DemandForecast;
use App\Models\User;
use App\Services\Forecasting\DemandDataset;
use App\Services\Forecasting\ForecastOverview;
use App\Support\ChartScale;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 09:00'));
    $this->admin = User::factory()->admin()->create();

    // Never start Python in tests: the seasonal fallback stands in for the LSTM.
    config(['carhub.forecasting.python' => '/nonexistent/python']);
});

/**
 * A booking dataset with a weekday/weekend pattern, as a CSV upload.
 */
function rentalDataset(string $dateColumn = 'pickup_date'): UploadedFile
{
    $csv = "{$dateColumn},car_class\n";

    for ($day = CarbonImmutable::parse('2023-01-01'); $day->lte(CarbonImmutable::parse('2023-12-31')); $day = $day->addDay()) {
        $csv .= $day->toDateString().','.($day->isWeekend() ? 'SUV' : 'Economy')."\n";
    }

    return UploadedFile::fake()->createWithContent('kaggle-car-rentals.csv', $csv);
}

/**
 * Store a forecast run: Sedan from the LSTM, SUV from the seasonal fallback.
 */
function storeForecastRun(string $runId = 'run-latest'): void
{
    foreach (range(0, 29) as $offset) {
        $date = today()->addDays($offset)->toDateString();

        DemandForecast::factory()->create([
            'run_id' => $runId, 'vehicle_type' => VehicleType::Sedan, 'date' => $date, 'predicted_requests' => 0.5,
            'method' => DemandForecast::METHOD_LSTM, 'meta' => ['model' => 'lstm-v1', 'backend' => 'torch', 'val_mae' => 0.412, 'train_windows' => 269, 'source' => 'carhub'],
        ]);
        DemandForecast::factory()->create([
            'run_id' => $runId, 'vehicle_type' => VehicleType::Suv, 'date' => $date, 'predicted_requests' => 0.25,
            'method' => DemandForecast::METHOD_SEASONAL, 'meta' => ['reason' => 'too few requests to learn from', 'source' => 'carhub'],
        ]);
    }
}

test('only administrators open the demand forecast page, from the admin menu', function () {
    $this->actingAs(User::factory()->verifiedCompany()->create())->get(route('admin.forecast'))->assertForbidden();
    $this->actingAs(User::factory()->renter()->create())->get(route('admin.forecast'))->assertForbidden();

    $this->actingAs($this->admin)->get(route('admin.forecast'))
        ->assertOk()
        ->assertSee('Demand forecast')
        ->assertSee(route('admin.forecast'));
});

test('without a forecast the page says how to make one, and that the LSTM is missing', function () {
    Livewire::actingAs($this->admin)
        ->test('pages::admin.forecast')
        ->assertSee('No forecast yet')
        ->assertSee('The LSTM is not installed on this server')
        ->assertSee('How the model works')
        ->assertSee('LSTM (32 units)')
        ->assertSee('or a public rental dataset uploaded here (its latest 1095 days');
});

test('the latest run shows which body types the LSTM forecast and how accurate it was', function () {
    // Each run replaces the days ahead, so an older run only keeps days already past.
    DemandForecast::factory()->create(['run_id' => 'run-old', 'date' => today()->subDay()->toDateString(), 'predicted_requests' => 9]);
    storeForecastRun();

    Livewire::actingAs($this->admin)
        ->test('pages::admin.forecast')
        ->assertSee('1 of 2')
        ->assertSee('Seasonal fallback')
        ->assertSee('Validation error (MAE): 0.41 requests a day')
        ->assertSee('269 training windows')
        ->assertSee('too few requests to learn from')
        ->assertSee('running on PyTorch')
        ->assertSee('22.5')
        ->assertDontSee('No forecast yet');

    $latest = (new ForecastOverview)->latest();

    expect($latest['runId'])->toBe('run-latest')
        ->and($latest['types']['Sedan']['next7'])->toBe(3.5)
        ->and($latest['types']['Sedan']['next30'])->toBe(15.0)
        ->and($latest['daily'][today()->toDateString()])->toBe(0.75);
});

test('the charts follow the chosen body type', function () {
    storeForecastRun();

    Livewire::actingAs($this->admin)
        ->test('pages::admin.forecast')
        ->set('bodyType', 'SUV')
        ->assertSee('SUV demand')
        ->assertSee('0.25')
        ->set('bodyType', 'nonsense')
        ->assertSee('Demand, all body types');
});

test('retraining runs in the background and the page waits for it', function () {
    Queue::fake();

    $page = Livewire::actingAs($this->admin)
        ->test('pages::admin.forecast')
        ->call('retrain')
        ->assertSet('watching', true)
        ->assertSee('Training the LSTM…');

    Queue::assertPushed(RunDemandForecast::class, fn (RunDemandForecast $job) => $job->requestedBy === $this->admin->id && $job->dataset === null);

    // A second run is refused while the first is training.
    $page->call('retrain')->assertHasErrors('forecast');
    Queue::assertPushed(RunDemandForecast::class, 1);

    // The worker finishes: the page shows the new forecast and stops waiting.
    Cache::forget(RunDemandForecast::RUNNING_KEY);
    storeForecastRun();

    $page->call('checkProgress')
        ->assertSet('watching', false)
        ->assertDontSee('Training the LSTM…')
        ->assertSee('1 of 2');
});

test('a run forecasts every body type and records who asked for it', function () {
    Livewire::actingAs($this->admin)
        ->test('pages::admin.forecast')
        ->call('retrain')
        ->assertSet('watching', false)
        ->assertSee('0 of 6');

    expect(DemandForecast::distinct()->count('vehicle_type'))->toBe(6)
        ->and(Cache::has(RunDemandForecast::RUNNING_KEY))->toBeFalse();

    $log = ActivityLog::where('action', 'forecast.generated')->sole();

    expect($log->actor_id)->toBe($this->admin->id)
        ->and($log->properties['error'])->toContain('not installed');
});

test('the LSTM\'s output is stored with its accuracy and the engine it ran on', function () {
    Storage::fake('local');
    config(['carhub.forecasting.python' => PHP_BINARY]);

    Process::fake(function (PendingProcess $process) {
        $series = ['forecast' => collect(range(0, 29))->map(fn (int $offset) => ['date' => today()->addDays($offset)->toDateString(), 'value' => 1.25])->all(), 'val_mae' => 0.37, 'train_windows' => 280];
        File::put(Storage::disk('local')->path('ml/forecast.json'), json_encode(['model' => 'lstm', 'version' => 'lstm-v1', 'backend' => 'torch', 'series' => ['Sedan' => $series], 'skipped' => ['Van' => 'too few requests to learn from']]));

        return Process::result();
    });

    $result = app(ForecastDemand::class)->handle(actor: $this->admin);

    Process::assertRan(fn (PendingProcess $process) => in_array('--lookback', $process->command, true));

    $sedan = DemandForecast::where('vehicle_type', 'Sedan')->first();

    expect($result['types']['Sedan']['method'])->toBe('lstm')
        ->and($result['types']['Van']['note'])->toBe('too few requests to learn from')
        ->and($sedan->predicted_requests)->toBe(1.25)
        ->and($sedan->meta)->toMatchArray(['backend' => 'torch', 'val_mae' => 0.37, 'train_windows' => 280, 'source' => 'carhub']);
});

test('a failed LSTM run explains why on the page', function () {
    Storage::fake('local');
    config(['carhub.forecasting.python' => PHP_BINARY]);
    Process::fake(fn () => Process::result(errorOutput: "Traceback...\nModuleNotFoundError: No module named 'keras'", exitCode: 1));

    app(ForecastDemand::class)->handle();

    Livewire::actingAs($this->admin)
        ->test('pages::admin.forecast')
        ->assertSee('The last run could not use the LSTM')
        ->assertSee('No module named')
        ->assertSee('by the system (weekly schedule or server command)');
});

test('administrators train the LSTM on an uploaded public dataset', function () {
    Queue::fake();
    Storage::fake('local');
    Storage::disk('local')->put(StartDemandForecast::DATASET_FOLDER.'/older.csv', 'date');

    Livewire::actingAs($this->admin)
        ->test('pages::admin.forecast')
        ->set('form.file', rentalDataset())
        ->set('form.date_column', 'pickup_date')
        ->set('form.type_column', 'car_class')
        ->call('trainOnDataset')
        ->assertHasNoErrors()
        ->assertSet('form.date_column', 'date');

    Queue::assertPushed(RunDemandForecast::class, function (RunDemandForecast $job) {
        return $job->dataset['name'] === 'kaggle-car-rentals.csv'
            && $job->dataset['type_column'] === 'car_class'
            && Storage::disk('local')->exists($job->dataset['path']);
    });

    expect(Storage::disk('local')->files(StartDemandForecast::DATASET_FOLDER))->toHaveCount(1);
});

test('a column that is not in the dataset is refused before training', function () {
    Queue::fake();
    Storage::fake('local');

    Livewire::actingAs($this->admin)
        ->test('pages::admin.forecast')
        ->set('form.file', rentalDataset())
        ->set('form.date_column', '10-12-22')
        ->call('trainOnDataset')
        ->assertHasErrors(['form.date_column' => 'in']);

    Queue::assertNothingPushed();
    expect(Storage::disk('local')->files(StartDemandForecast::DATASET_FOLDER))->toBeEmpty()
        ->and(StartDemandForecast::isRunning())->toBeFalse();
});

test('a dataset run stores where its history came from', function () {
    Storage::fake('local');

    Livewire::actingAs($this->admin)
        ->test('pages::admin.forecast')
        ->set('form.file', rentalDataset())
        ->set('form.date_column', 'pickup_date')
        ->set('form.type_column', 'car_class')
        ->call('trainOnDataset')
        ->assertHasNoErrors()
        ->assertSee('kaggle-car-rentals.csv');

    $suv = DemandForecast::where('vehicle_type', 'SUV')->get();

    expect($suv->first()->meta['source'])->toBe('kaggle-car-rentals.csv')
        ->and($suv->sum('predicted_requests'))->toBeGreaterThan(0)
        ->and(ActivityLog::where('action', 'forecast.generated')->sole()->description)->toContain('kaggle-car-rentals.csv');
});

test('a run whose dataset has gone is logged and lets the next run start', function () {
    Storage::fake('local');
    Cache::put(RunDemandForecast::RUNNING_KEY, ['started_at' => now()->toIso8601String(), 'source' => 'gone.csv'], 60);

    (new RunDemandForecast($this->admin->id, ['path' => 'ml/datasets/gone.csv', 'name' => 'gone.csv', 'date_column' => 'date', 'type_column' => null, 'count_column' => null]))
        ->handle(app(ForecastDemand::class), app(DemandDataset::class));

    expect(ActivityLog::where('action', 'forecast.failed')->sole()->description)->toContain('cannot be read')
        ->and(StartDemandForecast::isRunning())->toBeFalse()
        ->and(DemandForecast::count())->toBe(0);
});

test('chart labels keep two places for small fractions', function () {
    expect(ChartScale::compact(0.25))->toBe('0.25')
        ->and(ChartScale::compact(0.5))->toBe('0.5')
        ->and(ChartScale::compact(2.5))->toBe('2.5')
        ->and(ChartScale::compact(3.75))->toBe('3.75')
        ->and(ChartScale::compact(12.5))->toBe('12.5')
        ->and(ChartScale::compact(3))->toBe('3');
});

test('an empty FORECAST_PYTHON falls back to the project\'s virtual environment', function () {
    $_ENV['FORECAST_PYTHON'] = $_SERVER['FORECAST_PYTHON'] = '';

    try {
        $config = require config_path('carhub.php');
    } finally {
        unset($_ENV['FORECAST_PYTHON'], $_SERVER['FORECAST_PYTHON']);
    }

    expect($config['forecasting']['python'])->toBe(base_path('ml/.venv/bin/python'));
});

test('a forecast learned from a dataset is not compared with CarHub\'s own recent demand', function () {
    storeForecastRun();
    DemandForecast::query()->update(['meta->source' => 'kaggle-car-rentals.csv']);

    Livewire::actingAs($this->admin)
        ->test('pages::admin.forecast')
        ->assertSee('this forecast learned from kaggle-car-rentals.csv')
        ->assertSee('Per day, forecast')
        ->assertDontSee('Per day, forecast vs.');
});

/**
 * An hourly demand dataset shaped like the Kaggle one the panel chose (date, hour, demand).
 */
function hourlyDemandDataset(): UploadedFile
{
    $csv = "date,hour,demand\n";

    for ($day = CarbonImmutable::parse('2020-01-01'); $day->lte(CarbonImmutable::parse('2020-06-30')); $day = $day->addDay()) {
        foreach ([8, 12, 18] as $hour) {
            $csv .= $day->toDateString().','.$hour.','.($day->isWeekend() ? 90 : 60)."\n";
        }
    }

    return UploadedFile::fake()->createWithContent('analytics-vidhya-hackathon-april-2022-train.csv', $csv);
}

test('picking a dataset lists its columns and fills in the date and count columns', function () {
    Queue::fake();
    Storage::fake('local');

    Livewire::actingAs($this->admin)
        ->test('pages::admin.forecast')
        ->assertSee('Choose the file first.')
        ->set('form.file', hourlyDemandDataset())
        ->assertHasNoErrors()
        ->assertSet('form.columns', ['date', 'hour', 'demand'])
        ->assertSet('form.date_column', 'date')
        ->assertSet('form.count_column', 'demand')
        ->assertSet('form.type_column', '')
        ->assertSee('First row of the file:')
        ->assertSee('date = 2020-01-01 · hour = 8 · demand = 60')
        ->assertSee('None: each row is one booking')
        ->call('trainOnDataset')
        ->assertHasNoErrors();

    Queue::assertPushed(RunDemandForecast::class, fn (RunDemandForecast $job) => $job->dataset['date_column'] === 'date'
        && $job->dataset['count_column'] === 'demand'
        && $job->dataset['type_column'] === null);
});

test('a dataset with one row per booking gets its car class column picked, and no count', function () {
    Storage::fake('local');

    Livewire::actingAs($this->admin)
        ->test('pages::admin.forecast')
        ->set('form.file', rentalDataset())
        ->assertSet('form.columns', ['pickup_date', 'car_class'])
        ->assertSet('form.date_column', 'pickup_date')
        ->assertSet('form.type_column', 'car_class')
        ->assertSet('form.count_column', '');
});

test('a file without column names is refused as soon as it is picked', function () {
    Storage::fake('local');

    Livewire::actingAs($this->admin)
        ->test('pages::admin.forecast')
        ->set('form.file', UploadedFile::fake()->createWithContent('empty.csv', "\n\n"))
        ->assertHasErrors('form.file')
        ->assertSet('form.columns', []);
});
