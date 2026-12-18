@php
    $specs = [
        ['label' => __('Body type'), 'value' => $vehicle->type->value],
        ['label' => __('Seats'), 'value' => $vehicle->seats],
        ['label' => __('Transmission'), 'value' => $vehicle->transmission->value],
        ['label' => __('Fuel'), 'value' => $vehicle->fuel->value],
        ['label' => __('Year'), 'value' => $vehicle->year],
    ];
@endphp

<x-layouts::marketing
    :title="$vehicle->year.' '.$vehicle->name"
    :description="__('Rent a :year :name in :location from ₱:price per day on CarHub.', [
        'year' => $vehicle->year,
        'name' => $vehicle->name,
        'location' => $vehicle->location,
        'price' => number_format($vehicle->price_per_day),
    ])"
    :mobile-action-bar="true"
>
    {{-- pb-28 below lg clears the fixed booking bar at the foot of the viewport. --}}
    <div class="bg-zinc-50 pb-28 lg:pb-20">
        <div class="mx-auto max-w-7xl px-4 pt-6 sm:px-6 lg:px-8">
            <nav aria-label="{{ __('Breadcrumb') }}" class="-mx-1.5 flex items-center gap-1 text-sm text-zinc-500">
                <a href="{{ route('vehicles.index') }}" class="rounded px-1.5 py-2 transition-colors hover:text-brand-700">{{ __('Browse') }}</a>
                <span aria-hidden="true">/</span>
                <a href="{{ route('vehicles.index', ['type' => $vehicle->type->value]) }}" class="rounded px-1.5 py-2 transition-colors hover:text-brand-700">{{ $vehicle->type->value }}</a>
                <span aria-hidden="true">/</span>
                <span class="truncate px-1.5 text-zinc-800">{{ $vehicle->name }}</span>
            </nav>

            <div class="mt-6 lg:grid lg:grid-cols-[minmax(0,1fr)_22rem] lg:items-start lg:gap-10">
                {{-- Main column --}}
                <div class="space-y-8">
                    <div class="overflow-hidden rounded-2xl border border-zinc-200 bg-white">
                        <x-marketing.vehicle-image :vehicle="$vehicle" class="aspect-video" />
                    </div>

                    <div>
                        <div class="flex flex-wrap items-start justify-between gap-4">
                            <div class="min-w-0">
                                <h1 class="text-3xl font-bold tracking-tight text-zinc-900 [overflow-wrap:anywhere] sm:text-4xl">
                                    {{ $vehicle->year }} {{ $vehicle->name }}
                                </h1>
                                <div class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-2 text-sm text-zinc-600">
                                    <span class="flex items-center gap-1.5">
                                        <svg class="size-4 text-amber-400" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                                            <path d="M12 2.5 15 9l7 .8-5.2 4.7 1.5 6.9L12 17.9 5.7 21.4l1.5-6.9L2 9.8 9 9l3-6.5Z" />
                                        </svg>
                                        <span class="font-semibold text-zinc-900">{{ number_format($vehicle->rating, 1) }}</span>
                                        <span class="text-zinc-500">({{ trans_choice('{1} :count trip|[2,*] :count trips', $vehicle->trips_count, ['count' => $vehicle->trips_count]) }})</span>
                                    </span>
                                    <span class="flex min-w-0 items-center gap-1.5 [overflow-wrap:anywhere]">
                                        <svg class="size-4 shrink-0 text-zinc-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 21s7-5.6 7-11a7 7 0 1 0-14 0c0 5.4 7 11 7 11Z" />
                                            <circle cx="12" cy="10" r="2.5" />
                                        </svg>
                                        {{ $vehicle->location }}
                                    </span>
                                </div>
                            </div>

                            <div class="flex flex-wrap items-center gap-2">
                            @if ($vehicle->registrationStatus() === \App\Enums\RegistrationStatus::Verified)
                                <span class="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 px-3 py-1.5 text-sm font-semibold text-emerald-700 ring-1 ring-emerald-200" data-test="registration-verified">
                                    <flux:icon.check-badge variant="micro" />
                                    {{ __('Registration verified') }}
                                </span>
                            @endif
                            @if ($vehicle->instant_book)
                                <span class="inline-flex items-center gap-1.5 rounded-full bg-brand-50 px-3 py-1.5 text-sm font-semibold text-brand-700 ring-1 ring-brand-200">
                                    <svg class="size-3.5" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                                        <path d="M13.5 2 4 13.5h6L9.5 22 20 9.5h-6.9L13.5 2Z" />
                                    </svg>
                                    {{ __('Instant book') }}
                                </span>
                            @endif
                            </div>
                        </div>

                        <p class="mt-5 text-base/7 text-zinc-600">{{ $vehicle->description }}</p>
                    </div>

                    {{-- Specs. Five items over two mobile columns leaves an odd cell, so the
                         last one spans the full width below sm. --}}
                    <dl class="grid grid-cols-2 gap-px overflow-hidden rounded-2xl border border-zinc-200 bg-zinc-200 sm:grid-cols-5">
                        @foreach ($specs as $spec)
                            <div @class([
                                'bg-white p-4 text-center',
                                'max-sm:col-span-2' => $loop->last && $loop->count % 2 !== 0,
                            ])>
                                <dt class="text-xs font-medium uppercase tracking-wide text-zinc-500">{{ $spec['label'] }}</dt>
                                <dd class="mt-1.5 font-semibold text-zinc-900">{{ $spec['value'] }}</dd>
                            </div>
                        @endforeach
                    </dl>

                    {{-- Features --}}
                    <div class="rounded-2xl border border-zinc-200 bg-white p-6">
                        <h2 class="text-lg font-semibold text-zinc-900">{{ __('What this vehicle has') }}</h2>
                        <ul class="mt-5 grid gap-3 sm:grid-cols-2">
                            @foreach ($vehicle->features as $feature)
                                <li class="flex min-w-0 items-center gap-2.5 text-sm text-zinc-700 [overflow-wrap:anywhere]">
                                    <svg class="size-4.5 shrink-0 text-brand-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />
                                    </svg>
                                    {{ $feature }}
                                </li>
                            @endforeach
                        </ul>
                    </div>

                    {{-- Rental company --}}
                    <div class="rounded-2xl border border-zinc-200 bg-white p-6">
                        <h2 class="text-lg font-semibold text-zinc-900">{{ __('Rental company') }}</h2>

                        <div class="mt-5 flex flex-wrap items-center gap-4">
                            <span class="flex size-14 shrink-0 items-center justify-center rounded-full bg-linear-to-br from-brand-600 to-brand-500 text-lg font-semibold text-white">
                                {{ $vehicle->company->initials() }}
                            </span>

                            <div class="min-w-0 flex-1">
                                <p class="flex items-center gap-2 font-semibold text-zinc-900">
                                    <span class="min-w-0 [overflow-wrap:anywhere]">{{ $vehicle->company->displayName() }}</span>
                                    @if ($vehicle->company->isVerifiedCompany())
                                        <span class="inline-flex shrink-0 items-center gap-1 rounded-full bg-emerald-50 px-2 py-0.5 text-xs font-semibold text-emerald-700 ring-1 ring-emerald-200">
                                            <svg class="size-3" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                                                <path d="M12 2 4 5.5v6c0 4.6 3.4 8.9 8 10 4.6-1.1 8-5.4 8-10v-6L12 2Zm-1 13.4-3.2-3.2 1.4-1.4 1.8 1.8 4.3-4.3 1.4 1.4-5.7 5.7Z" />
                                            </svg>
                                            {{ __('Verified') }}
                                        </span>
                                    @endif
                                </p>
                                @if ($vehicle->company->company_address)
                                    <p class="mt-1 text-sm text-zinc-600">{{ $vehicle->company->company_address }}</p>
                                @endif
                                <p class="mt-1 text-sm text-zinc-500">
                                    {{ __('On CarHub since :year', ['year' => $vehicle->company->company_verified_at?->year ?? $vehicle->company->created_at->year]) }}
                                    &middot;
                                    {{ trans_choice('{1} :count trip|[2,*] :count trips', $companyTrips, ['count' => $companyTrips]) }}
                                    @if ($companyRating !== null)
                                        &middot;
                                        {{ __(':rating average rating', ['rating' => number_format($companyRating, 1)]) }}
                                    @endif
                                </p>
                            </div>
                        </div>
                    </div>

                    {{-- Availability --}}
                    <div
                        id="availability"
                        x-data="{ glow: false, glowTimer: null }"
                        x-on:highlight-calendar.window="glow = true; clearTimeout(glowTimer); glowTimer = setTimeout(() => glow = false, 1800)"
                        class="scroll-mt-24 rounded-2xl border border-zinc-200 bg-white p-6 transition duration-500"
                        :class="{ 'border-brand-400! ring-4 ring-brand-100': glow }"
                    >
                        <h2 class="text-lg font-semibold text-zinc-900">{{ __('Availability') }}</h2>
                        <p class="mt-1 text-sm text-zinc-600">{{ __('Two taps: first the day you pick up the car, then the day you bring it back.') }}</p>
                        <div class="mt-5">
                            <livewire:vehicle.availability-calendar :vehicle="$vehicle" />
                        </div>
                    </div>

                    @if ($vehicle->latitude !== null && $vehicle->longitude !== null)
                        {{-- Pickup area --}}
                        <div class="rounded-2xl border border-zinc-200 bg-white p-6">
                            <h2 class="text-lg font-semibold text-zinc-900">{{ __('Pickup area') }}</h2>
                            <p class="mt-1 text-sm text-zinc-600">
                                {{ __('Around :location. The exact pickup point is shared once your booking is confirmed.', ['location' => $vehicle->location]) }}
                            </p>
                            @if ($vehicle->hasTravelLimit())
                                <p class="mt-3 flex items-start gap-2 rounded-lg bg-amber-50 px-3 py-2.5 text-sm text-amber-900" data-test="travel-limit">
                                    <flux:icon.map variant="mini" class="mt-0.5 size-4 shrink-0 text-amber-600" />
                                    {{ __('Travel area: free within :km km of the pickup point. Farther destinations cost ₱:rate per extra km, there and back. If the car carries a GPS tracker, going past what you booked is charged at return.', [
                                        'km' => $vehicle->travel_radius_km,
                                        'rate' => number_format($vehicle->out_of_area_rate_per_km),
                                    ]) }}
                                </p>
                            @endif
                            <div
                                class="mt-5"
                                x-data="pickupAreaMap({ latitude: {{ round($vehicle->latitude, 3) }}, longitude: {{ round($vehicle->longitude, 3) }} })"
                            >
                                <div x-ref="map" class="z-0 h-64 w-full overflow-hidden rounded-xl border border-zinc-200"></div>
                            </div>
                        </div>
                    @endif

                    {{-- Reviews --}}
                    <div class="rounded-2xl border border-zinc-200 bg-white p-6">
                        <div class="flex flex-wrap items-baseline justify-between gap-3">
                            <h2 class="text-lg font-semibold text-zinc-900">{{ __('Reviews') }}</h2>
                            @if ($vehicle->reviews_count > 0)
                                <p class="text-sm text-zinc-600">
                                    <span class="font-semibold text-zinc-900">{{ number_format($vehicle->rating, 1) }}</span>
                                    {{ trans_choice('{1} from :count review|[2,*] from :count reviews', $vehicle->reviews_count, ['count' => $vehicle->reviews_count]) }}
                                </p>
                            @endif
                        </div>

                        @if ($reviews->isEmpty())
                            <p class="mt-3 text-sm text-zinc-500">{{ __('No reviews yet. Renters can rate the vehicle after their trip.') }}</p>
                        @else
                            <div class="mt-5 space-y-3">
                                @foreach ($reviews as $review)
                                    <x-booking.review :review="$review" />
                                @endforeach
                            </div>
                        @endif
                    </div>

                    {{-- Requirements --}}
                    <div class="rounded-2xl border border-zinc-200 bg-white p-6">
                        <h2 class="text-lg font-semibold text-zinc-900">{{ __('What you will need') }}</h2>
                        <p class="mt-2 text-sm/6 text-zinc-600">
                            {{ __('These checks run once, before your first booking is confirmed. Nothing is shared with the rental company beyond your verification status.') }}
                        </p>

                        <div class="mt-6 space-y-5">
                            @foreach ([
                                [
                                    'title' => __('Two valid government-issued IDs'),
                                    'body' => __('Upload two independent IDs — for example a driver\'s licence plus a passport, UMID, or PhilSys card. Both are matched against the name on your account.'),
                                ],
                                [
                                    'title' => __('A valid driver\'s licence'),
                                    'body' => __('You must be at least 21 years old with a licence that stays valid for the full rental period.'),
                                ],
                                [
                                    'title' => __('A signed digital rental contract'),
                                    'body' => __('At pickup, you and the rental company both sign a contract recording condition, fuel level, mileage, and the deposit held.'),
                                ],
                                [
                                    'title' => __('Consent to GPS tracking'),
                                    'body' => __('The rental company can see the vehicle\'s location for the duration of your trip only. Tracking stops the moment the rental closes.'),
                                ],
                            ] as $requirement)
                                <div class="flex gap-3.5">
                                    <span class="mt-0.5 flex size-6 shrink-0 items-center justify-center rounded-full bg-brand-50 text-brand-600">
                                        <svg class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />
                                        </svg>
                                    </span>
                                    <div>
                                        <h3 class="text-sm font-semibold text-zinc-900">{{ $requirement['title'] }}</h3>
                                        <p class="mt-1 text-sm/6 text-zinc-600">{{ $requirement['body'] }}</p>
                                    </div>
                                </div>
                            @endforeach
                        </div>

                        <p class="mt-6 border-t border-zinc-100 pt-5 text-sm text-zinc-500">
                            {{ __('Full details are in our') }}
                            <a href="{{ route('terms') }}" class="font-medium text-brand-600 underline underline-offset-2 hover:text-brand-700">{{ __('terms & conditions') }}</a>.
                        </p>
                    </div>
                </div>

                {{-- Booking panel: kept in view while scrolling only on screens tall enough to show all of it --}}
                <div id="book" class="mt-8 scroll-mt-24 lg:top-24 lg:mt-0 lg:[@media(min-height:70rem)]:sticky">
                    <livewire:vehicle.booking-panel :vehicle="$vehicle" />
                </div>
            </div>

            {{-- Similar vehicles --}}
            <section class="mt-16">
                <div class="flex items-end justify-between gap-4">
                    <div>
                        <h2 class="text-2xl font-bold tracking-tight text-zinc-900">{{ __('You might also like') }}</h2>
                        <p class="mt-2 text-sm text-zinc-600">{{ __('The closest listings by body type, size, price, and features.') }}</p>
                    </div>
                    <a href="{{ route('vehicles.index') }}" class="shrink-0 text-sm font-semibold text-brand-600 transition-colors hover:text-brand-700">
                        {{ __('See all') }} <span aria-hidden="true">&rarr;</span>
                    </a>
                </div>

                <div class="mt-6 grid gap-6 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ($similar as $candidate)
                        <x-marketing.vehicle-card :vehicle="$candidate" />
                    @endforeach
                </div>
            </section>
        </div>

        {{-- Mobile action bar. On phones the booking panel sits far below the fold, so the
             rate and the primary action are pinned to the viewport instead. --}}
        <div class="fixed inset-x-0 bottom-0 z-40 border-t border-zinc-200 bg-white/95 backdrop-blur-lg lg:hidden">
            <div class="flex items-center gap-3 px-4 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))]">
                <p class="min-w-0 flex-1">
                    <span class="block text-lg font-bold leading-tight text-zinc-900">
                        &#8369;{{ number_format($vehicle->price_per_day) }}
                        <span class="text-sm font-normal text-zinc-500">/{{ __('day') }}</span>
                    </span>
                    <span class="mt-0.5 flex items-center gap-1 text-xs text-zinc-500">
                        <svg class="size-3 shrink-0 text-amber-400" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                            <path d="M12 2.5 15 9l7 .8-5.2 4.7 1.5 6.9L12 17.9 5.7 21.4l1.5-6.9L2 9.8 9 9l3-6.5Z" />
                        </svg>
                        <span class="truncate">{{ number_format($vehicle->rating, 1) }} &middot; {{ $vehicle->location }}</span>
                    </span>
                </p>

                <a
                    href="#book"
                    class="shrink-0 rounded-xl bg-brand-600 px-5 py-3 text-sm font-semibold text-white shadow-sm shadow-brand-600/25 transition hover:bg-brand-700"
                >
                    {{ $vehicle->instant_book ? __('Book now') : __('Request') }}
                </a>
            </div>
        </div>
    </div>
</x-layouts::marketing>
