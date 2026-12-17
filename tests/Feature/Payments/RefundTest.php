<?php

use App\Actions\Bookings\RequestRefund;
use App\Actions\Bookings\RespondToRefundRequest;
use App\Actions\Bookings\SetRefundAccount;
use App\Actions\Payments\DeclineRefundRequest;
use App\Actions\Payments\RecordRefundSent;
use App\Actions\Payments\RefundRenter;
use App\Actions\Payments\ReleasePayout;
use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Enums\PayoutStatus;
use App\Enums\RefundRequestType;
use App\Enums\TransferMethod;
use App\Models\ActivityLog;
use App\Models\Booking;
use App\Models\HandoverPhoto;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\BookingRefunded;
use App\Notifications\BookingStatusUpdated;
use App\Notifications\RefundRequestDeclined;
use App\Notifications\RefundRequested;
use App\Notifications\RefundSent;
use App\Support\TransferAccount;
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
    $this->account = new TransferAccount(TransferMethod::Gcash, 'Juan Dela Cruz', '09171234567');
});

test('a renter without the car asks for a refund, and the payout is locked', function () {
    Livewire::actingAs($this->renter)
        ->test('pages::trips.show', ['booking' => $this->booking])
        ->assertSee('data-test="request-refund-button"', escape: false)
        ->set('refundRequestType', 'wrong_or_broken_car')
        ->set('refundRequestReason', 'The car they gave me is not the one I booked.')
        ->set('refundAccount.account_number', '0917 123-4567')
        ->set('refundAccount.account_name', 'Juan Dela Cruz')
        ->call('requestRefund')
        ->assertHasNoErrors()
        ->assertSee('You asked for a refund')
        ->assertSee('data-test="refund-account-on-file"', escape: false)
        ->assertSee('GCash 09171234567 (Juan Dela Cruz)')
        ->assertDontSee('data-test="confirm-receipt-button"', escape: false)
        ->assertDontSee('data-test="request-refund-button"', escape: false);

    $booking = $this->booking->fresh();

    expect($booking->payoutStatus())->toBe(PayoutStatus::Disputed)
        ->and($booking->refund_request_type)->toBe(RefundRequestType::WrongOrBrokenCar)
        ->and($booking->refund_request_reason)->toBe('The car they gave me is not the one I booked.')
        ->and($booking->refundAccount())->toEqual($this->account)
        ->and(ActivityLog::where('action', 'booking.refund_requested')->exists())->toBeTrue()
        ->and(fn () => app(ReleasePayout::class)->handle($booking->forceFill(['renter_confirmed_pickup_at' => now()]), $this->admin))->toThrow(ValidationException::class);

    Notification::assertSentTo($this->admin, RefundRequested::class, fn (RefundRequested $notification) => $notification->toArray($this->admin)['url'] === route('admin.refunds'));
    Notification::assertSentTo($this->company, RefundRequested::class);
});

test('once the renter confirms they have the car, the booking can no longer be refunded', function () {
    $this->booking->forceFill(['status' => BookingStatus::Ongoing, 'picked_up_at' => now(), 'renter_confirmed_pickup_at' => now()])->save();

    Livewire::actingAs($this->renter)
        ->test('pages::trips.show', ['booking' => $this->booking])
        ->assertSee('data-test="receipt-confirmed"', escape: false)
        ->assertDontSee('data-test="request-refund-button"', escape: false);

    expect($this->renter->can('requestRefund', $this->booking))->toBeFalse()
        ->and(fn () => app(RequestRefund::class)->handle($this->booking, $this->renter, RefundRequestType::WrongOrBrokenCar, 'The engine died an hour after pickup.', $this->account))
        ->toThrow(ValidationException::class, 'You confirmed you have the car, so this booking can no longer be refunded')
        ->and(fn () => app(RefundRenter::class)->handle($this->booking, $this->admin, 'Broken car.'))
        ->toThrow(ValidationException::class, 'The renter confirmed they have the car, so this booking can no longer be refunded.');

    Livewire::actingAs($this->admin)
        ->test('pages::admin.payouts')
        ->assertSee('data-test="release-payout"', escape: false)
        ->assertSee('Renter confirmed: no refunds')
        ->assertDontSee('data-test="refund-renter"', escape: false);
});

