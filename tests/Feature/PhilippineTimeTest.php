<?php

use App\Actions\Bookings\GenerateRentalContract;
use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\HandoverPhoto;
use App\Models\Payment;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

test('CarHub runs on Philippine time', function () {
    expect(config('app.timezone'))->toBe('Asia/Manila')
        ->and(now()->getOffset())->toBe(8 * 3600);
});

test('a rental company can release the vehicle at the local pickup time it sees', function () {
    Notification::fake();
    Storage::fake(HandoverPhoto::DISK);

    // 2:40 PM in Manila. Pickup was booked for 9:00 AM local time that day.
    $this->travelTo(CarbonImmutable::parse('2026-12-04 06:40:00', 'UTC'));
    $booking = Booking::factory()->confirmed()->between('2026-12-04 09:00', '2026-12-06 09:00')->create();

    Livewire::actingAs($booking->company)
        ->test('pages::company.bookings.show', ['booking' => $booking])
        ->assertSee('Pickup is Fri, Dec 4, 9:00 AM')
        ->set('pickupOdometer', '1000')
        ->set('pickupFuel', 'quarter')
        ->set('pickupPhotos', [UploadedFile::fake()->image('front.jpg')])
        ->call('releaseVehicle')
        ->assertHasNoErrors();

    expect($booking->fresh()->status)->toBe(BookingStatus::Ongoing);
});

test('times CarHub recorded in UTC move to Philippine time, and typed pickup times stay', function () {
    $booking = Booking::factory()->status(BookingStatus::AwaitingPayment)->between('2026-12-04 09:00', '2026-12-05 09:00')->create();
    $payment = Payment::factory()->for($booking)->create();
    $other = Booking::factory()->status(BookingStatus::AwaitingPayment)->between('2026-12-04 09:00', '2026-12-05 09:00')->create();

    // As the app wrote them while it ran on UTC.
    DB::table('bookings')->where('id', $booking->id)->update(['created_at' => '2026-12-03 23:54:45', 'payment_due_at' => '2026-12-04 23:54:45']);
    DB::table('bookings')->where('id', $other->id)->update(['payment_due_at' => '2026-12-05 03:00:00']);
    DB::table('payments')->where('id', $payment->id)->update(['paid_at' => '2026-12-04 00:09:09']);

    $migration = require database_path('migrations/2026_12_04_150335_convert_recorded_times_to_philippine_time.php');
    $migration->up();

    $row = DB::table('bookings')->where('id', $booking->id)->first();

    expect(CarbonImmutable::parse($row->created_at)->format('Y-m-d H:i:s'))->toBe('2026-12-04 07:54:45')
        ->and(CarbonImmutable::parse($row->pickup_at)->format('Y-m-d H:i:s'))->toBe('2026-12-04 09:00:00')
        ->and(CarbonImmutable::parse($row->return_at)->format('Y-m-d H:i:s'))->toBe('2026-12-05 09:00:00')
        ->and(CarbonImmutable::parse($row->payment_due_at)->format('Y-m-d H:i:s'))->toBe('2026-12-05 07:54:45')
        ->and(CarbonImmutable::parse(DB::table('payments')->where('id', $payment->id)->value('paid_at'))->format('H:i:s'))->toBe('08:09:09')
        // A deadline that now runs past the return time is capped at it.
        ->and(CarbonImmutable::parse(DB::table('bookings')->where('id', $other->id)->value('payment_due_at'))->format('Y-m-d H:i:s'))->toBe('2026-12-05 09:00:00');

    $migration->down();

    expect(CarbonImmutable::parse(DB::table('bookings')->where('id', $booking->id)->value('created_at'))->format('Y-m-d H:i:s'))->toBe('2026-12-03 23:54:45');
});

test('a contract made while CarHub ran on UTC shows its recorded times in Philippine time and its pickup as chosen', function () {
    $booking = Booking::factory()->approved()->withAcceptedTerms()->between('2026-12-04 09:00', '2026-12-05 09:00')->create();
    $contract = app(GenerateRentalContract::class)->handle($booking);

    // As contracts were frozen while the app ran on UTC.
    $snapshot = $contract->snapshot;
    $snapshot['generated_at'] = '2026-12-03T23:44:29+00:00';
    $snapshot['booking']['pickup_at'] = '2026-12-04T09:00:00+00:00';
    $snapshot['booking']['return_at'] = '2026-12-05T09:00:00+00:00';
    $contract->forceFill(['snapshot' => $snapshot])->save();

    $this->actingAs($booking->renter)
        ->get(route('bookings.contract', $booking))
        ->assertOk()
        ->assertSee('prepared Dec 4, 2026 7:44 AM')
        ->assertSee('Dec 4, 2026 9:00 AM')
        ->assertSee('Dec 5, 2026 9:00 AM');
});
