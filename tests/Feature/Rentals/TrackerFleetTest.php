<?php

use App\Enums\BookingStatus;
use App\Models\ActivityLog;
use App\Models\Booking;
use App\Models\GpsDevice;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleLocation;
use App\Support\TrackerRequestLog;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-06 10:00'));
    config(['carhub.tracking.enrollment_key' => 'test-enrollment-key']);

    $this->admin = User::factory()->admin()->create();
    $this->company = User::factory()->verifiedCompany()->create(['company_name' => 'Cebu Wheels']);
});

/**
 * Enroll a tracker as the firmware does on its first connection.
 *
 * @param  array<string, mixed>  $payload
 */
function enrollTracker(array $payload = [], ?string $key = 'test-enrollment-key'): TestResponse
{
    return test()->withHeaders($key === null ? [] : ['X-Enrollment-Key' => $key])
        ->postJson(route('api.trackers.enroll'), [...['imei' => '860000000000001', 'model' => 'A7670G', 'firmware' => '1.0.0'], ...$payload]);
}

/**
 * Send one report from a tracker.
 *
 * @param  array<string, mixed>  $payload
 */
function sendReport(string $token, array $payload): TestResponse
{
    return test()->withToken($token)->postJson(route('api.tracking.pings'), $payload);
}

test('a new tracker enrolls itself and its token works straight away', function () {
    $token = enrollTracker()->assertCreated()->json('token');

    $tracker = GpsDevice::sole();

    expect($token)->toStartWith('gps_')
        ->and($tracker)->imei->toBe('860000000000001')->model->toBe('A7670G')->firmware->toBe('1.0.0')
        ->vehicle_id->toBeNull()->company_id->toBeNull()
        ->and(GpsDevice::findByToken($token)?->is($tracker))->toBeTrue()
        ->and(ActivityLog::where('action', 'tracker.enrolled')->exists())->toBeTrue();

    sendReport($token, ['fix' => false, 'satellites' => 0, 'battery' => 80, 'signal' => -75])->assertAccepted();
});

test('enrolling needs the enrollment key', function (?string $key) {
    enrollTracker(key: $key)->assertUnauthorized();

    expect(GpsDevice::count())->toBe(0);
})->with(['missing' => [null], 'wrong' => ['not-the-key']]);

test('enrollment is closed when no key is configured', function () {
    config(['carhub.tracking.enrollment_key' => null]);

    enrollTracker(key: '')->assertUnauthorized();
});

test('enrollment needs a real IMEI', function () {
    enrollTracker(['imei' => 'abc'])->assertUnprocessable()->assertJsonValidationErrors('imei');
});

test('a tracker that already has a token cannot be taken over by enrolling again', function () {
    $token = enrollTracker()->json('token');

    enrollTracker()->assertConflict();

    sendReport($token, ['fix' => false])->assertAccepted();
});

test('after an admin resets its pairing the tracker enrolls again and keeps its vehicle', function () {
    $vehicle = Vehicle::factory()->for($this->company, 'company')->create();
    $tracker = GpsDevice::factory()->enrolled('860000000000001')->withToken('gps_old')->create(['company_id' => $this->company->id, 'vehicle_id' => $vehicle->id]);

    Livewire::actingAs($this->admin)->test('pages::admin.trackers.index')->call('resetPairing', $tracker->id);

    sendReport('gps_old', ['fix' => false])->assertUnauthorized();

    $token = enrollTracker()->assertCreated()->json('token');

    expect($tracker->fresh())->vehicle_id->toBe($vehicle->id)->company_id->toBe($this->company->id)
        ->and(GpsDevice::count())->toBe(1);

    sendReport($token, ['fix' => false])->assertAccepted();
});

