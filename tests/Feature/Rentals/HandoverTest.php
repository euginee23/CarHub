<?php

use App\Actions\Bookings\MarkVehicleReturned;
use App\Enums\BookingStatus;
use App\Enums\FuelLevel;
use App\Enums\HandoverStage;
use App\Models\Booking;
use App\Models\HandoverPhoto;
use App\Models\User;
use App\Notifications\BookingStatusUpdated;
use App\Notifications\VehicleReturnedByRenter;
use App\Services\Availability\AvailabilityChecker;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
    Storage::fake(HandoverPhoto::DISK);
    $this->travelTo(CarbonImmutable::parse('2026-10-05 08:30'));

    $this->booking = Booking::factory()->confirmed()->between('2026-10-05 09:00', '2026-10-07 09:00')->create();
    $this->booking->vehicle->forceFill(['trips_count' => 10])->save();
    $this->company = $this->booking->company;
});

/**
 * Release the vehicle from the rental company's booking page.
 */
function releaseVehicle(Booking $booking, User $company, string $odometer = '42000'): Testable
{
    return Livewire::actingAs($company)
        ->test('pages::company.bookings.show', ['booking' => $booking])
        ->set('pickupOdometer', $odometer)
        ->set('pickupFuel', 'full')
        ->set('pickupNotes', 'Small scratch on the rear bumper.')
        ->set('pickupPhotos', [UploadedFile::fake()->image('front.jpg'), UploadedFile::fake()->image('scratch.jpg')])
        ->call('releaseVehicle');
}

test('the rental company hands the vehicle over and the rental starts', function () {
    releaseVehicle($this->booking, $this->company)->assertHasNoErrors();

    $booking = $this->booking->fresh();

    expect($booking)
        ->status->toBe(BookingStatus::Ongoing)
        ->pickup_odometer->toBe(42000)
        ->pickup_fuel->toBe(FuelLevel::Full)
        ->pickup_notes->toBe('Small scratch on the rear bumper.')
        ->and($booking->picked_up_at->format('Y-m-d H:i'))->toBe('2026-10-05 08:30')
        ->and($booking->statusChanges->last()->note)->toBe('Vehicle released at 42,000 km with a full tank.');

    Notification::assertSentTo($booking->renter, BookingStatusUpdated::class, fn ($n) => $n->status === BookingStatus::Ongoing);
});

test('the vehicle cannot be released long before pickup', function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-05 06:00'));

    releaseVehicle($this->booking, $this->company)->assertHasErrors('handover');

    expect($this->booking->fresh()->status)->toBe(BookingStatus::Confirmed);
});

test('only paid bookings can be handed over', function () {
    $booking = Booking::factory()->status(BookingStatus::AwaitingPayment)->forVehicle($this->booking->vehicle)
        ->between('2026-10-05 09:00', '2026-10-06 09:00')->create();

    releaseVehicle($booking, $this->company)->assertHasErrors('handover');
});

test('the odometer reading is required', function () {
    releaseVehicle($this->booking, $this->company, '')->assertHasErrors(['pickupOdometer' => 'required']);
});

test('the rental company records the return and the rental completes', function () {
    releaseVehicle($this->booking, $this->company);
    $this->travelTo(CarbonImmutable::parse('2026-10-07 08:45'));

    Livewire::actingAs($this->company)
        ->test('pages::company.bookings.show', ['booking' => $this->booking->fresh()])
        ->set('returnOdometer', '42350')
        ->set('returnFuel', 'three_quarters')
        ->set('returnPhotos', [UploadedFile::fake()->image('return.jpg')])
        ->call('recordReturn')
        ->assertHasNoErrors();

    $booking = $this->booking->fresh();

    expect($booking)
        ->status->toBe(BookingStatus::Completed)
        ->return_odometer->toBe(42350)
        ->return_fuel->toBe(FuelLevel::ThreeQuarters)
        ->and($booking->distanceDriven())->toBe(350)
        ->and($booking->wasReturnedLate())->toBeFalse()
        ->and($booking->vehicle->fresh()->trips_count)->toBe(11)
        ->and($booking->statusChanges->last()->note)->toContain('350 km driven');

    Notification::assertSentTo($booking->renter, BookingStatusUpdated::class, fn ($n) => $n->status === BookingStatus::Completed);
});

test('a return more than an hour past the deadline is flagged late', function () {
    releaseVehicle($this->booking, $this->company);
    $this->travelTo(CarbonImmutable::parse('2026-10-07 11:00'));

    Livewire::actingAs($this->company)
        ->test('pages::company.bookings.show', ['booking' => $this->booking->fresh()])
        ->set('returnOdometer', '42100')
        ->set('returnPhotos', [UploadedFile::fake()->image('return.jpg')])
        ->call('recordReturn')
        ->assertSee('Late');

    expect($this->booking->fresh()->wasReturnedLate())->toBeTrue();
});

test('the return odometer cannot go backwards', function () {
    releaseVehicle($this->booking, $this->company);

    Livewire::actingAs($this->company)
        ->test('pages::company.bookings.show', ['booking' => $this->booking->fresh()])
        ->set('returnOdometer', '41000')
        ->set('returnPhotos', [UploadedFile::fake()->image('return.jpg')])
        ->call('recordReturn')
        ->assertHasErrors('returnOdometer');

    expect($this->booking->fresh()->status)->toBe(BookingStatus::Ongoing);
});

