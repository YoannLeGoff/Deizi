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

// Eligibility of a date ("mileage" in events.json; absent = to decide).
const MILEAGE_ELIGIBILITY = ['undecided' => 'À décider', 'eligible' => 'Éligible', 'not_eligible' => 'Non éligible'];
// Tabs of mileage-admin.php.
const MILEAGE_TABS = ['eligibilite' => 'Éligibilité des dates', 'baremes' => 'Barèmes', 'reglages' => 'Réglages'];
const MILEAGE_DECLARATION_STATUSES = ['draft', 'submitted', 'returned', 'accepted'];
const MILEAGE_MODES = ['car', 'bus', 'none'];
const MILEAGE_DIRECTIONS = ['round', 'out', 'back'];
const MILEAGE_DEFAULT_MISSIONS = ['Encadrement', 'Réunion', 'Transport de matériel', 'Organisation'];
// Accepted declarations are kept at least this long (LPF, art. L102 E).
const MILEAGE_MIN_RETENTION_YEARS = 6;
// Entries of the audit journal ("kind": "mileage"): who did what for which year and member, never
// a town or an amount. Changes of eligibility are recorded with the other fields of the date.
const MILEAGE_LOG_ACTIONS = [
    'submit' => 'Déclaration de frais transmise',
    'accept' => 'Déclaration de frais acceptée',
    'return' => 'Déclaration de frais renvoyée',
    'exclude' => 'Trajet écarté d’une déclaration de frais',
    'account' => 'Abandon de frais comptabilisé',
    'archive' => 'Déclaration de frais archivée consultée',
    'scale' => 'Barème kilométrique modifié',
    'settings' => 'Réglages des frais kilométriques modifiés',
];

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
        || app_event_mileage($event) !== 'eligible'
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

function app_event_mileage(array $event): string
{
    $value = $event['mileage'] ?? null;
    return is_string($value) && isset(MILEAGE_ELIGIBILITY[$value]) ? $value : 'undecided';
}

// data/mileage.json, every field checked. For reading only: a change is made to the stored entry
// inside update_json_file(), so that what this version does not understand is never lost.
function app_mileage_read(): array
{
    return app_mileage_normalize(read_json_file(app_data_path('mileage.json')));
}

function app_mileage_normalize(array $raw): array
{
    $list = static fn (mixed $value): array => is_array($value) ? array_filter($value, 'is_array') : [];
    $data = ['profiles' => [], 'scales' => [], 'declarations' => [], 'settings' => app_mileage_normalize_settings($raw['settings'] ?? null), 'distances' => []];
    foreach ($list($raw['profiles'] ?? null) as $userId => $profile) {
        $data['profiles'][$userId] = ['city' => app_mileage_normalize_city($profile['city'] ?? null), 'vehicles' => app_mileage_normalize_vehicles($profile['vehicles'] ?? null)];
    }
    foreach ($list($raw['scales'] ?? null) as $year => $scale) {
        if (app_mileage_is_year($year)) {
            $data['scales'][$year] = app_mileage_normalize_scale($scale);
        }
    }
    $seen = [];
    foreach ($list($raw['declarations'] ?? null) as $declaration) {
        $declaration = app_mileage_normalize_declaration($declaration);
        // One declaration per member and year: the first one counts.
        if ($declaration !== null && !isset($seen[$declaration['user_id']][$declaration['year']])) {
            $seen[$declaration['user_id']][$declaration['year']] = true;
            $data['declarations'][$declaration['id']] = $declaration;
        }
    }
    foreach ($list($raw['distances'] ?? null) as $key => $distance) {
        if (is_int($distance['distance'] ?? null) && $distance['distance'] >= 0) {
            $data['distances'][$key] = $distance;
        }
    }
    return $data;
}

function app_mileage_is_year(mixed $year): bool
{
    return is_int($year) && $year >= 2000 && $year <= 2100;
}

function app_mileage_text(mixed $value): string
{
    return is_string($value) ? trim($value) : '';
}

