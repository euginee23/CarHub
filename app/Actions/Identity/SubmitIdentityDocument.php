<?php

namespace App\Actions\Identity;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Models\User;
use App\Models\VerificationDocument;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

class SubmitIdentityDocument
{
    /**
     * Store one of the renter's government IDs, or their selfie holding one, for
     * review. A renter keeps at most two IDs on file, each of a different type, and
     * one selfie; rejected ones can be replaced. Card IDs need a photo of the back
     * too (DocumentType::needsBackPhoto); a passport is its photo page only.
     *
     * @throws ValidationException
     */
    public function handle(User $user, DocumentType $type, UploadedFile $file, ?UploadedFile $back = null): VerificationDocument
    {
        if (! $user->isRenter()) {
            throw ValidationException::withMessages(['type' => __('Only renter accounts verify their identity to book.')]);
        }

        $active = $user->identityDocuments()->whereIn('status', [DocumentStatus::Pending, DocumentStatus::Approved]);

        if ($type === DocumentType::Selfie) {
            if ((clone $active)->where('type', DocumentType::Selfie)->exists()) {
                throw ValidationException::withMessages(['type' => __('You already have a selfie on file.')]);
            }
        } else {
            if (! in_array($type, DocumentType::governmentIds(), true)) {
                throw ValidationException::withMessages(['type' => __('Choose a government-issued ID.')]);
            }

            if ((clone $active)->where('type', $type)->exists()) {
                throw ValidationException::withMessages(['type' => __('You already have a :type on file. Your two IDs must be different kinds.', ['type' => $type->label()])]);
            }

            if ((clone $active)->whereIn('type', DocumentType::governmentIds())->count() >= User::REQUIRED_IDENTITY_DOCUMENTS) {
                throw ValidationException::withMessages(['type' => __('You already have two IDs on file.')]);
            }
        }

        if ($type->needsBackPhoto() && $back === null) {
            throw ValidationException::withMessages(['backFile' => __('Add a photo of the back of your :type.', ['type' => $type->label()])]);
        }

        $back = $type->needsBackPhoto() ? $back : null;

        return $user->identityDocuments()->create([
            'user_id' => $user->id,
            'type' => $type,
            'path' => $file->store('identity/'.$user->id, VerificationDocument::DISK),
            'original_name' => $file->getClientOriginalName(),
            'back_path' => $back?->store('identity/'.$user->id, VerificationDocument::DISK) ?: null,
            'back_original_name' => $back?->getClientOriginalName(),
        ]);
    }
}