test('a tracker without a GPS fix is online and searching, with no position', function () {
    $tracker = GpsDevice::factory()->enrolled()->withToken('gps_t')->create();

    sendReport('gps_t', ['fix' => false, 'satellites' => 3, 'battery' => 64, 'signal' => -81, 'network' => 'SMART LTE'])
        ->assertAccepted()
        ->assertJson(['received' => 0, 'stored' => 0]);

    expect($tracker->fresh())
        ->isOnline()->toBeTrue()
        ->hasFix()->toBeFalse()
        ->gps_fix->toBeFalse()
        ->satellites->toBe(3)
        ->battery_percent->toBe(64)
        ->signal_dbm->toBe(-81)
        ->network->toBe('SMART LTE')
        ->hasPosition()->toBeFalse()
        ->and(TrackerRequestLog::for($tracker)[0])->toMatchArray(['fix' => false, 'lat' => null, 'satellites' => 3, 'battery' => 64, 'signal' => -81]);
});

test('a fix moves the tracker even when it is not on a rental, without trip history', function () {
    $tracker = GpsDevice::factory()->enrolled()->withToken('gps_t')->create();

    sendReport('gps_t', ['fix' => true, 'lat' => 10.3157, 'lng' => 123.8854, 'satellites' => 9, 'hdop' => 0.9, 'battery' => 76, 'signal' => -73])
        ->assertAccepted()
        ->assertJson(['received' => 1, 'stored' => 0]);

    expect($tracker->fresh())
        ->hasFix()->toBeTrue()
        ->last_latitude->toBe(10.3157)
        ->last_longitude->toBe(123.8854)
        ->hdop->toBe(0.9)
        ->last_fix_at->not->toBeNull()
        ->and(VehicleLocation::count())->toBe(0);
});

test('a position sent without a fix is ignored', function () {
    $tracker = GpsDevice::factory()->enrolled()->withToken('gps_t')->create();

    sendReport('gps_t', ['fix' => false, 'lat' => 0, 'lng' => 0])->assertAccepted();

    expect($tracker->fresh())->gps_fix->toBeFalse()->hasPosition()->toBeFalse();
});

test('trackers that send only a position are treated as having a fix', function () {
    $tracker = GpsDevice::factory()->withToken('gps_t')->create();

    sendReport('gps_t', ['lat' => 10.3, 'lng' => 123.8])->assertAccepted();

    expect($tracker->fresh()->gps_fix)->toBeTrue();
});

test('during a rental the fitted tracker adds to the trip history', function () {
    $booking = Booking::factory()->status(BookingStatus::Ongoing)->between('2026-12-06 09:00', '2026-12-08 09:00')->create();
    GpsDevice::factory()->enrolled()->withToken('gps_t')->create(['company_id' => $booking->company_id, 'vehicle_id' => $booking->vehicle_id]);

    sendReport('gps_t', ['fix' => true, 'lat' => 10.3157, 'lng' => 123.8854, 'battery' => 70])->assertAccepted()->assertJson(['stored' => 1]);

    expect(VehicleLocation::sole()->booking_id)->toBe($booking->id);
});

test('tracker state is validated', function (array $payload, string $field) {
    GpsDevice::factory()->enrolled()->withToken('gps_t')->create();

    sendReport('gps_t', $payload)->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'battery over 100%' => [['fix' => false, 'battery' => 120], 'battery'],
    'positive signal' => [['fix' => false, 'signal' => 10], 'signal'],
    'fix without a position' => [['fix' => true], 'lat'],
]);

test('a tracker that stops reporting goes offline after a minute', function () {
    $tracker = GpsDevice::factory()->enrolled()->reporting()->create();

    expect($tracker->isOnline())->toBeTrue();

    $this->travel(GpsDevice::ONLINE_SECONDS + 1)->seconds();

    expect($tracker->isOnline())->toBeFalse()->and($tracker->hasFix())->toBeFalse();
});

test('admins see every tracker, including one that just enrolled', function () {
    enrollTracker();
    $vehicle = Vehicle::factory()->for($this->company, 'company')->create(['brand' => 'Toyota', 'model' => 'Vios']);
    GpsDevice::factory()->enrolled()->reporting()->create(['company_id' => $this->company->id, 'vehicle_id' => $vehicle->id]);

    $this->actingAs($this->admin)->get(route('admin.trackers.index'))
        ->assertOk()
        ->assertSee('860000000000001')
        ->assertSee('Not given out')
        ->assertSee('Not assigned')
        ->assertSee('Cebu Wheels')
        ->assertSee('Assigned')
        ->assertSee('Toyota Vios')
        ->assertSee('76%')
        ->assertSee('GPS fixed');
});