// Town: name and postcode; INSEE code and position when it was chosen in the official list.
function app_mileage_normalize_city(mixed $city): ?array
{
    $name = app_mileage_text($city['name'] ?? null);
    $postcode = app_mileage_text($city['postcode'] ?? null);
    if ($name === '' || preg_match('/^\d{5}$/', $postcode) !== 1) {
        return null;
    }
    $coordinates = app_mileage_text($city['coordinates'] ?? null);
    return [
        'name' => $name,
        'postcode' => $postcode,
        'insee' => app_mileage_text($city['insee'] ?? null),
        'coordinates' => app_parse_coordinates($coordinates) !== null ? $coordinates : '',
    ];
}

function app_mileage_normalize_vehicles(mixed $vehicles): array
{
    $result = [];
    foreach (is_array($vehicles) ? $vehicles : [] as $vehicle) {
        $id = $vehicle['id'] ?? null;
        $type = $vehicle['type'] ?? null;
        if (!is_string($id) || $id === '' || !is_string($type) || !isset(MILEAGE_SCALE_ROWS[$type])) {
            continue;
        }
        $power = $vehicle['power'] ?? null;
        $result[$id] = [
            'id' => $id,
            'label' => mb_substr(app_mileage_text($vehicle['label'] ?? null), 0, 60),
            'type' => $type,
            // An unreadable power is unknown: the amount then stays pending.
            'power' => $type !== 'moped' && is_int($power) && $power >= 1 && $power <= 99 ? $power : null,
            'electric' => ($vehicle['electric'] ?? false) === true,
        ];
    }
    return $result;
}

// A scale is only active with a complete car table and its source; otherwise it is a draft.
function app_mileage_normalize_scale(array $scale): array
{
    $percent = $scale['electric_percent'] ?? null;
    $result = [
        'source' => app_mileage_text($scale['source'] ?? null),
        'published_on' => app_parse_date($scale['published_on'] ?? null)?->format('Y-m-d') ?? '',
        'applies_to' => app_mileage_text($scale['applies_to'] ?? null),
        'provisional' => ($scale['provisional'] ?? false) === true,
        'electric_percent' => is_int($percent) && $percent >= 0 && $percent <= 100 ? $percent : null,
        'updated_at' => app_mileage_text($scale['updated_at'] ?? null),
        'updated_by' => app_mileage_text($scale['updated_by'] ?? null),
        'revision' => is_int($scale['revision'] ?? null) ? $scale['revision'] : 0,
    ];
    foreach (MILEAGE_SCALE_ROWS as $type => $rows) {
        foreach ($rows as $row) {
            for ($bracket = 0; $bracket < 3; $bracket++) {
                $cell = $scale[$type][$row][$bracket] ?? null;
                $rate = $cell['rate'] ?? null;
                $fixed = $cell['fixed'] ?? null;
                $result[$type][$row][$bracket] = ['rate' => is_int($rate) ? $rate : null, 'fixed' => is_int($fixed) ? $fixed : null];
            }
        }
    }
    $result['status'] = ($scale['status'] ?? null) === 'active' && app_mileage_scale_can_be_active($result) ? 'active' : 'draft';
    return $result;
}

function app_mileage_scale_can_be_active(array $scale): bool
{
    return $scale['source'] !== '' && $scale['published_on'] !== '' && $scale['applies_to'] !== ''
        && app_mileage_table_is_complete('car', $scale['car']);
}

// Scale used for the amounts of $year; empty while none is active (amounts are then null).
function app_mileage_active_scale(array $data, int $year): array
{
    $scale = $data['scales'][$year] ?? null;
    return $scale !== null && $scale['status'] === 'active' ? $scale : [];
}

