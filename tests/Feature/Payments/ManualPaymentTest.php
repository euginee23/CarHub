<?php

use App\Actions\Bookings\ExpireStaleBookings;
use App\Actions\Payments\ApproveManualPayment;
use App\Actions\Payments\RejectManualPayment;
use App\Actions\Payments\SubmitManualPayment;
use App\Actions\Payments\UpdatePaymentSettings;
use App\Enums\BookingStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentMode;
use App\Enums\PaymentStatus;
use App\Enums\PayoutStatus;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\BookingStatusUpdated;
use App\Notifications\ManualPaymentRejected;
use App\Notifications\ManualPaymentSubmitted;
use App\Services\Payments\ManualGateway;
use App\Support\AppNavigation;
use App\Support\PaymentSettings;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
    Storage::fake('local');
    $this->travelTo(CarbonImmutable::parse('2026-10-01 08:00'));

    $this->admin = User::factory()->admin()->create();
    $this->renter = User::factory()->withVerifiedIdentity()->create(['name' => 'Ana Reyes']);
    $this->booking = Booking::factory()
        ->status(BookingStatus::AwaitingPayment)
        ->for($this->renter, 'renter')
        ->between('2026-10-10 09:00', '2026-10-12 09:00')
        ->create(['total' => 18400, 'payment_due_at' => now()->addDay()]);
});

/**
 * Switch payments to the administrator's QR, as System settings does.
 */
function switchToManualQr(User $admin): void
{
    app(UpdatePaymentSettings::class)->handle(
        $admin,
        PaymentMode::ManualQr,
        UploadedFile::fake()->image('gcash-qr.png', 400, 400),
        'Juan Dela Cruz',
        '0917 123 4567',
        'Write your booking reference in the message.',
    );
}

/**
 * The renter sends the receipt of a QR payment.
 */
function sendReceipt(Booking $booking, string $receipt = '1012 345 678901'): Payment
{
    return app(SubmitManualPayment::class)->handle($booking, $booking->renter, $receipt, UploadedFile::fake()->image('receipt.png', 600, 1200));
}

test('only administrators can open system settings, and only they see it in the account menu', function () {
    $this->actingAs($this->admin)->get(route('system.edit'))->assertOk()->assertSee('Manual QR payments');
    $this->actingAs($this->renter)->get(route('system.edit'))->assertForbidden();

    $routes = fn (User $user): array => array_column(AppNavigation::sections($user)['account']['links'], 'route');

    expect($routes($this->admin))->toBe(['profile.edit', 'notifications.index', 'system.edit', 'security.edit'])
        ->and($routes($this->renter))->not->toContain('system.edit');
});

test('switching to manual QR needs the QR image and the name on the account', function () {
    $page = Livewire::actingAs($this->admin)
        ->test('pages::settings.system')
        ->set('manualQr', true)
        ->assertSeeHtml('data-test="manual-qr-warning"')
        ->call('save')
        ->assertHasErrors(['accountName' => 'required'])
        ->set('accountName', 'Juan Dela Cruz')
        ->call('save')
        ->assertHasErrors('qrImage');

    expect(app(PaymentSettings::class)->usesManualQr())->toBeFalse();

    $page->set('qrImage', UploadedFile::fake()->image('gcash-qr.png', 400, 400))
        ->call('save')
        ->assertHasNoErrors()
        ->assertSeeHtml('data-test="current-qr"');

    $settings = app(PaymentSettings::class);

    expect($settings->usesManualQr())->toBeTrue()
        ->and($settings->accountName())->toBe('Juan Dela Cruz');
    $this->assertDatabaseHas('activity_logs', ['action' => 'settings.payments']);

    $page->set('manualQr', false)->call('save')->assertHasNoErrors();

    expect(app(PaymentSettings::class)->mode())->toBe(PaymentMode::PayMongo);
});

test('the QR is shown to signed-in users only', function () {
    switchToManualQr($this->admin);

    $this->actingAs($this->renter)->get(route('payments.qr-code'))->assertOk();
    $this->post(route('logout'));
    $this->get(route('payments.qr-code'))->assertRedirect(route('login'));
});

test('in manual mode checkout shows the QR and asks for the receipt instead of opening PayMongo', function () {
    Livewire::actingAs($this->renter)
        ->test('pages::trips.checkout', ['booking' => $this->booking])
        ->assertSeeHtml('data-test="pay-now"')
        ->assertDontSeeHtml('data-test="manual-qr"');

    switchToManualQr($this->admin);

    Livewire::actingAs($this->renter)
        ->test('pages::trips.checkout', ['booking' => $this->booking])
        ->assertSeeHtml('data-test="manual-qr"')
        ->assertSeeHtml('data-test="manual-payment-form"')
        ->assertSee('Juan Dela Cruz')
        ->assertSeeHtml('&#8369;18,400.00')
        ->assertSee($this->booking->reference)
        ->assertSee('Write your booking reference in the message.')
        ->assertDontSeeHtml('data-test="pay-now"');
});

