<?php

use App\Actions\Bookings\CreateBookingRequest;
use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\GpsDevice;
use App\Models\HandoverPhoto;
use App\Models\User;
use App\Models\Vehicle;
use App\Notifications\VehicleLeftTravelArea;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/** The pickup point the travel-limited vehicle uses, in Cebu City. */
const PICKUP_LAT = 10.3157;
const PICKUP_LNG = 123.8854;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-10-01 08:00'));

    // Free within 50 km, then ₱10 per extra km, counted there and back.
    $this->vehicle = Vehicle::factory()->withTravelLimit(radiusKm: 50, ratePerKm: 10)->create(['price_per_day' => 2000, 'instant_book' => false]);
    $this->renter = User::factory()->withVerifiedIdentity()->create();
});

/**
 * A point the given distance due north of the pickup point (one degree of latitude is about 111.2 km).
 *
 * @return array{0: float, 1: float}
 */
function pointNorthOfPickup(float $km): array
{
    return [round(PICKUP_LAT + rad2deg($km / 6371.0), 7), PICKUP_LNG];
}

/**
 * Report the vehicle's position the given distance north of the pickup point, as its tracker would.
 */
function reportPositionAt(float $km): void
{
    [$lat, $lng] = pointNorthOfPickup($km);

    test()->withToken('gps_area_token')->postJson(route('api.tracking.pings'), ['lat' => $lat, 'lng' => $lng])->assertAccepted();
}

test('a destination inside the free area costs nothing extra', function () {
    expect($this->vehicle->outOfAreaFeeFor(30.0))->toBe(0)
        ->and($this->vehicle->outOfAreaFeeFor(50.0))->toBe(0)
        ->and($this->vehicle->outOfAreaFeeFor(null))->toBe(0);
});

test('each kilometre beyond the free area is charged there and back', function () {
    // 60.2 km is 10.2 km past the area: 11 started km, both ways, at ₱10.
    expect($this->vehicle->outOfAreaFeeFor(60.2))->toBe(11 * 2 * 10);
});

test('vehicles without a travel limit never charge for distance', function () {
    $vehicle = Vehicle::factory()->create();

    expect($vehicle->hasTravelLimit())->toBeFalse()
        ->and($vehicle->outOfAreaFeeFor(500.0))->toBe(0);
});

test('renters must say where they are taking the car', function () {
    Livewire::actingAs($this->renter)
        ->test('vehicle.booking-panel', ['vehicle' => Vehicle::factory()->create()])
        ->set('pickupDate', '2026-10-05')
        ->set('returnDate', '2026-10-07')
        ->call('requestBooking')
        ->assertHasErrors(['destination' => 'required']);

    expect(Booking::count())->toBe(0);
});

test('a travel-limited vehicle needs the destination pinned on the map', function () {
    Livewire::actingAs($this->renter)
        ->test('vehicle.booking-panel', ['vehicle' => $this->vehicle])
        ->set('pickupDate', '2026-10-05')
        ->set('returnDate', '2026-10-07')
        ->set('destination', 'Moalboal, Cebu')
        ->call('requestBooking')
        ->assertHasErrors(['destinationLatitude' => 'required']);

    expect(Booking::count())->toBe(0);
});

test('a destination beyond the free area adds its fee to the price', function () {
    [$lat, $lng] = pointNorthOfPickup(100.0);

    Livewire::actingAs($this->renter)
        ->test('vehicle.booking-panel', ['vehicle' => $this->vehicle])
        ->set('pickupDate', '2026-10-05')
        ->set('returnDate', '2026-10-07')
        ->set('destination', 'Bogo City')
        ->set('destinationLatitude', $lat)
        ->set('destinationLongitude', $lng)
        ->assertSeeHtml('data-test="quote-out-of-area-fee"')
        ->assertSee('50 km beyond the free area')
        ->call('requestBooking')
        ->assertHasNoErrors();

    $booking = Booking::sole();

    // 2 days at ₱2,000, plus 50 km beyond, there and back, at ₱10; the 15% service fee covers both.
    expect($booking)
        ->destination->toBe('Bogo City')
        ->destination_km->toBe(100.0)
        ->out_of_area_fee->toBe(1000)
        ->subtotal->toBe(5000)
        ->service_fee->toBe(750)
        ->total->toBe(5750)
        ->and($booking->rentSubtotal())->toBe(4000)
        ->and($booking->paidReachKm())->toBe(100.0);
});