function app_mileage_normalize_declaration(array $declaration): ?array
{
    $id = app_mileage_text($declaration['id'] ?? null);
    $userId = app_mileage_text($declaration['user_id'] ?? null);
    $year = $declaration['year'] ?? null;
    if ($id === '' || $userId === '' || !app_mileage_is_year($year)) {
        return null;
    }
    $status = $declaration['status'] ?? null;
    $membership = $declaration['membership'] ?? null;
    $block = static fn (string $key): ?array => is_array($declaration[$key] ?? null) ? $declaration[$key] : null;
    $trips = [];
    foreach (is_array($declaration['trips'] ?? null) ? $declaration['trips'] : [] as $eventId => $trip) {
        if (is_array($trip)) {
            $trips[$eventId] = app_mileage_normalize_trip($trip);
        }
    }
    return [
        'id' => $id,
        'user_id' => $userId,
        'year' => $year,
        // An unknown status is never editable by the member: it waits for a controller.
        'status' => in_array($status, MILEAGE_DECLARATION_STATUSES, true) ? $status : 'submitted',
        'revision' => is_int($declaration['revision'] ?? null) ? $declaration['revision'] : 0,
        'trips' => $trips,
        'waiver' => $block('waiver'),
        'snapshot' => $block('snapshot'),
        'membership' => in_array($membership, ['valid', 'invalid'], true) ? $membership : 'unchecked',
        'review' => $block('review'),
        'accounted_on' => app_parse_date($declaration['accounted_on'] ?? null)?->format('Y-m-d'),
        'receipt' => $block('receipt'),
    ];
}

function app_mileage_normalize_trip(array $trip): array
{
    $distance = static fn (string $key): ?int => is_int($trip[$key] ?? null) && $trip[$key] >= 0 ? $trip[$key] : null;
    return [
        // No mode by default: the member must choose one.
        'mode' => in_array($trip['mode'] ?? null, MILEAGE_MODES, true) ? $trip['mode'] : null,
        'direction' => in_array($trip['direction'] ?? null, MILEAGE_DIRECTIONS, true) ? $trip['direction'] : 'round',
        'vehicle_id' => app_mileage_text($trip['vehicle_id'] ?? null),
        'mission' => app_mileage_text($trip['mission'] ?? null),
        'mission_note' => app_mileage_text($trip['mission_note'] ?? null),
        'departure' => app_mileage_normalize_city($trip['departure'] ?? null),
        'computed' => $distance('computed'),
        'corrected' => $distance('corrected'),
        'reason' => app_mileage_text($trip['reason'] ?? null),
        'excluded' => is_array($trip['excluded'] ?? null) ? $trip['excluded'] : null,
    ];
}

function app_mileage_normalize_settings(mixed $settings): array
{
    $settings = is_array($settings) ? $settings : [];
    $deadlines = [];
    foreach (is_array($settings['deadlines'] ?? null) ? $settings['deadlines'] : [] as $year => $deadline) {
        if (app_mileage_is_year($year) && ($date = app_parse_date($deadline)) !== null) {
            $deadlines[$year] = $date->format('Y-m-d');
        }
    }
    $missions = array_values(array_filter(array_map('app_mileage_text', is_array($settings['missions'] ?? null) ? $settings['missions'] : []), static fn (string $mission): bool => $mission !== ''));
    $coordinates = app_mileage_text($settings['headquarters']['coordinates'] ?? null);
    $retention = $settings['retention_years'] ?? null;
    $opening = is_array($settings['opening'] ?? null) ? $settings['opening'] : [];
    return [
        'revision' => is_int($settings['revision'] ?? null) ? $settings['revision'] : 0,
        'headquarters' => [
            'label' => app_mileage_text($settings['headquarters']['label'] ?? null),
            'coordinates' => app_parse_coordinates($coordinates) !== null ? $coordinates : '',
        ],
        'deadlines' => $deadlines,
        'missions' => $missions !== [] ? $missions : MILEAGE_DEFAULT_MISSIONS,
        'retention_years' => is_int($retention) ? max(MILEAGE_MIN_RETENTION_YEARS, $retention) : MILEAGE_MIN_RETENTION_YEARS,
        'signed_copy' => ($settings['signed_copy'] ?? true) !== false,
        'data_controller' => app_mileage_text($settings['data_controller'] ?? null),
        'data_contact' => app_mileage_text($settings['data_contact'] ?? null),
        // Conditions confirmed by an administrator before anyone may declare (FR-045).
        'opening' => [
            'eligible' => ($opening['eligible'] ?? false) === true,
            'decision_on' => app_parse_date($opening['decision_on'] ?? null)?->format('Y-m-d') ?? '',
            'decision_reference' => app_mileage_text($opening['decision_reference'] ?? null),
            'confirmed_by' => app_mileage_text($opening['confirmed_by'] ?? null),
            'confirmed_at' => app_mileage_text($opening['confirmed_at'] ?? null),
        ],
    ];
}

