<?php

use App\Actions\Tracking\AnswerTrackerRequest;
use App\Actions\Tracking\RequestTrackers;
use App\Enums\TrackerRequestStatus;
use App\Models\ActivityLog;
use App\Models\TrackerRequest;
use App\Models\User;
use App\Models\Vehicle;
use App\Notifications\TrackerRequestAnswered;
use App\Notifications\TrackersRequested;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
    $this->company = User::factory()->verifiedCompany()->create(['company_name' => 'Cebu Wheels']);
});

test('a rental company asks for trackers for its vehicles and every administrator is told', function () {
    Notification::fake();

    $vios = Vehicle::factory()->for($this->company, 'company')->create(['brand' => 'Toyota', 'model' => 'Vios']);
    $hilux = Vehicle::factory()->for($this->company, 'company')->create(['brand' => 'Toyota', 'model' => 'Hilux']);

    Livewire::actingAs($this->company)
        ->test('pages::company.trackers.index')
        ->assertSee('Request a GPS tracker')
        ->call('startRequest')
        ->set('requestForm.vehicle_ids', [(string) $vios->id, (string) $hilux->id])
        ->assertSet('requestForm.quantity', 2)
        ->set('requestForm.note', 'Deliver to our Mandaue garage')
        ->call('sendRequest')
        ->assertHasNoErrors()
        ->assertSee('Your requests to CarHub')
        ->assertSee('Waiting for CarHub')
        ->assertDontSee('Request a GPS tracker');

    $request = TrackerRequest::sole();

    expect($request->company_id)->toBe($this->company->id)
        ->and($request->quantity)->toBe(2)
        ->and($request->vehicle_ids)->toEqualCanonicalizing([$vios->id, $hilux->id])
        ->and($request->status)->toBe(TrackerRequestStatus::Pending)
        ->and(ActivityLog::where('action', 'tracker.requested')->exists())->toBeTrue();

    Notification::assertSentTo($this->admin, TrackersRequested::class);
});

test('a company cannot name another company\'s vehicles or ask for fewer trackers than vehicles', function () {
    Notification::fake();

    $own = Vehicle::factory()->for($this->company, 'company')->create();
    $other = Vehicle::factory()->create();

    Livewire::actingAs($this->company)
        ->test('pages::company.trackers.index')
        ->set('requestForm.vehicle_ids', [(string) $own->id, (string) $other->id])
        ->set('requestForm.quantity', 1)
        ->call('sendRequest')
        ->assertHasNoErrors();

    expect(TrackerRequest::sole()->vehicle_ids)->toBe([$own->id]);
});

test('a company has one request waiting at a time and can cancel it', function () {
    Notification::fake();

    $pending = TrackerRequest::factory()->for($this->company, 'company')->create();

    Livewire::actingAs($this->company)
        ->test('pages::company.trackers.index')
        ->set('requestForm.quantity', 1)
        ->call('sendRequest')
        ->assertHasErrors('quantity')
        ->call('cancelRequest', $pending->id)
        ->assertSee('Cancelled')
        ->assertSee('Request a GPS tracker');

    expect($pending->fresh()->status)->toBe(TrackerRequestStatus::Cancelled)
        ->and(TrackerRequest::count())->toBe(1);
});

test('only verified rental companies can open the trackers page to ask', function () {
    $this->actingAs(User::factory()->company()->create())->get(route('company.trackers.index'))->assertForbidden();
    $this->actingAs(User::factory()->withVerifiedIdentity()->create())->get(route('company.trackers.index'))->assertRedirect(route('dashboard'));

    expect(fn () => app(RequestTrackers::class)->handle(User::factory()->company()->create(), 1))
        ->toThrow(AuthorizationException::class);
});

test('an administrator approves a request and the company is told', function () {
    Notification::fake();

    $request = TrackerRequest::factory()->for($this->company, 'company')->create(['quantity' => 3, 'note' => 'Before Christmas please']);

    Livewire::actingAs($this->admin)
        ->test('pages::admin.trackers.index')
        ->assertSee('Tracker requests (1)')
        ->assertSee('Cebu Wheels asks for 3 trackers')
        ->assertSee('Before Christmas please')
        ->call('startAnswer', $request->id, 'approve')
        ->set('answerNote', 'We fit them on Monday.')
        ->call('sendAnswer')
        ->assertHasNoErrors()
        ->assertDontSee('Tracker requests (1)');

    $request->refresh();

    expect($request->status)->toBe(TrackerRequestStatus::Approved)
        ->and($request->answer_note)->toBe('We fit them on Monday.')
        ->and($request->answered_by)->toBe($this->admin->id)
        ->and($request->answered_at)->not->toBeNull();

    Notification::assertSentTo($this->company, TrackerRequestAnswered::class);
});

test('declining a request needs a reason the company sees', function () {
    Notification::fake();

    $request = TrackerRequest::factory()->for($this->company, 'company')->create();

    $page = Livewire::actingAs($this->admin)
        ->test('pages::admin.trackers.index')
        ->call('startAnswer', $request->id, 'decline')
        ->call('sendAnswer')
        ->assertHasErrors('answerNote');

    expect($request->fresh()->status)->toBe(TrackerRequestStatus::Pending);

    $page->set('answerNote', 'No stock until January.')->call('sendAnswer')->assertHasNoErrors();

    expect($request->fresh()->status)->toBe(TrackerRequestStatus::Declined);

    Notification::assertSentTo($this->company, TrackerRequestAnswered::class);

    $this->company->notify(new TrackerRequestAnswered($request->fresh()));

    Livewire::actingAs($this->company)
        ->test('pages::company.trackers.index')
        ->assertSee('CarHub: No stock until January.');
});

test('the bell asks administrators to answer a request until someone has', function () {
    $request = TrackerRequest::factory()->for($this->company, 'company')->create(['quantity' => 2]);
    $this->admin->notify(new TrackersRequested($request));

    Livewire::actingAs($this->admin)
        ->test('notifications.bell')
        ->assertSee('GPS tracker request')
        ->assertSee('Cebu Wheels asks for 2 GPS trackers.')
        ->assertSee('Approve or decline');

    $request->forceFill(['status' => TrackerRequestStatus::Approved])->save();

    Livewire::actingAs($this->admin)
        ->test('notifications.bell')
        ->assertDontSee('Approve or decline')
        ->assertSee('See trackers');
});

test('an answered request cannot be answered again', function () {
    $request = TrackerRequest::factory()->approved()->for($this->company, 'company')->create();

    expect(fn () => app(AnswerTrackerRequest::class)->decline($request, $this->admin, 'Changed my mind'))
        ->toThrow(ValidationException::class);
});
