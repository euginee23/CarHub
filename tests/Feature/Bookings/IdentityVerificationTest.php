<?php

use App\Actions\Identity\SubmitIdentityDocument;
use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\IdentityStatus;
use App\Models\Booking;
use App\Models\User;
use App\Models\VerificationDocument;
use App\Notifications\IdentityDocumentReviewed;
use App\Notifications\IdentityVerified;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake(VerificationDocument::DISK);
    Notification::fake();
});

/**
 * Upload one ID through the renter's ID component.
 */
function uploadId(User $user, DocumentType $type): Testable
{
    $form = Livewire::actingAs($user)
        ->test('identity.id-documents')
        ->set('type', $type->value)
        ->set('file', UploadedFile::fake()->image($type->value.'.jpg'));

    if ($type->needsBackPhoto()) {
        $form->set('backFile', UploadedFile::fake()->image($type->value.'-back.jpg'));
    }

    return $form->call('submitForReview');
}

/**
 * Store an ID on file for the user without going through the form.
 */
function idOnFile(User $user, DocumentType $type, DocumentStatus $status = DocumentStatus::Pending): VerificationDocument
{
    return VerificationDocument::factory()->create([
        'documentable_type' => $user->getMorphClass(),
        'documentable_id' => $user->id,
        'user_id' => $user->id,
        'type' => $type,
        'status' => $status,
    ]);
}

test('the ID verification settings page is displayed', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('identity.edit'))
        ->assertOk()
        ->assertSee('Scan two valid government IDs and take a selfie to start renting')
        ->assertSee('ID 1 of 2');
});

test('renters without two approved IDs are kept on their ID verification', function (string $route) {
    $renter = User::factory()->create();
    idOnFile($renter, DocumentType::Passport, DocumentStatus::Approved);
    idOnFile($renter, DocumentType::NationalId);

    $this->actingAs($renter)
        ->get(route($route))
        ->assertRedirect(route('identity.edit'));
})->with(['renter.dashboard', 'trips.index']);

test('renters with two approved IDs can use the renting area', function () {
    $this->actingAs(User::factory()->withVerifiedIdentity()->create())
        ->get(route('renter.dashboard'))
        ->assertOk();
});

test('renters waiting on review are told so', function () {
    $renter = User::factory()->create();
    idOnFile($renter, DocumentType::Passport);
    idOnFile($renter, DocumentType::NationalId);
    idOnFile($renter, DocumentType::Selfie);

    $this->actingAs($renter)
        ->get(route('identity.edit'))
        ->assertOk()
        ->assertSee('Waiting for an administrator to review your IDs')
        ->assertDontSee('data-test="upload-id"', escape: false);
});

test('a verified renter is offered the way to their dashboard', function () {
    $this->actingAs(User::factory()->withVerifiedIdentity()->create())
        ->get(route('identity.edit'))
        ->assertOk()
        ->assertSee('Your identity is verified')
        ->assertSee('Go to your dashboard');
});

test('the identity status follows the renter\'s IDs', function (array $documents, IdentityStatus $expected) {
    $renter = User::factory()->create();

    foreach ($documents as [$type, $status]) {
        idOnFile($renter, $type, $status);
    }

    expect($renter->identityStatus())->toBe($expected)
        ->and(User::withIdentityStatus($expected)->pluck('id')->all())->toBe([$renter->id]);
})->with([
    'no IDs' => [[], IdentityStatus::NotUploaded],
    'one ID' => [[[DocumentType::Passport, DocumentStatus::Pending]], IdentityStatus::NotUploaded],
    'one approved, one rejected' => [[[DocumentType::Passport, DocumentStatus::Approved], [DocumentType::Umid, DocumentStatus::Rejected]], IdentityStatus::NotUploaded],
    'two pending, no selfie yet' => [[[DocumentType::Passport, DocumentStatus::Pending], [DocumentType::Umid, DocumentStatus::Pending]], IdentityStatus::NotUploaded],
    'two pending and a selfie' => [[[DocumentType::Passport, DocumentStatus::Pending], [DocumentType::Umid, DocumentStatus::Pending], [DocumentType::Selfie, DocumentStatus::Pending]], IdentityStatus::Pending],
    'two pending and a rejected selfie' => [[[DocumentType::Passport, DocumentStatus::Pending], [DocumentType::Umid, DocumentStatus::Pending], [DocumentType::Selfie, DocumentStatus::Rejected]], IdentityStatus::NotUploaded],
    'one approved, one pending, and a selfie' => [[[DocumentType::Passport, DocumentStatus::Approved], [DocumentType::Umid, DocumentStatus::Pending], [DocumentType::Selfie, DocumentStatus::Pending]], IdentityStatus::Pending],
    'one ID and a selfie' => [[[DocumentType::Passport, DocumentStatus::Pending], [DocumentType::Selfie, DocumentStatus::Pending]], IdentityStatus::NotUploaded],
    'two approved, verified before selfies' => [[[DocumentType::Passport, DocumentStatus::Approved], [DocumentType::Umid, DocumentStatus::Approved]], IdentityStatus::Approved],
    'two approved and a selfie' => [[[DocumentType::Passport, DocumentStatus::Approved], [DocumentType::Umid, DocumentStatus::Approved], [DocumentType::Selfie, DocumentStatus::Approved]], IdentityStatus::Approved],
]);

