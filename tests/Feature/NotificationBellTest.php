<?php

use App\Enums\BookingStatus;
use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\PayoutStatus;
use App\Enums\TransferMethod;
use App\Models\Booking;
use App\Models\User;
use App\Models\VerificationDocument;
use App\Notifications\BookingRefunded;
use App\Notifications\BookingRequested;
use App\Notifications\BookingStatusUpdated;
use App\Notifications\IdentityDocumentReviewed;
use App\Notifications\PayoutUpdated;
use App\Notifications\RefundRequested;
use App\Notifications\RefundSent;
use App\Notifications\VehicleReceiptReminder;
use App\Support\TransferAccount;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-01 08:00'));
});

test('a new request asks the rental company to answer, and stops asking once answered', function () {
    $booking = Booking::factory()->create(['pickup_at' => now()->addDays(3), 'return_at' => now()->addDays(5)]);
    $booking->company->notify(new BookingRequested($booking));

    $bell = Livewire::actingAs($booking->company)
        ->test('notifications.bell')
        ->assertSee('New booking request')
        ->assertSee('Review and answer')
        ->assertSee('Needs your answer');

    $bell->call('open', $booking->company->notifications()->sole()->id)
        ->assertRedirect(route('company.bookings.show', $booking));

    $booking->forceFill(['status' => BookingStatus::Approved, 'approved_at' => now()])->save();

    Livewire::actingAs($booking->company)
        ->test('notifications.bell')
        ->assertDontSee('Needs your answer')
        ->assertSee('See booking')
        ->assertSee(BookingStatus::Approved->label());
});

test('an approval takes the renter straight to checkout while there is something to finish', function () {
    $booking = Booking::factory()->approved()->create();
    $booking->renter->notify(new BookingStatusUpdated($booking, BookingStatus::Approved));
    $notification = $booking->renter->notifications()->sole();

    Livewire::actingAs($booking->renter)
        ->test('notifications.bell')
        ->assertSee('Continue to checkout')
        ->assertSee('Action needed')
        ->call('open', $notification->id)
        ->assertRedirect(route('trips.checkout', $booking));

    expect($notification->fresh()->read_at)->not->toBeNull();

    $booking->forceFill(['status' => BookingStatus::Confirmed])->save();

    Livewire::actingAs($booking->renter)
        ->test('notifications.bell')
        ->assertSee('See your trip')
        ->call('open', $notification->id)
        ->assertRedirect(route('trips.show', $booking));
});

test('a finished trip asks the renter for a rating', function () {
    $booking = Booking::factory()->status(BookingStatus::Completed)->create();
    $booking->renter->notify(new BookingStatusUpdated($booking, BookingStatus::Completed));

    Livewire::actingAs($booking->renter)
        ->test('notifications.bell')
        ->assertSee('Leave a rating');
});

test('once the trip starts the renter is asked to confirm they have the car, until they do', function () {
    $booking = Booking::factory()->status(BookingStatus::Ongoing)->create(['picked_up_at' => now()]);
    $booking->renter->notify(new BookingStatusUpdated($booking, BookingStatus::Ongoing));

    Livewire::actingAs($booking->renter)
        ->test('notifications.bell')
        ->assertSee('Confirm you have the car')
        ->assertSee('Action needed');

    $booking->forceFill(['renter_confirmed_pickup_at' => now()])->save();

    Livewire::actingAs($booking->renter)
        ->test('notifications.bell')
        ->assertDontSee('Confirm you have the car')
        ->assertSee('See your trip');
});

test('a reminder asks the renter to confirm they have the car and opens the trip', function () {
    $booking = Booking::factory()->status(BookingStatus::Ongoing)->create(['picked_up_at' => now()]);
    $booking->renter->notify(new VehicleReceiptReminder($booking));

    Livewire::actingAs($booking->renter)
        ->test('notifications.bell')
        ->assertSee('Do you have the '.$booking->vehicle->name.'?')
        ->assertSee('Confirm you have the car')
        ->call('open', $booking->renter->notifications()->sole()->id)
        ->assertRedirect(route('trips.show', $booking));
});