test('a completed rental frees the vehicle for new bookings', function () {
    $checker = app(AvailabilityChecker::class);
    $window = [CarbonImmutable::parse('2026-10-06 09:00'), CarbonImmutable::parse('2026-10-08 09:00')];

    expect($checker->isAvailable($this->booking->vehicle, ...$window))->toBeFalse();

    releaseVehicle($this->booking, $this->company);
    Livewire::actingAs($this->company)
        ->test('pages::company.bookings.show', ['booking' => $this->booking->fresh()])
        ->set('returnOdometer', '42100')
        ->set('returnPhotos', [UploadedFile::fake()->image('return.jpg')])
        ->set('returnPhotos', [UploadedFile::fake()->image('return.jpg')])
        ->call('recordReturn');

    expect($checker->isAvailable($this->booking->vehicle->fresh(), ...$window))->toBeTrue();
});

test('the renter sees the trip in progress with a link to the live map', function () {
    releaseVehicle($this->booking, $this->company);

    $this->actingAs($this->booking->renter)
        ->get(route('trips.show', $this->booking))
        ->assertOk()
        ->assertSee('You are on your trip')
        ->assertSee(route('bookings.tracking', $this->booking))
        ->assertSee('Handover record')
        ->assertSee('42,000 km');
});

test('photos of the car\'s condition are required at pickup and at return', function () {
    Livewire::actingAs($this->company)
        ->test('pages::company.bookings.show', ['booking' => $this->booking])
        ->set('pickupOdometer', '42000')
        ->call('releaseVehicle')
        ->assertHasErrors(['pickupPhotos' => 'required']);

    releaseVehicle($this->booking, $this->company);

    Livewire::actingAs($this->company)
        ->test('pages::company.bookings.show', ['booking' => $this->booking->fresh()])
        ->set('returnOdometer', '42100')
        ->call('recordReturn')
        ->assertHasErrors(['returnPhotos' => 'required']);

    expect($this->booking->fresh()->status)->toBe(BookingStatus::Ongoing);
});

test('condition photos are kept for each stage and shown to both sides', function () {
    releaseVehicle($this->booking, $this->company)->assertHasNoErrors();

    $photos = $this->booking->handoverPhotos()->get();

    expect($photos)->toHaveCount(2)
        ->and($photos->every(fn (HandoverPhoto $photo) => $photo->stage === HandoverStage::Pickup && $photo->uploaded_by === $this->company->id))->toBeTrue();

    Storage::disk(HandoverPhoto::DISK)->assertExists($photos->first()->path);

    $url = route('bookings.handover-photos.show', [$this->booking, $photos->first()]);

    $this->actingAs($this->booking->renter)->get(route('trips.show', $this->booking))->assertSee($url, escape: false);
    $this->actingAs($this->booking->renter)->get($url)->assertOk();
    $this->actingAs($this->company)->get($url)->assertOk();
    $this->actingAs(User::factory()->admin()->create())->get($url)->assertOk();
    $this->actingAs(User::factory()->withVerifiedIdentity()->create())->get($url)->assertForbidden();

    $other = Booking::factory()->create();
    $this->actingAs($other->renter)->get(route('bookings.handover-photos.show', [$other, $photos->first()]))->assertNotFound();
});

test('the renter says they returned the car and the rental company is asked to inspect it', function () {
    releaseVehicle($this->booking, $this->company);
    $this->travelTo(CarbonImmutable::parse('2026-10-07 08:40'));

    $this->actingAs($this->booking->renter)
        ->get(route('trips.show', $this->booking->fresh()))
        ->assertSee('Returning the car')
        ->assertSee('data-test="mark-returned"', escape: false);

    Livewire::actingAs($this->booking->renter)
        ->test('pages::trips.show', ['booking' => $this->booking->fresh()])
        ->set('returnNote', 'Keys left with the guard at the office.')
        ->set('renterReturnPhotos', [UploadedFile::fake()->image('parked.jpg')])
        ->call('markReturned')
        ->assertHasNoErrors()
        ->assertSee('You told the rental company you returned the car');

    $booking = $this->booking->fresh();

    expect($booking->renter_returned_at)->not->toBeNull()
        ->and($booking->renter_return_notes)->toBe('Keys left with the guard at the office.')
        ->and($booking->status)->toBe(BookingStatus::Ongoing)
        ->and($booking->handoverPhotos()->where('stage', HandoverStage::RenterReturn)->count())->toBe(1);

    Notification::assertSentTo($this->company, VehicleReturnedByRenter::class);

    Livewire::actingAs($this->company)
        ->test('pages::company.bookings.show', ['booking' => $booking])
        ->assertSee('The renter says they returned the car');

    expect(fn () => app(MarkVehicleReturned::class)->handle($booking, $booking->renter))->toThrow(ValidationException::class);
});

test('only the renter can say the car was returned, and only during the trip', function () {
    expect(fn () => app(MarkVehicleReturned::class)->handle($this->booking, $this->booking->renter))
        ->toThrow(ValidationException::class, 'Only a vehicle out on a rental can be returned.');

    releaseVehicle($this->booking, $this->company);

    expect(fn () => app(MarkVehicleReturned::class)->handle($this->booking->fresh(), $this->company))
        ->toThrow(ValidationException::class, 'Only the renter on the booking can say the vehicle was returned.');
});
