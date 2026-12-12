<?php

namespace App\Policies;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Models\Booking;
use App\Models\User;
use App\Models\VerificationDocument;

class VerificationDocumentPolicy
{
    /**
     * The person who submitted a document and administrators may open it. A rental
     * company may also open a renter's approved government IDs (not their selfie) once that renter has booked one
     * of its vehicles, so it can check them before approving and at handover.
     */
    public function view(User $user, VerificationDocument $document): bool
    {
        if ($user->isAdmin() || $document->user_id === $user->id) {
            return true;
        }

        return $user->isVerifiedCompany()
            && $document->documentable_type === (new User)->getMorphClass()
            && $document->status === DocumentStatus::Approved
            && in_array($document->type, DocumentType::governmentIds(), true)
            && Booking::where('company_id', $user->id)->where('renter_id', $document->user_id)->exists();
    }

    /**
     * Only administrators review identity and vehicle documents.
     */
    public function review(User $user, VerificationDocument $document): bool
    {
        return $user->isAdmin();
    }
}