// What is missing before anyone may declare: confirmations of an administrator (FR-045) and the
// information given to members when their data is collected (FR-055).
function app_mileage_opening_gaps(array $data): array
{
    $opening = $data['settings']['opening'];
    return array_keys(array_filter([
        'eligible' => !$opening['eligible'],
        'decision' => $opening['decision_on'] === '' || $opening['decision_reference'] === '',
        'confirmation' => $opening['confirmed_by'] === '' || $opening['confirmed_at'] === '',
        'privacy' => $data['settings']['data_controller'] === '' || $data['settings']['data_contact'] === '',
    ]));
}

function app_mileage_is_open(array $data): bool
{
    return app_mileage_opening_gaps($data) === [];
}

// Last day to submit the declaration of $year: 31 December unless a controller changed it.
function app_mileage_deadline(array $data, int $year): string
{
    return $data['settings']['deadlines'][$year] ?? $year . '-12-31';
}

function app_is_mileage_log_entry(array $entry): bool
{
    return ($entry['kind'] ?? null) === 'mileage';
}

// Journal entry of $action (MILEAGE_LOG_ACTIONS) for $year; $member is null for a scale or settings.
function app_mileage_log_entry(string $action, int $year, ?array $member, array $author, ?array $impersonator = null): array
{
    $entry = [
        'kind' => 'mileage',
        'at' => (new DateTimeImmutable('now', new DateTimeZone('Europe/Paris')))->format(DATE_ATOM),
        'event_id' => '',
        'action' => $action,
        'year' => $year,
        'member_id' => (string) ($member['id'] ?? ''),
        'member' => (string) ($member['username'] ?? ''),
        'by_id' => (string) $author['id'],
        'by' => (string) $author['username'],
        'source' => 'mileage',
    ];
    if ($impersonator !== null) {
        $entry['by'] .= '-i-' . (string) $impersonator['username'];
        $entry['impersonator_id'] = (string) $impersonator['id'];
        $entry['impersonator'] = (string) $impersonator['username'];
    }
    return $entry;
}

// Whole audit journal as $user may see it: who declares expenses is only known to controllers,
// while organizers also read the journal.
function app_audit_log_for(array $user): array
{
    $entries = app_attendance_log_read(true);
    return app_can_manage_logistics($user) ? $entries
        : array_values(array_filter($entries, static fn (array $entry): bool => !app_is_mileage_log_entry($entry)));
}

// 529 => "0,529", for the fields of a scale; "" when unknown.
function app_mileage_rate_input(?int $rate): string
{
    return $rate === null ? '' : number_format($rate / 1000, 3, ',', '');
}

// Reads a table of a scale as typed: [table, state], the state being 'empty', 'partial', 'complete'
// or 'invalid' (a value that is not a positive number). Fixed amounts are typed in euros.
function app_mileage_parse_table(string $type, mixed $input): array
{
    $table = [];
    $filled = 0;
    $invalid = false;
    foreach (MILEAGE_SCALE_ROWS[$type] as $row) {
        for ($bracket = 0; $bracket < 3; $bracket++) {
            $typedRate = is_string($input[$row][$bracket]['rate'] ?? null) ? trim($input[$row][$bracket]['rate']) : '';
            $rate = app_mileage_parse_rate($typedRate);
            $fixed = $bracket === 1 ? app_parse_amount($input[$row][$bracket]['fixed'] ?? '') : 0;
            $invalid = $invalid || $fixed === false || ($typedRate !== '' && ($rate === null || $rate === 0));
            $filled += ($rate !== null ? 1 : 0) + ($bracket === 1 && is_int($fixed) ? 1 : 0);
            $table[$row][$bracket] = ['rate' => $rate, 'fixed' => $fixed === false ? null : $fixed];
        }
    }
    // Three rates and one fixed amount per row.
    $expected = 4 * count(MILEAGE_SCALE_ROWS[$type]);
    return [$table, $invalid ? 'invalid' : ($filled === 0 ? 'empty' : ($filled === $expected ? 'complete' : 'partial'))];
}

