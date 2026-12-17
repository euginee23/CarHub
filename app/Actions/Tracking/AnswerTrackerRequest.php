<?php

namespace App\Actions\Tracking;

use App\Enums\TrackerRequestStatus;
use App\Models\TrackerRequest;
use App\Models\User;
use App\Notifications\TrackerRequestAnswered;
use App\Support\ActivityLogger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AnswerTrackerRequest
{
    /**
     * An administrator agrees to send the trackers. They are then given out
     * through AssignTracker, as every tracker is.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function approve(TrackerRequest $request, User $administrator, ?string $note = null): TrackerRequest
    {
        return $this->answer($request, $administrator, TrackerRequestStatus::Approved, $note);
    }

    /**
     * An administrator turns the request down, saying why.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function decline(TrackerRequest $request, User $administrator, string $note): TrackerRequest
    {
        if (blank($note)) {
            throw ValidationException::withMessages(['answerNote' => __('Tell the rental company why.')]);
        }

        return $this->answer($request, $administrator, TrackerRequestStatus::Declined, $note);
    }

    /**
     * Record the answer once, then tell the company.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    protected function answer(TrackerRequest $request, User $administrator, TrackerRequestStatus $status, ?string $note): TrackerRequest
    {
        if (! $administrator->isAdmin()) {
            throw new AuthorizationException(__('Only administrators can answer tracker requests.'));
        }

        $request = DB::transaction(function () use ($request, $administrator, $status, $note): TrackerRequest {
            $request = TrackerRequest::whereKey($request->getKey())->lockForUpdate()->firstOrFail();

            if (! $request->isPending()) {
                throw ValidationException::withMessages(['request' => __('This request was already answered.')]);
            }

            $request->forceFill([
                'status' => $status,
                'answer_note' => filled($note) ? trim((string) $note) : null,
                'answered_by' => $administrator->id,
                'answered_at' => now(),
            ])->save();

            return $request;
        });

        ActivityLogger::record(
            $status === TrackerRequestStatus::Approved ? 'tracker.request_approved' : 'tracker.request_declined',
            $status === TrackerRequestStatus::Approved
                ? __(':admin approved :company\'s request for :count GPS tracker(s).', ['admin' => $administrator->name, 'company' => $request->company->displayName(), 'count' => $request->quantity])
                : __(':admin declined :company\'s request for :count GPS tracker(s).', ['admin' => $administrator->name, 'company' => $request->company->displayName(), 'count' => $request->quantity]),
            $request,
            actor: $administrator,
        );

        $request->company->notify(new TrackerRequestAnswered($request));

        return $request;
    }
}