test('only admins can open the admin trackers pages', function () {
    $tracker = GpsDevice::factory()->enrolled()->create(['company_id' => $this->company->id]);

    $this->actingAs($this->company)->get(route('admin.trackers.index'))->assertForbidden();
    $this->actingAs($this->company)->get(route('admin.trackers.show', $tracker))->assertForbidden();
});

test('an admin gives a tracker to a rental company', function () {
    $tracker = GpsDevice::factory()->enrolled()->create();

    Livewire::actingAs($this->admin)
        ->test('pages::admin.trackers.index')
        ->call('startAssigning', $tracker->id)
        ->set('companyId', (string) $this->company->id)
        ->call('assignToCompany')
        ->assertHasNoErrors();

    expect($tracker->fresh()->company_id)->toBe($this->company->id)
        ->and(ActivityLog::where('action', 'tracker.assigned_to_company')->exists())->toBeTrue();
});

test('trackers only go to verified rental companies', function () {
    $tracker = GpsDevice::factory()->enrolled()->create();
    $unverified = User::factory()->company()->create();

    Livewire::actingAs($this->admin)
        ->test('pages::admin.trackers.index')
        ->call('startAssigning', $tracker->id)
        ->set('companyId', (string) $unverified->id)
        ->call('assignToCompany')
        ->assertHasErrors('company');

    expect($tracker->fresh()->company_id)->toBeNull();
});

test('taking a tracker back also takes it off its vehicle', function () {
    $vehicle = Vehicle::factory()->for($this->company, 'company')->create();
    $tracker = GpsDevice::factory()->enrolled()->create(['company_id' => $this->company->id, 'vehicle_id' => $vehicle->id]);

    Livewire::actingAs($this->admin)->test('pages::admin.trackers.index')->call('takeBack', $tracker->id);

    expect($tracker->fresh())->company_id->toBeNull()->vehicle_id->toBeNull();
});

test('a rental company sees only the trackers given to it', function () {
    GpsDevice::factory()->enrolled('860000000000111')->create(['company_id' => $this->company->id]);
    GpsDevice::factory()->enrolled('860000000000222')->create(['company_id' => User::factory()->verifiedCompany()->create()->id]);
    GpsDevice::factory()->enrolled('860000000000333')->create();

    $this->actingAs($this->company)->get(route('company.trackers.index'))
        ->assertOk()
        ->assertSee('860000000000111')
        ->assertDontSee('860000000000222')
        ->assertDontSee('860000000000333')
        ->assertSee('Not assigned to a vehicle');
});

test('a rental company assigns its tracker to one of its vehicles and can unassign it', function () {
    $vehicle = Vehicle::factory()->for($this->company, 'company')->create(['brand' => 'Toyota', 'model' => 'Vios']);
    $tracker = GpsDevice::factory()->enrolled()->create(['company_id' => $this->company->id]);

    $component = Livewire::actingAs($this->company)
        ->test('pages::company.trackers.index')
        ->call('startAssigning', $tracker->id)
        ->assertSee('Toyota Vios')
        ->set('vehicleId', (string) $vehicle->id)
        ->call('assignToVehicle')
        ->assertHasNoErrors();

    expect($tracker->fresh()->vehicle_id)->toBe($vehicle->id);

    $component->call('unassign', $tracker->id);

    expect($tracker->fresh())->vehicle_id->toBeNull()->company_id->toBe($this->company->id);
});