test('a renter can upload two different IDs for review', function () {
    $user = User::factory()->create();

    uploadId($user, DocumentType::DriversLicense)->assertHasNoErrors()->assertDispatched('identity-documents-updated');
    uploadId($user, DocumentType::Passport)->assertHasNoErrors();

    expect($user->identityDocuments()->pluck('type')->all())->toContain(DocumentType::DriversLicense, DocumentType::Passport)
        ->and($user->hasVerifiedIdentity())->toBeFalse();

    $user->identityDocuments->each(fn (VerificationDocument $document) => Storage::disk(VerificationDocument::DISK)->assertExists($document->path));
});

test('after the first ID the renter is told it arrived and asked for the second', function () {
    uploadId(User::factory()->create(), DocumentType::DriversLicense)
        ->assertHasNoErrors()
        ->assertSee(DocumentType::DriversLicense->label().' uploaded')
        ->assertSee('Now scan a second, different ID below.')
        ->assertSee('ID 2 of 2')
        ->assertSee('1 of 2 uploaded')
        ->assertSee('wire:key="id-upload-form-1"', escape: false);
});

test('the ID form sends to an action the browser can reach', function () {
    Livewire::actingAs(User::factory()->create())
        ->test('identity.id-documents')
        ->assertSee('wire:submit="submitForReview"', escape: false)
        ->assertDontSee('wire:submit="upload"', escape: false);
});

test('an attached photo is previewed before it is sent', function () {
    Livewire::actingAs(User::factory()->create())
        ->test('identity.id-documents')
        ->assertSee('data-test="id-photo-picker"', escape: false)
        ->assertDontSee('data-test="id-photo-ready"', escape: false)
        ->set('file', UploadedFile::fake()->image('license-front.jpg'))
        ->assertSee('data-test="id-photo-ready"', escape: false)
        ->assertDontSee('data-test="id-photo-picker"', escape: false)
        ->assertSee('license-front.jpg')
        ->assertSee('Ready to send')
        ->assertSee('alt="Preview of your ID"', escape: false);
});

test('a photo attached after pressing Upload ID too early is still shown', function () {
    Livewire::actingAs(User::factory()->create())
        ->test('identity.id-documents')
        ->call('submitForReview')
        ->assertHasErrors(['type', 'file'])
        ->set('file', UploadedFile::fake()->image('license-front.jpg'))
        ->assertHasNoErrors('file')
        ->assertHasErrors('type')
        ->assertSee('data-test="id-photo-ready"', escape: false);
});

test('an unsupported file is refused as soon as it is attached', function () {
    Livewire::actingAs(User::factory()->create())
        ->test('identity.id-documents')
        ->set('file', UploadedFile::fake()->create('license.heic', 300, 'image/heic'))
        ->assertHasErrors(['file' => 'mimes'])
        ->assertDontSee('data-test="id-photo-ready"', escape: false);
});

