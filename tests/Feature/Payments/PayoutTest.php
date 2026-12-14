<?php

use App\Actions\Bookings\ConfirmVehicleReceived;
use App\Actions\Bookings\RemindRenterToConfirmPickup;
use App\Actions\Payments\ReleasePayout;
use App\Enums\BookingStatus;
use App\Enums\PayoutStatus;
use App\Models\ActivityLog;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\PayoutUpdated;
use App\Notifications\VehicleReceiptReminder;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-10-05 10:00'));

    $this->admin = User::factory()->admin()->create();
    $this->booking = Booking::factory()
        ->status(BookingStatus::Ongoing)
        ->between('2026-10-05 09:00', '2026-10-07 09:00')
        ->create(['subtotal' => 15000, 'service_fee' => 2250, 'total' => 17250, 'picked_up_at' => now()->subHour()]);
    $this->renter = $this->booking->renter;
    $this->company = $this->booking->company;
});

test('CarHub holds a paid booking\'s payout until the renter confirms they have the vehicle', function (BookingStatus $status, ?PayoutStatus $payout) {
    $this->booking->forceFill(['status' => $status])->save();

    expect($this->booking->payoutStatus())->toBe($payout);
})->with([
    'approved, not paid yet' => [BookingStatus::Approved, null],
    'awaiting payment' => [BookingStatus::AwaitingPayment, null],
    'paid and confirmed' => [BookingStatus::Confirmed, PayoutStatus::Held],
    'on the trip' => [BookingStatus::Ongoing, PayoutStatus::Held],
    'returned' => [BookingStatus::Completed, PayoutStatus::Held],
    'cancelled' => [BookingStatus::Cancelled, null],
]);

test('the rental company sees the renter paid CarHub and its share is held', function () {
    Payment::factory()->paid()->for($this->booking)->create(['amount' => 1725000]);

    Livewire::actingAs($this->company)
        ->test('pages::company.bookings.show', ['booking' => $this->booking])
        ->assertSee('Payout to rental company')
        ->assertSee('Held by CarHub')
        ->assertSee('Renter paid CarHub')
        ->assertSee('17,250.00')
        ->assertSee('15,000.00')
        ->assertSee('Waiting for renter to confirm')
        ->assertSee('CarHub is waiting for the renter to confirm they have the car');
});

test('the rental company sees held payouts on its bookings list and overview', function () {
    $this->booking->forceFill(['status' => BookingStatus::Confirmed, 'picked_up_at' => null])->save();

    Livewire::actingAs($this->company)
        ->test('pages::company.bookings.index')
        ->set('tab', 'upcoming')
        ->assertSee('data-test="payout-badge"', escape: false)
        ->assertSee('Held by CarHub');

    Livewire::actingAs($this->company)
        ->test('pages::company.dashboard')
        ->assertSee('data-test="held-by-carhub"', escape: false)
        ->assertSee('₱15,000')
        ->assertSee('Paid to CarHub — hand over');

    expect(Livewire::actingAs($this->company)->test('pages::company.dashboard')->instance()->stats)
        ->toMatchArray(['held' => 15000, 'released' => 0]);
});

test('after the handover the renter confirms they have the vehicle and the payout is ready', function () {
    Livewire::actingAs($this->renter)
        ->test('pages::trips.show', ['booking' => $this->booking])
        ->assertSee('data-test="confirm-receipt"', escape: false)
        ->call('confirmReceipt')
        ->assertHasNoErrors()
        ->assertDontSee('data-test="confirm-receipt"', escape: false)
        ->assertSee('You confirmed you have the car');

    $booking = $this->booking->fresh();

    expect($booking->renter_confirmed_pickup_at)->not->toBeNull()
        ->and($booking->payoutStatus())->toBe(PayoutStatus::Ready)
        ->and(ActivityLog::where('action', 'booking.vehicle_received')->where('actor_id', $this->renter->id)->exists())->toBeTrue();

    Notification::assertSentTo($this->company, PayoutUpdated::class, fn (PayoutUpdated $notification) => $notification->status === PayoutStatus::Ready);
    Notification::assertSentTo($this->admin, PayoutUpdated::class, fn (PayoutUpdated $notification, array $channels, User $admin) => $notification->toArray($admin)['url'] === route('admin.payouts', ['status' => 'ready']));
    Notification::assertNotSentTo($this->renter, PayoutUpdated::class);
});