test('a destination inside the free area keeps the plain price', function () {
    [$lat, $lng] = pointNorthOfPickup(20.0);

    Livewire::actingAs($this->renter)
        ->test('vehicle.booking-panel', ['vehicle' => $this->vehicle])
        ->set('pickupDate', '2026-10-05')
        ->set('returnDate', '2026-10-07')
        ->set('destination', 'Talisay City')
        ->set('destinationLatitude', $lat)
        ->set('destinationLongitude', $lng)
        ->assertSee('inside the free area')
        ->assertDontSeeHtml('data-test="quote-out-of-area-fee"')
        ->call('requestBooking')
        ->assertHasNoErrors();

    expect(Booking::sole())
        ->out_of_area_fee->toBe(0)
        ->subtotal->toBe(4000)
        ->total->toBe(4600);
});

test('the booking action refuses a travel-limited vehicle without a pinned destination', function () {
    expect(fn () => app(CreateBookingRequest::class)->handle(
        $this->renter,
        $this->vehicle,
        CarbonImmutable::parse('2026-10-05 09:00'),
        CarbonImmutable::parse('2026-10-07 09:00'),
        destination: ['name' => 'Somewhere'],
    ))->toThrow(ValidationException::class);
});

test('the destination and its fee show on the booking for both sides', function () {
    $booking = Booking::factory()->for($this->vehicle)->create([
        'destination' => 'Bogo City',
        'destination_km' => 100.0,
        'out_of_area_fee' => 1000,
        'subtotal' => 5000,
    ]);

    $this->actingAs($booking->renter)->get(route('trips.show', $booking))
        ->assertSuccessful()
        ->assertSee('Going to Bogo City')
        ->assertSeeHtml('data-test="out-of-area-fee"');

    $this->actingAs($booking->company)->get(route('company.bookings.show', $booking))
        ->assertSuccessful()
        ->assertSee('Going to Bogo City');
});

