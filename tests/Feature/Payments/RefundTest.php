<?php

use App\Actions\Bookings\RequestRefund;
use App\Actions\Payments\DeclineRefundRequest;
use App\Actions\Payments\RefundRenter;
use App\Actions\Payments\ReleasePayout;
use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Enums\PayoutStatus;
use App\Models\ActivityLog;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\BookingRefunded;
use App\Notifications\BookingStatusUpdated;
use App\Notifications\RefundRequestDeclined;
use App\Notifications\RefundRequested;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-04 15:20'));

    $this->admin = User::factory()->admin()->create();
    $this->booking = Booking::factory()->confirmed()->between('2026-12-04 09:00', '2026-12-05 09:00')
        ->create(['subtotal' => 2500, 'service_fee' => 375, 'total' => 2875]);
    $this->payment = Payment::factory()->paid()->for($this->booking)->create(['amount' => 287500]);
    $this->renter = $this->booking->renter;
    $this->company = $this->booking->company;
});

test('a renter without the car asks for a refund, and the payout is locked', function () {
    Livewire::actingAs($this->renter)
        ->test('pages::trips.show', ['booking' => $this->booking])
        ->assertSee('data-test="request-refund-button"', escape: false)
        ->set('refundRequestReason', 'The car they gave me is not the one I booked.')
        ->call('requestRefund')
        ->assertHasNoErrors()
        ->assertSee('You asked for a refund')
        ->assertDontSee('data-test="confirm-receipt-button"', escape: false)
        ->assertDontSee('data-test="request-refund-button"', escape: false);

    $booking = $this->booking->fresh();

    expect($booking->payoutStatus())->toBe(PayoutStatus::Disputed)
        ->and($booking->refund_request_reason)->toBe('The car they gave me is not the one I booked.')
        ->and(ActivityLog::where('action', 'booking.refund_requested')->exists())->toBeTrue()
        ->and(fn () => app(ReleasePayout::class)->handle($booking->forceFill(['renter_confirmed_pickup_at' => now()]), $this->admin))->toThrow(ValidationException::class);

    Notification::assertSentTo($this->admin, RefundRequested::class, fn (RefundRequested $notification) => $notification->toArray($this->admin)['url'] === route('admin.payouts', ['status' => 'disputed']));
    Notification::assertSentTo($this->company, RefundRequested::class);
});

test('a renter who already confirmed can still ask for a refund if the car turns out broken', function () {
    $this->booking->forceFill(['status' => BookingStatus::Ongoing, 'picked_up_at' => now(), 'renter_confirmed_pickup_at' => now()])->save();

    Livewire::actingAs($this->renter)
        ->test('pages::trips.show', ['booking' => $this->booking])
        ->assertSee('Problem with the car? Ask for a refund')
        ->set('refundRequestReason', 'The engine died an hour after pickup.')
        ->call('requestRefund')
        ->assertHasNoErrors();

    expect($this->booking->fresh()->payoutStatus())->toBe(PayoutStatus::Disputed);
});

test('a refund request needs a reason, and can be sent once while CarHub holds the payment', function () {
    Livewire::actingAs($this->renter)
        ->test('pages::trips.show', ['booking' => $this->booking])
        ->call('requestRefund')
        ->assertHasErrors(['refundRequestReason' => 'required']);

    $request = app(RequestRefund::class);

    expect(fn () => $request->handle($this->booking, $this->company, 'Not mine to ask.'))->toThrow(ValidationException::class);

    $request->handle($this->booking, $this->renter, 'Never got the car.');

    expect(fn () => $request->handle($this->booking->fresh(), $this->renter, 'Asking again.'))->toThrow(ValidationException::class)
        ->and($this->renter->can('requestRefund', $this->booking->fresh()))->toBeFalse();

    $released = Booking::factory()->status(BookingStatus::Completed)->create(['renter_confirmed_pickup_at' => now(), 'payout_released_at' => now()]);

    expect($released->renter->can('requestRefund', $released))->toBeFalse()
        ->and(fn () => $request->handle($released, $released->renter, 'Too late.'))->toThrow(ValidationException::class);
});

test('an administrator refunds a renter who never got the car, which cancels the booking', function () {
    app(RequestRefund::class)->handle($this->booking, $this->renter, 'Wrong vehicle handed over.');

    $component = Livewire::actingAs($this->admin)
        ->test('pages::admin.payouts')
        ->assertSee('Wrong vehicle handed over.')
        ->assertSee('data-test="decline-refund"', escape: false)
        ->call('startRefund', $this->booking->id)
        ->assertSet('refundReason', 'Wrong vehicle handed over.')
        ->assertSee('Refund ₱2,875.00 to '.$this->renter->name.'?')
        ->call('refund')
        ->assertHasNoErrors()
        ->assertSee('data-test="mark-refund-sent"', escape: false);

    expect($component->instance()->totals['refunded'])->toBe(['count' => 1, 'amount' => 2875]);

    $booking = $this->booking->fresh();

    expect($booking)
        ->payoutStatus()->toBe(PayoutStatus::Refunded)
        ->status->toBe(BookingStatus::Cancelled)
        ->refunded_by->toBe($this->admin->id)
        ->and($this->payment->fresh()->status)->toBe(PaymentStatus::RefundDue)
        ->and(ActivityLog::where('action', 'payout.refunded')->where('actor_id', $this->admin->id)->exists())->toBeTrue();

    Notification::assertSentTo($this->renter, BookingRefunded::class, fn (BookingRefunded $notification) => str_contains($notification->toArray($this->renter)['body'], 'Wrong vehicle handed over.'));
    Notification::assertSentTo($this->company, BookingRefunded::class);
    Notification::assertSentTo($this->company, BookingStatusUpdated::class, fn (BookingStatusUpdated $notification) => $notification->status === BookingStatus::Cancelled);

    $component->call('markRefundSent', $this->booking->id)->assertSee('Refund sent');

    expect($this->payment->fresh()->status)->toBe(PaymentStatus::Refunded);
});

