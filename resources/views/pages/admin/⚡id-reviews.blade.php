<?php

use App\Actions\Identity\ReviewIdentityDocument;
use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Models\User;
use App\Models\VerificationDocument;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('ID reviews')] class extends Component {
    use WithPagination;

    public ?int $rejectingId = null;

    public string $rejectionReason = '';

    /**
     * Renters with IDs or a selfie awaiting review, longest waiting first, each with
     * everything they have on file so the reviewer sees the whole person at once.
     *
     * @return LengthAwarePaginator<int, User>
     */
    #[Computed]
    public function renters(): LengthAwarePaginator
    {
        $pending = fn (Builder $query) => $query->where('status', DocumentStatus::Pending);

        return User::query()
            ->whereHas('identityDocuments', $pending)
            ->withMin(['identityDocuments as waiting_since' => $pending], 'created_at')
            ->with(['identityDocuments' => fn ($query) => $query->whereIn('status', [DocumentStatus::Pending, DocumentStatus::Approved])->orderBy('created_at')])
            ->orderBy('waiting_since')
            ->paginate(10);
    }

    /**
     * Approve a renter's two IDs and selfie together.
     */
    public function approve(int $userId, ReviewIdentityDocument $reviewIdentityDocument): void
    {
        $renter = User::whereHas('identityDocuments', fn (Builder $query) => $query->where('status', DocumentStatus::Pending))->findOrFail($userId);

        try {
            $reviewIdentityDocument->approveRenter($renter, Auth::user());
        } catch (ValidationException $exception) {
            Flux::toast(variant: 'danger', text: $exception->getMessage());

            return;
        }

        unset($this->renters);

        Flux::toast(variant: 'success', text: __(':name is verified and can now book.', ['name' => $renter->name]));
    }

    /**
     * Open the rejection modal for one ID or selfie.
     */
    public function startRejecting(int $documentId): void
    {
        $this->rejectingId = $this->pendingDocument($documentId)->id;
        $this->rejectionReason = '';

        Flux::modal('reject-id')->show();
    }

    /**
     * Reject the ID currently open in the modal.
     */
    public function reject(ReviewIdentityDocument $reviewIdentityDocument): void
    {
        $this->validate(['rejectionReason' => ['required', 'string', 'min:5', 'max:500']]);

        $reviewIdentityDocument->reject($this->pendingDocument((int) $this->rejectingId), Auth::user(), $this->rejectionReason);

        $this->reset(['rejectingId', 'rejectionReason']);
        unset($this->renters);

        Flux::modal('reject-id')->close();
        Flux::toast(variant: 'success', text: __('Rejected. The renter was asked to upload another valid ID.'));
    }

    /**
     * Find a renter ID or selfie that is still awaiting review.
     */
    protected function pendingDocument(int $documentId): VerificationDocument
    {
        return VerificationDocument::query()
            ->where('documentable_type', (new User)->getMorphClass())
            ->where('status', DocumentStatus::Pending)
            ->findOrFail($documentId);
    }
}; ?>

