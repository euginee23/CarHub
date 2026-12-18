<?php

namespace App\Services\Reports;

use App\Enums\BookingStatus;
use App\Enums\IdentityStatus;
use App\Models\Booking;
use App\Models\DemandForecast;
use App\Models\Review;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The real figures behind the public home page: what is on the marketplace,
 * how busy it has been, and what renters said after their trips. Nothing here
 * is made up, so a section without data yet comes back empty and the page
 * leaves it out.
 */
class MarketplaceHighlights
{
    /**
     * Headline counts for the trust strip.
     *
     * @return array{vehicles: int, companies: int, verifiedRenters: int, completedTrips: int}
     */
    public function totals(): array
    {
        return [
            'vehicles' => Vehicle::listed()->count(),
            'companies' => Vehicle::listed()->distinct()->count('company_id'),
            'verifiedRenters' => User::withIdentityStatus(IdentityStatus::Approved)->whereNull('suspended_at')->count(),
            'completedTrips' => Booking::where('status', BookingStatus::Completed)->count(),
        ];
    }

    /**
     * The average rating renters have given, or null before the first review.
     *
     * @return array{average: float, count: int}|null
     */
    public function rating(): ?array
    {
        $count = Review::count();

        if ($count === 0) {
            return null;
        }

        return ['average' => round((float) Review::avg('rating'), 1), 'count' => $count];
    }

    /**
     * The newest favourable reviews that say something, of vehicles still listed.
     *
     * @return Collection<int, Review>
     */
    public function testimonials(int $limit = 3): Collection
    {
        return Review::query()
            ->with(['reviewer', 'vehicle'])
            ->where('rating', '>=', 4)
            ->whereNotNull('comment')
            ->where('comment', '!=', '')
            ->whereIn('vehicle_id', Vehicle::listed()->select('id'))
            ->whereHas('reviewer', fn (Builder $reviewers) => $reviewers->whereNull('suspended_at'))
            ->latest()
            ->take($limit)
            ->get();
    }

    /**
     * Marketplace demand for the pitch to rental companies: the going daily rate,
     * booking requests per week (keyed by the Monday that starts each week), the
     * last 30 days at a glance, and the change in requests against the 30 days
     * before. Null while nothing is listed.
     *
     * @return array{averageRate: int, vehicles: int, companies: int, weeklyRequests: array<string, int>, requestChange: float|null, last30Days: array{requests: int, bookedDays: float, completedTrips: int}, forecastRequests: int|null}|null
     */
    public function demand(int $weeks = 12): ?array
    {
        $averageRate = Vehicle::listed()->avg('price_per_day');

        if ($averageRate === null) {
            return null;
        }

        $today = CarbonImmutable::today();
        $recent = new RentalReports($today->subDays(29), $today);
        $requests = $recent->bookingsCreated()->count();
        $previousRequests = (new RentalReports($today->subDays(59), $today->subDays(30)))->bookingsCreated()->count();

        $weeklyRequests = collect((new RentalReports($today->subWeeks($weeks - 1)->startOfWeek(), $today))->dailyBookings())
            ->groupBy(fn (int $count, string $day) => CarbonImmutable::parse($day)->startOfWeek()->toDateString(), preserveKeys: true)
            ->map(fn ($days) => (int) $days->sum())
            ->all();

        // A forecast learned from a public dataset is at that company's scale, not CarHub's, so the home page leaves it out.
        $forecast = DemandForecast::whereBetween('date', [$today->toDateString(), $today->addDays(27)->toDateString()])
            ->get(['predicted_requests', 'meta'])
            ->filter(fn (DemandForecast $row) => ($row->meta['source'] ?? 'carhub') === 'carhub');

        return [
            'averageRate' => (int) round((float) $averageRate),
            'vehicles' => Vehicle::listed()->count(),
            'companies' => Vehicle::listed()->distinct()->count('company_id'),
            'weeklyRequests' => $weeklyRequests,
            'requestChange' => $previousRequests > 0 ? round(($requests - $previousRequests) / $previousRequests, 2) : null,
            'last30Days' => [
                'requests' => $requests,
                'bookedDays' => round((float) collect($recent->demandByType())->sum('rentedDays'), 1),
                'completedTrips' => Booking::where('status', BookingStatus::Completed)->whereBetween('return_at', [$recent->from, $recent->to])->count(),
            ],
            'forecastRequests' => $forecast->isNotEmpty() ? (int) round((float) $forecast->sum('predicted_requests')) : null,
        ];
    }
}
