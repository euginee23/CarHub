<?php

use App\Actions\Bookings\CreateBookingRequest;
use App\Models\Booking;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

test('a renter without their details is asked for them before booking', function () {
    $renter = User::factory()->withoutProfile()->withVerifiedIdentity()->create();

    expect($renter->hasCompleteRenterProfile())->toBeFalse()
        ->and($renter->isReadyToRent())->toBeFalse();

    $this->actingAs($renter)->get(route('renter.dashboard'))
        ->assertOk()
        ->assertSee('Finish your renter profile');

    $this->actingAs($renter)
        ->get(route('identity.edit'))
        ->assertOk()
        ->assertSee('Your details')
        ->assertSee('Emergency contact')
        ->assertSee('data-test="profile-needed"', escape: false);
});

test('a renter fills in their details and can then rent', function () {
    $renter = User::factory()->withoutProfile()->withVerifiedIdentity()->create(['phone' => '09171234567']);

    Livewire::actingAs($renter)
        ->test('identity.profile-setup')
        ->set('form.address', '123 Osmeña Blvd., Brgy. Capitol Site, Cebu City')
        ->set('form.birthdate', now()->subYears(25)->toDateString())
        ->set('form.emergency_contact_name', 'Maria Santos')
        ->set('form.emergency_contact_relationship', 'Mother')
        ->set('form.emergency_contact_phone', '09181234567')
        ->call('saveProfile')
        ->assertHasNoErrors()
        ->assertSet('editing', false)
        ->assertDispatched('renter-profile-updated');

    $renter->refresh();

    expect($renter->address)->toBe('123 Osmeña Blvd., Brgy. Capitol Site, Cebu City')
        ->and($renter->emergency_contact_name)->toBe('Maria Santos')
        ->and($renter->emergency_contact_phone)->toBe('09181234567')
        ->and($renter->isReadyToRent())->toBeTrue();

    $this->actingAs($renter)->get(route('renter.dashboard'))->assertOk();
});

test('the renter profile is checked', function (string $field, mixed $value, string $rule) {
    $renter = User::factory()->withoutProfile()->create(['phone' => '09171234567']);

    Livewire::actingAs($renter)
        ->test('identity.profile-setup')
        ->set('form.address', '123 Osmeña Blvd., Brgy. Capitol Site, Cebu City')
        ->set('form.birthdate', now()->subYears(25)->toDateString())
        ->set('form.emergency_contact_name', 'Maria Santos')
        ->set('form.emergency_contact_relationship', 'Mother')
        ->set('form.emergency_contact_phone', '09181234567')
        ->set('form.'.$field, $value)
        ->call('saveProfile')
        ->assertHasErrors(['form.'.$field => $rule]);
})->with([
    'under 18' => ['birthdate', now()->subYears(17)->toDateString(), 'before_or_equal'],
    'no address' => ['address', '', 'required'],
    'no emergency contact' => ['emergency_contact_name', '', 'required'],
    'emergency number is their own' => ['emergency_contact_phone', '09171234567', 'different'],
    'emergency number is not a mobile number' => ['emergency_contact_phone', '0322345678', 'regex'],
]);

test('a renter with details on file sees them and can edit them', function () {
    $renter = User::factory()->withVerifiedIdentity()->create(['emergency_contact_name' => 'Jose Reyes']);

    Livewire::actingAs($renter)
        ->test('identity.profile-setup')
        ->assertSet('editing', false)
        ->assertSee('Emergency contact: Jose Reyes')
        ->set('editing', true)
        ->assertSee('Save details');

    $this->actingAs($renter)->get(route('identity.edit'))->assertSee('Go to your dashboard');
});

test('a verified renter without their details is sent to finish them before booking', function () {
    $renter = User::factory()->withVerifiedIdentity()->withoutProfile()->create();
    $vehicle = Vehicle::factory()->create();

    Livewire::actingAs($renter)
        ->test('vehicle.booking-panel', ['vehicle' => $vehicle])
        ->assertSeeHtml('data-test="finish-profile-to-book"')
        ->set('pickupDate', now()->addDays(4)->toDateString())
        ->set('returnDate', now()->addDays(6)->toDateString())
        ->set('destination', 'Moalboal, Cebu')
        ->call('requestBooking')
        ->assertRedirect(route('identity.edit'));

    expect(Booking::count())->toBe(0);
});

test('renters who had trips before the profile existed can still reach them', function () {
    $renter = User::factory()->withoutProfile()->withVerifiedIdentity()->create();
    $booking = Booking::factory()->confirmed()->for($renter, 'renter')->create();

    $this->actingAs($renter)->get(route('dashboard'))->assertRedirect(route('renter.dashboard'));
    $this->actingAs($renter)->get(route('trips.index'))->assertOk();
    $this->actingAs($renter)->get(route('trips.show', $booking))->assertOk();
});

test('the booking action refuses a renter without their details', function () {
    $renter = User::factory()->withoutProfile()->withVerifiedIdentity()->create();

    expect(fn () => app(CreateBookingRequest::class)->handle(
        $renter,
        Vehicle::factory()->create(),
        now()->addDays(4)->setTime(9, 0),
        now()->addDays(6)->setTime(9, 0),
    ))->toThrow(ValidationException::class, 'Add your address, birthday and an emergency contact before booking.');
});