test('the renter can confirm as soon as the booking is paid, without waiting for the company to record the handover', function () {
    $this->booking->forceFill(['status' => BookingStatus::Confirmed, 'picked_up_at' => null])->save();

    Livewire::actingAs($this->renter)
        ->test('pages::trips.show', ['booking' => $this->booking])
        ->assertSee('data-test="confirm-receipt-button"', escape: false)
        ->assertSee('Only press this once the car and its keys are in your hands')
        ->call('confirmReceipt')
        ->assertHasNoErrors()
        ->assertSee('You confirmed you have the car');

    expect($this->booking->fresh())
        ->status->toBe(BookingStatus::Confirmed)
        ->payoutStatus()->toBe(PayoutStatus::Ready);

    Notification::assertSentTo($this->company, PayoutUpdated::class, fn (PayoutUpdated $notification) => str_contains($notification->toArray($this->company)['body'], 'Please also record the handover in CarHub.'));

    Livewire::actingAs($this->admin)
        ->test('pages::admin.payouts')
        ->assertSee('Yes — renter has the car')
        ->assertSee('handover not recorded by the company')
        ->assertSee('data-test="release-payout"', escape: false);
});

test('a booking that is not paid cannot be confirmed', function (BookingStatus $status) {
    $this->booking->forceFill(['status' => $status, 'picked_up_at' => null])->save();

    expect($this->renter->can('confirmReceipt', $this->booking))->toBeFalse()
        ->and(fn () => app(ConfirmVehicleReceived::class)->handle($this->booking, $this->renter))->toThrow(ValidationException::class);

    Livewire::actingAs($this->renter)
        ->test('pages::trips.show', ['booking' => $this->booking])
        ->assertDontSee('data-test="confirm-receipt-button"', escape: false);
})->with([BookingStatus::Approved, BookingStatus::AwaitingPayment, BookingStatus::Cancelled]);

test('only the renter on the booking can confirm, and only once', function () {
    expect(fn () => app(ConfirmVehicleReceived::class)->handle($this->booking, $this->company))->toThrow(ValidationException::class)
        ->and(fn () => app(ConfirmVehicleReceived::class)->handle($this->booking, User::factory()->withVerifiedIdentity()->create()))->toThrow(ValidationException::class)
        ->and($this->company->can('confirmReceipt', $this->booking))->toBeFalse();

    app(ConfirmVehicleReceived::class)->handle($this->booking, $this->renter);

    expect($this->renter->can('confirmReceipt', $this->booking->fresh()))->toBeFalse()
        ->and(fn () => app(ConfirmVehicleReceived::class)->handle($this->booking->fresh(), $this->renter))->toThrow(ValidationException::class);
});

test('a renter who returned the car without confirming can still confirm', function () {
    $this->booking->forceFill(['status' => BookingStatus::Completed, 'returned_at' => now()])->save();

    expect($this->renter->can('confirmReceipt', $this->booking))->toBeTrue();

    app(ConfirmVehicleReceived::class)->handle($this->booking, $this->renter);

    expect($this->booking->fresh()->payoutStatus())->toBe(PayoutStatus::Ready);
});