test('manual mode falls back to PayMongo when the QR image is gone', function () {
    switchToManualQr($this->admin);
    Storage::disk('local')->delete((string) app(PaymentSettings::class)->qrPath());

    Livewire::actingAs($this->renter)
        ->test('pages::trips.checkout', ['booking' => $this->booking])
        ->assertSeeHtml('data-test="pay-now"')
        ->assertDontSeeHtml('data-test="manual-qr"');
});

test('a renter sends the reference number and a screenshot, then waits while CarHub checks it', function () {
    switchToManualQr($this->admin);

    Livewire::actingAs($this->renter)
        ->test('pages::trips.checkout', ['booking' => $this->booking])
        ->set('paymentReference', '1012 345 678901')
        ->set('paymentProof', UploadedFile::fake()->image('receipt.png', 600, 1200))
        ->call('sendPayment')
        ->assertHasNoErrors()
        ->assertSeeHtml('data-test="payment-under-review"')
        ->assertSeeHtml('wire:poll.15s="checkProgress"')
        ->assertDontSeeHtml('data-test="manual-payment-form"')
        ->assertDontSeeHtml('data-test="payment-countdown"');

    $payment = $this->booking->payments()->sole();

    expect($payment->provider)->toBe(ManualGateway::NAME)
        ->and($payment->status)->toBe(PaymentStatus::Pending)
        ->and($payment->isAwaitingReview())->toBeTrue()
        ->and($payment->payer_reference)->toBe('1012 345 678901')
        ->and($payment->amount)->toBe(1840000)
        ->and($this->booking->fresh()->status)->toBe(BookingStatus::AwaitingPayment);
    Storage::disk('local')->assertExists($payment->proof_path);
    Notification::assertSentTo($this->admin, ManualPaymentSubmitted::class);
    Notification::assertNotSentTo($this->renter, ManualPaymentSubmitted::class);
});

test('while CarHub checks a payment the renter cannot cancel, pay again or open PayMongo', function () {
    switchToManualQr($this->admin);
    sendReceipt($this->booking);

    expect($this->renter->can('cancel', $this->booking->fresh()))->toBeFalse();

    Livewire::actingAs($this->renter)
        ->test('booking.cancel', ['booking' => $this->booking->fresh()])
        ->call('cancel')
        ->assertForbidden();

    expect(fn () => sendReceipt($this->booking->fresh(), '2222 333 444555'))
        ->toThrow(ValidationException::class, 'You already sent a payment for this booking.');

    Livewire::actingAs($this->renter)
        ->test('pages::trips.checkout', ['booking' => $this->booking->fresh()])
        ->call('pay')
        ->assertHasErrors('payment');

    expect($this->booking->payments()->count())->toBe(1)
        ->and($this->booking->fresh()->status)->toBe(BookingStatus::AwaitingPayment);
});

test('the reference number and a screenshot of the receipt are both required', function () {
    switchToManualQr($this->admin);

    Livewire::actingAs($this->renter)
        ->test('pages::trips.checkout', ['booking' => $this->booking])
        ->call('sendPayment')
        ->assertHasErrors(['paymentReference' => 'required', 'paymentProof' => 'required'])
        ->set('paymentReference', '1012 345 678901')
        ->set('paymentProof', UploadedFile::fake()->create('receipt.pdf', 100, 'application/pdf'))
        ->assertHasErrors('paymentProof');

    expect($this->booking->payments()->count())->toBe(0);
});

test('a renter cannot send a QR payment while payments go through PayMongo', function () {
    expect(fn () => sendReceipt($this->booking))->toThrow(ValidationException::class, 'Paying by QR is turned off right now.');
});

test('an administrator who finds the money confirms the booking', function () {
    switchToManualQr($this->admin);
    $payment = sendReceipt($this->booking);

    Livewire::actingAs($this->admin)
        ->test('pages::admin.payments.index')
        ->assertSee('Payments to check (1)')
        ->assertSee('Waiting for you to check')
        ->assertSee('1012 345 678901')
        ->assertSeeHtml(route('payments.proof', $payment))
        ->call('startApprove', $payment->id)
        ->assertSee('Did ₱18,400.00 from Ana Reyes arrive?')
        ->call('approvePayment')
        ->assertHasNoErrors()
        ->assertDontSee('Payments to check');

    $payment->refresh();
    $booking = $this->booking->fresh();

    expect($payment->status)->toBe(PaymentStatus::Paid)
        ->and($payment->method)->toBe(PaymentMethod::ManualQr)
        ->and($payment->reviewed_by)->toBe($this->admin->id)
        ->and($booking->status)->toBe(BookingStatus::Confirmed)
        ->and($booking->payoutStatus())->toBe(PayoutStatus::Held);
    Notification::assertSentTo($this->renter, BookingStatusUpdated::class);
    Notification::assertSentTo($booking->company, BookingStatusUpdated::class);

    Livewire::actingAs($this->renter)
        ->test('pages::trips.checkout', ['booking' => $booking])
        ->assertRedirect(route('trips.show', $booking));

    expect(fn () => app(ApproveManualPayment::class)->handle($payment->fresh(), $this->admin))
        ->toThrow(ValidationException::class, 'This payment was already checked.');
});