test('an attached PDF is shown without an image preview', function () {
    Livewire::actingAs(User::factory()->create())
        ->test('identity.id-documents')
        ->set('file', UploadedFile::fake()->create('passport-scan.pdf', 300, 'application/pdf'))
        ->assertSee('passport-scan.pdf')
        ->assertDontSee('alt="Preview of your ID"', escape: false);
});

test('IDs over 5 MB are refused', function () {
    Livewire::actingAs(User::factory()->create())
        ->test('identity.id-documents')
        ->set('type', DocumentType::Passport->value)
        ->set('file', UploadedFile::fake()->image('passport.jpg')->size(VerificationDocument::MAX_UPLOAD_KILOBYTES + 1))
        ->call('submitForReview')
        ->assertHasErrors(['file' => 'max']);
});

test('a photo that never reached the server is explained in plain words', function () {
    Livewire::actingAs(User::factory()->create())
        ->test('identity.id-documents')
        ->call('_uploadErrored', 'file', null, false)
        ->assertHasErrors('file')
        ->assertSee('Your photo did not finish uploading. Check your internet connection and choose the file again.')
        ->assertDontSee('The file failed to upload.');
});

test('validation errors from the temporary upload are kept', function () {
    $errors = json_encode(['errors' => ['files.0' => ['The files.0 field must not be greater than 12288 kilobytes.']]]);

    Livewire::actingAs(User::factory()->create())
        ->test('identity.id-documents')
        ->call('_uploadErrored', 'file', $errors, false)
        ->assertHasErrors('file')
        ->assertSee('The file field must not be greater than 12288 kilobytes.');
});

test('both IDs must be different kinds', function () {
    $user = User::factory()->create();
    idOnFile($user, DocumentType::Passport);

    uploadId($user, DocumentType::Passport)->assertHasErrors('type');

    expect($user->identityDocuments()->count())->toBe(1);
});

test('no more than two IDs can be on file at once', function () {
    $user = User::factory()->create();
    idOnFile($user, DocumentType::Passport);
    idOnFile($user, DocumentType::Umid, DocumentStatus::Approved);

    expect(fn () => app(SubmitIdentityDocument::class)->handle($user, DocumentType::NationalId, UploadedFile::fake()->image('third.jpg')))
        ->toThrow(ValidationException::class, 'You already have two IDs on file.');

    uploadId($user, DocumentType::NationalId)->assertHasNoErrors();

    expect($user->identityDocuments()->where('type', DocumentType::NationalId)->exists())->toBeFalse()
        ->and($user->identityDocuments()->where('type', DocumentType::Selfie)->exists())->toBeTrue();
});

test('a rejected ID can be replaced', function () {
    $user = User::factory()->create();
    idOnFile($user, DocumentType::Passport, DocumentStatus::Rejected);
    idOnFile($user, DocumentType::Umid, DocumentStatus::Approved);

    uploadId($user, DocumentType::Passport)->assertHasNoErrors();

    expect($user->identityDocuments()->where('status', DocumentStatus::Pending)->count())->toBe(1);
});

test('vehicle papers do not count as an ID', function () {
    uploadId(User::factory()->create(), DocumentType::VehicleRegistration)->assertHasErrors('type');
});

test('a pending ID can be withdrawn', function () {
    $user = User::factory()->create();
    $document = idOnFile($user, DocumentType::Passport);

    Livewire::actingAs($user)->test('identity.id-documents')->call('remove', $document->id);

    expect($document->fresh())->toBeNull();
});

test('identity is verified only with two approved IDs of different types', function () {
    $user = User::factory()->create();
    idOnFile($user, DocumentType::Passport, DocumentStatus::Approved);

    expect($user->hasVerifiedIdentity())->toBeFalse();

    idOnFile($user, DocumentType::Umid);

    expect($user->hasVerifiedIdentity())->toBeFalse();

    $user->identityDocuments()->update(['status' => DocumentStatus::Approved]);

    expect($user->hasVerifiedIdentity())->toBeTrue();
});

