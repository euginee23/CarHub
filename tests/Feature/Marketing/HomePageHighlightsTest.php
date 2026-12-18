<?php

use App\Enums\BookingStatus;
use App\Enums\VehicleStatus;
use App\Enums\VehicleType;
use App\Models\Booking;
use App\Models\DemandForecast;
use App\Models\Review;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Reports\MarketplaceHighlights;

beforeEach(function () {
    $this->travelTo('2026-12-03 10:00:00');
});

test('the trust strip counts what is really on CarHub', function () {
    $company = User::factory()->verifiedCompany()->create();
    $listed = Vehicle::factory()->count(2)->for($company, 'company')->create();
    Vehicle::factory()->draft()->create();
    Booking::factory()->forVehicle($listed->first())->status(BookingStatus::Completed)->create();
    User::factory()->renter()->create();
    User::factory()->withVerifiedIdentity()->suspended()->create();

    expect(app(MarketplaceHighlights::class)->totals())->toBe([
        'vehicles' => 2,
        'companies' => 1,
        'verifiedRenters' => 1,
        'completedTrips' => 1,
    ]);
});

test('the home page no longer shows made-up figures', function () {
    Vehicle::factory()->create();

    $this->get(route('home'))
        ->assertOk()
        ->assertSee('Rental companies')
        ->assertSee('Completed trips')
        ->assertDontSee('Cities served')
        ->assertDontSee('4.8/5')
        ->assertDontSee('Illustrative figures')
        ->assertDontSee('2021 Toyota Innova in Cebu City')
        ->assertDontSee('Patricia Gonzales');
});

test('testimonials stay hidden until renters have reviewed a trip', function () {
    Vehicle::factory()->create();

    $this->get(route('home'))
        ->assertOk()
        ->assertDontSee('data-test="testimonials"', escape: false);
});

test('testimonials are renters\' own favourable reviews', function () {
    $vehicle = Vehicle::factory()->create(['brand' => 'Toyota', 'model' => 'Vios', 'year' => 2022]);
    $renter = User::factory()->withVerifiedIdentity()->create(['name' => 'Maria Santos']);
    $booking = Booking::factory()->forVehicle($vehicle)->status(BookingStatus::Completed)->create(['renter_id' => $renter->id]);
    Review::factory()->for($booking)->create(['rating' => 5, 'comment' => 'Clean car and a quick handover.']);
    Review::factory()->for(Booking::factory()->forVehicle($vehicle)->status(BookingStatus::Completed))->create(['rating' => 2, 'comment' => 'Pickup was late.']);
    Review::factory()->for(Booking::factory()->forVehicle($vehicle)->status(BookingStatus::Completed))->create(['rating' => 5, 'comment' => null]);

    $this->get(route('home'))
        ->assertOk()
        ->assertSee('data-test="testimonials"', escape: false)
        ->assertSee('Clean car and a quick handover.')
        ->assertSee('Maria Santos')
        ->assertSee('Rented the '.$vehicle->name)
        ->assertSee('Rated 4.0 out of 5 across 3 reviews.')
        ->assertDontSee('Pickup was late.');
});

test('testimonials leave out vehicles that are no longer listed', function () {
    $listed = Vehicle::factory()->create();
    $unlisted = Vehicle::factory()->create(['status' => VehicleStatus::Unlisted]);
    Review::factory()->for(Booking::factory()->forVehicle($listed)->status(BookingStatus::Completed))->create(['rating' => 5, 'comment' => 'Still on CarHub.']);
    Review::factory()->for(Booking::factory()->forVehicle($unlisted)->status(BookingStatus::Completed))->create(['rating' => 5, 'comment' => 'Taken off CarHub.']);

    expect(app(MarketplaceHighlights::class)->testimonials()->pluck('comment')->all())->toBe(['Still on CarHub.']);
});

test('the demand panel shows the marketplace\'s real rate and requests', function () {
    $vehicle = Vehicle::factory()->create(['price_per_day' => 2000]);
    Vehicle::factory()->create(['price_per_day' => 3000]);
    Booking::factory()->forVehicle($vehicle)->count(2)->create(['created_at' => now()->subDays(3)]);
    Booking::factory()->forVehicle($vehicle)->create(['created_at' => now()->subDays(40)]);

    $demand = app(MarketplaceHighlights::class)->demand();

    expect($demand['averageRate'])->toBe(2500)
        ->and($demand['companies'])->toBe(2)
        ->and($demand['last30Days']['requests'])->toBe(2)
        ->and($demand['requestChange'])->toBe(1.0)
        ->and($demand['weeklyRequests'])->toHaveCount(12)
        ->and(array_sum($demand['weeklyRequests']))->toBe(3)
        ->and(array_key_first($demand['weeklyRequests']))->toBe('2026-09-14')
        ->and($demand['forecastRequests'])->toBeNull();

    $this->get(route('home'))
        ->assertOk()
        ->assertSee('Average daily rate on CarHub')
        ->assertSee('2,500')
        ->assertSee('+100% requests vs. the previous 30 days')
        ->assertSee('Across 2 vehicles listed by 2 rental companies.')
        ->assertDontSee('forecast for the next four weeks');
});

test('the demand panel mentions the stored forecast when there is one', function () {
    Vehicle::factory()->create();
    DemandForecast::factory()->create(['vehicle_type' => VehicleType::Suv, 'date' => now()->addDays(2), 'predicted_requests' => 3.4]);
    DemandForecast::factory()->create(['vehicle_type' => VehicleType::Suv, 'date' => now()->addDays(40), 'predicted_requests' => 9]);

    expect(app(MarketplaceHighlights::class)->demand()['forecastRequests'])->toBe(3);

    $this->get(route('home'))->assertSee('About 3 more requests are forecast for the next four weeks.');
});

test('a forecast learned from a public dataset is not claimed on the home page', function () {
    Vehicle::factory()->create();
    DemandForecast::factory()->create(['vehicle_type' => VehicleType::Sedan, 'date' => now()->addDays(2), 'predicted_requests' => 1500, 'meta' => ['source' => 'analytics-vidhya-hackathon-april-2022-train.csv']]);

    expect(app(MarketplaceHighlights::class)->demand()['forecastRequests'])->toBeNull();

    $this->get(route('home'))->assertDontSee('forecast for the next four weeks');
});

test('the demand panel is left out while nothing is listed', function () {
    Vehicle::factory()->draft()->create();

    expect(app(MarketplaceHighlights::class)->demand())->toBeNull();

    $this->get(route('home'))
        ->assertOk()
        ->assertDontSee('data-test="marketplace-demand"', escape: false);
});