test('the rental company is told a paid booking is held by CarHub', function () {
    $booking = Booking::factory()->status(BookingStatus::Confirmed)->create();
    $booking->company->notify(new BookingStatusUpdated($booking, BookingStatus::Confirmed));

    Livewire::actingAs($booking->company)
        ->test('notifications.bell')
        ->assertSee('Booking confirmed — payment held by CarHub')
        ->assertSee('Paid · held by CarHub');
});

test('administrators are asked to release a ready payout, and the rental company sees it was paid', function () {
    $admin = User::factory()->admin()->create();
    $booking = Booking::factory()->status(BookingStatus::Ongoing)->create(['renter_confirmed_pickup_at' => now()]);
    $admin->notify(new PayoutUpdated($booking, PayoutStatus::Ready));

    $bell = Livewire::actingAs($admin)
        ->test('notifications.bell')
        ->assertSee('Payout ready to release')
        ->assertSee('Release the payout');

    $bell->call('open', $admin->notifications()->sole()->id)
        ->assertRedirect(route('admin.payouts', ['status' => 'ready']));

    $booking->forceFill(['payout_released_at' => now()])->save();
    $booking->company->notify(new PayoutUpdated($booking, PayoutStatus::Released));

    Livewire::actingAs($booking->company)
        ->test('notifications.bell')
        ->assertSee('Payout released')
        ->assertSee('Paid out');
});

test('administrators are asked to decide a refund request, and the renter is told about the refund', function () {
    $admin = User::factory()->admin()->create();
    $booking = Booking::factory()->confirmed()->create(['refund_requested_at' => now(), 'refund_request_reason' => 'Flat tyre at pickup.']);
    $admin->notify(new RefundRequested($booking));
    $booking->company->notify(new RefundRequested($booking));

    Livewire::actingAs($admin)->test('notifications.bell')->assertSee('Refund requested')->assertSee('Refund or decline');
    Livewire::actingAs($booking->company)->test('notifications.bell')->assertSee('The renter asked for a refund')->assertSee('Payout on hold');

    $booking->forceFill(['refunded_at' => now(), 'refund_reason' => 'Flat tyre at pickup.'])->save();
    $booking->renter->notify(new BookingRefunded($booking));

    Livewire::actingAs($booking->renter)->test('notifications.bell')->assertSee('Your payment is being refunded')->assertSee('Say where to send it');

    $booking->setRefundAccount(new TransferAccount(TransferMethod::Maya, 'Juan Dela Cruz', '09171234567'));
    $booking->forceFill(['refund_sent_at' => now(), 'refund_reference' => 'MY-123'])->save();
    $booking->renter->notify(new RefundSent($booking));

    Livewire::actingAs($booking->renter)->test('notifications.bell')
        ->assertSee('Refund sent')
        ->assertSee('See the reference')
        ->assertDontSee('Say where to send it');
});

test('once both IDs are approved the renter is sent to find a car', function () {
    $renter = User::factory()->withVerifiedIdentity()->create();
    $renter->notify(new IdentityDocumentReviewed($renter->identityDocuments()->first()));

    Livewire::actingAs($renter)
        ->test('notifications.bell')
        ->assertSee('Find a car to rent')
        ->call('open', $renter->notifications()->sole()->id)
        ->assertRedirect(route('vehicles.index'));
});

test('a rejected ID asks for a replacement', function () {
    $renter = User::factory()->create();
    $document = VerificationDocument::factory()->create([
        'documentable_type' => $renter->getMorphClass(),
        'documentable_id' => $renter->id,
        'user_id' => $renter->id,
        'type' => DocumentType::Passport,
        'status' => DocumentStatus::Rejected,
        'rejection_reason' => 'Blurry photo',
    ]);
    $renter->notify(new IdentityDocumentReviewed($document));

    Livewire::actingAs($renter)
        ->test('notifications.bell')
        ->assertSee('Upload a new ID')
        ->call('open', $renter->notifications()->sole()->id)
        ->assertRedirect(route('identity.edit'));
});

test('an empty bell says the user is all caught up', function () {
    Livewire::actingAs(User::factory()->create())
        ->test('notifications.bell')
        ->assertSee('You are all caught up.');
});