test('administrators approve a renter\'s two IDs and selfie with one button', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();
    $passport = idOnFile($user, DocumentType::Passport);
    $umid = idOnFile($user, DocumentType::Umid);
    $selfie = idOnFile($user, DocumentType::Selfie);

    Livewire::actingAs($admin)
        ->test('pages::admin.id-reviews')
        ->assertSee($user->name)
        ->assertSeeHtml('data-test="approve-renter"')
        ->call('approve', $user->id)
        ->assertHasNoErrors();

    foreach ([$passport, $umid, $selfie] as $document) {
        expect($document->fresh()->status)->toBe(DocumentStatus::Approved)
            ->and($document->fresh()->reviewed_by)->toBe($admin->id);
    }

    expect($user->hasVerifiedIdentity())->toBeTrue();

    Notification::assertSentToTimes($user, IdentityVerified::class, 1);
    Notification::assertNotSentTo($user, IdentityDocumentReviewed::class);
});

test('a renter is not approved until both IDs and the selfie are on file', function (array $types, string $message) {
    $user = User::factory()->create();

    foreach ($types as $type) {
        idOnFile($user, $type);
    }

    Livewire::actingAs(User::factory()->admin()->create())
        ->test('pages::admin.id-reviews')
        ->assertSee($message)
        ->call('approve', $user->id);

    expect($user->identityDocuments()->where('status', DocumentStatus::Approved)->count())->toBe(0);

    Notification::assertNotSentTo($user, IdentityVerified::class);
})->with([
    'one ID and a selfie' => [[DocumentType::Passport, DocumentType::Selfie], 'Waiting for a second ID'],
    'two IDs, no selfie' => [[DocumentType::Passport, DocumentType::Umid], 'Waiting for the selfie'],
]);

test('rejecting one ID asks the renter for another valid ID and keeps the rest waiting', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();
    $kept = idOnFile($user, DocumentType::Passport);
    $rejected = idOnFile($user, DocumentType::Umid);
    idOnFile($user, DocumentType::Selfie);

    Livewire::actingAs($admin)
        ->test('pages::admin.id-reviews')
        ->call('startRejecting', $rejected->id)
        ->set('rejectionReason', 'The photo is too blurry to read.')
        ->call('reject')
        ->assertHasNoErrors();

    expect($rejected->fresh()->status)->toBe(DocumentStatus::Rejected)
        ->and($rejected->fresh()->rejection_reason)->toBe('The photo is too blurry to read.')
        ->and($kept->fresh()->status)->toBe(DocumentStatus::Pending);

    Notification::assertSentTo($user, IdentityDocumentReviewed::class, function (IdentityDocumentReviewed $notification) use ($user) {
        return str_contains($notification->toArray($user)['body'], 'Please upload another valid government ID to replace it.');
    });

    $this->actingAs($user)->get(route('identity.edit'))->assertSee('Please upload another valid ID below.');
});

test('after two IDs the renter is asked for a selfie taken with the camera', function () {
    $user = User::factory()->create();
    idOnFile($user, DocumentType::Passport);
    idOnFile($user, DocumentType::Umid);

    Livewire::actingAs($user)
        ->test('identity.id-documents')
        ->assertSee('Selfie with your ID')
        ->assertSee('Take a selfie with your ID')
        ->assertSeeHtml('capture="user"')
        ->set('file', UploadedFile::fake()->image('selfie.jpg'))
        ->call('submitForReview')
        ->assertHasNoErrors();

    expect($user->identityDocuments()->where('type', DocumentType::Selfie)->where('status', DocumentStatus::Pending)->exists())->toBeTrue()
        ->and($user->identityStatus())->toBe(IdentityStatus::Pending);
});

test('IDs can be scanned with the camera or chosen as a photo', function () {
    Livewire::actingAs(User::factory()->create())
        ->test('identity.id-documents')
        ->assertSee('Scan the front')
        ->assertSeeHtml('data-test="camera-open"')
        ->assertSee('No camera? Choose a photo instead');
});

test('a selfie must be a photo', function () {
    $user = User::factory()->create();
    idOnFile($user, DocumentType::Passport);
    idOnFile($user, DocumentType::Umid);

    Livewire::actingAs($user)
        ->test('identity.id-documents')
        ->set('file', UploadedFile::fake()->create('selfie.pdf', 100, 'application/pdf'))
        ->call('submitForReview')
        ->assertHasErrors('file');
});

