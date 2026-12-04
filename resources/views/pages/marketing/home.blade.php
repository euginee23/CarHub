@php
    $highlights = app(\App\Services\Reports\MarketplaceHighlights::class);
    $totals = $highlights->totals();
    $demand = $highlights->demand();
    $rating = $highlights->rating();
    $testimonials = $highlights->testimonials();
    $featured = \App\Models\Vehicle::listed()
        ->with('coverPhoto')
        ->orderByDesc('featured')
        ->orderByDesc('rating')
        ->take(6)
        ->get();
    $types = \App\Models\Vehicle::listed()->distinct()->orderBy('type')->pluck('type')->map->value;
    $minDate = now()->addDay()->toDateString();
@endphp

<x-layouts::marketing
    :title="__('Rent a vehicle from trusted local rental companies')"
    :description="__('Rent a vehicle from verified local rental companies. Every CarHub trip is ID-verified, GPS-tracked from pickup to return, and paid for through validated, secure payments.')"
>
    {{-- Hero --}}
    <section class="relative isolate overflow-hidden bg-white">
        <x-marketing.glow />

        <div class="relative mx-auto max-w-7xl px-4 pb-16 pt-16 sm:px-6 lg:px-8 lg:pb-24 lg:pt-24">
            <div class="mx-auto max-w-3xl text-center">
                <h1 class="text-4xl font-bold tracking-tight text-balance text-zinc-900 sm:text-6xl">
                    {{ __('Rent the right car,') }}
                    <span class="text-gradient">{{ __('matched to you') }}</span>
                </h1>

                <p class="mx-auto mt-6 max-w-2xl text-lg/8 text-pretty text-zinc-600">
                    {{ __('CarHub connects renters with verified local rental companies. Filter down to exactly the vehicle you need, book it in minutes, and drive away covered — every trip is GPS-tracked from pickup to return.') }}
                </p>
            </div>

            {{-- Search bar --}}
            <form
                method="GET"
                action="{{ route('vehicles.index') }}"
                class="mx-auto mt-10 max-w-4xl rounded-2xl border border-zinc-200 bg-white/90 p-2 shadow-xl shadow-brand-900/5 backdrop-blur-xl sm:mt-12"
            >
                <div class="grid gap-2 md:grid-cols-[1.4fr_1fr_1fr_auto]">
                    <label class="group flex items-center gap-3 rounded-xl px-3.5 py-2.5 transition-colors focus-within:bg-brand-50/60 hover:bg-zinc-50">
                        <svg class="size-5 shrink-0 text-zinc-400 group-focus-within:text-brand-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 21s7-5.6 7-11a7 7 0 1 0-14 0c0 5.4 7 11 7 11Z" />
                            <circle cx="12" cy="10" r="2.5" />
                        </svg>
                        <span class="min-w-0 flex-1">
                            <span class="block text-xs font-semibold uppercase tracking-wide text-zinc-500">{{ __('Where') }}</span>
                            <input
                                type="text"
                                name="search"
                                placeholder="{{ __('City or vehicle') }}"
                                class="w-full border-0 bg-transparent p-0 text-sm text-zinc-900 outline-hidden placeholder:text-zinc-400"
                            />
                        </span>
                    </label>

                    <label class="group flex items-center gap-3 rounded-xl px-3.5 py-2.5 transition-colors focus-within:bg-brand-50/60 hover:bg-zinc-50 md:border-s md:border-zinc-200">
                        <svg class="size-5 shrink-0 text-zinc-400 group-focus-within:text-brand-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M6.75 3v2.25M17.25 3v2.25M3.75 8.25h16.5M4.5 5.25h15a.75.75 0 0 1 .75.75v13.5a.75.75 0 0 1-.75.75h-15a.75.75 0 0 1-.75-.75V6a.75.75 0 0 1 .75-.75Z" />
                        </svg>
                        <span class="min-w-0 flex-1">
                            <span class="block text-xs font-semibold uppercase tracking-wide text-zinc-500">{{ __('Pickup') }}</span>
                            <input
                                type="date"
                                name="pickup"
                                min="{{ $minDate }}"
                                class="w-full border-0 bg-transparent p-0 text-sm text-zinc-900 outline-hidden"
                            />
                        </span>
                    </label>

                    <label class="group flex items-center gap-3 rounded-xl px-3.5 py-2.5 transition-colors focus-within:bg-brand-50/60 hover:bg-zinc-50 md:border-s md:border-zinc-200">
                        <svg class="size-5 shrink-0 text-zinc-400 group-focus-within:text-brand-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M6.75 3v2.25M17.25 3v2.25M3.75 8.25h16.5M4.5 5.25h15a.75.75 0 0 1 .75.75v13.5a.75.75 0 0 1-.75.75h-15a.75.75 0 0 1-.75-.75V6a.75.75 0 0 1 .75-.75Zm5.25 8.25 1.5 1.5 3-3" />
                        </svg>
                        <span class="min-w-0 flex-1">
                            <span class="block text-xs font-semibold uppercase tracking-wide text-zinc-500">{{ __('Return') }}</span>
                            <input
                                type="date"
                                name="return"
                                min="{{ $minDate }}"
                                class="w-full border-0 bg-transparent p-0 text-sm text-zinc-900 outline-hidden"
                            />
                        </span>
                    </label>

                    <button
                        type="submit"
                        class="flex items-center justify-center gap-2 rounded-xl bg-brand-600 px-6 py-3.5 text-sm font-semibold text-white shadow-sm shadow-brand-600/25 transition hover:bg-brand-700"
                    >
                        <svg class="size-4.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-4.35-4.35M17 10.5a6.5 6.5 0 1 1-13 0 6.5 6.5 0 0 1 13 0Z" />
                        </svg>
                        {{ __('Search') }}
                    </button>
                </div>
            </form>

            <div class="mt-6 flex flex-wrap items-center justify-center gap-2">
                <span class="text-sm text-zinc-500">{{ __('Popular:') }}</span>
                @foreach ($types as $type)
                    <a
                        href="{{ route('vehicles.index', ['type' => $type]) }}"
                        class="rounded-full border border-zinc-200 bg-white px-4 py-2 text-sm text-zinc-600 transition-colors hover:border-brand-300 hover:text-brand-700"
                    >
                        {{ $type }}
                    </a>
                @endforeach
            </div>
        </div>
    </section>

    {{-- Trust strip: live counts from the database --}}
    <section class="border-y border-zinc-200 bg-zinc-50">
        <div class="mx-auto grid max-w-7xl grid-cols-2 gap-8 px-4 py-12 sm:px-6 lg:grid-cols-4 lg:px-8">
            <x-marketing.stat :value="number_format($totals['vehicles'])" :label="__('Vehicles listed')" />
            <x-marketing.stat :value="number_format($totals['companies'])" :label="__('Rental companies')" />
            <x-marketing.stat :value="number_format($totals['verifiedRenters'])" :label="__('ID-verified renters')" />
            <x-marketing.stat :value="number_format($totals['completedTrips'])" :label="__('Completed trips')" />
        </div>
    </section>


    {{-- How it works --}}
    <section class="bg-white py-20 lg:py-28">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <div class="grid gap-14 lg:grid-cols-2 lg:gap-20">
                <div>
                    <x-marketing.section-heading
                        align="left"
                        :eyebrow="__('How it works')"
                        :title="__('Booked in four steps')"
                        :description="__('From search to keys in hand — every step validated so both sides of the trip are protected.')"
                    />

                    <a
                        href="{{ route('how-it-works') }}"
                        class="mt-8 inline-flex items-center gap-2 text-sm font-semibold text-brand-600 transition-colors hover:text-brand-700"
                    >
                        {{ __('See the full walkthrough') }}
                        <span aria-hidden="true">&rarr;</span>
                    </a>
                </div>

                <div>
                    <x-marketing.step number="1" :title="__('Search and compare')">
                        {{ __('Filter by body type, transmission, seats, and daily rate, or let the recommendation engine surface the closest matches to what you need.') }}
                    </x-marketing.step>

                    <x-marketing.step number="2" :title="__('Book and verify your identity')">
                        {{ __('Pick your dates and upload two valid government-issued IDs. Verification is one-time and usually clears in minutes — the rental company sees a confirmed identity before accepting.') }}
                    </x-marketing.step>

                    <x-marketing.step number="3" :title="__('Pay securely')">
                        {{ __('Pay with GCash, Maya, card, or bank transfer. Every payment is validated and confirmed before a reservation is held, and released in full if the rental company declines.') }}
                    </x-marketing.step>

                    <x-marketing.step number="4" :title="__('Drive, tracked and covered')" :last="true">
                        {{ __('Sign the digital rental contract at pickup. The trip is GPS-tracked and insured for its full duration, and closes out automatically on return.') }}
                    </x-marketing.step>
                </div>
            </div>
        </div>
    </section>

    {{-- Featured vehicles --}}
    <section class="border-t border-zinc-200 bg-zinc-50 py-20 lg:py-28">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <div class="flex flex-col gap-6 sm:flex-row sm:items-end sm:justify-between">
                <x-marketing.section-heading
                    align="left"
                    :eyebrow="__('Available now')"
                    :title="__('Featured vehicles')"
                    :description="__('A cross-section of what rental companies near you have listed this week.')"
                />

                <a
                    href="{{ route('vehicles.index') }}"
                    class="inline-flex shrink-0 items-center gap-2 rounded-lg border border-zinc-300 bg-white px-4 py-2.5 text-sm font-semibold text-zinc-700 transition hover:border-zinc-400 hover:bg-zinc-50"
                >
                    {{ __('Browse all vehicles') }}
                    <span aria-hidden="true">&rarr;</span>
                </a>
            </div>

            <div class="mt-10 grid gap-6 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($featured as $vehicle)
                    <x-marketing.vehicle-card :vehicle="$vehicle" />
                @endforeach
            </div>
        </div>
    </section>

    {{-- Trust & safety --}}
    <section class="bg-white py-20 lg:py-28">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <x-marketing.section-heading
                :eyebrow="__('Trust & safety')"
                :title="__('Nobody hands over keys to a stranger')"
                :description="__('Renting between private parties only works if both sides are accountable. These checks are not optional on CarHub.')"
            />

            <div class="mt-14 grid gap-6 sm:grid-cols-2 lg:grid-cols-4">
                <x-marketing.feature-card :title="__('Two valid IDs required')">
                    <x-slot:icon>
                        <svg class="size-5.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6.75h16.5a.75.75 0 0 1 .75.75v9a.75.75 0 0 1-.75.75H3.75a.75.75 0 0 1-.75-.75v-9a.75.75 0 0 1 .75-.75Zm10.5 3.75h4.5m-4.5 3h3" />
                            <circle cx="8.25" cy="11.25" r="1.75" />
                            <path stroke-linecap="round" d="M5.5 15.25c.4-1.1 1.45-1.75 2.75-1.75s2.35.65 2.75 1.75" />
                        </svg>
                    </x-slot:icon>
                    {{ __('Every renter submits two independent government-issued IDs before their first booking. No verification, no keys.') }}
                </x-marketing.feature-card>

                <x-marketing.feature-card :title="__('Verified rental companies')">
                    <x-slot:icon>
                        <svg class="size-5.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 3 4.5 6v6c0 4.4 3.1 8.2 7.5 9.4 4.4-1.2 7.5-5 7.5-9.4V6L12 3Z" />
                            <path stroke-linecap="round" stroke-linejoin="round" d="m9.5 12 1.9 1.9 3.6-3.8" />
                        </svg>
                    </x-slot:icon>
                    {{ __('Rental companies prove vehicle registration and identity before listing. Their rating, response time, and trip count are public on every listing.') }}
                </x-marketing.feature-card>

                <x-marketing.feature-card :title="__('Digital rental contract')">
                    <x-slot:icon>
                        <svg class="size-5.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M14.25 3v4.5a.75.75 0 0 0 .75.75h4.5M14.25 3H6.75a.75.75 0 0 0-.75.75v16.5a.75.75 0 0 0 .75.75h10.5a.75.75 0 0 0 .75-.75V8.25L14.25 3Z" />
                            <path stroke-linecap="round" d="M9 13.5h6M9 16.5h4" />
                        </svg>
                    </x-slot:icon>
                    {{ __('Both parties sign a contract that records condition, fuel level, mileage, and deposit at pickup and return. Disputes are settled against a record, not memory.') }}
                </x-marketing.feature-card>

                <x-marketing.feature-card :title="__('Insured every trip')">
                    <x-slot:icon>
                        <svg class="size-5.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 21c4.4-1.4 7.5-5.2 7.5-9.7V6.2L12 3 4.5 6.2v5.1c0 4.5 3.1 8.3 7.5 9.7Z" />
                            <path stroke-linecap="round" d="M12 9v6m-3-3h6" />
                        </svg>
                    </x-slot:icon>
                    {{ __('Third-party liability coverage and roadside assistance are included on every booking, with comprehensive cover available at checkout.') }}
                </x-marketing.feature-card>
            </div>
        </div>
    </section>

    {{-- For rental companies --}}
    <section class="border-y border-zinc-200 bg-zinc-50 py-20 lg:py-28">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <div class="grid items-center gap-14 lg:grid-cols-2 lg:gap-20">
                <div>
                    <x-marketing.section-heading
                        align="left"
                        :eyebrow="__('For rental companies')"
                        :title="__('Fill your fleet\'s empty days')"
                        :description="__('Get your rental company verified once, then post your vehicles straight to the marketplace and let CarHub handle the matching, the renter vetting, and the paperwork.')"
                    />

                    <ul class="mt-8 space-y-4">
                        @foreach ([
                            __('Suggested daily rates based on live local demand — override them any time.'),
                            __('Review every renter\'s verification status, rating, and trip history before you accept.'),
                            __('See your vehicle on a map for the duration of an active rental.'),
                            __('Payment held safely by CarHub and released to your GCash, Maya, or bank once the renter confirms they have the vehicle.'),
                        ] as $benefit)
                            <li class="flex gap-3">
                                <svg class="mt-0.5 size-5 shrink-0 text-brand-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" />
                                </svg>
                                <span class="text-base/7 text-zinc-600">{{ $benefit }}</span>
                            </li>
                        @endforeach
                    </ul>

                    <div class="mt-9 flex flex-wrap gap-3">
                        <a
                            href="{{ route('register', ['as' => 'company']) }}"
                            class="rounded-lg bg-brand-600 px-5 py-3 text-sm font-semibold text-white shadow-sm shadow-brand-600/25 transition hover:bg-brand-700"
                        >
                            {{ __('List your vehicle') }}
                        </a>
                        <a
                            href="{{ route('how-it-works') }}#for-companies"
                            class="rounded-lg border border-zinc-300 bg-white px-5 py-3 text-sm font-semibold text-zinc-700 transition hover:border-zinc-400"
                        >
                            {{ __('How it works for companies') }}
                        </a>
                    </div>
                </div>

                {{-- Live marketplace demand --}}
                @if ($demand)
                    <div class="glass-card p-6 sm:p-8" data-test="marketplace-demand">
                        <div class="flex flex-wrap items-start justify-between gap-4">
                            <div>
                                <p class="text-sm font-medium text-zinc-500">{{ __('Average daily rate on CarHub') }}</p>
                                <p class="mt-1 text-3xl font-bold tracking-tight text-zinc-900">&#8369;{{ number_format($demand['averageRate']) }}</p>
                            </div>
                            @if ($demand['requestChange'] !== null)
                                @php($busier = $demand['requestChange'] >= 0)
                                <span @class([
                                    'inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold ring-1',
                                    'bg-emerald-50 text-emerald-700 ring-emerald-200' => $busier,
                                    'bg-zinc-100 text-zinc-600 ring-zinc-200' => ! $busier,
                                ])>
                                    <svg @class(['size-3', 'rotate-180' => ! $busier]) viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                                        <path d="M12 4.5 20 16H4l8-11.5Z" />
                                    </svg>
                                    {{ __(':change% requests vs. the previous 30 days', ['change' => ($busier ? '+' : '').round($demand['requestChange'] * 100)]) }}
                                </span>
                            @endif
                        </div>

                        <p class="mt-4 text-sm/6 text-zinc-600">
                            {{ __('Across :vehicles listed by :companies.', [
                                'vehicles' => trans_choice('{1} :count vehicle|[2,*] :count vehicles', $demand['vehicles'], ['count' => number_format($demand['vehicles'])]),
                                'companies' => trans_choice('{1} :count rental company|[2,*] :count rental companies', $demand['companies'], ['count' => number_format($demand['companies'])]),
                            ]) }}
                        </p>

                        <div class="mt-6">
                            <p class="text-xs font-medium text-zinc-500">{{ __('Booking requests per week') }}</p>
                            <x-chart.columns class="mt-3" :data="$demand['weeklyRequests']" :value-label="__('Requests')" :period-label="__('Week of')" />
                        </div>

                        <dl class="mt-6 grid grid-cols-3 gap-4 border-t border-zinc-200 pt-6">
                            <div>
                                <dt class="text-xs text-zinc-500">{{ __('Requests') }}</dt>
                                <dd class="mt-1 text-lg font-semibold text-zinc-900">{{ number_format($demand['last30Days']['requests']) }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs text-zinc-500">{{ __('Booked days') }}</dt>
                                <dd class="mt-1 text-lg font-semibold text-zinc-900">{{ \Illuminate\Support\Number::format($demand['last30Days']['bookedDays'], maxPrecision: 1) }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs text-zinc-500">{{ __('Trips completed') }}</dt>
                                <dd class="mt-1 text-lg font-semibold text-brand-600">{{ number_format($demand['last30Days']['completedTrips']) }}</dd>
                            </div>
                        </dl>

                        <p class="mt-4 text-xs text-zinc-400">
                            {{ __('Live figures from bookings on CarHub over the last 30 days.') }}
                            @if ($demand['forecastRequests'] !== null)
                                {{ trans_choice('{0} No further requests are forecast for the next four weeks.|{1} About :count more request is forecast for the next four weeks.|[2,*] About :count more requests are forecast for the next four weeks.', $demand['forecastRequests'], ['count' => number_format($demand['forecastRequests'])]) }}
                            @endif
                        </p>
                    </div>
                @endif
            </div>
        </div>
    </section>

    {{-- Testimonials: renters' own reviews, shown once there are some --}}
    @if ($testimonials->isNotEmpty())
        <section class="bg-white py-20 lg:py-28" data-test="testimonials">
            <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
                <x-marketing.section-heading
                    :eyebrow="__('From the community')"
                    :title="__('What renters say after their trips')"
                    :description="$rating ? trans_choice('{1} Rated :average out of 5 in :count review.|[2,*] Rated :average out of 5 across :count reviews.', $rating['count'], ['average' => number_format($rating['average'], 1), 'count' => number_format($rating['count'])]) : null"
                />

                <div class="mt-14 grid gap-6 lg:grid-cols-3">
                    @foreach ($testimonials as $review)
                        <figure class="flex flex-col rounded-2xl border border-zinc-200 bg-white p-6">
                            <div class="flex gap-0.5" aria-label="{{ __(':rating out of 5 stars', ['rating' => $review->rating]) }}">
                                @for ($star = 1; $star <= 5; $star++)
                                    <svg @class(['size-4', 'text-amber-400' => $star <= $review->rating, 'text-zinc-200' => $star > $review->rating]) viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                                        <path d="M12 2.5 15 9l7 .8-5.2 4.7 1.5 6.9L12 17.9 5.7 21.4l1.5-6.9L2 9.8 9 9l3-6.5Z" />
                                    </svg>
                                @endfor
                            </div>

                            <blockquote class="mt-4 flex-1 text-base/7 text-zinc-700">
                                &ldquo;{{ $review->comment }}&rdquo;
                            </blockquote>

                            <figcaption class="mt-6 flex items-center gap-3 border-t border-zinc-100 pt-5">
                                <span class="flex size-10 items-center justify-center rounded-full bg-brand-50 text-sm font-semibold text-brand-700">
                                    {{ $review->reviewer->initials() }}
                                </span>
                                <span class="min-w-0">
                                    <span class="block truncate text-sm font-semibold text-zinc-900">{{ $review->reviewer->name }}</span>
                                    <span class="block truncate text-sm text-zinc-500">{{ __('Rented the :vehicle', ['vehicle' => $review->vehicle->name]) }} &middot; {{ $review->created_at?->format('M Y') }}</span>
                                </span>
                            </figcaption>
                        </figure>
                    @endforeach
                </div>
            </div>
        </section>
    @endif

    {{-- Final CTA --}}
    <section class="relative isolate overflow-hidden bg-linear-to-br from-brand-700 via-brand-600 to-brand-500 py-20 lg:py-24">
        <x-marketing.glow variant="cta" class="opacity-60" />

        <div class="relative mx-auto max-w-3xl px-4 text-center sm:px-6 lg:px-8">
            <h2 class="text-3xl font-bold tracking-tight text-balance text-white sm:text-4xl">
                {{ __('Your next trip is one search away') }}
            </h2>
            <p class="mx-auto mt-4 max-w-xl text-lg/8 text-pretty text-brand-100">
                {{ __('Join CarHub as a renter, or register your rental company and list your fleet.') }}
            </p>

            <div class="mt-9 flex flex-wrap items-center justify-center gap-3">
                <a
                    href="{{ route('vehicles.index') }}"
                    class="rounded-lg bg-white px-6 py-3 text-sm font-semibold text-brand-700 shadow-sm transition hover:bg-brand-50"
                >
                    {{ __('Find a vehicle') }}
                </a>
                <a
                    href="{{ route('register', ['as' => 'company']) }}"
                    class="rounded-lg border border-white/30 bg-white/10 px-6 py-3 text-sm font-semibold text-white backdrop-blur transition hover:bg-white/20"
                >
                    {{ __('List your vehicle') }}
                </a>
            </div>
        </div>
    </section>
</x-layouts::marketing>