<div>
    <x-app.page-header :title="__('ID reviews')" :description="__('Check that both IDs are genuine, readable, and current, that they match the renter\'s name, and that the face in the selfie matches the IDs. Then approve them together.')" />

    <x-app.content class="space-y-6">
        @if ($this->renters->isEmpty())
            <flux:card>
                <flux:text>{{ __('No IDs are waiting for review.') }}</flux:text>
            </flux:card>
        @else
            @foreach ($this->renters as $renter)
                @php
                    $governmentIds = $renter->identityDocuments->filter(fn ($document) => in_array($document->type, DocumentType::governmentIds(), true));
                    $selfie = $renter->identityDocuments->firstWhere('type', DocumentType::Selfie);
                    $missing = array_filter([
                        $governmentIds->count() < User::REQUIRED_IDENTITY_DOCUMENTS ? __('Waiting for a second ID') : null,
                        $selfie === null ? __('Waiting for the selfie') : null,
                    ]);
                @endphp

                <flux:card wire:key="renter-{{ $renter->id }}" class="space-y-4" data-test="id-review-{{ $renter->id }}">
                    <div class="flex flex-wrap items-start justify-between gap-4">
                        <div class="min-w-0">
                            <flux:heading size="lg">{{ $renter->name }}</flux:heading>
                            <flux:text class="text-xs">
                                {{ $renter->email }}
                                @if ($renter->phone) &middot; {{ $renter->phone }} @endif
                                @if ($renter->birthdate) &middot; {{ __('Born :date', ['date' => $renter->birthdate->format('M j, Y')]) }} @endif
                            </flux:text>
                            <flux:text class="text-xs">{{ __('Waiting since :time', ['time' => \Illuminate\Support\Carbon::parse($renter->waiting_since)->diffForHumans()]) }}</flux:text>
                        </div>

                        <div class="flex flex-col items-end gap-1">
                            <flux:button
                                variant="primary"
                                icon="check-badge"
                                wire:click="approve({{ $renter->id }})"
                                :disabled="$missing !== []"
                                data-test="approve-renter"
                            >
                                {{ __('Approve') }}
                            </flux:button>
                            @foreach ($missing as $reason)
                                <flux:text class="text-xs text-amber-700">{{ $reason }}</flux:text>
                            @endforeach
                        </div>
                    </div>

                    <div class="grid gap-3 sm:grid-cols-3">
                        @foreach ($renter->identityDocuments as $document)
                            <div wire:key="document-{{ $document->id }}" class="min-w-0 space-y-2 rounded-xl border border-zinc-200 p-3">
                                @php
                                    $photos = array_filter([
                                        'front' => [$document->type->needsBackPhoto() || $document->type === DocumentType::Passport ? $document->type->frontLabel() : null, route('documents.show', $document), $document->isPdf()],
                                        'back' => $document->hasBack() ? [__('Back'), route('documents.back', $document), $document->isPdf(back: true)] : null,
                                    ]);
                                @endphp
                                <div @class(['grid gap-2', 'grid-cols-2' => count($photos) > 1 || $document->type->needsBackPhoto()])>
                                    @foreach ($photos as $side => [$label, $url, $isPdf])
                                        <a href="{{ $url }}" target="_blank" class="relative block overflow-hidden rounded-lg bg-zinc-100" data-test="id-review-{{ $side }}">
                                            @if ($isPdf)
                                                <span class="flex h-36 items-center justify-center text-sm font-semibold text-zinc-500">{{ __('Open PDF') }}</span>
                                            @else
                                                <img src="{{ $url }}" alt="{{ trim($document->type->label().' '.$label) }}" class="h-36 w-full object-cover" loading="lazy" />
                                            @endif
                                            @if ($label)
                                                <span class="absolute start-1.5 top-1.5 rounded bg-zinc-900/70 px-1.5 py-0.5 text-[0.65rem] font-semibold uppercase tracking-wide text-white">{{ $label }}</span>
                                            @endif
                                        </a>
                                    @endforeach
                                    @if ($document->type->needsBackPhoto() && ! $document->hasBack())
                                        <span class="flex h-36 items-center justify-center rounded-lg border border-dashed border-zinc-300 p-2 text-center text-xs text-zinc-500" data-test="id-review-no-back">{{ __('No back photo (uploaded before back photos were required)') }}</span>
                                    @endif
                                </div>
                                <div class="flex items-center justify-between gap-2">
                                    <span class="truncate text-sm font-medium text-zinc-900">{{ $document->type->label() }}</span>
                                    <flux:badge size="sm" :color="$document->status->color()">{{ $document->status->label() }}</flux:badge>
                                </div>
                                @if ($document->status === DocumentStatus::Pending)
                                    <flux:button size="xs" variant="ghost" class="w-full" wire:click="startRejecting({{ $document->id }})">{{ __('Reject this one') }}</flux:button>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </flux:card>
            @endforeach

            {{ $this->renters->links() }}
        @endif

        <flux:modal name="reject-id" class="md:w-md">
            <form wire:submit="reject" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Reject') }}</flux:heading>
                    <flux:text class="mt-2">{{ __('Tell the renter what was wrong. They will be asked to upload another valid ID, and their other uploads stay waiting for you.') }}</flux:text>
                </div>
                <flux:textarea wire:model="rejectionReason" :label="__('Reason')" rows="3" :placeholder="__('e.g. The photo is blurry, the ID has expired, or the face does not match.')" />
                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="danger">{{ __('Reject') }}</flux:button>
                </div>
            </form>
        </flux:modal>
    </x-app.content>
</div>