test('a selfie does not count as one of the two IDs', function () {
    $user = User::factory()->create();
    idOnFile($user, DocumentType::Passport, DocumentStatus::Approved);
    idOnFile($user, DocumentType::Selfie, DocumentStatus::Approved);

    expect($user->hasVerifiedIdentity())->toBeFalse();
});

test('rental company application documents are not in the renter ID queue', function () {
    VerificationDocument::factory()->create(); // Attached to a rental company application.

    $component = Livewire::actingAs(User::factory()->admin()->create())->test('pages::admin.id-reviews');

    expect($component->instance()->renters)->toHaveCount(0);
});

test('only administrators can open the ID review queue', function () {
    $this->actingAs(User::factory()->create())->get(route('admin.id-reviews'))->assertForbidden();
});

test('a rental company can open the approved IDs of renters who booked with it, but not their selfie', function () {
    $booking = Booking::factory()->create();
    $renter = $booking->renter;
    $selfie = idOnFile($renter, DocumentType::Selfie, DocumentStatus::Approved);

    $renter->identityDocuments()->get()->each(fn (VerificationDocument $document) => Storage::disk(VerificationDocument::DISK)->put($document->path, 'image'));

    $governmentId = $renter->identityDocuments()->where('type', DocumentType::DriversLicense)->first();

    $this->actingAs($booking->company)->get(route('documents.show', $governmentId))->assertOk();
    $this->actingAs($booking->company)->get(route('documents.show', $selfie))->assertForbidden();
    $this->actingAs(User::factory()->verifiedCompany()->create())->get(route('documents.show', $governmentId))->assertForbidden();
    $this->actingAs(User::factory()->admin()->create())->get(route('documents.show', $selfie))->assertOk();
});

test('the rental company and administrators see the renter\'s two IDs on the booking', function () {
    $booking = Booking::factory()->create();

    $this->actingAs($booking->company)
        ->get(route('company.bookings.show', $booking))
        ->assertOk()
        ->assertSee('data-test="renter-ids"', escape: false)
        ->assertSee([DocumentType::DriversLicense->label(), DocumentType::Passport->label()]);

    $this->actingAs(User::factory()->admin()->create())
        ->get(route('admin.bookings.show', $booking))
        ->assertOk()
        ->assertSee('data-test="renter-ids"', escape: false)
        ->assertSee(DocumentType::Passport->label());
});

test('a card ID needs a photo of the back as well as the front', function () {
    Storage::fake(VerificationDocument::DISK);
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test('identity.id-documents')
        ->set('type', DocumentType::DriversLicense->value)
        ->assertSeeHtml('data-test="id-photo-side"')
        ->assertSeeHtml('data-test="id-back-side"')
        ->assertSee('Scan the back')
        ->set('file', UploadedFile::fake()->image('front.jpg'))
        ->call('submitForReview')
        ->assertHasErrors(['backFile' => 'required']);

    expect($user->identityDocuments()->count())->toBe(0);

    expect(fn () => app(SubmitIdentityDocument::class)->handle($user, DocumentType::Umid, UploadedFile::fake()->image('front.jpg')))
        ->toThrow(ValidationException::class, 'Add a photo of the back of your UMID.');
});

test('the front and back of a card ID are stored together', function () {
    Storage::fake(VerificationDocument::DISK);
    $user = User::factory()->create();

    uploadId($user, DocumentType::DriversLicense)->assertHasNoErrors();

    $document = $user->identityDocuments()->sole();

    expect($document->path)->not->toBeNull()
        ->and($document->back_path)->not->toBeNull()
        ->and($document->back_path)->not->toBe($document->path)
        ->and($document->back_original_name)->toBe(DocumentType::DriversLicense->value.'-back.jpg')
        ->and($document->hasBack())->toBeTrue();

    Storage::disk(VerificationDocument::DISK)->assertExists([$document->path, $document->back_path]);
});

test('a passport needs only its photo page', function () {
    Storage::fake(VerificationDocument::DISK);
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test('identity.id-documents')
        ->set('type', DocumentType::Passport->value)
        ->assertSee('Scan the photo page')
        ->assertDontSeeHtml('data-test="id-back-side"')
        ->set('file', UploadedFile::fake()->image('passport.jpg'))
        ->set('backFile', UploadedFile::fake()->image('stray.jpg'))
        ->call('submitForReview')
        ->assertHasNoErrors();

    $passport = $user->identityDocuments()->sole();

    expect($passport->type)->toBe(DocumentType::Passport)
        ->and($passport->back_path)->toBeNull()
        ->and($passport->hasBack())->toBeFalse();
});

