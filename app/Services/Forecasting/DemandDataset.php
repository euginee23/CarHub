<?php

namespace App\Services\Forecasting;

use App\Enums\VehicleStatus;
use App\Enums\VehicleType;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use SplFileObject;
use Throwable;

/**
 * Reads a public car rental dataset (for example one downloaded from Kaggle) as
 * daily booking requests per body type, so the LSTM has years of history to
 * learn from while CarHub's own is still short.
 *
 * The dataset is a CSV with one row per booking (or a count column). Its dates
 * are moved forward by whole weeks so it ends just before today: weekdays still
 * line up, and the forecast continues from today. Body types are read from a
 * column when there is one; otherwise each day's total is split across body
 * types in proportion to CarHub's listed fleet.
 */
class DemandDataset
{
    /**
     * The most recent days of a dataset that are kept, so training stays quick.
     */
    public const int MAX_DAYS = 1095;

    /**
     * Whole words in a dataset's car class that mean each body type, checked in
     * this order so "mini van" is an MPV before "van" can match it.
     *
     * @var array<string, array<int, string>>
     */
    protected const array TYPE_WORDS = [
        'MPV' => ['mpv', 'minivan', 'mini van', 'people carrier', '7 seater', '7-seater', 'multi-purpose'],
        'SUV' => ['suv', 'crossover', '4x4', 'jeep', 'off-road', 'offroad'],
        'Pickup' => ['pickup', 'pick-up', 'pick up', 'truck'],
        'Van' => ['van', 'minibus', 'bus', 'cargo', 'shuttle'],
        'Hatchback' => ['hatch', 'hatchback', 'mini', 'economy', 'subcompact', 'small', 'city car'],
        'Sedan' => ['sedan', 'saloon', 'compact', 'intermediate', 'standard', 'midsize', 'mid-size', 'full', 'fullsize', 'full-size', 'premium', 'luxury', 'executive'],
    ];

    /**
     * How many rows were used, and how many were skipped and why, after load().
     *
     * @var array{rows: int, skipped_dates: int, skipped_types: int, first_day: string|null, last_day: string|null, shifted_days: int}
     */
    public array $summary = ['rows' => 0, 'skipped_dates' => 0, 'skipped_types' => 0, 'first_day' => null, 'last_day' => null, 'shifted_days' => 0];

