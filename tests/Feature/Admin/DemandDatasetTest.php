<?php

use App\Enums\VehicleType;
use App\Models\DemandForecast;
use App\Models\Vehicle;
use App\Services\Forecasting\DemandDataset;
use Carbon\CarbonImmutable;

beforeEach(function () {
    // Sunday, so "yesterday" is a Saturday.
    $this->travelTo(CarbonImmutable::parse('2026-10-11 09:00'));

    // Never start TensorFlow in tests: the seasonal fallback stands in for the LSTM.
    config(['carhub.forecasting.python' => '/nonexistent/python']);
});

/**
 * Write a CSV to a temporary file and return its path.
 *
 * @param  array<int, array<int, string|int>>  $rows
 */
function datasetFile(array $rows): string
{
    $path = tempnam(sys_get_temp_dir(), 'dataset').'.csv';
    $handle = fopen($path, 'w');

    foreach ($rows as $row) {
        fputcsv($handle, $row);
    }

    fclose($handle);

    return $path;
}

test('car classes from public datasets map onto CarHub body types', function (string $label, ?VehicleType $type) {
    expect(app(DemandDataset::class)->matchType($label))->toBe($type);
})->with([
    ['SUV', VehicleType::Suv],
    ['Compact SUV', VehicleType::Suv],
    ['Economy', VehicleType::Hatchback],
    ['Hatchback', VehicleType::Hatchback],
    ['Mini Van', VehicleType::Mpv],
    ['Minivan', VehicleType::Mpv],
    ['Cargo Van', VehicleType::Van],
    ['Intermediate', VehicleType::Sedan],
    ['Executive', VehicleType::Sedan],
    ['Business', null],
    ['Pick-up Truck', VehicleType::Pickup],
    ['Motorbike', null],
]);

test('a dataset with one row per booking becomes daily requests per body type', function () {
    $path = datasetFile([
        ['booking_id', 'Pickup Date', 'Car Class'],
        [1, '2024-03-01', 'SUV'],
        [2, '2024-03-01 14:30', 'Economy'],
        [3, '2024-03-01', 'suv'],
        [4, '2024-03-03', 'Intermediate'],
        [5, 'not a date', 'SUV'],
        [6, '2024-03-03', 'Motorbike'],
    ]);

    $dataset = app(DemandDataset::class);
    $history = $dataset->load($path, CarbonImmutable::yesterday(), 'pickup date', 'car class');

    expect($history)->toHaveCount(3)
        ->and(array_values($history)[0]['SUV'])->toBe(2.0)
        ->and(array_values($history)[0]['Hatchback'])->toBe(1.0)
        ->and(array_values($history)[1]['Sedan'])->toBe(0.0)
        ->and(array_values($history)[2]['Sedan'])->toBe(1.0)
        ->and($dataset->summary)->toMatchArray(['rows' => 4, 'skipped_dates' => 1, 'skipped_types' => 1]);
});

test('dataset dates move forward by whole weeks to end just before today', function () {
    // Friday, March 1st and Sunday, March 3rd, 2024.
    $path = datasetFile([['date', 'type'], ['2024-03-01', 'SUV'], ['2024-03-03', 'SUV']]);

    $history = app(DemandDataset::class)->load($path, CarbonImmutable::yesterday(), 'date', 'type');

    $first = CarbonImmutable::parse(array_key_first($history));
    $last = CarbonImmutable::parse(array_key_last($history));

    expect($first->dayOfWeek)->toBe(CarbonImmutable::parse('2024-03-01')->dayOfWeek)
        ->and($last->lte(CarbonImmutable::yesterday()))->toBeTrue()
        ->and($last->gt(CarbonImmutable::yesterday()->subWeek()))->toBeTrue();
});

test('a count column is summed instead of counting rows', function () {
    $path = datasetFile([['day', 'segment', 'rentals'], ['2024-03-01', 'Van', 4], ['2024-03-01', 'Van', 3]]);

    $history = app(DemandDataset::class)->load($path, CarbonImmutable::yesterday(), 'day', 'segment', 'rentals');

    expect(array_values($history)[0]['Van'])->toBe(7.0);
});

test('without a body type column, each day is split by CarHub\'s listed fleet', function () {
    Vehicle::factory()->count(3)->create(['type' => VehicleType::Suv]);
    Vehicle::factory()->create(['type' => VehicleType::Sedan]);

    $path = datasetFile([['date'], ['2024-03-01'], ['2024-03-01'], ['2024-03-01'], ['2024-03-01']]);

    $day = array_values(app(DemandDataset::class)->load($path, CarbonImmutable::yesterday()))[0];

    expect($day['SUV'])->toBe(3.0)
        ->and($day['Sedan'])->toBe(1.0)
        ->and($day['Van'])->toBe(0.0);
});

test('a missing column is reported by name', function () {
    $path = datasetFile([['when', 'class'], ['2024-03-01', 'SUV']]);

    expect(fn () => app(DemandDataset::class)->load($path, CarbonImmutable::yesterday(), 'date'))
        ->toThrow(InvalidArgumentException::class, 'The dataset has no "date" column. Its columns are: when, class.');
});

test('the forecast command trains on a dataset and keeps where the history came from', function () {
    $rows = [['date', 'class']];

    for ($day = CarbonImmutable::parse('2023-01-01'); $day->lte(CarbonImmutable::parse('2024-03-31')); $day = $day->addDay()) {
        $rows[] = [$day->toDateString(), $day->isWeekend() ? 'SUV' : 'Sedan'];
    }

    $this->artisan('demand:forecast', ['--dataset' => datasetFile($rows), '--type-column' => 'class'])
        ->expectsOutputToContain('Training on')
        ->assertSuccessful();

    $forecast = DemandForecast::where('vehicle_type', 'SUV')->orderBy('date')->get();

    expect($forecast)->not->toBeEmpty()
        ->and($forecast->first()->date->toDateString() >= today()->toDateString())->toBeTrue()
        ->and(str_ends_with($forecast->first()->meta['source'], '.csv'))->toBeTrue()
        ->and($forecast->sum('predicted_requests'))->toBeGreaterThan(0);
});

test('the forecast command explains an unreadable dataset', function () {
    $this->artisan('demand:forecast', ['--dataset' => '/nonexistent/kaggle.csv'])
        ->expectsOutputToContain('cannot be read')
        ->assertFailed();

    expect(DemandForecast::count())->toBe(0);
});