test('a refund request needs a reason, and can be sent once while CarHub holds the payment', function () {
    Livewire::actingAs($this->renter)
        ->test('pages::trips.show', ['booking' => $this->booking])
        ->call('requestRefund')
        ->assertHasErrors(['refundRequestType' => 'required', 'refundRequestReason' => 'required'])
        ->set('refundRequestType', 'not-a-reason')
        ->call('requestRefund')
        ->assertHasErrors(['refundRequestType'])
        ->set('refundRequestType', 'car_not_received')
        ->set('refundRequestReason', 'Never got the car.')
        ->set('refundAccount.method', 'bank')
        ->set('refundAccount.account_number', '0917123')
        ->call('requestRefund')
        ->assertHasErrors(['refundAccount.account_name' => 'required', 'refundAccount.bank_name' => 'required'])
        ->set('refundAccount.method', 'maya')
        ->set('refundAccount.account_name', 'Juan Dela Cruz')
        ->call('requestRefund')
        ->assertHasErrors(['refundAccount.account_number' => 'regex']);

    expect($this->booking->fresh()->refund_requested_at)->toBeNull();

    $request = app(RequestRefund::class);

    expect(fn () => $request->handle($this->booking, $this->company, RefundRequestType::Other, 'Not mine to ask.', $this->account))->toThrow(ValidationException::class);

    $request->handle($this->booking, $this->renter, RefundRequestType::CarNotReceived, 'Never got the car.', $this->account);

    expect(fn () => $request->handle($this->booking->fresh(), $this->renter, RefundRequestType::Other, 'Asking again.', $this->account))->toThrow(ValidationException::class)
        ->and($this->renter->can('requestRefund', $this->booking->fresh()))->toBeFalse();

    $released = Booking::factory()->status(BookingStatus::Completed)->create(['renter_confirmed_pickup_at' => now(), 'payout_released_at' => now()]);

    expect($released->renter->can('requestRefund', $released))->toBeFalse()
        ->and(fn () => $request->handle($released, $released->renter, RefundRequestType::Emergency, 'Too late.', $this->account))->toThrow(ValidationException::class);
});

test('an administrator refunds a renter who never got the car, then records where it was sent', function () {
    app(RequestRefund::class)->handle($this->booking, $this->renter, RefundRequestType::WrongOrBrokenCar, 'Wrong vehicle handed over.', $this->account);

    $component = Livewire::actingAs($this->admin)
        ->test('pages::admin.refunds')
        ->assertSee('Wrong vehicle handed over.')
        ->assertSee('Wrong or broken car')
        ->assertSee('data-test="decline-refund"', escape: false)
        ->call('startRefund', $this->booking->id)
        ->assertSet('refundReason', 'Wrong vehicle handed over.')
        ->assertSee('Refund ₱2,875.00 to '.$this->renter->name.'?')
        ->assertSee('The renter wants it sent to GCash 09171234567 (Juan Dela Cruz).')
        ->call('refund')
        ->assertHasNoErrors()
        ->assertSet('tab', 'send')
        ->assertSee('data-test="send-refund"', escape: false)
        ->assertSee('GCash 09171234567 (Juan Dela Cruz)');

    expect($component->instance()->counts)->toMatchArray(['decide' => 0, 'send' => 1, 'sent' => 0]);

    $booking = $this->booking->fresh();

    expect($booking)
        ->payoutStatus()->toBe(PayoutStatus::Refunded)
        ->status->toBe(BookingStatus::Cancelled)
        ->refunded_by->toBe($this->admin->id)
        ->and($this->payment->fresh()->status)->toBe(PaymentStatus::RefundDue)
        ->and(ActivityLog::where('action', 'payout.refunded')->where('actor_id', $this->admin->id)->exists())->toBeTrue();

    Notification::assertSentTo($this->renter, BookingRefunded::class, fn (BookingRefunded $notification) => str_contains($notification->toArray($this->renter)['body'], 'Wrong vehicle handed over.')
        && str_contains($notification->toArray($this->renter)['body'], 'GCash ••••4567'));
    Notification::assertSentTo($this->company, BookingRefunded::class);
    Notification::assertSentTo($this->company, BookingStatusUpdated::class, fn (BookingStatusUpdated $notification) => $notification->status === BookingStatus::Cancelled);

    $component->call('startSendRefund', $this->booking->id)
        ->assertSee('data-test="send-refund-destination"', escape: false)
        ->call('sendRefund')
        ->assertHasErrors(['refundTransferReference' => 'required'])
        ->set('refundTransferReference', ' GC-5521 0098 ')
        ->call('sendRefund')
        ->assertHasNoErrors()
        ->assertDontSee('data-test="send-refund"', escape: false)
        ->set('tab', 'sent')
        ->assertSee('Refund sent')
        ->assertSee('Reference GC-5521 0098');

    $booking = $this->booking->fresh();

    expect($booking->refund_sent_at)->not->toBeNull()
        ->and($booking->refund_reference)->toBe('GC-5521 0098')
        ->and($this->payment->fresh()->status)->toBe(PaymentStatus::Refunded)
        ->and($this->payment->fresh()->failure_reason)->toContain('Sent to GCash 09171234567 (Juan Dela Cruz), reference GC-5521 0098.')
        ->and(ActivityLog::where('action', 'payout.refund_sent')->where('actor_id', $this->admin->id)->exists())->toBeTrue();

    Notification::assertSentTo($this->renter, RefundSent::class, function (RefundSent $notification) {
        $body = $notification->toArray($this->renter)['body'];

        return str_contains($body, 'GCash ••••4567') && str_contains($body, 'GC-5521 0098');
    });

    Livewire::actingAs($this->renter)
        ->test('pages::trips.show', ['booking' => $booking])
        ->assertSee('CarHub sent your ₱2,875 refund')
        ->assertSee('Transfer reference: GC-5521 0098')
        ->assertDontSee('data-test="refund-account"', escape: false);

    expect(fn () => app(RecordRefundSent::class)->handle($booking, $this->admin, 'Again'))->toThrow(ValidationException::class)
        ->and(fn () => app(SetRefundAccount::class)->handle($booking, $this->renter, $this->account))->toThrow(ValidationException::class, 'The refund was already sent');
});

