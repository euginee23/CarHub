<?php

use App\Models\Vehicle;
use Database\Seeders\VehicleSeeder;
use Illuminate\Support\Collection;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(VehicleSeeder::class);
});

/**
 * The filtered vehicles a browse component is currently rendering.
 *
 * @return Collection<int, Vehicle>
 */
function renderedVehicles(Testable $component): Collection
{
    return $component->instance()->vehicles;
}

/**
 * Every seeded vehicle, for building expectations.
 *
 * @return Collection<int, Vehicle>
 */
function demoVehicles(): Collection
{
    return Vehicle::listed()->get();
}

test('the browse page lists every vehicle by default', function () {
    $component = Livewire::test('pages::marketing.browse')->assertOk();

    expect(renderedVehicles($component))->toHaveCount(demoVehicles()->count());
});

test('filtering by body type narrows the results', function () {
    $expected = demoVehicles()->filter(fn (Vehicle $vehicle) => $vehicle->type->value === 'SUV');

    $component = Livewire::test('pages::marketing.browse')
        ->set('type', 'SUV')
        ->assertSee($expected->first()->name);

    expect(renderedVehicles($component)->map(fn (Vehicle $vehicle) => $vehicle->type->value)->unique()->values()->all())->toBe(['SUV']);
    expect(renderedVehicles($component))->toHaveCount($expected->count());
});

test('searching matches on model name', function () {
    $component = Livewire::test('pages::marketing.browse')
        ->set('search', 'Fortuner')
        ->assertSee('Toyota Fortuner')
        ->assertDontSee('Suzuki Swift');

    expect(renderedVehicles($component))->toHaveCount(1);
});

test('searching matches on location', function () {
    $expected = demoVehicles()->where('location', 'Mandaue City');

    $component = Livewire::test('pages::marketing.browse')->set('search', 'mandaue');

    expect(renderedVehicles($component))->toHaveCount($expected->count());
});

test('the maximum daily rate excludes pricier vehicles', function () {
    $component = Livewire::test('pages::marketing.browse')->set('maxPrice', '2500');

    expect(renderedVehicles($component)->max('price_per_day'))->toBeLessThanOrEqual(2500);
    expect(renderedVehicles($component))->toHaveCount(demoVehicles()->where('price_per_day', '<=', 2500)->count());
});

test('the minimum seats filter only keeps larger vehicles', function () {
    $component = Livewire::test('pages::marketing.browse')->set('seats', '7');

    expect(renderedVehicles($component)->min('seats'))->toBeGreaterThanOrEqual(7);
    expect(renderedVehicles($component))->toHaveCount(demoVehicles()->where('seats', '>=', 7)->count());
});

test('sorting by price orders the results cheapest first', function () {
    $component = Livewire::test('pages::marketing.browse')->set('sort', 'price-asc');

    expect(renderedVehicles($component)->first()->price_per_day)
        ->toBe(demoVehicles()->min('price_per_day'));
});

test('a single filter can be cleared', function () {
    $component = Livewire::test('pages::marketing.browse')
        ->set('type', 'SUV')
        ->call('clearFilter', 'type')
        ->assertSet('type', '');

    expect(renderedVehicles($component))->toHaveCount(demoVehicles()->count());
});

test('all filters can be cleared at once', function () {
    $component = Livewire::test('pages::marketing.browse')
        ->set('type', 'Van')
        ->set('search', 'Hiace')
        ->set('sort', 'rating')
        ->call('clearFilters')
        ->assertSet('type', '')
        ->assertSet('search', '')
        ->assertSet('sort', 'recommended');

    expect(renderedVehicles($component))->toHaveCount(demoVehicles()->count());
});

test('over-filtering shows the empty state', function () {
    $component = Livewire::test('pages::marketing.browse')
        ->set('type', 'Van')
        ->set('maxPrice', '1500')
        ->assertSee('No vehicles match those filters');

    expect(renderedVehicles($component))->toBeEmpty();
});

test('search terms from the home page search bar are applied on mount', function () {
    $this->get(route('vehicles.index', ['search' => 'Fortuner']))
        ->assertOk()
        ->assertSee('Toyota Fortuner')
        ->assertDontSee('Suzuki Swift');
});

test('draft and unlisted vehicles are never shown', function () {
    $draft = Vehicle::factory()->draft()->create(['brand' => 'Hidden', 'model' => 'Draft']);
    $unlisted = Vehicle::factory()->unlisted()->create(['brand' => 'Hidden', 'model' => 'Unlisted']);

    $component = Livewire::test('pages::marketing.browse')->set('search', 'Hidden');

    expect(renderedVehicles($component))->toBeEmpty();
});

test('trip dates carried over from the home page are shown for context', function () {
    $this->get(route('vehicles.index', ['pickup' => '2026-09-01', 'return' => '2026-09-04']))
        ->assertOk()
        ->assertSee('Sep 1')
        ->assertSee('Sep 4, 2026');
});

test('filtering by features shows only vehicles that have every ticked feature', function () {
    $wanted = ['Dashcam', 'Bluetooth audio'];
    $expected = demoVehicles()->filter(fn (Vehicle $vehicle) => array_diff($wanted, $vehicle->features) === []);

    $component = Livewire::test('pages::marketing.browse')
        ->set('features', $wanted)
        ->assertSee(__('With :features', ['features' => 'Bluetooth audio, Dashcam']));

    expect(renderedVehicles($component)->modelKeys())->toEqualCanonicalizing($expected->modelKeys());
});

test('selecting all features keeps only fully equipped vehicles', function () {
    $loaded = Vehicle::factory()->create(['features' => Vehicle::FEATURE_OPTIONS]);

    $component = Livewire::test('pages::marketing.browse')
        ->set('features', Vehicle::FEATURE_OPTIONS)
        ->assertSee(__('All features'));

    expect(renderedVehicles($component)->modelKeys())->toContain($loaded->id)
        ->and(renderedVehicles($component)->every(fn (Vehicle $vehicle) => array_diff(Vehicle::FEATURE_OPTIONS, $vehicle->features) === []))->toBeTrue();
});

test('unknown features are ignored and the feature filter can be cleared', function () {
    $component = Livewire::test('pages::marketing.browse')
        ->set('features', ['Jetpack'])
        ->assertSee(__('Select all'));

    expect(renderedVehicles($component))->toHaveCount(demoVehicles()->count());

    $component->set('features', ['Dashcam'])->call('clearFilter', 'features')->assertSet('features', []);
});
