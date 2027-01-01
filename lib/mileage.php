<?php
declare(strict_types=1);

// Waiver of mileage expenses ("Abandon de frais kilométriques"), by calendar year: rules and
// calculations, checked by tools/mileage-check.php. Exact integers only: distances in tenths of a
// kilometre, rates in thousandths of a euro per kilometre, amounts in cents.

// Pilot phase: only these roles declare their own trips. To open the feature to other roles, change
// this list and RIGHTS_MATRIX together.
const MILEAGE_DECLARANT_ROLES = LOGISTICS_ROLES;

// Scale of each type of vehicle: lowest fiscal power of each row, and last kilometre of the first
// two brackets (a limit belongs to the lower bracket).
const MILEAGE_SCALE_ROWS = [
    'car' => [3, 4, 5, 6, 7],
    'motorcycle' => [1, 3, 6],
    'moped' => [0],
];
const MILEAGE_SCALE_LIMITS = [
    'car' => [5000, 20000],
    'motorcycle' => [3000, 6000],
    'moped' => [3000, 6000],
];
// Difference between two brackets at their limit, in thousandths of the amount, above which a typing
// mistake is likely (the published car scale stays below 3).
const MILEAGE_SCALE_MAX_JUMP = 10;

// A minor never declares: someone else was driving.
function app_can_declare_mileage(array $user): bool
{
    return in_array($user['role'] ?? null, MILEAGE_DECLARANT_ROLES, true) && ($user['minor'] ?? false) !== true;
}

// Tenths of a kilometre counted for a trip whose one-way distance is $oneWay.
function app_mileage_counted_distance(string $mode, string $direction, int $oneWay): int
{
    if ($oneWay < 0) {
        throw new InvalidArgumentException('Distance négative.');
    }
    return match ($mode) {
        'none' => 0,
        'car', 'bus' => match ($direction) {
            'round' => 2 * $oneWay,
            'out', 'back' => $oneWay,
        },
    };
}

// "0,529" or "0.529" => 529 thousandths of a euro; null when empty, negative or invalid.
function app_mileage_parse_rate(mixed $value): ?int
{
    if (!is_string($value) || preg_match('/^(\d{1,2})(?:[.,](\d{1,3}))?$/', trim($value), $match) !== 1) {
        return null;
    }
    return (int) $match[1] * 1000 + (int) str_pad($match[2] ?? '', 3, '0');
}

// Row of the scale for a fiscal power; null when the power is unknown.
function app_mileage_scale_row(string $type, ?int $power): ?int
{
    if ($type === 'moped') {
        return 0;
    }
    if ($power === null || $power < 1) {
        return null;
    }
    $rows = MILEAGE_SCALE_ROWS[$type];
    $row = $rows[0];
    foreach ($rows as $lowest) {
        $row = $power >= $lowest ? $lowest : $row;
    }
    return $row;
}

// Whether every cell of a table [row => [bracket => ['rate', 'fixed']]] can be used. Only the
// middle bracket has a fixed amount.
function app_mileage_table_is_complete(string $type, mixed $table): bool
{
    foreach (MILEAGE_SCALE_ROWS[$type] as $row) {
        for ($bracket = 0; $bracket < 3; $bracket++) {
            $rate = $table[$row][$bracket]['rate'] ?? null;
            $fixed = $table[$row][$bracket]['fixed'] ?? null;
            if (!is_int($rate) || $rate <= 0 || !is_int($fixed) || $fixed < 0 || ($bracket !== 1 && $fixed !== 0)) {
                return false;
            }
        }
    }
    return true;
}

// [[row, limit in km]] where the amount changes abruptly from one bracket to the next, in a
// complete table: a warning for whoever fills it, not an error.
function app_mileage_table_jumps(string $type, array $table): array
{
    $jumps = [];
    foreach (MILEAGE_SCALE_ROWS[$type] as $row) {
        foreach (MILEAGE_SCALE_LIMITS[$type] as $bracket => $limit) {
            // rate (thousandths) × km / 10 = cents.
            [$before, $after] = array_map(
                static fn (array $cell): int => intdiv($limit * $cell['rate'], 10) + $cell['fixed'],
                [$table[$row][$bracket], $table[$row][$bracket + 1]]
            );
            if (abs($after - $before) * 1000 > $before * MILEAGE_SCALE_MAX_JUMP) {
                $jumps[] = [$row, $limit];
            }
        }
    }
    return $jumps;
}