test('a refund cannot be recorded as sent until the renter says where, and only by administrators', function () {
    app(RefundRenter::class)->handle($this->booking, $this->admin, 'The company cancelled on the day.');

    $booking = $this->booking->fresh();

    Notification::assertSentTo($this->renter, BookingRefunded::class, fn (BookingRefunded $notification) => str_contains($notification->toArray($this->renter)['body'], 'GCash, Maya or a bank account'));

    Livewire::actingAs($this->admin)
        ->test('pages::admin.refunds', ['tab' => 'send'])
        ->assertSee('Started by CarHub')
        ->assertSee('Waiting for the renter to say where to send it.');

    expect(fn () => app(RecordRefundSent::class)->handle($booking, $this->admin, 'GC-1'))->toThrow(ValidationException::class)
        ->and(fn () => app(SetRefundAccount::class)->handle($booking, $this->company, $this->account))->toThrow(ValidationException::class);

    Livewire::actingAs($this->renter)
        ->test('pages::trips.show', ['booking' => $booking])
        ->assertSee('Where should CarHub send your refund?')
        ->set('refundAccount.method', 'bank')
        ->set('refundAccount.bank_name', 'BPI')
        ->set('refundAccount.account_number', '1234-5678-90')
        ->set('refundAccount.account_name', 'Juan Dela Cruz')
        ->call('saveRefundAccount')
        ->assertHasNoErrors()
        ->assertSee('BPI account 1234567890 (Juan Dela Cruz)');

    $booking->refresh();

    expect($booking->refundAccount()?->method)->toBe(TransferMethod::Bank)
        ->and(ActivityLog::where('action', 'booking.refund_account_set')->exists())->toBeTrue()
        ->and(fn () => app(RecordRefundSent::class)->handle($booking, $this->company, 'BPI-1'))->toThrow(AuthorizationException::class);

    app(RecordRefundSent::class)->handle($booking, $this->admin, 'BPI-778812');

    expect($booking->fresh()->refund_reference)->toBe('BPI-778812');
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
    app(RequestRefund::class)->handle($this->booking, $this->renter, RefundRequestType::Other, 'Changed my mind.', $this->account);

    Livewire::actingAs($this->admin)
        ->test('pages::admin.refunds')
        ->call('startDecline', $this->booking->id)
        ->call('declineRefund')
        ->assertHasErrors(['declineNote' => 'required'])
        ->set('declineNote', 'The car was handed over as booked and in good condition.')
        ->call('declineRefund')
        ->assertHasNoErrors()
        ->assertSee('data-test="refunds-empty"', escape: false)
        ->set('tab', 'declined')
        ->assertSee('The car was handed over as booked and in good condition.');

    $booking = $this->booking->fresh();

    expect($booking->payoutStatus())->toBe(PayoutStatus::Held)
        ->and($this->renter->can('requestRefund', $booking))->toBeFalse();

    Notification::assertSentTo($this->renter, RefundRequestDeclined::class);
    Notification::assertSentTo($this->company, RefundRequestDeclined::class);

    Livewire::actingAs($this->renter)
        ->test('pages::trips.show', ['booking' => $booking])
        ->assertSee('CarHub declined your refund request')
        ->assertSee('The car was handed over as booked and in good condition.');

    $booking->forceFill(['renter_confirmed_pickup_at' => now()])->save();

    app(ReleasePayout::class)->handle($booking, $this->admin, 'GC-1');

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
        ->assertSee(route('admin.refunds', ['refund' => $this->booking->reference]), escape: false);

    Livewire::withQueryParams(['refund' => $this->booking->reference])
        ->actingAs($this->admin)
        ->test('pages::admin.refunds')
        ->assertSee('data-test="refund-named"', escape: false)
        ->call('startRefund', $this->booking->id)
        ->assertSet('refundReason', '')
        ->call('refund')
        ->assertHasErrors(['refundReason' => 'required']);

    expect($this->booking->fresh()->refunded_at)->toBeNull();
});