    /**
     * Read the dataset as [Y-m-d => [body type => requests]], oldest first, ending
     * within a week before $lastDay.
     *
     * @return array<string, array<string, float>>
     *
     * @throws InvalidArgumentException When the file or a named column is missing.
     */
    public function load(string $path, CarbonImmutable $lastDay, string $dateColumn = 'date', ?string $typeColumn = null, ?string $countColumn = null): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new InvalidArgumentException(__('The dataset file :path cannot be read.', ['path' => $path]));
        }

        $file = new SplFileObject($path);
        $file->setFlags(SplFileObject::READ_CSV | SplFileObject::SKIP_EMPTY | SplFileObject::READ_AHEAD | SplFileObject::DROP_NEW_LINE);

        $file->rewind();
        $firstRow = $file->current();

        if (! is_array($firstRow)) {
            throw new InvalidArgumentException(__('No usable rows were found in the dataset. Check the column names.'));
        }

        $header = array_map(fn ($name) => mb_strtolower(trim((string) $name, " \t\n\r\0\x0B\u{FEFF}\"")), $firstRow);
        $columns = [
            'date' => $this->columnIndex($header, $dateColumn),
            'type' => $typeColumn === null ? null : $this->columnIndex($header, $typeColumn),
            'count' => $countColumn === null ? null : $this->columnIndex($header, $countColumn),
        ];

        $totals = [];
        $this->summary = ['rows' => 0, 'skipped_dates' => 0, 'skipped_types' => 0, 'first_day' => null, 'last_day' => null, 'shifted_days' => 0];

        foreach ($file as $line => $row) {
            // The header is the first line; blank lines come through as [null].
            if ($line === 0 || ! is_array($row) || $row === [null]) {
                continue;
            }

            $day = $this->parseDay($row[$columns['date']] ?? null);

            if ($day === null) {
                $this->summary['skipped_dates']++;

                continue;
            }

            $type = $columns['type'] === null ? '*' : $this->matchType((string) ($row[$columns['type']] ?? ''))?->value;

            if ($type === null) {
                $this->summary['skipped_types']++;

                continue;
            }

            $count = $columns['count'] === null ? 1.0 : (float) ($row[$columns['count']] ?? 0);
            $totals[$day][$type] = ($totals[$day][$type] ?? 0.0) + max(0.0, $count);
            $this->summary['rows']++;
        }

        if ($totals === []) {
            throw new InvalidArgumentException(__('No usable rows were found in the dataset. Check the column names.'));
        }

        return $this->redate($this->splitTotals($totals, $columns['type'] === null), $lastDay);
    }

    /**
     * The body type a dataset's car class or category means, if any.
     */
    public function matchType(string $label): ?VehicleType
    {
        $label = mb_strtolower(trim($label));

        if ($label === '') {
            return null;
        }

        foreach (self::TYPE_WORDS as $type => $words) {
            foreach ($words as $word) {
                if (preg_match('/(?<![\p{L}\d])'.preg_quote($word, '/').'s?(?![\p{L}\d])/u', $label) === 1) {
                    return VehicleType::from($type);
                }
            }
        }

        return null;
    }

    /**
     * The position of a column in the header, by name, ignoring case.
     *
     * @param  array<int, string>  $header
     *
     * @throws InvalidArgumentException
     */
    protected function columnIndex(array $header, string $name): int
    {
        $index = array_search(mb_strtolower(trim($name)), $header, true);

        if ($index === false) {
            throw new InvalidArgumentException(__('The dataset has no ":column" column. Its columns are: :columns.', ['column' => $name, 'columns' => implode(', ', $header)]));
        }

        return (int) $index;
    }

    /**
     * A dataset date or timestamp as Y-m-d, or null when it is not one.
     */
    protected function parseDay(mixed $value): ?string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->toDateString();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Every day's requests per body type. A dataset without body types has each
     * day's total split by the share of each type in CarHub's listed fleet
     * (evenly when nothing is listed yet).
     *
     * @param  array<string, array<string, float>>  $totals
     * @return array<string, array<string, float>>
     */
    protected function splitTotals(array $totals, bool $untyped): array
    {
        $types = array_map(fn (VehicleType $type) => $type->value, VehicleType::cases());
        $shares = $untyped ? $this->fleetShares() : [];

        return array_map(function (array $counts) use ($types, $untyped, $shares): array {
            return collect($types)->mapWithKeys(fn (string $type) => [
                $type => round($untyped ? ($counts['*'] ?? 0.0) * $shares[$type] : ($counts[$type] ?? 0.0), 3),
            ])->all();
        }, $totals);
    }

    /**
     * Each body type's share of CarHub's listed vehicles.
     *
     * @return array<string, float>
     */
    protected function fleetShares(): array
    {
        $types = array_map(fn (VehicleType $type) => $type->value, VehicleType::cases());
        $listed = Vehicle::where('status', VehicleStatus::Listed)->toBase()->selectRaw('type, count(*) as total')->groupBy('type')->pluck('total', 'type');
        $fleet = (int) $listed->sum();

        return collect($types)->mapWithKeys(fn (string $type) => [
            $type => $fleet > 0 ? (int) ($listed[$type] ?? 0) / $fleet : 1 / count($types),
        ])->all();
    }

    /**
     * Fill missing days with zero, keep the most recent MAX_DAYS, and move the
     * dates forward by whole weeks so the dataset ends within a week before $lastDay.
     *
     * @param  array<string, array<string, float>>  $days
     * @return array<string, array<string, float>>
     */
    protected function redate(array $days, CarbonImmutable $lastDay): array
    {
        ksort($days);

        $first = CarbonImmutable::parse(array_key_first($days));
        $last = CarbonImmutable::parse(array_key_last($days));
        $first = $first->max($last->subDays(self::MAX_DAYS - 1));

        $shift = $last->lte($lastDay) ? 7 * intdiv((int) $last->diffInDays($lastDay), 7) : -7 * (int) ceil($lastDay->diffInDays($last) / 7);
        $empty = array_fill_keys(array_map(fn (VehicleType $type) => $type->value, VehicleType::cases()), 0.0);

        $history = [];

        for ($day = $first; $day->lte($last); $day = $day->addDay()) {
            $history[$day->addDays($shift)->toDateString()] = $days[$day->toDateString()] ?? $empty;
        }

        $this->summary['first_day'] = $first->toDateString();
        $this->summary['last_day'] = $last->toDateString();
        $this->summary['shifted_days'] = $shift;

        return $history;
    }
}