// Dates of the eligibility page for $year, oldest first: cancelled and refused dates are left out.
function app_mileage_year_events(array $events, int $year): array
{
    $events = array_values(array_filter($events, static fn (mixed $event): bool => is_array($event)
        && is_string($event['id'] ?? null)
        && (int) app_parse_date($event['date'] ?? null)?->format('Y') === $year
        && !in_array($event['status'] ?? null, ['cancelled', 'refused'], true)));
    usort($events, 'app_compare_events');
    return $events;
}

// Number of declarations that would lose a trip if $eventIds were no longer eligible; an accepted
// declaration never changes.
function app_mileage_declarations_using(array $data, array $eventIds): int
{
    return count(array_filter($data['declarations'], static fn (array $declaration): bool => $declaration['status'] !== 'accepted'
        && array_intersect(array_map('strval', array_keys($declaration['trips'])), $eventIds) !== []));
}

// $event with its eligibility changed ("undecided" is not stored).
function app_mileage_set_eligibility(array $event, string $eligibility): array
{
    unset($event['mileage']);
    return $eligibility === 'undecided' ? $event : $event + ['mileage' => $eligibility];
}

// --- Vehicles and town of a declarant ("Mon compte") ---

const MILEAGE_VEHICLE_TYPES = ['car' => 'Voiture', 'motorcycle' => 'Moto', 'moped' => 'Cyclomoteur'];
const MILEAGE_VEHICLES_MAX = 10;
const MILEAGE_COMMUNES_URL = 'https://geo.api.gouv.fr/communes';
// External services (contracts/services-externes.md): seconds and bytes at most per answer.
const MILEAGE_HTTP_TIMEOUT = 5;
const MILEAGE_HTTP_MAX_BYTES = 2_000_000;

// JSON answer of a public service, or null when it is unavailable. Only the query is sent: nothing
// about the member, no redirection followed.
function app_mileage_http_json(string $url): ?array
{
    $body = '';
    $handle = curl_init($url);
    curl_setopt_array($handle, [
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => MILEAGE_HTTP_TIMEOUT,
        CURLOPT_TIMEOUT => MILEAGE_HTTP_TIMEOUT,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
        // A short count stops the transfer.
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
            $body .= $chunk;
            return strlen($body) > MILEAGE_HTTP_MAX_BYTES ? 0 : strlen($chunk);
        },
    ]);
    $done = curl_exec($handle);
    $code = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_close($handle);
    $data = $done !== false && $code === 200 ? json_decode($body, true) : null;
    return is_array($data) ? $data : null;
}

// Towns of a postcode as stored in a profile; [] when the postcode is unknown, null when the
// service does not answer. The service is sometimes slow (over 4 s): the last answer is kept in the
// session, so that saving the town just chosen does not ask again.
function app_mileage_communes(string $postcode): ?array
{
    if (($_SESSION['mileage_communes']['postcode'] ?? null) === $postcode) {
        return $_SESSION['mileage_communes']['list'];
    }
    // The other pages of the member do not wait for the answer.
    session_write_close();
    $answer = app_mileage_http_json(MILEAGE_COMMUNES_URL . '?' . http_build_query(['codePostal' => $postcode, 'fields' => 'nom,code,codesPostaux,centre']));
    session_start();
    if ($answer === null) {
        return null;
    }
    $communes = app_mileage_parse_communes($answer, $postcode);
    $_SESSION['mileage_communes'] = ['postcode' => $postcode, 'list' => $communes];
    return $communes;
}