test('refund requests and refunds are counted apart from money still held', function () {
    $refunded = Booking::factory()->status(BookingStatus::Completed)->for($this->company, 'company')->create(['refunded_at' => now(), 'refund_reason' => 'Broken car.']);
    app(RequestRefund::class)->handle($this->booking, $this->renter, RefundRequestType::CarNotReceived, 'No car at the pickup point.', $this->account);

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

test('the rental company is told of a refund request and can answer it once with its side', function () {
    $this->booking->forceFill(['status' => BookingStatus::Ongoing, 'picked_up_at' => now()])->save();
    HandoverPhoto::factory()->for($this->booking)->count(2)->create();

    app(RequestRefund::class)->handle($this->booking, $this->renter, RefundRequestType::WrongOrBrokenCar, 'The aircon does not work.', $this->account);

    Notification::assertSentTo($this->company, RefundRequested::class, fn (RefundRequested $notification) => str_contains($notification->toArray($this->company)['body'], 'tell CarHub your side'));

    Livewire::actingAs($this->company)
        ->test('pages::company.bookings.show', ['booking' => $this->booking->fresh()])
        ->assertSee('data-test="answer-refund-request"', escape: false)
        ->assertSee('The renter has not confirmed in CarHub that they had the car.')
        ->assertSee('2 condition photos from the handover.')
        ->set('refundResponse', 'They drove off with the car at 9:10 AM and the aircon was fine.')
        ->call('respondToRefund')
        ->assertHasNoErrors()
        ->assertDontSee('data-test="answer-refund-request"', escape: false)
        ->assertSee('data-test="refund-company-response"', escape: false);

    $booking = $this->booking->fresh();

    expect($booking->refund_company_response)->toBe('They drove off with the car at 9:10 AM and the aircon was fine.')
        ->and($booking->payoutStatus())->toBe(PayoutStatus::Disputed)
        ->and(ActivityLog::where('action', 'booking.refund_answered')->exists())->toBeTrue()
        ->and(fn () => app(RespondToRefundRequest::class)->handle($booking, $this->company, 'Again.'))->toThrow(ValidationException::class);

    Livewire::actingAs($this->admin)
        ->test('pages::admin.payouts', ['status' => 'disputed'])
        ->assertSee('Company: “They drove off with the car at 9:10 AM and the aircon was fine.”')
        ->assertSee('Refund to: GCash 09171234567 (Juan Dela Cruz)')
        ->assertSee('2 condition photos.');
});

test('a refund request can only be answered by its rental company while it is open', function () {
    expect(fn () => app(RespondToRefundRequest::class)->handle($this->booking, $this->company, 'Nothing to answer.'))
        ->toThrow(ValidationException::class, 'There is no open refund request on this booking.');

    app(RequestRefund::class)->handle($this->booking, $this->renter, RefundRequestType::CarNotReceived, 'No car was handed over.', $this->account);

    expect(fn () => app(RespondToRefundRequest::class)->handle($this->booking->fresh(), User::factory()->verifiedCompany()->create(), 'Not mine.'))
        ->toThrow(ValidationException::class, 'Only the rental company on the booking can answer the refund request.');
});

test('a renter with an emergency before pickup asks for a refund, and the administrator refunds it in full', function () {
    $booking = Booking::factory()->confirmed()->between('2026-12-05 09:00', '2026-12-06 09:00')
        ->for($this->renter, 'renter')
        ->create(['subtotal' => 2500, 'service_fee' => 375, 'total' => 2875]);
    $payment = Payment::factory()->paid()->for($booking)->create(['amount' => 287500]);

    Livewire::actingAs($this->renter)
        ->test('pages::trips.show', ['booking' => $booking])
        ->assertSee('data-test="refund-before-pickup"', escape: false)
        ->assertSee('Request a refund')
        ->set('refundRequestType', 'emergency')
        ->set('refundRequestReason', 'My father was rushed to hospital, so I cannot travel.')
        ->set('refundAccount.account_number', '09171234567')
        ->set('refundAccount.account_name', 'Juan Dela Cruz')
        ->call('requestRefund')
        ->assertHasNoErrors()
        ->assertSee('You asked for a refund')
        ->assertSee('Emergency');

    $booking->refresh();

    expect($booking->refund_request_type)->toBe(RefundRequestType::Emergency)
        ->and($booking->payoutStatus())->toBe(PayoutStatus::Disputed);

    Notification::assertSentTo($this->admin, RefundRequested::class, function (RefundRequested $notification) {
        $message = $notification->toArray($this->admin);

        return $message['url'] === route('admin.refunds') && str_contains($message['body'], 'Emergency: “My father was rushed to hospital');
    });
    Notification::assertSentTo($booking->company, RefundRequested::class, fn (RefundRequested $notification) => str_contains($notification->toArray($booking->company)['body'], 'Emergency'));

    Livewire::actingAs($booking->company)
        ->test('pages::company.bookings.show', ['booking' => $booking])
        ->assertSee('data-test="refund-type"', escape: false);

    Livewire::actingAs($this->admin)
        ->test('pages::admin.refunds')
        ->assertSee('Emergency')
        ->assertSee('My father was rushed to hospital, so I cannot travel.')
        ->assertSee('GCash 09171234567 (Juan Dela Cruz)')
        ->assertSee('Not handed over yet')
        ->call('startRefund', $booking->id)
        ->assertSet('refundReason', 'My father was rushed to hospital, so I cannot travel.')
        ->call('refund')
        ->assertHasNoErrors()
        ->assertSet('tab', 'send');

    $booking->refresh();

    expect($booking->status)->toBe(BookingStatus::Cancelled)
        ->and($booking->payoutStatus())->toBe(PayoutStatus::Refunded)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::RefundDue);

    Notification::assertSentTo($this->renter, BookingRefunded::class);
});

test('only administrators can open the refunds page', function () {
    $this->actingAs($this->renter)->get(route('admin.refunds'))->assertForbidden();
    $this->actingAs($this->company)->get(route('admin.refunds'))->assertForbidden();
    $this->actingAs($this->admin)->get(route('admin.refunds'))->assertOk()->assertSee('Refunds')->assertSee('To decide');
});

test('a booking that can no longer be refunded says so when an administrator opens it to refund', function () {
    $this->booking->forceFill(['renter_confirmed_pickup_at' => now()])->save();

    Livewire::withQueryParams(['refund' => $this->booking->reference])
        ->actingAs($this->admin)
        ->test('pages::admin.refunds')
        ->assertSee('This booking can no longer be refunded: ready to release.')
        ->assertDontSee('data-test="refund-named"', escape: false);
});

test('a renter is told before confirming that refunds close once they have the car', function () {
    $this->actingAs($this->renter)
        ->get(route('trips.show', $this->booking))
        ->assertSee('data-test="refund-lock-notice"', escape: false)
        ->assertSee('Once you confirm, the booking can no longer be refunded.');
});
