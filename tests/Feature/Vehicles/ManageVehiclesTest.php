<?php

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\RegistrationStatus;
use App\Enums\VehicleStatus;
use App\Enums\VehicleType;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehiclePhoto;
use App\Models\VerificationDocument;
use App\Notifications\VehicleRegistrationReviewed;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake(VehiclePhoto::DISK);
    Storage::fake(VerificationDocument::DISK);
});

/**
 * A complete, valid set of listing fields, keyed for the component's form object.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function validListing(array $overrides = []): array
{
    return collect([
        'brand' => 'Toyota',
        'model' => 'Vios',
        'year' => '2022',
        'plate_number' => 'nbc-1234',
        'registration_expires_on' => now()->addMonths(6)->toDateString(),
        'registration' => UploadedFile::fake()->image('orcr.jpg'),
        'type' => 'Sedan',
        'transmission' => 'Automatic',
        'fuel' => 'Gasoline',
        'seats' => '5',
        'price_per_day' => '1800',
        'description' => 'A dependable, fuel-sipping sedan for city and provincial trips.',
        'features' => ['Air conditioning', 'Dashcam'],
        'location' => 'Cebu City',
        'latitude' => 10.3157,
        'longitude' => 123.8854,
        'status' => 'listed',
        'instant_book' => true,
        ...$overrides,
    ])->mapWithKeys(fn (mixed $value, string $field) => ['form.'.$field => $value])->all();
}

test('rental companies who are not verified yet cannot manage vehicles', function (string $routeName) {
    $this->actingAs(User::factory()->company()->create())
        ->get(route($routeName))
        ->assertForbidden();
})->with(['company.vehicles.index', 'company.vehicles.create']);

test('renter accounts are sent back to their own dashboard from the rental company area', function (string $routeName) {
    $this->actingAs(User::factory()->create())
        ->get(route($routeName))
        ->assertRedirect(route('dashboard'));
})->with(['company.vehicles.index', 'company.vehicles.create']);

test('verified rental companies see their own vehicles only', function () {
    $company = User::factory()->verifiedCompany()->create();
    Vehicle::factory()->for($company, 'company')->create(['brand' => 'Honda', 'model' => 'Civic']);
    Vehicle::factory()->create(['brand' => 'Nissan', 'model' => 'Navara']);

    $this->actingAs($company)
        ->get(route('company.vehicles.index'))
        ->assertOk()
        ->assertSee('Honda Civic')
        ->assertDontSee('Nissan Navara');
});

test('a verified rental company can list a vehicle with photos', function () {
    $company = User::factory()->verifiedCompany()->create();

    Livewire::actingAs($company)
        ->test('pages::company.vehicles.form')
        ->fill(validListing())
        ->set('newPhotos', [UploadedFile::fake()->image('front.jpg'), UploadedFile::fake()->image('side.jpg')])
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect();

    $vehicle = $company->vehicles()->sole();

    expect($vehicle->name)->toBe('Toyota Vios')
        ->and($vehicle->slug)->toBe('toyota-vios-2022')
        ->and($vehicle->type)->toBe(VehicleType::Sedan)
        ->and($vehicle->status)->toBe(VehicleStatus::Listed)
        ->and($vehicle->price_per_day)->toBe(1800)
        ->and($vehicle->features)->toBe(['Air conditioning', 'Dashcam'])
        ->and($vehicle->instant_book)->toBeTrue()
        ->and($vehicle->photos)->toHaveCount(2);

    Storage::disk(VehiclePhoto::DISK)->assertExists($vehicle->photos->pluck('path')->all());

    $this->get(route('vehicles.show', $vehicle))->assertOk()->assertSee('Toyota Vios');
});

test('picked photos are previewed and can be dropped before the listing is saved', function () {
    $company = User::factory()->verifiedCompany()->create();

    Livewire::actingAs($company)
        ->test('pages::company.vehicles.form')
        ->assertDontSee('data-test="new-photos"', escape: false)
        ->fill(validListing())
        ->set('newPhotos', [UploadedFile::fake()->image('front.jpg'), UploadedFile::fake()->image('side.jpg')])
        ->assertSee('2 new photos will be added when you save.')
        ->call('discardNewPhoto', 0)
        ->assertSee('1 new photo will be added when you save.')
        ->call('save')
        ->assertHasNoErrors();

    expect($company->vehicles()->sole()->photos)->toHaveCount(1);
});

test('saving waits for photos that are still uploading', function () {
    Livewire::actingAs(User::factory()->verifiedCompany()->create())
        ->test('pages::company.vehicles.form')
        ->assertSee('x-bind:disabled="photosUploading || registrationUploading"', escape: false)
        ->assertSee('Save is ready once the photos finish uploading.');
});

test('oversized photos are refused in plain words', function () {
    Livewire::actingAs(User::factory()->verifiedCompany()->create())
        ->test('pages::company.vehicles.form')
        ->fill(validListing())
        ->set('newPhotos', [UploadedFile::fake()->image('front.jpg')->size(6000)])
        ->call('save')
        ->assertHasErrors(['newPhotos.0' => 'max'])
        ->assertSee('Each photo must be 5 MB or smaller.');
});

test('slugs stay unique when the same model is listed twice', function () {
    Vehicle::factory()->create(['brand' => 'Toyota', 'model' => 'Vios', 'year' => 2022]);

    Livewire::actingAs(User::factory()->verifiedCompany()->create())
        ->test('pages::company.vehicles.form')
        ->fill(validListing())
        ->call('save')
        ->assertHasNoErrors();

    expect(Vehicle::pluck('slug')->all())->toContain('toyota-vios-2022', 'toyota-vios-2022-2');
});

test('a vehicle can be listed for as little as ₱20 a day, so real payments can be tried cheaply', function () {
    Livewire::actingAs(User::factory()->verifiedCompany()->create())
        ->test('pages::company.vehicles.form')
        ->fill(validListing(['price_per_day' => '20']))
        ->call('save')
        ->assertHasNoErrors();

    expect(Vehicle::sole()->price_per_day)->toBe(20);
});

test('listing fields are validated', function (string $field, mixed $value, string $rule) {
    Livewire::actingAs(User::factory()->verifiedCompany()->create())
        ->test('pages::company.vehicles.form')
        ->fill(validListing([$field => $value]))
        ->call('save')
        ->assertHasErrors(['form.'.$field => $rule]);

    expect(Vehicle::count())->toBe(0);
})->with([
    'missing brand' => ['brand', '', 'required'],
    'unknown body type' => ['type', 'Tank', 'Illuminate\Validation\Rules\Enum'],
    'price too low' => ['price_per_day', '19', 'min'],
    'missing map pin' => ['latitude', null, 'required'],
    'short description' => ['description', 'Nice car.', 'min'],
    'missing plate' => ['plate_number', '', 'required'],
    'plate in the wrong format' => ['plate_number', '12-ABCD', 'regex'],
    'expired registration' => ['registration_expires_on', '2020-01-01', 'after_or_equal'],
    'missing OR/CR' => ['registration', null, 'required'],
]);

test('a new listing keeps its plate number and OR/CR for an administrator to check', function () {
    $company = User::factory()->verifiedCompany()->create();

    Livewire::actingAs($company)
        ->test('pages::company.vehicles.form')
        ->fill(validListing())
        ->call('save')
        ->assertHasNoErrors();

    $vehicle = Vehicle::sole();
    $document = $vehicle->latestRegistration;

    expect($vehicle->plate_number)->toBe('NBC 1234')
        ->and($document->type)->toBe(DocumentType::VehicleRegistration)
        ->and($document->status)->toBe(DocumentStatus::Pending)
        ->and($document->user_id)->toBe($company->id)
        ->and($vehicle->registrationStatus())->toBe(RegistrationStatus::Pending)
        ->and($vehicle->isListed())->toBeTrue();

    Storage::disk(VerificationDocument::DISK)->assertExists($document->path);

    $this->get(route('vehicles.show', $vehicle))->assertDontSee('data-test="registration-verified"', escape: false);
});

test('two listings cannot share a plate number', function () {
    Vehicle::factory()->create(['plate_number' => 'NBC 1234']);

    Livewire::actingAs(User::factory()->verifiedCompany()->create())
        ->test('pages::company.vehicles.form')
        ->fill(validListing(['plate_number' => 'NBC1234']))
        ->call('save')
        ->assertHasErrors(['form.plate_number' => 'unique']);
});

test('changing the plate number asks for a new OR/CR', function () {
    $vehicle = Vehicle::factory()->create(['plate_number' => 'NBC 1234']);

    Livewire::actingAs($vehicle->company)
        ->test('pages::company.vehicles.form', ['vehicle' => $vehicle])
        ->assertSet('form.registrationRequired', false)
        ->set('form.plate_number', 'NBC 9999')
        ->call('save')
        ->assertHasErrors(['form.registration' => 'required'])
        ->set('form.registration', UploadedFile::fake()->image('new-orcr.jpg'))
        ->call('save')
        ->assertHasNoErrors();

    expect($vehicle->fresh()->registrationStatus())->toBe(RegistrationStatus::Pending);
});

test('listings from before plates were asked for must add them on their next edit', function () {
    $vehicle = Vehicle::factory()->unregistered()->create();

    expect($vehicle->registrationStatus())->toBe(RegistrationStatus::Missing);

    Livewire::actingAs($vehicle->company)
        ->test('pages::company.vehicles.form', ['vehicle' => $vehicle])
        ->set('form.price_per_day', '2400')
        ->call('save')
        ->assertHasErrors(['form.plate_number' => 'required', 'form.registration' => 'required']);
});

test('administrators verify or reject a vehicle\'s OR/CR and the rental company is told', function () {
    Notification::fake();
    $admin = User::factory()->admin()->create();
    $verified = Vehicle::factory()->unregistered()->create(['plate_number' => 'VER 1111', 'registration_expires_on' => now()->addYear()]);
    $rejected = Vehicle::factory()->unregistered()->create(['plate_number' => 'REJ 2222', 'registration_expires_on' => now()->addYear()]);

    foreach ([$verified, $rejected] as $vehicle) {
        $vehicle->registrationDocuments()->create(['user_id' => $vehicle->company_id, 'type' => DocumentType::VehicleRegistration, 'path' => 'documents/orcr.jpg', 'original_name' => 'orcr.jpg']);
    }

    Livewire::actingAs($admin)
        ->test('pages::admin.vehicles.index')
        ->set('status', 'registration')
        ->assertSee(['VER 1111', 'REJ 2222'])
        ->call('verifyRegistration', $verified->id)
        ->call('startRejectingRegistration', $rejected->id)
        ->set('registrationRejectionReason', 'The plate on the OR/CR does not match.')
        ->call('rejectRegistration')
        ->assertHasNoErrors();

    expect($verified->fresh()->registrationStatus())->toBe(RegistrationStatus::Verified)
        ->and($rejected->fresh()->registrationStatus())->toBe(RegistrationStatus::Rejected);

    Notification::assertSentTo($verified->company, VehicleRegistrationReviewed::class);
    Notification::assertSentTo($rejected->company, VehicleRegistrationReviewed::class, fn (VehicleRegistrationReviewed $notification) => str_contains($notification->toArray($rejected->company)['body'], 'does not match'));

    $this->get(route('vehicles.show', $verified))->assertSee('data-test="registration-verified"', escape: false);

    Livewire::actingAs($rejected->company)
        ->test('pages::company.vehicles.form', ['vehicle' => $rejected->fresh()])
        ->assertSee('The last OR/CR was not accepted')
        ->assertSet('form.registrationRequired', true);
});

test('an expired registration shows as expired', function () {
    $vehicle = Vehicle::factory()->create(['registration_expires_on' => now()->subDay()]);

    expect($vehicle->registrationStatus())->toBe(RegistrationStatus::Expired);
});

test('plate numbers are written the way the LTO prints them', function (string $typed, string $stored) {
    expect(Vehicle::normalizePlate($typed))->toBe($stored);
})->with([
    ['abc1234', 'ABC 1234'],
    ['ABC-123', 'ABC 123'],
    [' xyz 9876 ', 'XYZ 9876'],
]);

test('a rental company can update their vehicle', function () {
    $vehicle = Vehicle::factory()->create(['price_per_day' => 2000]);

    Livewire::actingAs($vehicle->company)
        ->test('pages::company.vehicles.form', ['vehicle' => $vehicle])
        ->assertSet('form.price_per_day', '2000')
        ->set('form.price_per_day', '2400')
        ->set('form.status', 'unlisted')
        ->call('save')
        ->assertHasNoErrors();

    expect($vehicle->fresh())
        ->price_per_day->toBe(2400)
        ->status->toBe(VehicleStatus::Unlisted);
});

test('photos can be added to a listing that was saved without them', function () {
    $vehicle = Vehicle::factory()->create();

    Livewire::actingAs($vehicle->company)
        ->test('pages::company.vehicles.form', ['vehicle' => $vehicle])
        ->set('newPhotos', [UploadedFile::fake()->image('front.jpg'), UploadedFile::fake()->image('side.jpg')])
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('newPhotos', [])
        ->assertDontSee('data-test="new-photos"', escape: false);

    expect($vehicle->photos()->count())->toBe(2);

    $this->get(route('vehicles.show', $vehicle))->assertSee($vehicle->fresh()->coverPhoto->url(), escape: false);
});

test('a rental company cannot edit another rental company\'s vehicle', function () {
    $vehicle = Vehicle::factory()->create();

    $this->actingAs(User::factory()->verifiedCompany()->create())
        ->get(route('company.vehicles.edit', $vehicle))
        ->assertForbidden();
});

test('photos can be reordered and deleted', function () {
    $vehicle = Vehicle::factory()->create();
    $first = VehiclePhoto::factory()->for($vehicle)->create(['position' => 0]);
    $second = VehiclePhoto::factory()->for($vehicle)->create(['position' => 1]);
    Storage::disk(VehiclePhoto::DISK)->put($first->path, 'image');

    $component = Livewire::actingAs($vehicle->company)
        ->test('pages::company.vehicles.form', ['vehicle' => $vehicle])
        ->call('movePhoto', $second->id, 'up');

    expect($vehicle->photos()->pluck('id')->all())->toBe([$second->id, $first->id]);

    $component->call('deletePhoto', $first->id);

    expect($vehicle->photos()->pluck('id')->all())->toBe([$second->id]);
    Storage::disk(VehiclePhoto::DISK)->assertMissing($first->path);
});

test('the uploaded cover photo is shown on the public listing', function () {
    $vehicle = Vehicle::factory()->create();
    $photo = VehiclePhoto::factory()->for($vehicle)->create();

    $this->get(route('vehicles.show', $vehicle))
        ->assertOk()
        ->assertSee($photo->url(), escape: false);
});

test('suspended users are signed out', function () {
    $this->actingAs(User::factory()->suspended()->create())
        ->get(route('dashboard'))
        ->assertRedirect(route('login'));

    $this->assertGuest();
});
