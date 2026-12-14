<?php

use App\Actions\Payments\ReleasePayout;
use App\Enums\BookingStatus;
use App\Enums\TransferMethod;
use App\Models\ActivityLog;
use App\Models\Booking;
use App\Models\User;
use App\Models\Vehicle;
use App\Notifications\PayoutUpdated;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00'));

    $this->admin = User::factory()->admin()->create();
    $this->company = User::factory()->verifiedCompany()->withoutPayoutAccount()->create(['company_name' => 'Cebu Wheels']);
    $this->booking = Booking::factory()
        ->for(Vehicle::factory()->for($this->company, 'company'))
        ->status(BookingStatus::Ongoing)
        ->between('2026-12-10 09:00', '2026-12-12 09:00')
        ->create(['subtotal' => 4000, 'service_fee' => 600, 'total' => 4600, 'picked_up_at' => now()->subHour(), 'renter_confirmed_pickup_at' => now()]);
});

test('a payout cannot be released until the rental company adds a payout account', function () {
    expect(fn () => app(ReleasePayout::class)->handle($this->booking, $this->admin, 'GC-1'))
        ->toThrow(ValidationException::class, 'Cebu Wheels has not added a payout account yet');

    Livewire::actingAs($this->admin)
        ->test('pages::admin.payouts')
        ->call('startRelease', $this->booking->id)
        ->assertSee('No payout account yet')
        ->assertSee('Cebu Wheels has not added a payout account yet. Ask them to add one on their Payouts page');

    expect($this->booking->fresh()->payout_released_at)->toBeNull();
});

test('a rental company without a payout account is asked to add one', function () {
    Livewire::actingAs($this->company)
        ->test('pages::company.dashboard')
        ->assertSee('data-test="payout-account-missing"', escape: false);

    Livewire::actingAs($this->company)
        ->test('pages::company.payouts')
        ->assertSet('editingAccount', true)
        ->assertSee('Payouts cannot be released until you do.');
});

test('a rental company adds its payout account, and payouts are sent there', function () {
    $this->actingAs($this->company)->get(route('company.payouts'))->assertSuccessful();

    Livewire::actingAs($this->company)
        ->test('pages::company.payouts')
        ->set('account.method', 'bank')
        ->set('account.account_number', '0012 3456 7890')
        ->set('account.account_name', 'Cebu Wheels Inc.')
        ->call('saveAccount')
        ->assertHasErrors(['account.bank_name' => 'required'])
        ->set('account.bank_name', 'BDO')
        ->call('saveAccount')
        ->assertHasNoErrors()
        ->assertSet('editingAccount', false)
        ->assertSee('BDO account 001234567890 (Cebu Wheels Inc.)');

    $account = $this->company->fresh()->payoutAccount();

    expect($account?->method)->toBe(TransferMethod::Bank)
        ->and($account?->accountNumber)->toBe('001234567890')
        ->and(ActivityLog::where('action', 'company.payout_account_set')->exists())->toBeTrue();

    app(ReleasePayout::class)->handle($this->booking->fresh(), $this->admin, 'BDO-99812');

    Notification::assertSentTo($this->company, PayoutUpdated::class, fn (PayoutUpdated $notification) => str_contains($notification->toArray($this->company)['body'], 'BDO account 001234567890'));

    Livewire::actingAs($this->company->fresh())
        ->test('pages::company.payouts')
        ->assertSee('data-test="payout-sent-details"', escape: false)
        ->assertSee('Ref. BDO-99812')
        ->assertSee('₱4,000');
});

test('GCash and Maya payouts need a Philippine mobile number', function (string $number, bool $valid) {
    $component = Livewire::actingAs($this->company)
        ->test('pages::company.payouts')
        ->set('account.method', 'maya')
        ->set('account.account_number', $number)
        ->set('account.account_name', 'Cebu Wheels Inc.')
        ->call('saveAccount');

    $valid ? $component->assertHasNoErrors() : $component->assertHasErrors(['account.account_number' => 'regex']);
})->with([
    '09 number' => ['0917 123 4567', true],
    '+63 number' => ['+639171234567', true],
    'too short' => ['0917123', false],
    'landline' => ['(032) 234-5678', false],
]);

test('only verified rental companies can open the payouts page', function () {
    $this->actingAs(User::factory()->company()->create())->get(route('company.payouts'))->assertForbidden();
    $this->actingAs(User::factory()->create())->get(route('company.payouts'))->assertRedirect(route('dashboard'));
});
