<?php

use App\Actions\Bookings\RaiseSafetyAlert;
use App\Enums\BookingStatus;
use App\Enums\SafetyAlertKind;
use App\Models\Booking;
use App\Models\GpsDevice;
use App\Models\SafetyAlert;
use App\Models\User;
use App\Notifications\SafetyAlertRaised;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-10-05 10:00'));

    $this->admin = User::factory()->admin()->create();
    $this->booking = Booking::factory()->status(BookingStatus::Ongoing)->between('2026-10-05 09:00', '2026-10-07 09:00')
        ->create(['picked_up_at' => '2026-10-05 09:05']);
    $this->renter = $this->booking->renter;
});

test('the renter sees the safety card with emergency numbers during the trip', function () {
    $this->actingAs($this->renter)->get(route('trips.show', $this->booking))
        ->assertSuccessful()
        ->assertSeeHtml('data-test="safety-card"')
        ->assertSeeHtml('href="tel:911"')
        ->assertSeeHtml('href="tel:'.$this->renter->emergency_contact_phone.'"')
        ->assertSee('Text '.$this->renter->emergency_contact_name.' where I am');
});

test('a help request alerts the rental company and every administrator with the renter\'s location', function () {
    Livewire::actingAs($this->renter)
        ->test('booking.safety', ['booking' => $this->booking])
        ->set('kind', SafetyAlertKind::Breakdown->value)
        ->set('message', 'Flat tyre near Carcar.')
        ->set('latitude', 10.1065)
        ->set('longitude', 123.6403)
        ->call('sendAlert')
        ->assertHasNoErrors()
        ->assertSeeHtml('data-test="safety-alert-status"');

    $alert = SafetyAlert::sole();

    expect($alert)
        ->booking_id->toBe($this->booking->id)
        ->user_id->toBe($this->renter->id)
        ->kind->toBe(SafetyAlertKind::Breakdown)
        ->message->toBe('Flat tyre near Carcar.')
        ->latitude->toBe(10.1065)
        ->location_source->toBe(SafetyAlert::SOURCE_PHONE)
        ->and($alert->mapUrl())->toContain('10.1065,123.6403');

    Notification::assertSentTo($this->booking->company, SafetyAlertRaised::class);
    Notification::assertSentTo($this->admin, SafetyAlertRaised::class);
    Notification::assertNotSentTo($this->renter, SafetyAlertRaised::class);

    $mail = (new SafetyAlertRaised($alert))->toMail($this->admin);

    expect(implode(' ', $mail->introLines))
        ->toContain($this->renter->phone)
        ->toContain($this->renter->emergency_contact_phone)
        ->toContain('google.com/maps');
});

test('without the phone\'s location the car\'s GPS position is sent', function () {
    GpsDevice::factory()->for($this->booking->vehicle)->create(['last_latitude' => 10.3, 'last_longitude' => 123.9]);

    app(RaiseSafetyAlert::class)->handle($this->booking->fresh(), $this->renter, SafetyAlertKind::Emergency);

    expect(SafetyAlert::sole())
        ->latitude->toBe(10.3)
        ->location_source->toBe(SafetyAlert::SOURCE_TRACKER);
});

test('the kind of help is required', function () {
    Livewire::actingAs($this->renter)
        ->test('booking.safety', ['booking' => $this->booking])
        ->call('sendAlert')
        ->assertHasErrors(['kind' => 'required']);

    expect(SafetyAlert::count())->toBe(0);
});

test('a double tap does not page everyone twice', function () {
    $raise = app(RaiseSafetyAlert::class);
    $raise->handle($this->booking, $this->renter, SafetyAlertKind::Unsafe);

    expect(fn () => $raise->handle($this->booking, $this->renter, SafetyAlertKind::Unsafe))->toThrow(ValidationException::class);

    $this->travel(RaiseSafetyAlert::COOLDOWN_MINUTES + 1)->minutes();
    $raise->handle($this->booking, $this->renter, SafetyAlertKind::Unsafe);

    expect(SafetyAlert::count())->toBe(2);
});

test('only the renter can ask for help, and only around the trip', function (BookingStatus $status, bool $allowed) {
    $this->booking->forceFill(['status' => $status, 'returned_at' => $status === BookingStatus::Completed ? now()->subHours(2) : null])->save();

    expect($this->renter->can('raiseSafetyAlert', $this->booking))->toBe($allowed)
        ->and($this->booking->company->can('raiseSafetyAlert', $this->booking))->toBeFalse();
})->with([
    'awaiting payment' => [BookingStatus::AwaitingPayment, false],
    'confirmed' => [BookingStatus::Confirmed, true],
    'ongoing' => [BookingStatus::Ongoing, true],
    'just returned' => [BookingStatus::Completed, true],
    'cancelled' => [BookingStatus::Cancelled, false],
]);

test('help requests close a day after the return', function () {
    $this->booking->forceFill(['status' => BookingStatus::Completed, 'returned_at' => now()->subDays(2)])->save();

    expect($this->renter->can('raiseSafetyAlert', $this->booking))->toBeFalse();
});

test('the rental company sees the request with the renter\'s contacts and marks it handled', function () {
    $alert = SafetyAlert::factory()->for($this->booking)->create(['user_id' => $this->renter->id, 'kind' => SafetyAlertKind::Breakdown]);

    $this->actingAs($this->booking->company)->get(route('company.bookings.show', $this->booking))
        ->assertSuccessful()
        ->assertSeeHtml('data-test="safety-alerts"')
        ->assertSee($this->renter->emergency_contact_name);

    Livewire::actingAs($this->booking->company)
        ->test('booking.safety-alerts', ['booking' => $this->booking])
        ->set("notes.{$alert->id}", 'Sent a mechanic; tyre replaced.')
        ->call('resolveAlert', $alert->id)
        ->assertHasNoErrors()
        ->assertSee('Handled by '.$this->booking->company->name);

    expect($alert->fresh())
        ->resolved_at->not->toBeNull()
        ->resolved_by->toBe($this->booking->company->id)
        ->resolution_note->toBe('Sent a mechanic; tyre replaced.');
});

test('the renter cannot close their own help request', function () {
    $alert = SafetyAlert::factory()->for($this->booking)->create(['user_id' => $this->renter->id]);

    Livewire::actingAs($this->renter)
        ->test('booking.safety-alerts', ['booking' => $this->booking])
        ->call('resolveAlert', $alert->id)
        ->assertHasErrors('safety');

    expect($alert->fresh()->isOpen())->toBeTrue();
});

test('open help requests are at the top of the admin overview until handled', function () {
    $alert = SafetyAlert::factory()->for($this->booking)->create(['user_id' => $this->renter->id, 'kind' => SafetyAlertKind::Emergency]);

    $this->actingAs($this->admin)->get(route('admin.dashboard'))
        ->assertSeeHtml('data-test="open-safety-alerts"')
        ->assertSee('A renter needs help');

    $this->actingAs($this->admin)->get(route('admin.bookings.show', $this->booking))
        ->assertSeeHtml('data-test="safety-alerts"');

    $alert->forceFill(['resolved_at' => now(), 'resolved_by' => $this->admin->id])->save();

    $this->actingAs($this->admin)->get(route('admin.dashboard'))
        ->assertDontSeeHtml('data-test="open-safety-alerts"');
});