test('refunding a rental already under way keeps the trip going but pays the company nothing', function () {
    $this->booking->forceFill(['status' => BookingStatus::Ongoing, 'picked_up_at' => now()])->save();

    app(RefundRenter::class)->handle($this->booking, $this->admin, 'The car broke down on the first day.');

    $booking = $this->booking->fresh();

    expect($booking->status)->toBe(BookingStatus::Ongoing)
        ->and($booking->payoutStatus())->toBe(PayoutStatus::Refunded)
        ->and($this->renter->can('confirmReceipt', $booking))->toBeFalse()
        ->and(fn () => app(ReleasePayout::class)->handle($booking->forceFill(['renter_confirmed_pickup_at' => now()]), $this->admin))->toThrow(ValidationException::class);

    Livewire::actingAs($this->renter)
        ->test('pages::trips.show', ['booking' => $booking->fresh()])
        ->assertSee('CarHub is refunding your ₱2,875')
        ->assertSee('The car broke down on the first day.');

    Livewire::actingAs($this->company)
        ->test('pages::company.bookings.show', ['booking' => $booking->fresh()])
        ->assertSee('Refunded to renter')
        ->assertSee('the rental company is not paid for this booking');
});

test('an administrator can decline a refund request, and the payout carries on', function () {
    $this->booking->forceFill(['renter_confirmed_pickup_at' => now()])->save();
    app(RequestRefund::class)->handle($this->booking, $this->renter, 'Changed my mind.');

    Livewire::actingAs($this->admin)
        ->test('pages::admin.payouts')
        ->call('startDecline', $this->booking->id)
        ->call('declineRefund')
        ->assertHasErrors(['declineNote' => 'required'])
        ->set('declineNote', 'The car was handed over as booked and in good condition.')
        ->call('declineRefund')
        ->assertHasNoErrors();

    $booking = $this->booking->fresh();

    expect($booking->payoutStatus())->toBe(PayoutStatus::Ready)
        ->and($this->renter->can('requestRefund', $booking))->toBeFalse();

    Notification::assertSentTo($this->renter, RefundRequestDeclined::class);
    Notification::assertSentTo($this->company, RefundRequestDeclined::class);

    Livewire::actingAs($this->renter)
        ->test('pages::trips.show', ['booking' => $booking])
        ->assertSee('CarHub declined your refund request')
        ->assertSee('The car was handed over as booked and in good condition.');

    app(ReleasePayout::class)->handle($booking, $this->admin);

    expect($booking->fresh()->payoutStatus())->toBe(PayoutStatus::Released);
});

test('only money CarHub still holds can be refunded, and only by administrators', function () {
    expect(fn () => app(RefundRenter::class)->handle($this->booking, $this->company, 'Not allowed.'))->toThrow(AuthorizationException::class)
        ->and(fn () => app(DeclineRefundRequest::class)->handle($this->booking, $this->admin, 'No request.'))->toThrow(ValidationException::class);

    $this->booking->forceFill(['renter_confirmed_pickup_at' => now(), 'payout_released_at' => now()])->save();

    expect(fn () => app(RefundRenter::class)->handle($this->booking, $this->admin, 'Too late.'))->toThrow(ValidationException::class);

    Livewire::actingAs($this->admin)
        ->test('pages::admin.payouts')
        ->assertDontSee('data-test="refund-renter"', escape: false);
});

test('a refund needs a reason the renter and rental company can read', function () {
    Livewire::actingAs($this->admin)
        ->test('pages::admin.payouts')
        ->assertSee('data-test="refund-renter"', escape: false)
        ->call('startRefund', $this->booking->id)
        ->assertSet('refundReason', '')
        ->call('refund')
        ->assertHasErrors(['refundReason' => 'required']);

    expect($this->booking->fresh()->refunded_at)->toBeNull();
});

test('refund requests and refunds are counted apart from money still held', function () {
    $refunded = Booking::factory()->status(BookingStatus::Completed)->for($this->company, 'company')->create(['refunded_at' => now(), 'refund_reason' => 'Broken car.']);
    app(RequestRefund::class)->handle($this->booking, $this->renter, 'No car at the pickup point.');

    $totals = Livewire::actingAs($this->admin)->test('pages::admin.payouts')->instance()->totals;

    expect($totals['disputed']['count'])->toBe(1)
        ->and($totals['held']['count'])->toBe(0)
        ->and($totals['refunded']['count'])->toBe(1);

    expect(Livewire::actingAs($this->company)->test('pages::company.dashboard')->instance()->stats['held'])->toBe(2500);

    Livewire::actingAs($this->admin)
        ->test('pages::admin.dashboard')
        ->assertSee('Refund requests');

    expect($refunded->payoutStatus())->toBe(PayoutStatus::Refunded);
});