// Amount of a vehicle for its whole year, in cents, rounded once. $vehicle: 'type', 'power',
// 'electric'. Null when the scale does not cover this vehicle ("en attente du barème").
function app_mileage_vehicle_amount(array $scale, array $vehicle, int $distance): ?int
{
    $type = $vehicle['type'] ?? '';
    if ($distance < 0 || !isset(MILEAGE_SCALE_ROWS[$type]) || !app_mileage_table_is_complete($type, $scale[$type] ?? null)) {
        return null;
    }
    $row = app_mileage_scale_row($type, $vehicle['power'] ?? null);
    $electric = ($vehicle['electric'] ?? false) === true;
    $percent = $electric ? ($scale['electric_percent'] ?? null) : 0;
    if ($row === null || !is_int($percent) || $percent < 0) {
        return null;
    }
    if ($distance === 0) {
        return 0;
    }
    [$first, $second] = MILEAGE_SCALE_LIMITS[$type];
    $bracket = $distance <= $first * 10 ? 0 : ($distance <= $second * 10 ? 1 : 2);
    $cell = $scale[$type][$row][$bracket];
    // Ten-thousandths of a cent, then rounded to the nearest cent.
    $exact = ($distance * $cell['rate'] + $cell['fixed'] * 100) * (100 + $percent);
    return intdiv($exact + 5000, 10000);
}

// Shares $amount between trips in proportion to their distances [key => tenths of km]. The cents
// left go to the largest remainders, so the shares always add up to $amount.
function app_mileage_share_amount(int $amount, array $distances): array
{
    $total = array_sum($distances);
    if ($total <= 0) {
        return array_map(static fn (): int => 0, $distances);
    }
    $shares = [];
    $remainders = [];
    foreach ($distances as $key => $distance) {
        $shares[$key] = intdiv($amount * $distance, $total);
        $remainders[$key] = $amount * $distance % $total;
    }
    arsort($remainders);
    foreach (array_slice(array_keys($remainders), 0, $amount - array_sum($shares)) as $key) {
        $shares[$key]++;
    }
    return $shares;
}

// Totals of a year. $trips: [key => ['vehicle_id', 'mode', 'direction', 'distance' (one way)]];
// $vehicles: [id => vehicle]. Brackets apply to each vehicle separately. An amount is null while a
// vehicle that was used has no scale.
function app_mileage_totals(array $trips, array $vehicles, array $scale): array
{
    $byVehicle = [];
    $result = ['distance' => 0, 'amount' => 0, 'vehicles' => [], 'trips' => []];
    foreach ($trips as $key => $trip) {
        $distance = app_mileage_counted_distance($trip['mode'], $trip['direction'], $trip['distance']);
        $result['trips'][$key] = ['distance' => $distance, 'amount' => 0];
        if ($trip['mode'] !== 'none') {
            $byVehicle[$trip['vehicle_id']][$key] = $distance;
        }
    }
    foreach ($byVehicle as $id => $distances) {
        $distance = array_sum($distances);
        $amount = app_mileage_vehicle_amount($scale, $vehicles[$id] ?? [], $distance);
        $shares = $amount === null ? [] : app_mileage_share_amount($amount, $distances);
        foreach (array_keys($distances) as $key) {
            $result['trips'][$key]['amount'] = $shares[$key] ?? null;
        }
        $result['vehicles'][$id] = ['distance' => $distance, 'amount' => $amount];
        $result['distance'] += $distance;
        $result['amount'] = $amount === null || $result['amount'] === null ? null : $result['amount'] + $amount;
    }
    return $result;
}

// Place of a date in the declaration of $user for $year: null when it is not proposed, otherwise
// the list of what is missing ('location', 'status', 'response'), empty when it can be declared.
// A date belongs to the year of its first day and is past once its last day is over.
function app_mileage_event_gaps(array $user, array $event, int $year, DateTimeImmutable $today): ?array
{
    $first = app_parse_date($event['date'] ?? null);
    $last = app_parse_date($event['end_date'] ?? null) ?? $first;
    $status = $event['status'] ?? null;
    $response = app_attendance_response($event['attendance'] ?? null, (string) ($user['id'] ?? ''));
    if ($first === null || (int) $first->format('Y') !== $year || $last->format('Y-m-d') >= $today->format('Y-m-d')
        || ($event['mileage'] ?? null) !== 'eligible'
        || in_array($status, ['cancelled', 'refused'], true)
        || $response === 'absent'
        || !app_user_can_see_event($user, $event)
        // Logisticians and administrators see every date: keep only those that concern them.
        || ($response !== 'present' && !app_user_concerned_by_event($user, $event))) {
        return null;
    }
    $gaps = [];
    if (trim((string) ($event['location'] ?? '')) === '') {
        $gaps[] = 'location';
    }
    if (!in_array($status, ['confirmed', 'completed', 'information'], true)) {
        $gaps[] = 'status';
    }
    if ($response !== 'present') {
        $gaps[] = 'response';
    }
    return $gaps;
}
