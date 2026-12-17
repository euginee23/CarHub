<?php

use App\Support\NotificationPresenter;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Notifications')] class extends Component {
    use WithPagination;

    /**
     * "unread", or "" for every notification.
     */
    #[Url(except: '')]
    public string $show = '';

    /**
     * Every notification the user has received, newest first.
     *
     * @return LengthAwarePaginator<int, DatabaseNotification>
     */
    #[Computed]
    public function notifications(): LengthAwarePaginator
    {
        return Auth::user()->notifications()
            ->when($this->show === 'unread', fn ($query) => $query->whereNull('read_at'))
            ->latest()
            ->paginate(20);
    }

    /**
     * How each notification on this page shows: icon, colour, status chip, action, and destination.
     *
     * @return array<string, array{icon: string, tone: string, chip: string|null, action: string, url: string}>
     */
    #[Computed]
    public function presented(): array
    {
        return NotificationPresenter::presentAll($this->notifications->getCollection(), Auth::user());
    }

    /**
     * How many notifications the user has received, and how many are unread.
     *
     * @return array{total: int, unread: int}
     */
    #[Computed]
    public function counts(): array
    {
        return [
            'total' => Auth::user()->notifications()->count(),
            'unread' => Auth::user()->unreadNotifications()->count(),
        ];
    }

    /**
     * Mark a notification as read and go to where it needs the user now.
     */
    public function open(string $notificationId): void
    {
        $notification = Auth::user()->notifications()->findOrFail($notificationId);
        $notification->markAsRead();

        $this->redirect(NotificationPresenter::presentAll(collect([$notification]), Auth::user())[$notification->id]['url']);
    }

    /**
     * Mark every notification as read.
     */
    public function markAllAsRead(): void
    {
        Auth::user()->unreadNotifications()->update(['read_at' => now()]);

        unset($this->notifications, $this->presented, $this->counts);

        Flux::toast(text: __('All notifications marked as read.'));
    }

    /**
     * Go back to the first page whenever the filter changes.
     */
    public function updatedShow(): void
    {
        $this->resetPage();
    }
}; ?>

<div>
    <x-app.page-header :title="__('Notifications')" :description="__('Everything CarHub has told you, newest first. Tap one to go straight to it.')">
        @if ($this->counts['unread'] > 0)
            <x-slot:actions>
                <flux:button icon="check" wire:click="markAllAsRead" data-test="mark-all-read">{{ __('Mark all as read') }}</flux:button>
            </x-slot:actions>
        @endif
    </x-app.page-header>

    <x-app.content width="4xl" class="space-y-6">
        <div class="flex flex-wrap gap-2">
            @foreach (['' => __('All (:count)', ['count' => $this->counts['total']]), 'unread' => __('Unread (:count)', ['count' => $this->counts['unread']])] as $key => $label)
                <flux:button wire:key="show-{{ $key ?: 'all' }}" size="sm" :variant="$show === $key ? 'primary' : 'outline'" wire:click="$set('show', '{{ $key }}')">{{ $label }}</flux:button>
            @endforeach
        </div>

        @if ($this->notifications->isEmpty())
            <div class="rounded-2xl border border-zinc-200 bg-white px-6 py-12 text-center">
                <span class="mx-auto flex size-12 items-center justify-center rounded-full bg-emerald-50 text-emerald-600">
                    <flux:icon.check variant="mini" class="size-6" />
                </span>
                <p class="mt-3 font-semibold text-zinc-900">{{ $show === 'unread' ? __('No unread notifications.') : __('No notifications yet.') }}</p>
                <p class="mt-1 text-sm text-zinc-500">{{ __('We’ll let you know here when something needs you.') }}</p>
            </div>
        @else
            <div class="overflow-hidden rounded-2xl border border-zinc-200 bg-white">
                <div class="divide-y divide-zinc-100">
                    @foreach ($this->notifications as $notification)
                        <x-notifications.item
                            :notification="$notification"
                            :shown="$this->presented[$notification->id]"
                            :timestamp="$notification->created_at->format('M j, Y · g:i A')"
                            class="sm:px-6"
                        />
                    @endforeach
                </div>
            </div>

            {{ $this->notifications->links() }}
        @endif
    </x-app.content>
</div>
