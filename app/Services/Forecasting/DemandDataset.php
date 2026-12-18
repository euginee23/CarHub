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
     * The dataset's column names, its first row, and a guess at which columns hold
     * the date, the car class and a count, so the admin picks columns from a list
     * instead of typing their names (one typed a date, "10-12-22", as the column).
     *
     * @return array{columns: list<string>, sample: array<string, string>, date: string|null, type: string|null, count: string|null}
     */
    public function inspect(string $path, int $sampleRows = 50): array
    {
        $inspection = ['columns' => [], 'sample' => [], 'date' => null, 'type' => null, 'count' => null];

        if (! is_file($path) || ! is_readable($path)) {
            return $inspection;
        }

        $file = new SplFileObject($path);
        $file->setFlags(SplFileObject::READ_CSV | SplFileObject::SKIP_EMPTY | SplFileObject::READ_AHEAD | SplFileObject::DROP_NEW_LINE);

        $rows = [];

        foreach ($file as $row) {
            if (! is_array($row) || $row === [null]) {
                continue;
            }

            $rows[] = array_map(fn ($value) => trim((string) $value, " \t\n\r\0\x0B\u{FEFF}\""), $row);

            if (count($rows) > $sampleRows) {
                break;
            }
        }

        $header = array_shift($rows) ?? [];
        $columns = array_filter($header, fn (string $name) => $name !== '');

        if ($columns === []) {
            return $inspection;
        }

        $values = [];

        foreach ($columns as $index => $name) {
            $values[$name] = array_values(array_filter(array_map(fn (array $row) => $row[$index] ?? '', $rows), fn (string $value) => $value !== ''));
        }

        $inspection['columns'] = array_values(array_unique($columns));
        $inspection['sample'] = collect($columns)->mapWithKeys(fn (string $name, int $index) => [$name => mb_strimwidth($rows[0][$index] ?? '', 0, 40, '…')])->all();

        $dates = array_filter($inspection['columns'], fn (string $name) => $values[$name] !== [] && collect($values[$name])->every(fn (string $value) => $this->looksLikeDate($value)));
        $inspection['date'] = $this->firstNamed($dates, '/date|day|time|pickup|start|booked/i') ?? (array_values($dates)[0] ?? null);

        $numbers = array_filter($inspection['columns'], fn (string $name) => $name !== $inspection['date'] && $values[$name] !== [] && collect($values[$name])->every(fn (string $value) => is_numeric($value)));
        $inspection['count'] = $this->firstNamed($numbers, '/demand|count|bookings?|rentals?|requests?|orders?|trips?|qty|quantity|volume|total|number/i');

        $labels = array_filter($inspection['columns'], fn (string $name) => $name !== $inspection['date'] && ! in_array($name, $numbers, true) && collect($values[$name])->contains(fn (string $value) => $this->matchType($value) !== null));
        $inspection['type'] = $this->firstNamed($labels, '/class|type|category|segment|body|vehicle|car|model/i') ?? (array_values($labels)[0] ?? null);

        return $inspection;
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
     * Whether a value reads as a date: it has a date separator or a month name, so
     * plain numbers such as an hour or a count are never taken for one.
     */
    protected function looksLikeDate(string $value): bool
    {
        return preg_match('/^\d{8}$|[-\/.:]|[a-z]{3}/i', $value) === 1 && $this->parseDay($value) !== null;
    }

    /**
     * The first of these columns whose name matches the pattern.
     *
     * @param  array<int, string>  $columns
     */
    protected function firstNamed(array $columns, string $pattern): ?string
    {
        foreach ($columns as $name) {
            if (preg_match($pattern, $name) === 1) {
                return $name;
            }
        }

        return null;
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