test('an administrator releases a ready payout and the rental company is told', function () {
    $this->booking->forceFill(['renter_confirmed_pickup_at' => now()])->save();

    $component = Livewire::actingAs($this->admin)
        ->test('pages::admin.payouts')
        ->assertSee($this->booking->reference)
        ->assertSee('data-test="release-payout"', escape: false);

    expect($component->instance()->totals['ready'])->toBe(['count' => 1, 'amount' => 15000]);

    $component->call('startRelease', $this->booking->id)
        ->assertSee('Release ₱15,000.00 to '.$this->company->displayName().'?')
        ->assertSee($this->company->payoutAccount()->describe())
        ->call('release')
        ->assertHasErrors(['transferReference' => 'required'])
        ->set('transferReference', '  GC-1234567  ')
        ->call('release')
        ->assertHasNoErrors()
        ->assertDontSee('data-test="release-payout"', escape: false);

    $booking = $this->booking->fresh();

    expect($booking->payoutStatus())->toBe(PayoutStatus::Released)
        ->and($booking->payout_released_by)->toBe($this->admin->id)
        ->and($booking->payout_reference)->toBe('GC-1234567')
        ->and($booking->payout_destination)->toBe($this->company->payoutAccount()->describe())
        ->and(ActivityLog::where('action', 'payout.released')->where('actor_id', $this->admin->id)->exists())->toBeTrue();

    Notification::assertSentTo($this->company, PayoutUpdated::class, fn (PayoutUpdated $notification) => $notification->status === PayoutStatus::Released
        && str_contains($notification->toArray($this->company)['body'], 'GC-1234567')
        && str_contains($notification->toArray($this->company)['body'], $this->company->payoutAccount()->describe()));

    Livewire::actingAs($this->company)
        ->test('pages::company.bookings.show', ['booking' => $booking])
        ->assertSee('Released')
        ->assertSee('GC-1234567');
});

test('a payout stays held while the renter has not confirmed they have the vehicle', function () {
    Livewire::actingAs($this->admin)
        ->test('pages::admin.payouts')
        ->assertDontSee('data-test="release-payout"', escape: false)
        ->assertSee('data-test="release-payout-locked"', escape: false)
        ->assertSee('Unlocks when the renter confirms')
        ->assertSee('Waiting for renter to confirm')
        ->call('startRelease', $this->booking->id)
        ->set('transferReference', 'GC-1234567')
        ->call('release')
        ->assertHasErrors('payout');

    expect($this->booking->fresh()->payout_released_at)->toBeNull();
    Notification::assertNotSentTo($this->company, PayoutUpdated::class);
});

test('a payout is released only once, and only by an administrator', function () {
    $this->booking->forceFill(['renter_confirmed_pickup_at' => now()])->save();

    expect(fn () => app(ReleasePayout::class)->handle($this->booking, $this->company))->toThrow(AuthorizationException::class);

    app(ReleasePayout::class)->handle($this->booking, $this->admin);

    expect(fn () => app(ReleasePayout::class)->handle($this->booking->fresh(), $this->admin))->toThrow(ValidationException::class);
});

test('a cancelled booking has no payout to release', function () {
    $this->booking->forceFill(['status' => BookingStatus::Cancelled, 'renter_confirmed_pickup_at' => now()])->save();

    expect(fn () => app(ReleasePayout::class)->handle($this->booking, $this->admin))->toThrow(ValidationException::class);
});

test('payouts can be filtered by stage, with ready ones first', function () {
    $ready = Booking::factory()->status(BookingStatus::Completed)->create(['renter_confirmed_pickup_at' => now()]);
    Booking::factory()->status(BookingStatus::Completed)->create(['renter_confirmed_pickup_at' => now(), 'payout_released_at' => now()]);
    Booking::factory()->approved()->create();

    $component = Livewire::actingAs($this->admin)->test('pages::admin.payouts');

    expect($component->instance()->bookings->total())->toBe(3)
        ->and($component->instance()->bookings->first()->is($ready))->toBeTrue();

    foreach (['held' => 1, 'ready' => 1, 'released' => 1] as $status => $count) {
        expect($component->set('status', $status)->instance()->bookings->total())->toBe($count);
    }
});

