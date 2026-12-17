<?php

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\User;
use App\Models\Vehicle;
use App\Notifications\BookingRequested;
use App\Support\AppNavigation;
use Livewire\Livewire;

test('renters see every payment they made, and only their own', function () {
    $booking = Booking::factory()->confirmed()->create();
    Payment::factory()->paid()->create(['booking_id' => $booking->id, 'amount' => 250000, 'payer_reference' => 'GC-123456']);
    $someoneElses = Payment::factory()->paid()->create();

    Livewire::actingAs($booking->renter)
        ->test('pages::renter.payments')
        ->assertSee('2,500.00')
        ->assertSee($booking->reference)
        ->assertSee('Receipt GC-123456')
        ->assertDontSee($someoneElses->booking->reference)
        ->set('search', 'no-such-reference')
        ->assertSee('No payments yet');

    expect(array_column(AppNavigation::sections($booking->renter)['renting']['links'], 'route'))->toContain('renter.payments');
});

test('rental companies cannot open the renter payment history', function () {
    $this->actingAs(User::factory()->verifiedCompany()->create())
        ->get(route('renter.payments'))
        ->assertRedirect(route('dashboard'));
});

test('the company history lists who booked, what came back, and what was paid', function () {
    $company = User::factory()->verifiedCompany()->create();
    $vehicle = Vehicle::factory()->for($company, 'company')->create(['brand' => 'Toyota', 'model' => 'Vios']);

    $requested = Booking::factory()->forVehicle($vehicle)->create();
    $returned = Booking::factory()->forVehicle($vehicle)->status(BookingStatus::Completed)->create([
        'picked_up_at' => now()->subDays(3),
        'returned_at' => now()->subDay(),
        'return_at' => now()->subDays(2),
        'return_odometer' => 45210,
    ]);
    Payment::factory()->paid()->create(['booking_id' => $returned->id]);
    $otherCompanys = Booking::factory()->create();

    $page = Livewire::actingAs($company)
        ->test('pages::company.history')
        ->assertSee($requested->reference)
        ->assertSee($returned->reference)
        ->assertDontSee($otherCompanys->reference);

    $page->set('tab', 'returned')
        ->assertSee('45,210 km')
        ->assertSee('Late')
        ->assertDontSee($requested->reference);

    $page->set('tab', 'payments')
        ->assertSee($returned->reference)
        ->assertSee(number_format($returned->subtotal, 2))
        ->assertDontSee($requested->reference);

    $page->set('tab', 'booked')
        ->set('search', $requested->renter->name)
        ->assertSee($requested->reference)
        ->assertDontSee($returned->reference);

    expect(array_column(AppNavigation::sections($company)['company']['links'], 'route'))->toContain('company.history');
});

test('the company vehicles page counts listings and searches them', function () {
    $company = User::factory()->verifiedCompany()->create();
    Vehicle::factory()->for($company, 'company')->create(['brand' => 'Toyota', 'model' => 'Vios', 'plate_number' => 'ABC 1234']);
    Vehicle::factory()->for($company, 'company')->create(['brand' => 'Mitsubishi', 'model' => 'Mirage']);
    Vehicle::factory()->for($company, 'company')->unlisted()->create(['brand' => 'Ford', 'model' => 'Raptor']);

    Livewire::actingAs($company)
        ->test('pages::company.vehicles.index')
        ->assertSet('counts', fn (array $counts) => $counts === ['total' => 3, 'listed' => 2, 'unlisted' => 1, 'draft' => 0])
        ->assertSee('Showing 3 of 3 vehicles')
        ->set('search', 'abc 1234')
        ->assertSee('Showing 1 of 3 vehicles')
        ->assertSee('Toyota Vios')
        ->assertDontSee('Mitsubishi Mirage')
        ->set('search', '')
        ->set('status', 'unlisted')
        ->assertSee('Ford Raptor')
        ->assertDontSee('Toyota Vios');
});

test('renters can search vehicles from a bar that is always on show, including by rental company', function () {
    $company = User::factory()->verifiedCompany()->create(['company_name' => 'EZ Car Rental']);
    Vehicle::factory()->for($company, 'company')->create(['brand' => 'Toyota', 'model' => 'Hiace']);
    Vehicle::factory()->create(['brand' => 'Honda', 'model' => 'Civic']);

    $this->get(route('vehicles.index'))->assertOk()->assertSee('data-test="vehicle-search"', false);

    Livewire::test('pages::marketing.browse')
        ->set('search', 'EZ Car')
        ->assertSee('Toyota Hiace')
        ->assertDontSee('Honda Civic');
});

test('everyone can see all their notifications on one page and mark them read', function () {
    $booking = Booking::factory()->create();
    $company = $booking->company;

    foreach (range(1, 25) as $ignored) {
        $company->notify(new BookingRequested($booking));
    }

    $this->actingAs($company)->get(route('notifications.index'))->assertOk()->assertSee('Unread (25)');

    Livewire::actingAs($company)
        ->test('notifications.bell')
        ->assertSee('See all notifications');

    $page = Livewire::actingAs($company)
        ->test('pages::notifications.index')
        ->assertSee('All (25)')
        ->assertSee('New booking request');

    expect($page->get('notifications')->count())->toBe(20)
        ->and($page->get('notifications')->total())->toBe(25);

    $page->call('markAllAsRead')->assertSee('Unread (0)');

    expect($company->unreadNotifications()->count())->toBe(0);

    $page->call('open', $company->notifications()->first()->id)
        ->assertRedirect(route('company.bookings.show', $booking));
});

test('the notifications page needs a signed-in user', function () {
    $this->get(route('notifications.index'))->assertRedirect(route('login'));
});

test('payments, history, and vehicles show as cards on phones instead of a wide table', function () {
    $company = User::factory()->verifiedCompany()->create();
    $vehicle = Vehicle::factory()->for($company, 'company')->create();
    $booking = Booking::factory()->forVehicle($vehicle)->confirmed()->create();
    Payment::factory()->paid()->create(['booking_id' => $booking->id]);

    Livewire::actingAs($booking->renter)
        ->test('pages::renter.payments')
        ->assertSeeHtml('data-test="payment-card"')
        ->assertSeeHtml('space-y-3 sm:hidden');

    $history = Livewire::actingAs($company)->test('pages::company.history')->assertSeeHtml('data-test="booked-card"');
    $history->set('tab', 'payments')->assertSeeHtml('data-test="company-payment-card"');

    Livewire::actingAs($company)
        ->test('pages::company.vehicles.index')
        ->assertSeeHtml('data-test="vehicle-card"');
});

test('stat cards size their number to the card, so long amounts fit on a phone', function () {
    $this->blade('<x-dashboard.stat label="Total paid" value="₱124,265.00" />')
        ->assertSee('@container', false)
        ->assertSee('text-lg @min-[8rem]:text-xl', false)
        ->assertSee('₱124,265.00');
});
