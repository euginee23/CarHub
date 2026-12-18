<?php

namespace App\Support;

use App\Enums\UserRole;
use App\Models\User;

/**
 * The areas of the signed-in app and the pages in each. The top navigation's
 * account menu and every page's section tabs are both built from this list.
 */
class AppNavigation
{
    /**
     * The areas the user can reach, in display order. Each kind of account has
     * exactly one working area — renting, company, or administration — plus
     * their account settings.
     *
     * @return array<string, array{label: string, links: array<int, array{label: string, route: string, active: string}>}>
     */
    public static function sections(User $user): array
    {
        $area = match ($user->role) {
            UserRole::Admin => ['admin' => self::adminSection()],
            UserRole::Company => ['company' => self::companySection($user)],
            UserRole::Renter => ['renting' => self::rentingSection($user)],
        };

        return [...$area, 'account' => self::accountSection($user)];
    }

    /**
     * The renting area, for renter accounts. Until two IDs are approved it only
     * holds their ID verification.
     *
     * @return array{label: string, links: array<int, array{label: string, route: string, active: string}>}
     */
    protected static function rentingSection(User $user): array
    {
        if (! $user->hasVerifiedIdentity()) {
            return [
                'label' => __('Renting'),
                'links' => [
                    ['label' => __('ID verification'), 'route' => 'identity.edit', 'active' => 'identity.edit'],
                ],
            ];
        }

        return [
            'label' => __('Renting'),
            'links' => [
                ['label' => __('Overview'), 'route' => 'renter.dashboard', 'active' => 'renter.dashboard'],
                ['label' => __('My trips'), 'route' => 'trips.index', 'active' => 'trips.*'],
                ['label' => __('Payment history'), 'route' => 'renter.payments', 'active' => 'renter.payments'],
                ['label' => __('ID verification'), 'route' => 'identity.edit', 'active' => 'identity.edit'],
            ],
        ];
    }

    /**
     * The company area, for rental company accounts. Until the company is
     * verified it only holds its verification application.
     *
     * @return array{label: string, links: array<int, array{label: string, route: string, active: string}>}
     */
    protected static function companySection(User $user): array
    {
        if (! $user->isVerifiedCompany()) {
            return [
                'label' => __('Company'),
                'links' => [
                    ['label' => __('Company verification'), 'route' => 'company.apply', 'active' => 'company.apply'],
                ],
            ];
        }

        return [
            'label' => __('Company'),
            'links' => [
                ['label' => __('Overview'), 'route' => 'company.dashboard', 'active' => 'company.dashboard'],
                ['label' => __('My vehicles'), 'route' => 'company.vehicles.index', 'active' => 'company.vehicles.*'],
                ['label' => __('Your trackers'), 'route' => 'company.trackers.index', 'active' => 'company.trackers.*'],
                ['label' => __('Booking requests'), 'route' => 'company.bookings.index', 'active' => 'company.bookings.*'],
                ['label' => __('History'), 'route' => 'company.history', 'active' => 'company.history'],
                ['label' => __('Payouts'), 'route' => 'company.payouts', 'active' => 'company.payouts'],
                ['label' => __('Rental contract'), 'route' => 'company.contract', 'active' => 'company.contract'],
                ['label' => __('Verification'), 'route' => 'company.apply', 'active' => 'company.apply'],
            ],
        ];
    }

    /**
     * The administration area.
     *
     * @return array{label: string, links: array<int, array{label: string, route: string, active: string}>}
     */
    protected static function adminSection(): array
    {
        return [
            'label' => __('Administration'),
            'links' => [
                ['label' => __('Overview'), 'route' => 'admin.dashboard', 'active' => 'admin.dashboard'],
                ['label' => __('Reports'), 'route' => 'admin.reports', 'active' => 'admin.reports'],
                ['label' => __('Demand forecast'), 'route' => 'admin.forecast', 'active' => 'admin.forecast'],
                ['label' => __('Bookings'), 'route' => 'admin.bookings.index', 'active' => 'admin.bookings.*'],
                ['label' => __('Payments'), 'route' => 'admin.payments.index', 'active' => 'admin.payments.*'],
                ['label' => __('Payouts'), 'route' => 'admin.payouts', 'active' => 'admin.payouts'],
                ['label' => __('Refunds'), 'route' => 'admin.refunds', 'active' => 'admin.refunds'],
                ['label' => __('Vehicles'), 'route' => 'admin.vehicles.index', 'active' => 'admin.vehicles.*'],
                ['label' => __('Trackers'), 'route' => 'admin.trackers.index', 'active' => 'admin.trackers.*'],
                ['label' => __('Users'), 'route' => 'admin.users', 'active' => 'admin.users'],
                ['label' => __('Company applications'), 'route' => 'admin.company-applications', 'active' => 'admin.company-applications'],
                ['label' => __('ID reviews'), 'route' => 'admin.id-reviews', 'active' => 'admin.id-reviews'],
                ['label' => __('History'), 'route' => 'admin.history', 'active' => 'admin.history'],
            ],
        ];
    }

    /**
     * The account settings area, shared by everyone; administrators also get System settings.
     *
     * @return array{label: string, links: array<int, array{label: string, route: string, active: string}>}
     */
    protected static function accountSection(User $user): array
    {
        return [
            'label' => __('Account'),
            'links' => [
                ['label' => __('Profile'), 'route' => 'profile.edit', 'active' => 'profile.edit'],
                ['label' => __('Notifications'), 'route' => 'notifications.index', 'active' => 'notifications.index'],
                ...($user->isAdmin() ? [['label' => __('System settings'), 'route' => 'system.edit', 'active' => 'system.edit']] : []),
                ['label' => __('Security'), 'route' => 'security.edit', 'active' => 'security.edit'],
            ],
        ];
    }

    /**
     * The user's areas as top-level header links: each goes to the area's first
     * page and stays highlighted on every page inside it. Account settings live
     * in the account menu instead.
     *
     * @return array<int, array{label: string, route: string, active: array<int, string>}>
     */
    public static function areas(User $user): array
    {
        $areas = [];

        foreach (self::sections($user) as $key => $section) {
            if ($key === 'account') {
                continue;
            }

            $areas[] = [
                'label' => $section['label'],
                'route' => $section['links'][0]['route'],
                'active' => array_column($section['links'], 'active'),
            ];
        }

        return $areas;
    }

    /**
     * The key of the area the current page belongs to, if any.
     *
     * @param  array<string, array{label: string, links: array<int, array{label: string, route: string, active: string}>}>  $sections
     */
    public static function currentSection(array $sections): ?string
    {
        foreach ($sections as $key => $section) {
            foreach ($section['links'] as $link) {
                if (request()->routeIs($link['active'])) {
                    return $key;
                }
            }
        }

        return null;
    }
}