test('only administrators can open the payouts page', function () {
    $this->actingAs($this->company)->get(route('admin.payouts'))->assertForbidden();
    $this->actingAs($this->admin)->get(route('admin.payouts'))->assertOk()->assertSee('Payouts');
});

test('the admin overview and booking page point to payouts waiting to be released', function () {
    $this->booking->forceFill(['renter_confirmed_pickup_at' => now()])->save();

    Livewire::actingAs($this->admin)
        ->test('pages::admin.dashboard')
        ->assertSee('Payouts ready to release');

    Livewire::actingAs($this->admin)
        ->test('pages::admin.bookings.show', ['booking' => $this->booking])
        ->assertSee('Ready to release')
        ->assertSee(route('admin.payouts', ['status' => 'ready', 'search' => $this->booking->reference]));
});

test('an administrator can remind a renter who has not confirmed yet', function () {
    Livewire::actingAs($this->admin)
        ->test('pages::admin.payouts')
        ->assertSee('data-test="remind-renter"', escape: false)
        ->call('remindRenter', $this->booking->id)
        ->assertHasNoErrors();

    Notification::assertSentTo($this->renter, VehicleReceiptReminder::class, fn (VehicleReceiptReminder $notification) => $notification->toArray($this->renter)['url'] === route('trips.show', $this->booking));

    expect(ActivityLog::where('action', 'booking.receipt_reminder')->where('actor_id', $this->admin->id)->exists())->toBeTrue()
        ->and(fn () => app(RemindRenterToConfirmPickup::class)->handle($this->booking, $this->company))->toThrow(AuthorizationException::class);
});

test('a renter is not reminded before pickup is due or after confirming', function () {
    $this->booking->forceFill(['status' => BookingStatus::Confirmed, 'picked_up_at' => null, 'pickup_at' => now()->addDay(), 'return_at' => now()->addDays(3)])->save();

    Livewire::actingAs($this->admin)
        ->test('pages::admin.payouts')
        ->assertSee('Not handed over yet')
        ->assertDontSee('data-test="remind-renter"', escape: false)
        ->call('remindRenter', $this->booking->id)
        ->assertHasErrors('reminder');

    $this->booking->forceFill(['status' => BookingStatus::Ongoing, 'picked_up_at' => now(), 'renter_confirmed_pickup_at' => now()])->save();

    expect(fn () => app(RemindRenterToConfirmPickup::class)->handle($this->booking, $this->admin))->toThrow(ValidationException::class);
    Notification::assertNotSentTo($this->renter, VehicleReceiptReminder::class);
});

test('once pickup time has passed, a renter who has not confirmed is prompted and can be reminded, handover recorded or not', function () {
    $this->booking->forceFill(['status' => BookingStatus::Confirmed, 'picked_up_at' => null])->save();

    Livewire::actingAs($this->admin)
        ->test('pages::admin.payouts')
        ->assertSee('handover not recorded')
        ->assertSee('data-test="remind-renter"', escape: false)
        ->call('remindRenter', $this->booking->id)
        ->assertHasNoErrors();

    Notification::assertSentTo($this->renter, VehicleReceiptReminder::class);

    Livewire::actingAs($this->renter)
        ->test('pages::renter.dashboard')
        ->assertSee('Do you have the '.$this->booking->vehicle->name.'?');
});

test('renters are prompted on their trips list and overview to confirm they have the car', function () {
    Livewire::actingAs($this->renter)
        ->test('pages::trips.index')
        ->set('tab', 'upcoming')
        ->assertSee('data-test="confirm-receipt-needed"', escape: false);

    Livewire::actingAs($this->renter)
        ->test('pages::renter.dashboard')
        ->assertSee('Do you have the '.$this->booking->vehicle->name.'?')
        ->assertSee(route('trips.show', $this->booking));

    $this->booking->forceFill(['renter_confirmed_pickup_at' => now()])->save();

    Livewire::actingAs($this->renter)
        ->test('pages::renter.dashboard')
        ->assertDontSee('Do you have the '.$this->booking->vehicle->name.'?');
});
