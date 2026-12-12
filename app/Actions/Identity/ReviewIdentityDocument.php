<?php

namespace App\Actions\Identity;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Models\User;
use App\Models\VerificationDocument;
use App\Notifications\IdentityDocumentReviewed;
use App\Notifications\IdentityVerified;
use App\Support\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

class ReviewIdentityDocument
{
    /**
     * Approve a renter's identity in one step: both government IDs and the selfie
     * holding one of them, together. Nothing is approved until all of them are on
     * file, so a renter is never left half-approved.
     *
     * @throws ValidationException
     */
    public function approveRenter(User $renter, User $reviewer): void
    {
        $onFile = $renter->identityDocuments()->whereIn('status', [DocumentStatus::Pending, DocumentStatus::Approved])->get();
        $governmentIds = $onFile->filter(fn (VerificationDocument $document) => in_array($document->type, DocumentType::governmentIds(), true));
        $pending = $onFile->where('status', DocumentStatus::Pending);

        if ($governmentIds->unique(fn (VerificationDocument $document) => $document->type->value)->count() < User::REQUIRED_IDENTITY_DOCUMENTS) {
            throw ValidationException::withMessages(['approve' => __(':name has not uploaded two different IDs yet.', ['name' => $renter->name])]);
        }

        if (! $onFile->contains(fn (VerificationDocument $document) => $document->type === DocumentType::Selfie)) {
            throw ValidationException::withMessages(['approve' => __(':name has not taken a selfie holding their ID yet.', ['name' => $renter->name])]);
        }

        if ($pending->isEmpty()) {
            throw ValidationException::withMessages(['approve' => __('Nothing from :name is waiting for review.', ['name' => $renter->name])]);
        }

        DB::transaction(function () use ($pending, $reviewer): void {
            $pending->each(fn (VerificationDocument $document) => $document->forceFill([
                'status' => DocumentStatus::Approved,
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => now(),
                'rejection_reason' => null,
            ])->save());
        });

        ActivityLogger::record(
            'identity_document.approved',
            __('Identity of :name approved (:documents).', ['name' => $renter->name, 'documents' => $pending->map(fn (VerificationDocument $document) => $document->type->label())->join(', ')]),
            $renter,
            actor: $reviewer,
        );

        $renter->notify(new IdentityVerified);
    }

    /**
     * Reject one of a renter's IDs, or their selfie, telling them why so they can
     * upload another valid ID. Their other submissions stay waiting for review.
     */
    public function reject(VerificationDocument $document, User $reviewer, string $reason): void
    {
        if ($document->status !== DocumentStatus::Pending) {
            throw new LogicException('Only pending documents can be reviewed.');
        }

        $document->forceFill([
            'status' => DocumentStatus::Rejected,
            'reviewed_by' => $reviewer->id,
            'reviewed_at' => now(),
            'rejection_reason' => $reason,
        ])->save();

        ActivityLogger::record(
            'identity_document.rejected',
            __(':type from :name rejected.', ['type' => $document->type->label(), 'name' => $document->user->name]),
            $document,
            ['reason' => $reason],
            $reviewer,
        );

        $document->user->notify(new IdentityDocumentReviewed($document));
    }
}