describe('during the trip', function () {
    beforeEach(function () {
        $this->travelTo(CarbonImmutable::parse('2026-10-05 10:00'));

        [$lat, $lng] = pointNorthOfPickup(20.0);

        $this->booking = Booking::factory()->for($this->vehicle)->status(BookingStatus::Ongoing)->between('2026-10-05 09:00', '2026-10-07 09:00')->create([
            'picked_up_at' => '2026-10-05 09:05',
            'pickup_odometer' => 42000,
            'destination' => 'Talisay City',
            'destination_latitude' => $lat,
            'destination_longitude' => $lng,
            'destination_km' => 20.0,
        ]);
        GpsDevice::factory()->withToken('gps_area_token')->for($this->vehicle)->create();
    });

    test('fixes inside the area only record how far the car has gone', function () {
        reportPositionAt(30.0);

        $booking = $this->booking->fresh();

        expect($booking->farthest_km)->toBe(30.0)
            ->and($booking->left_area_at)->toBeNull();

        Notification::assertNothingSent();
    });

    test('GPS drift just past the area is forgiven', function () {
        // 50 km paid for, with 5 km of leeway for drift and winding roads.
        reportPositionAt(54.0);

        expect($this->booking->fresh()->left_area_at)->toBeNull();

        Notification::assertNothingSent();
    });

    test('leaving the area tells the renter and the rental company, once', function () {
        reportPositionAt(80.0);
        reportPositionAt(90.0);

        $booking = $this->booking->fresh();

        expect($booking->left_area_at)->not->toBeNull()
            ->and($booking->farthest_km)->toBe(90.0);

        Notification::assertSentToTimes($booking->renter, VehicleLeftTravelArea::class, 1);
        Notification::assertSentToTimes($booking->company, VehicleLeftTravelArea::class, 1);

        $this->actingAs($booking->renter)->get(route('trips.show', $booking))->assertSeeHtml('data-test="left-area-notice"');
        $this->actingAs($booking->company)->get(route('company.bookings.show', $booking))->assertSeeHtml('data-test="left-area-notice"');
    });

    test('a vehicle without a travel limit is never flagged', function () {
        $this->vehicle->update(['travel_radius_km' => null, 'out_of_area_rate_per_km' => 0]);

        reportPositionAt(300.0);

        expect($this->booking->fresh())
            ->farthest_km->toBe(300.0)
            ->left_area_at->toBeNull();

        Notification::assertNothingSent();
    });

    test('the return records the extra distance fee, which the company marks as paid', function () {
        Storage::fake(HandoverPhoto::DISK);

        reportPositionAt(80.0);

        $this->travelTo(CarbonImmutable::parse('2026-10-07 08:45'));

        $page = Livewire::actingAs($this->booking->company)
            ->test('pages::company.bookings.show', ['booking' => $this->booking->fresh()])
            ->set('returnOdometer', '42400')
            ->set('returnFuel', 'full')
            ->set('returnPhotos', [UploadedFile::fake()->image('return.jpg')])
            ->call('recordReturn')
            ->assertHasNoErrors();

        // 80 km reached against 50 paid for: 30 km, there and back, at ₱10.
        $booking = $this->booking->fresh();

        expect($booking->excess_distance_fee)->toBe(600)
            ->and($booking->owesExcessDistanceFee())->toBeTrue();

        $this->actingAs($booking->renter)->get(route('trips.show', $booking))
            ->assertSeeHtml('data-test="excess-distance-fee"')
            ->assertSee('₱600');

        $this->actingAs($booking->company);

        $page->assertSeeHtml('data-test="settle-excess-fee"')
            ->call('settleExcessFee')
            ->assertHasNoErrors()
            ->assertDontSeeHtml('data-test="settle-excess-fee"');

        expect($booking->fresh()->excess_fee_settled_at)->not->toBeNull();
    });

    test('staying inside the area leaves nothing extra to pay at return', function () {
        Storage::fake(HandoverPhoto::DISK);

        reportPositionAt(40.0);

        Livewire::actingAs($this->booking->company)
            ->test('pages::company.bookings.show', ['booking' => $this->booking->fresh()])
            ->set('returnOdometer', '42100')
            ->set('returnFuel', 'full')
            ->set('returnPhotos', [UploadedFile::fake()->image('return.jpg')])
            ->call('recordReturn')
            ->assertHasNoErrors()
            ->assertDontSeeHtml('data-test="settle-excess-fee"');

        expect($this->booking->fresh()->excess_distance_fee)->toBe(0);
    });

    test('only the rental company can record the extra fee as paid', function () {
        $this->booking->forceFill(['status' => BookingStatus::Completed, 'farthest_km' => 80.0, 'excess_distance_fee' => 600])->save();

        expect($this->booking->renter->can('settleExcessFee', $this->booking))->toBeFalse()
            ->and($this->booking->company->can('settleExcessFee', $this->booking))->toBeTrue();
    });
});

test('rental companies set the travel area on the listing', function () {
    $vehicle = Vehicle::factory()->create();

    Livewire::actingAs($vehicle->company)
        ->test('pages::company.vehicles.form', ['vehicle' => $vehicle])
        ->set('form.limits_travel', true)
        ->set('form.travel_radius_km', '')
        ->call('save')
        ->assertHasErrors(['form.travel_radius_km' => 'required', 'form.out_of_area_rate_per_km' => 'required'])
        ->set('form.travel_radius_km', '80')
        ->set('form.out_of_area_rate_per_km', '12')
        ->call('save')
        ->assertHasNoErrors();

    expect($vehicle->fresh())
        ->travel_radius_km->toBe(80)
        ->out_of_area_rate_per_km->toBe(12);

    Livewire::actingAs($vehicle->company)
        ->test('pages::company.vehicles.form', ['vehicle' => $vehicle->fresh()])
        ->assertSet('form.limits_travel', true)
        ->set('form.limits_travel', false)
        ->call('save')
        ->assertHasNoErrors();

    expect($vehicle->fresh())
        ->travel_radius_km->toBeNull()
        ->out_of_area_rate_per_km->toBe(0);
});

test('the listing tells renters about the travel area', function () {
    $this->get(route('vehicles.show', $this->vehicle))
        ->assertSuccessful()
        ->assertSeeHtml('data-test="travel-limit"')
        ->assertSee('free within 50 km');
});
