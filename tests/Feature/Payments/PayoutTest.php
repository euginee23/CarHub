<?php

use App\Actions\Bookings\ConfirmVehicleReceived;
use App\Actions\Payments\ReleasePayout;
use App\Enums\BookingStatus;
use App\Enums\PayoutStatus;
use App\Models\ActivityLog;
use App\Models\Booking;
use App\Models\User;
use App\Notifications\PayoutUpdated;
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

test('the rental company sees its share is held by CarHub', function () {
    Livewire::actingAs($this->company)
        ->test('pages::company.bookings.show', ['booking' => $this->booking])
        ->assertSee('Payout to rental company')
        ->assertSee('Held by CarHub')
        ->assertSee('15,000.00')
        ->assertSee('Not confirmed yet');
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

test('the renter cannot confirm before the rental company records the handover', function () {
    $this->booking->forceFill(['status' => BookingStatus::Confirmed, 'picked_up_at' => null])->save();

    Livewire::actingAs($this->renter)
        ->test('pages::trips.show', ['booking' => $this->booking])
        ->assertDontSee('data-test="confirm-receipt"', escape: false)
        ->assertSee('CarHub holds your payment')
        ->call('confirmReceipt')
        ->assertForbidden();

    expect(fn () => app(ConfirmVehicleReceived::class)->handle($this->booking, $this->renter))->toThrow(ValidationException::class);
    expect($this->booking->fresh()->payoutStatus())->toBe(PayoutStatus::Held);
});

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
        ->set('transferReference', '  GC-1234567  ')
        ->call('release')
        ->assertHasNoErrors()
        ->assertDontSee('data-test="release-payout"', escape: false);

    $booking = $this->booking->fresh();

    expect($booking->payoutStatus())->toBe(PayoutStatus::Released)
        ->and($booking->payout_released_by)->toBe($this->admin->id)
        ->and($booking->payout_reference)->toBe('GC-1234567')
        ->and(ActivityLog::where('action', 'payout.released')->where('actor_id', $this->admin->id)->exists())->toBeTrue();

    Notification::assertSentTo($this->company, PayoutUpdated::class, fn (PayoutUpdated $notification) => $notification->status === PayoutStatus::Released
        && str_contains($notification->toArray($this->company)['body'], 'GC-1234567'));

    Livewire::actingAs($this->company)
        ->test('pages::company.bookings.show', ['booking' => $booking])
        ->assertSee('Released')
        ->assertSee('GC-1234567');
});

test('a payout stays held while the renter has not confirmed they have the vehicle', function () {
    Livewire::actingAs($this->admin)
        ->test('pages::admin.payouts')
        ->assertDontSee('data-test="release-payout"', escape: false)
        ->call('startRelease', $this->booking->id)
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