test('a rental company searches its vehicles by plate, brand or city when assigning a tracker', function () {
    $fittedNow = Vehicle::factory()->for($this->company, 'company')->create(['brand' => 'Toyota', 'model' => 'Vios', 'year' => 2022, 'plate_number' => 'ABC 1234', 'location' => 'Sample City']);
    $other = Vehicle::factory()->for($this->company, 'company')->create(['brand' => 'Toyota', 'model' => 'Vios', 'year' => 2020, 'plate_number' => 'XYZ 9876', 'location' => 'Uptown']);
    $rush = Vehicle::factory()->for($this->company, 'company')->create(['brand' => 'Toyota', 'model' => 'Rush', 'plate_number' => 'RSH 5555', 'location' => 'Uptown']);
    $hasOtherTracker = Vehicle::factory()->for($this->company, 'company')->create(['brand' => 'Mitsubishi', 'model' => 'Mirage', 'plate_number' => 'MRG 1111']);
    GpsDevice::factory()->enrolled()->create(['company_id' => $this->company->id, 'vehicle_id' => $hasOtherTracker->id]);
    $tracker = GpsDevice::factory()->enrolled()->create(['company_id' => $this->company->id, 'vehicle_id' => $fittedNow->id]);

    $component = Livewire::actingAs($this->company)
        ->test('pages::company.trackers.index')
        ->call('startAssigning', $tracker->id)
        ->assertSet('vehicleId', (string) $fittedNow->id)
        ->assertSee('Chosen: 2022 Toyota Vios · ABC 1234')
        ->assertSee('Search a car, plate, or city')
        ->assertSee('Fitted now')
        ->assertSee('1 vehicle already has another tracker, so it is not listed.')
        ->assertDontSee('MRG 1111');

    expect($component->get('vehicles')->modelKeys())->toEqualCanonicalizing([$fittedNow->id, $other->id, $rush->id]);

    $component->set('vehicleSearch', 'xyz 98');
    expect($component->get('vehicles')->modelKeys())->toBe([$other->id]);

    $component->set('vehicleSearch', 'vios uptown');
    expect($component->get('vehicles')->modelKeys())->toBe([$other->id]);

    $component->set('vehicleSearch', 'nothing like this')
        ->assertSee('None of your vehicles matches');

    $component->set('vehicleId', (string) $other->id)
        ->assertSee('Chosen: 2020 Toyota Vios · XYZ 9876')
        ->call('assignToVehicle')
        ->assertHasNoErrors()
        ->assertSet('vehicleSearch', '');

    expect($tracker->fresh()->vehicle_id)->toBe($other->id);
});

test('a rental company cannot assign a tracker to someone else\'s vehicle', function () {
    $otherVehicle = Vehicle::factory()->create();
    $tracker = GpsDevice::factory()->enrolled()->create(['company_id' => $this->company->id]);

    expect(fn () => Livewire::actingAs($this->company)
        ->test('pages::company.trackers.index')
        ->call('startAssigning', $tracker->id)
        ->set('vehicleId', (string) $otherVehicle->id)
        ->call('assignToVehicle'))->toThrow(ModelNotFoundException::class);

    expect($tracker->fresh()->vehicle_id)->toBeNull();
});

test('a vehicle carries one tracker at a time', function () {
    $vehicle = Vehicle::factory()->for($this->company, 'company')->create();
    GpsDevice::factory()->enrolled()->create(['company_id' => $this->company->id, 'vehicle_id' => $vehicle->id]);
    $tracker = GpsDevice::factory()->enrolled()->create(['company_id' => $this->company->id]);

    Livewire::actingAs($this->company)
        ->test('pages::company.trackers.index')
        ->call('startAssigning', $tracker->id)
        ->set('vehicleId', (string) $vehicle->id)
        ->call('assignToVehicle')
        ->assertHasErrors('vehicle');

    expect($tracker->fresh()->vehicle_id)->toBeNull();
});

test('a rental company cannot manage or watch another company\'s tracker', function () {
    $tracker = GpsDevice::factory()->enrolled()->create(['company_id' => User::factory()->verifiedCompany()->create()->id]);

    $this->actingAs($this->company)->get(route('company.trackers.show', $tracker))->assertForbidden();

    Livewire::actingAs($this->company)->test('pages::company.trackers.index')->call('startAssigning', $tracker->id)->assertForbidden();
});

