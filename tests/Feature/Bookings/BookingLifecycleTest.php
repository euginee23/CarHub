<?php

use App\Actions\Bookings\TransitionBooking;
use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\BookingStatusUpdated;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
});

test('bookings only move along the allowed lifecycle', function (BookingStatus $from, BookingStatus $to, bool $allowed) {
    expect($from->canTransitionTo($to))->toBe($allowed);
})->with([
    [BookingStatus::Requested, BookingStatus::Approved, true],
    [BookingStatus::Requested, BookingStatus::Confirmed, false],
    [BookingStatus::Approved, BookingStatus::AwaitingPayment, true],
    [BookingStatus::AwaitingPayment, BookingStatus::Confirmed, true],
    [BookingStatus::Confirmed, BookingStatus::Ongoing, true],
    [BookingStatus::Ongoing, BookingStatus::Completed, true],
    [BookingStatus::Ongoing, BookingStatus::Cancelled, false],
    [BookingStatus::Completed, BookingStatus::Requested, false],
    [BookingStatus::Declined, BookingStatus::Approved, false],
]);

test('an invalid transition is refused and nothing is recorded', function () {
    $booking = Booking::factory()->create();

    expect(fn () => app(TransitionBooking::class)->handle($booking, BookingStatus::Completed))->toThrow(LogicException::class);

    expect($booking->fresh()->status)->toBe(BookingStatus::Requested)
        ->and($booking->statusChanges()->count())->toBe(0);
});

test('every transition is written to the booking history', function () {
    $booking = Booking::factory()->create();
    $company = $booking->company;

    app(TransitionBooking::class)->handle($booking, BookingStatus::Approved, $company, 'Looks good.');

    $change = $booking->statusChanges()->sole();

    expect($change)
        ->from_status->toBe(BookingStatus::Requested)
        ->to_status->toBe(BookingStatus::Approved)
        ->changed_by->toBe($company->id)
        ->note->toBe('Looks good.');
});

test('the renter can cancel before paying and the rental company is told', function () {
    $booking = Booking::factory()->approved()->create();

    Livewire::actingAs($booking->renter)
        ->test('booking.cancel', ['booking' => $booking])
        ->set('reason', 'Plans changed.')
        ->call('cancel')
        ->assertHasNoErrors()
        ->assertRedirect(route('trips.show', $booking));

    expect($booking->fresh())
        ->status->toBe(BookingStatus::Cancelled)
        ->cancelled_by->toBe($booking->renter_id)
        ->cancellation_reason->toBe('Plans changed.');

    Notification::assertSentTo($booking->company, BookingStatusUpdated::class);
    Notification::assertNotSentTo($booking->renter, BookingStatusUpdated::class);
});

test('cancelling while awaiting payment closes the open checkout', function () {
    config(['carhub.payments.driver' => 'simulated']);
    $booking = Booking::factory()->status(BookingStatus::AwaitingPayment)->create(['payment_due_at' => now()->addDay()]);
    $payment = Payment::factory()->for($booking)->create(['provider' => 'simulated']);

    Livewire::actingAs($booking->renter)
        ->test('booking.cancel', ['booking' => $booking])
        ->call('cancel')
        ->assertHasNoErrors();

    expect($booking->fresh()->status)->toBe(BookingStatus::Cancelled)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Expired);
});

test('a checkout paid moments before cancelling confirms the booking instead', function () {
    config(['carhub.payments.driver' => 'simulated']);
    $booking = Booking::factory()->status(BookingStatus::AwaitingPayment)->create(['payment_due_at' => now()->addDay()]);
    $payment = Payment::factory()->for($booking)->create([
        'provider' => 'simulated',
        'amount' => $booking->totalInCentavos(),
        'payload' => ['simulated_outcome' => 'paid', 'simulated_method' => 'qrph'],
    ]);

    Livewire::actingAs($booking->renter)
        ->test('booking.cancel', ['booking' => $booking])
        ->call('cancel')
        ->assertHasErrors('booking')
        ->assertSee('Your payment has already gone through, so your booking is confirmed and can no longer be cancelled here.')
        ->assertNoRedirect();

    expect($booking->fresh()->status)->toBe(BookingStatus::Confirmed)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid);
});

test('a confirmed booking cannot be cancelled by the renter', function () {
    $booking = Booking::factory()->confirmed()->create();

    Livewire::actingAs($booking->renter)
        ->test('booking.cancel', ['booking' => $booking])
        ->call('cancel')
        ->assertForbidden();

    expect($booking->fresh()->status)->toBe(BookingStatus::Confirmed);
});

test('renters see their trips grouped by stage', function () {
    $renter = User::factory()->create();
    $upcoming = Booking::factory()->for($renter, 'renter')->create();
    $cancelled = Booking::factory()->for($renter, 'renter')->status(BookingStatus::Cancelled)->create();
    Booking::factory()->create(); // Someone else's trip.

    $component = Livewire::actingAs($renter)->test('pages::trips.index');

    expect($component->instance()->bookings->pluck('id')->all())->toBe([$upcoming->id]);

    $component->set('tab', 'cancelled');

    expect($component->instance()->bookings->pluck('id')->all())->toBe([$cancelled->id]);
});

test('only the renter can open their trip page', function () {
    $booking = Booking::factory()->create();

    $this->actingAs($booking->renter)->get(route('trips.show', $booking))->assertOk()->assertSee($booking->reference);
    $this->actingAs(User::factory()->withVerifiedIdentity()->create())->get(route('trips.show', $booking))->assertForbidden();
});

test('bookings are addressed by their reference, not their ID', function () {
    $booking = Booking::factory()->create();

    expect(route('trips.show', $booking))->toEndWith('/trips/'.$booking->reference);
});