test('switching from a card ID to a passport drops the back photo', function () {
    Livewire::actingAs(User::factory()->create())
        ->test('identity.id-documents')
        ->set('type', DocumentType::NationalId->value)
        ->set('backFile', UploadedFile::fake()->image('back.jpg'))
        ->set('type', DocumentType::Passport->value)
        ->assertSet('backFile', null);
});

test('the back of the ID must be a photo or PDF', function () {
    Livewire::actingAs(User::factory()->create())
        ->test('identity.id-documents')
        ->set('type', DocumentType::NationalId->value)
        ->set('backFile', UploadedFile::fake()->create('back.docx', 100, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'))
        ->assertHasErrors(['backFile' => 'mimes']);
});

test('the back of an ID is shown only to those who may see the front', function () {
    $booking = Booking::factory()->create();
    $renter = $booking->renter;
    $license = $renter->identityDocuments()->where('type', DocumentType::DriversLicense)->sole();
    $license->update(['back_path' => 'identity/'.$renter->id.'/back.jpg', 'back_original_name' => 'back.jpg']);
    Storage::disk(VerificationDocument::DISK)->put($license->back_path, 'image');

    $this->actingAs($renter)->get(route('documents.back', $license))->assertOk();
    $this->actingAs($booking->company)->get(route('documents.back', $license))->assertOk();
    $this->actingAs(User::factory()->admin()->create())->get(route('documents.back', $license))->assertOk();
    $this->actingAs(User::factory()->create())->get(route('documents.back', $license))->assertForbidden();

    $passport = $renter->identityDocuments()->where('type', DocumentType::Passport)->sole();
    $this->actingAs($renter)->get(route('documents.back', $passport))->assertNotFound();
});

test('withdrawing an ID deletes both photos', function () {
    Storage::fake(VerificationDocument::DISK);
    $user = User::factory()->create();

    uploadId($user, DocumentType::Umid);
    $document = $user->identityDocuments()->sole();

    Livewire::actingAs($user)->test('identity.id-documents')->call('remove', $document->id);

    expect($document->fresh())->toBeNull();
    Storage::disk(VerificationDocument::DISK)->assertMissing([$document->path, $document->back_path]);
});

test('administrators see the front and back of each ID, and note older IDs without a back', function () {
    $user = User::factory()->create();
    $license = idOnFile($user, DocumentType::DriversLicense);
    $license->update(['back_path' => 'identity/'.$user->id.'/back.jpg']);
    idOnFile($user, DocumentType::Umid);
    idOnFile($user, DocumentType::Selfie);

    Livewire::actingAs(User::factory()->admin()->create())
        ->test('pages::admin.id-reviews')
        ->assertSeeHtml('data-test="id-review-front"')
        ->assertSeeHtml('data-test="id-review-back"')
        ->assertSeeHtml('href="'.route('documents.back', $license).'"')
        ->assertSeeHtml('data-test="id-review-no-back"');
});

test('the rental company sees both sides of the renter\'s IDs', function () {
    $booking = Booking::factory()->create();
    $license = $booking->renter->identityDocuments()->where('type', DocumentType::DriversLicense)->sole();
    $license->update(['back_path' => 'identity/'.$booking->renter_id.'/back.jpg']);

    $this->actingAs($booking->company)
        ->get(route('company.bookings.show', $booking))
        ->assertOk()
        ->assertSee(route('documents.back', $license), escape: false)
        ->assertSee('Front and back');
});

test('the ID form keeps its "uploaded" notice when the page refreshes after an upload', function () {
    $page = Livewire::actingAs(User::factory()->create())->test('pages::settings.identity');

    $children = fn (): array => $page->snapshot['memo']['children'];
    $before = $children()['renter-id-documents'] ?? null;

    $page->call('refreshSetup');

    expect($before)->not->toBeNull()
        ->and($children()['renter-id-documents'] ?? null)->toBe($before)
        ->and($children())->toHaveKey('renter-profile-setup');
});