test('the live view shows the tracker searching for a fix, then its position and a terminal of reports', function () {
    $tracker = GpsDevice::factory()->enrolled()->withToken('gps_t')->create(['company_id' => $this->company->id]);

    sendReport('gps_t', ['fix' => false, 'satellites' => 2, 'battery' => 90, 'signal' => -70]);

    $component = Livewire::actingAs($this->company)
        ->test('tracking.tracker-monitor', ['device' => $tracker->fresh()])
        ->assertSee('Online')
        ->assertSee('Searching')
        ->assertSee('searching for GPS satellites')
        ->assertSee('No position yet.')
        ->assertSee('NO FIX')
        ->assertSee('bat 90%');

    sendReport('gps_t', ['fix' => true, 'lat' => 10.3157, 'lng' => 123.8854, 'satellites' => 8, 'battery' => 89, 'signal' => -71]);

    $component->call('refreshMonitor')
        ->assertSee('Fixed')
        ->assertSee('10.315700, 123.885400')
        ->assertSee('lat 10.315700 lng 123.885400')
        ->assertSee('sig -71 dBm')
        ->assertDispatched('tracker-updated', tracker: $tracker->id, latest: [
            'lat' => 10.3157,
            'lng' => 123.8854,
            'label' => $tracker->displayName().' · fix at 10:00:00 AM',
            'stale' => false,
        ]);
});

test('admins and the owning company can watch a tracker, nobody else', function (string $who, bool $allowed) {
    $tracker = GpsDevice::factory()->enrolled()->create(['company_id' => $this->company->id]);
    $user = match ($who) {
        'admin' => $this->admin,
        'company' => $this->company,
        'other company' => User::factory()->verifiedCompany()->create(),
        'renter' => User::factory()->create(),
    };

    $test = Livewire::actingAs($user)->test('tracking.tracker-monitor', ['device' => $tracker]);

    $allowed ? $test->assertOk() : $test->assertForbidden();
})->with([
    ['admin', true],
    ['company', true],
    ['other company', false],
    ['renter', false],
]);

test('the company opens its tracker\'s live view', function () {
    $tracker = GpsDevice::factory()->enrolled()->reporting()->create(['company_id' => $this->company->id]);

    $this->actingAs($this->company)->get(route('company.trackers.show', $tracker))
        ->assertOk()
        ->assertSee('Not fitted to a vehicle yet')
        ->assertSee('trackingMap(', escape: false);
});

test('unassigning an enrolled tracker from the vehicle page keeps it under Your trackers', function () {
    $vehicle = Vehicle::factory()->for($this->company, 'company')->create();
    $tracker = GpsDevice::factory()->enrolled()->create(['company_id' => $this->company->id, 'vehicle_id' => $vehicle->id]);

    Livewire::actingAs($this->company)
        ->test('pages::company.vehicles.form', ['vehicle' => $vehicle])
        ->assertSee($tracker->imei)
        ->assertDontSee('New token')
        ->call('disconnectTracker');

    expect($tracker->fresh())->not->toBeNull()->vehicle_id->toBeNull()->company_id->toBe($this->company->id);
});

test('an enrolled tracker is never given a token from the vehicle page', function () {
    $vehicle = Vehicle::factory()->for($this->company, 'company')->create();
    GpsDevice::factory()->enrolled()->withToken('gps_t')->create(['company_id' => $this->company->id, 'vehicle_id' => $vehicle->id]);

    Livewire::actingAs($this->company)
        ->test('pages::company.vehicles.form', ['vehicle' => $vehicle])
        ->call('connectTracker')
        ->assertHasErrors('tracker');

    sendReport('gps_t', ['fix' => false])->assertAccepted();
});

test('a tracker outlives the vehicle it was fitted to', function () {
    $vehicle = Vehicle::factory()->for($this->company, 'company')->create();
    $tracker = GpsDevice::factory()->enrolled()->create(['company_id' => $this->company->id, 'vehicle_id' => $vehicle->id]);

    $vehicle->delete();

    expect($tracker->fresh())->not->toBeNull()->vehicle_id->toBeNull();
});

test('trackers pairing from the vehicle page belong to the vehicle\'s company', function () {
    $vehicle = Vehicle::factory()->for($this->company, 'company')->create();

    Livewire::actingAs($this->company)->test('pages::company.vehicles.form', ['vehicle' => $vehicle])->call('connectTracker');

    expect(GpsDevice::sole()->company_id)->toBe($this->company->id);
});

test('admins and rental companies find their trackers in the navigation', function () {
    $this->actingAs($this->admin)->get(route('admin.dashboard'))->assertSee(route('admin.trackers.index'));
    $this->actingAs($this->company)->get(route('company.dashboard'))->assertSee(route('company.trackers.index'));
});
