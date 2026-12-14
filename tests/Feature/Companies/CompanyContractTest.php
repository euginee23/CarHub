<?php

use App\Actions\Bookings\SignRentalContract;
use App\Actions\Companies\UploadCompanyContract;
use App\Enums\BookingStatus;
use App\Models\ActivityLog;
use App\Models\Booking;
use App\Models\CompanyContract;
use App\Models\TermsVersion;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
    Storage::fake('local');
    $this->travelTo(CarbonImmutable::parse('2026-12-14 08:00'));

    $this->company = User::factory()->verifiedCompany()->create(['company_name' => 'Cebu Wheels']);
    $this->renter = User::factory()->withVerifiedIdentity()->create(['name' => 'Ana Reyes']);
    $this->terms = TermsVersion::factory()->create();
});

/**
 * An approved booking with this company, its terms accepted, ready to sign.
 */
function bookingReadyToSign(User $company, User $renter, TermsVersion $terms): Booking
{
    return Booking::factory()
        ->approved()
        ->for(Vehicle::factory()->for($company, 'company'))
        ->for($renter, 'renter')
        ->create(['terms_version_id' => $terms->id, 'terms_accepted_at' => now()]);
}

test('a rental company uploads its own contract as a PDF', function () {
    Livewire::actingAs($this->company)
        ->test('pages::company.contract')
        ->assertSee('data-test="no-contract"', escape: false)
        ->set('contractFile', UploadedFile::fake()->create('Cebu Wheels agreement.pdf', 300, 'application/pdf'))
        ->call('saveContract')
        ->assertHasNoErrors()
        ->assertSee('data-test="current-contract"', escape: false)
        ->assertSee('Cebu Wheels agreement.pdf');

    $contract = $this->company->fresh()->currentContract;

    expect($contract)->not->toBeNull()
        ->and($contract->mime_type)->toBe('application/pdf')
        ->and(ActivityLog::where('action', 'company.contract_uploaded')->exists())->toBeTrue();

    Storage::disk('local')->assertExists($contract->path);

    $this->actingAs($this->company)
        ->get(route('company-contracts.show', $contract))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');
});

test('only PDFs and photos of a sensible size are accepted', function (UploadedFile $file, string $rule) {
    Livewire::actingAs($this->company)
        ->test('pages::company.contract')
        ->set('contractFile', $file)
        ->assertHasErrors(['contractFile' => $rule]);

    expect(CompanyContract::count())->toBe(0);
})->with([
    'a Word document' => [fn () => UploadedFile::fake()->create('agreement.docx', 100, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'), 'mimes'],
    'too large' => [fn () => UploadedFile::fake()->create('agreement.pdf', CompanyContract::MAX_UPLOAD_KILOBYTES + 1, 'application/pdf'), 'max'],
]);

test('replacing or removing the contract keeps the old file for renters who agreed to it', function () {
    $first = app(UploadCompanyContract::class)->handle($this->company, UploadedFile::fake()->create('v1.pdf', 100, 'application/pdf'));

    Livewire::actingAs($this->company)
        ->test('pages::company.contract')
        ->call('$set', 'replacing', true)
        ->set('contractFile', UploadedFile::fake()->image('v2.jpg'))
        ->call('saveContract')
        ->assertHasNoErrors()
        ->assertSee('v2.jpg')
        ->call('removeContract')
        ->assertSee('data-test="no-contract"', escape: false);

    expect($this->company->fresh()->currentContract)->toBeNull()
        ->and($first->fresh()->retired_at)->not->toBeNull()
        ->and(CompanyContract::count())->toBe(2);

    Storage::disk('local')->assertExists($first->path);
});

test('renters who booked with the company can open its contract, others cannot', function () {
    $contract = CompanyContract::factory()->for($this->company, 'company')->create();
    Storage::disk('local')->put($contract->path, '%PDF-1.4 test');

    bookingReadyToSign($this->company, $this->renter, $this->terms);

    $this->actingAs($this->renter)->get(route('company-contracts.show', $contract))->assertOk();
    $this->actingAs(User::factory()->admin()->create())->get(route('company-contracts.show', $contract))->assertOk();
    $this->actingAs(User::factory()->withVerifiedIdentity()->create())->get(route('company-contracts.show', $contract))->assertForbidden();
    $this->actingAs(User::factory()->verifiedCompany()->create())->get(route('company-contracts.show', $contract))->assertForbidden();
});

test('renters must agree to the company\'s own contract to sign, and the signed contract records it', function () {
    $companyContract = app(UploadCompanyContract::class)->handle($this->company, UploadedFile::fake()->create('Cebu Wheels agreement.pdf', 100, 'application/pdf'));
    $booking = bookingReadyToSign($this->company, $this->renter, $this->terms);

    $checkout = Livewire::actingAs($this->renter)
        ->test('pages::trips.checkout', ['booking' => $booking])
        ->assertSee('data-test="company-contract"', escape: false)
        ->assertSee(route('company-contracts.show', $companyContract), escape: false)
        ->set('signature', 'Ana Reyes')
        ->set('signatureDrawing', UploadedFile::fake()->image('signature.png', 600, 200))
        ->set('agreeToContract', true)
        ->call('signContract')
        ->assertHasErrors('agreeToCompanyContract');

    expect($booking->fresh()->status)->toBe(BookingStatus::Approved);

    $checkout->set('signatureDrawing', UploadedFile::fake()->image('signature.png', 600, 200))
        ->set('agreeToCompanyContract', true)
        ->call('signContract')
        ->assertHasNoErrors();

    $booking = $booking->fresh();

    expect($booking->status)->toBe(BookingStatus::AwaitingPayment)
        ->and($booking->contract->snapshot['company_contract']['id'] ?? null)->toBe($companyContract->id);

    $this->actingAs($this->renter)
        ->get(route('bookings.contract', $booking))
        ->assertSee('The renter read and agreed to Cebu Wheels’s own contract, “Cebu Wheels agreement.pdf”', escape: false);
});

test('a renter cannot sign against a contract the company has since replaced', function () {
    $old = app(UploadCompanyContract::class)->handle($this->company, UploadedFile::fake()->create('v1.pdf', 100, 'application/pdf'));
    $booking = bookingReadyToSign($this->company, $this->renter, $this->terms);
    app(UploadCompanyContract::class)->handle($this->company, UploadedFile::fake()->create('v2.pdf', 100, 'application/pdf'));

    expect(fn () => app(SignRentalContract::class)->handle($booking, $this->renter, 'Ana Reyes', UploadedFile::fake()->image('signature.png', 600, 200), null, $old->id))
        ->toThrow(ValidationException::class, 'Cebu Wheels just updated its contract.');
});

test('companies without their own contract are signed against CarHub\'s terms only', function () {
    $booking = bookingReadyToSign($this->company, $this->renter, $this->terms);

    Livewire::actingAs($this->renter)
        ->test('pages::trips.checkout', ['booking' => $booking])
        ->assertDontSee('data-test="company-contract"', escape: false)
        ->set('signature', 'Ana Reyes')
        ->set('signatureDrawing', UploadedFile::fake()->image('signature.png', 600, 200))
        ->set('agreeToContract', true)
        ->call('signContract')
        ->assertHasNoErrors();

    expect($booking->fresh()->contract->snapshot['company_contract'])->toBeNull();
});