function app_mileage_parse_communes(array $answer, string $postcode): array
{
    $communes = [];
    foreach ($answer as $commune) {
        // The service gives longitude, then latitude.
        [$lng, $lat] = [$commune['centre']['coordinates'][0] ?? null, $commune['centre']['coordinates'][1] ?? null];
        $city = app_mileage_normalize_city([
            'name' => $commune['nom'] ?? null,
            'postcode' => $postcode,
            'insee' => $commune['code'] ?? null,
            'coordinates' => is_numeric($lng) && is_numeric($lat) ? app_format_coordinates([(float) $lat, (float) $lng]) : '',
        ]);
        if ($city !== null) {
            $communes[] = $city;
        }
    }
    return $communes;
}

// Town called $name, whatever its accents, capitals, hyphens and "St"; null when none matches.
function app_mileage_find_commune(array $communes, string $name): ?array
{
    $key = static fn (string $text): string => preg_replace(['/[^a-z0-9]+/', '/\bst\b/', '/\bste\b/'], [' ', 'saint', 'sainte'], app_ascii(trim($text))) ?? '';
    foreach ($communes as $commune) {
        if ($key($commune['name']) === $key($name)) {
            return $commune;
        }
    }
    return null;
}

// Reads the vehicles typed in "Mon compte": [vehicles, error]. Untouched new rows are ignored,
// ticked rows removed; $known are the ids the member already has.
function app_mileage_parse_vehicles(mixed $rows, array $known): array
{
    $vehicles = [];
    foreach (is_array($rows) ? $rows : [] as $row) {
        $label = app_clean_line($row['label'] ?? '', 60);
        $power = is_string($row['power'] ?? null) ? trim($row['power']) : '';
        if (!is_array($row) || ($row['delete'] ?? '') === '1' || (($row['id'] ?? '') === '' && $label === '' && $power === '')) {
            continue;
        }
        $type = $row['type'] ?? null;
        if (!is_string($type) || !isset(MILEAGE_VEHICLE_TYPES[$type]) || $label === '') {
            return [[], 'label'];
        }
        $power = $type === 'moped' ? null : filter_var($power, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 99]]);
        if ($power === false) {
            return [[], 'power'];
        }
        $vehicle = ['id' => in_array($row['id'] ?? null, $known, true) ? $row['id'] : 'v' . bin2hex(random_bytes(4)), 'label' => $label, 'type' => $type];
        if ($power !== null) {
            $vehicle['power'] = $power;
        }
        $vehicles[] = $vehicle + ['electric' => ($row['electric'] ?? '') === '1'];
    }
    return count($vehicles) > MILEAGE_VEHICLES_MAX ? [[], 'count'] : [$vehicles, null];
}

// Everything stored about a member, as stored (copy of their data); null when there is nothing.
function app_mileage_member_data(array $raw, string $userId): ?array
{
    $profile = $raw['profiles'][$userId] ?? null;
    $declarations = array_values(array_filter(
        is_array($raw['declarations'] ?? null) ? $raw['declarations'] : [],
        static fn (mixed $declaration): bool => is_array($declaration) && ($declaration['user_id'] ?? null) === $userId
    ));
    return $profile === null && $declarations === [] ? null : ['profile' => $profile, 'declarations' => $declarations];
}

// $raw without the vehicles, town and drafts of a member; declarations already submitted stay.
function app_mileage_erase_member(array $raw, string $userId): array
{
    unset($raw['profiles'][$userId]);
    if (is_array($raw['declarations'] ?? null)) {
        $raw['declarations'] = array_values(array_filter($raw['declarations'], static fn (mixed $declaration): bool => !is_array($declaration)
            || ($declaration['user_id'] ?? null) !== $userId || ($declaration['status'] ?? null) !== 'draft'));
    }
    return $raw;
}
