<?php

namespace App\Actions\Tracking;

use App\Enums\TrackerRequestStatus;
use App\Enums\UserRole;
use App\Models\TrackerRequest;
use App\Models\User;
use App\Notifications\TrackersRequested;
use App\Support\ActivityLogger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

class RequestTrackers
{
    /**
     * A verified rental company asks CarHub for GPS trackers, giving its name and
     * complete address and optionally naming the vehicles they are for. A company
     * has at most one request waiting at a time, and every administrator is told.
     *
     * @param  array<int, int|string>  $vehicleIds
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function handle(User $company, string $companyName, string $companyAddress, int $quantity, array $vehicleIds = [], ?string $note = null): TrackerRequest
    {
        if (! $company->isVerifiedCompany()) {
            throw new AuthorizationException(__('Only verified rental companies can ask for GPS trackers.'));
        }

        if ($company->trackerRequests()->pending()->exists()) {
            throw ValidationException::withMessages(['quantity' => __('You already have a request waiting for CarHub. Cancel it first to ask again.')]);
        }

        $companyName = trim($companyName);
        $companyAddress = trim($companyAddress);

        if ($companyName === '' || $companyAddress === '') {
            throw ValidationException::withMessages(['company_address' => __('Give the company name and its complete address.')]);
        }

        $vehicleIds = $company->vehicles()->whereIn('id', array_map('intval', $vehicleIds))->pluck('id')->all();

        if ($quantity < 1 || $quantity > TrackerRequest::MAX_QUANTITY) {
            throw ValidationException::withMessages(['quantity' => __('Ask for between 1 and :max trackers.', ['max' => TrackerRequest::MAX_QUANTITY])]);
        }

        if ($quantity < count($vehicleIds)) {
            throw ValidationException::withMessages(['quantity' => __('You chose :count vehicles, so ask for at least :count trackers.', ['count' => count($vehicleIds)])]);
        }

        $request = $company->trackerRequests()->create([
            'company_name' => $companyName,
            'company_address' => $companyAddress,
            'quantity' => $quantity,
            'vehicle_ids' => $vehicleIds === [] ? null : $vehicleIds,
            'note' => filled($note) ? trim((string) $note) : null,
        ]);

        ActivityLogger::record('tracker.requested', trans_choice(':company asked for :count GPS tracker.|:company asked for :count GPS trackers.', $quantity, [
            'company' => $companyName,
            'count' => $quantity,
        ]), $request, actor: $company);

        Notification::send(User::where('role', UserRole::Admin)->get(), new TrackersRequested($request));

        return $request;
    }

    /**
     * The company takes back a request no administrator has answered yet.
     *
     * @throws ValidationException
     */
    public function cancel(TrackerRequest $request, User $company): TrackerRequest
    {
        if ($request->company_id !== $company->id || ! $request->isPending()) {
            throw ValidationException::withMessages(['request' => __('This request can no longer be cancelled.')]);
        }

        $request->forceFill(['status' => TrackerRequestStatus::Cancelled])->save();

        ActivityLogger::record('tracker.request_cancelled', __(':company cancelled its GPS tracker request.', ['company' => $company->displayName()]), $request, actor: $company);

        return $request;
    }
}