test('a receipt reference sent before is flagged to the administrator', function () {
    switchToManualQr($this->admin);
    $earlier = Booking::factory()->confirmed()->create();
    Payment::factory()->paid()->for($earlier)->create(['provider' => ManualGateway::NAME])->forceFill(['payer_reference' => '1012 345 678901'])->save();

    sendReceipt($this->booking);

    Livewire::actingAs($this->admin)
        ->test('pages::admin.payments.index')
        ->assertSeeHtml('data-test="reused-receipt"');
});

test('an administrator who cannot find the money rejects it, and the renter can send it again', function () {
    switchToManualQr($this->admin);
    $this->booking->forceFill(['payment_due_at' => now()->addHour()])->save();
    $payment = sendReceipt($this->booking);

    $this->travel(3)->hours();

    Livewire::actingAs($this->admin)
        ->test('pages::admin.payments.index')
        ->call('startReject', $payment->id)
        ->call('rejectPayment')
        ->assertHasErrors(['rejectReason' => 'required'])
        ->set('rejectReason', 'No payment arrived with reference 1012 345 678901.')
        ->call('rejectPayment')
        ->assertHasNoErrors();

    $payment->refresh();

    expect($payment->status)->toBe(PaymentStatus::Failed)
        ->and($payment->failure_reason)->toBe('No payment arrived with reference 1012 345 678901.')
        ->and($payment->reviewed_by)->toBe($this->admin->id)
        ->and($this->booking->fresh()->payment_due_at->toDateTimeString())->toBe(now()->addHours(RejectManualPayment::GRACE_HOURS)->toDateTimeString());
    Notification::assertSentTo($this->renter, ManualPaymentRejected::class);

    Livewire::actingAs($this->renter)
        ->test('pages::trips.checkout', ['booking' => $this->booking])
        ->assertSee('CarHub could not confirm your last payment.')
        ->assertSee('No payment arrived with reference 1012 345 678901.')
        ->assertSeeHtml('data-test="manual-payment-form"');

    expect($this->renter->can('cancel', $this->booking->fresh()))->toBeTrue();

    sendReceipt($this->booking->fresh(), '1012 345 999999');

    expect($this->booking->payments()->awaitingReview()->count())->toBe(1);
});

test('a booking whose payment is being checked does not expire at its deadline', function () {
    switchToManualQr($this->admin);
    $payment = sendReceipt($this->booking);

    $this->travel(2)->days();
    app(ExpireStaleBookings::class)->handle();

    expect($this->booking->fresh()->status)->toBe(BookingStatus::AwaitingPayment)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Pending);

    app(RejectManualPayment::class)->handle($payment, $this->admin, 'Nothing arrived.');
    $this->travel(RejectManualPayment::GRACE_HOURS + 1)->hours();
    app(ExpireStaleBookings::class)->handle();

    expect($this->booking->fresh()->status)->toBe(BookingStatus::Expired);
});

test('only the renter and administrators can open a receipt screenshot', function () {
    switchToManualQr($this->admin);
    $payment = sendReceipt($this->booking);

    $this->actingAs($this->renter)->get(route('payments.proof', $payment))->assertOk();
    $this->actingAs($this->admin)->get(route('payments.proof', $payment))->assertOk();
    $this->actingAs(User::factory()->withVerifiedIdentity()->create())->get(route('payments.proof', $payment))->assertForbidden();
    $this->actingAs($this->booking->company)->get(route('payments.proof', $payment))->assertForbidden();
});

test('only administrators can confirm or reject QR payments', function () {
    switchToManualQr($this->admin);
    $payment = sendReceipt($this->booking);

    expect(fn () => app(ApproveManualPayment::class)->handle($payment, $this->booking->company))->toThrow(AuthorizationException::class)
        ->and(fn () => app(RejectManualPayment::class)->handle($payment, $this->renter, 'Nothing arrived.'))->toThrow(AuthorizationException::class)
        ->and(fn () => app(UpdatePaymentSettings::class)->handle($this->renter, PaymentMode::PayMongo))->toThrow(AuthorizationException::class);

    expect($payment->fresh()->isAwaitingReview())->toBeTrue();
});
