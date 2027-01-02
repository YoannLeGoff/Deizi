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
const MILEAGE_TABS = ['eligibilite' => 'Éligibilité des dates', 'declarations' => 'Déclarations', 'baremes' => 'Barèmes', 'archives' => 'Archives', 'reglages' => 'Réglages'];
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
    'purge' => 'Déclarations de frais supprimées à échéance',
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

// Cell of a complete table for a yearly distance in tenths of a kilometre.
function app_mileage_scale_cell(array $scale, string $type, int $row, int $distance): array
{
    [$first, $second] = MILEAGE_SCALE_LIMITS[$type];
    return $scale[$type][$row][$distance <= $first * 10 ? 0 : ($distance <= $second * 10 ? 1 : 2)];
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
    $cell = app_mileage_scale_cell($scale, $type, $row, $distance);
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

// Calendar years the module exists for, oldest first: those with at least one date that is neither
// cancelled nor refused. A year whose dates have gone stays as long as a declaration of it is not
// archived, so that it can still be processed.
function app_mileage_years(array $data, array $events, DateTimeImmutable $today): array
{
    $years = [];
    foreach ($events as $event) {
        if (is_array($event) && is_string($event['id'] ?? null) && !in_array($event['status'] ?? null, ['cancelled', 'refused'], true)) {
            $years[] = (int) app_parse_date($event['date'] ?? null)?->format('Y');
        }
    }
    foreach ($data['declarations'] as $declaration) {
        if (!app_mileage_is_archived($declaration, $today)) {
            $years[] = $declaration['year'];
        }
    }
    $years = array_values(array_unique(array_filter($years, 'app_mileage_is_year')));
    sort($years);
    return $years;
}

// The current year when it is one of $years (sorted), otherwise the last one before it, or the next.
function app_mileage_nearest_year(array $years, int $current): int
{
    $past = array_filter($years, static fn (int $year): bool => $year <= $current);
    return $past !== [] ? max($past) : ($years[0] ?? $current);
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

// --- Vehicles and town of a declarant ("Mes frais kilométriques") ---

const MILEAGE_VEHICLE_TYPES = ['car' => 'Voiture', 'motorcycle' => 'Moto', 'moped' => 'Cyclomoteur'];
const MILEAGE_VEHICLES_MAX = 10;
const MILEAGE_COMMUNES_URL = 'https://geo.api.gouv.fr/communes';
// External services (contracts/services-externes.md): seconds and bytes at most per answer.
const MILEAGE_HTTP_TIMEOUT = 5;
const MILEAGE_HTTP_MAX_BYTES = 2_000_000;

// JSON answers of public services [key => url] => [key => array, or null when unavailable]. Only the
// query is sent: nothing about the member, no redirection followed. Five requests at a time, ten per
// second at most; past $deadline seconds, the remaining ones count as unavailable.
function app_mileage_http_json(array $urls, int $deadline = 12): array
{
    $answers = array_fill_keys(array_keys($urls), null);
    $start = microtime(true);
    foreach (array_chunk($urls, 5, true) as $index => $chunk) {
        if (microtime(true) - $start > $deadline) {
            break;
        }
        if ($index > 0) {
            usleep((int) max(0, 500_000 - (microtime(true) - $chunkStart) * 1_000_000));
        }
        $chunkStart = microtime(true);
        $multi = curl_multi_init();
        $handles = [];
        $bodies = array_fill_keys(array_keys($chunk), '');
        foreach ($chunk as $key => $url) {
            $handles[$key] = curl_init($url);
            curl_setopt_array($handles[$key], [
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => MILEAGE_HTTP_TIMEOUT,
                CURLOPT_TIMEOUT => MILEAGE_HTTP_TIMEOUT,
                CURLOPT_HTTPHEADER => ['Accept: application/json'],
                // A short count stops the transfer.
                CURLOPT_WRITEFUNCTION => static function ($handle, string $part) use (&$bodies, $key): int {
                    $bodies[$key] .= $part;
                    return strlen($bodies[$key]) > MILEAGE_HTTP_MAX_BYTES ? 0 : strlen($part);
                },
            ]);
            curl_multi_add_handle($multi, $handles[$key]);
        }
        do {
            $status = curl_multi_exec($multi, $running);
            if ($running) {
                curl_multi_select($multi, 1.0);
            }
        } while ($running && $status === CURLM_OK);
        foreach ($handles as $key => $handle) {
            // A transfer cut short does not decode.
            $data = curl_getinfo($handle, CURLINFO_RESPONSE_CODE) === 200 ? json_decode($bodies[$key], true) : null;
            $answers[$key] = is_array($data) ? $data : null;
            curl_multi_remove_handle($multi, $handle);
            curl_close($handle);
        }
        curl_multi_close($multi);
    }
    return $answers;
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
    [$answer] = app_mileage_http_json([MILEAGE_COMMUNES_URL . '?' . http_build_query(['codePostal' => $postcode, 'fields' => 'nom,code,codesPostaux,centre'])]);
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

// Reads the vehicles typed in "Mes frais kilométriques": [vehicles, error]. Untouched new rows are ignored,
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

// Declarations erased with the account of a member; the accepted ones are kept as the law requires.
const MILEAGE_ERASED_WITH_ACCOUNT = ['draft', 'submitted', 'returned'];

// $raw without the vehicles and town of a member, nor their declarations in one of $statuses: by
// default the drafts, those already submitted stay.
function app_mileage_erase_member(array $raw, string $userId, array $statuses = ['draft']): array
{
    unset($raw['profiles'][$userId]);
    if (is_array($raw['declarations'] ?? null)) {
        $raw['declarations'] = array_values(array_filter($raw['declarations'], static fn (mixed $declaration): bool => !is_array($declaration)
            || ($declaration['user_id'] ?? null) !== $userId || !in_array($declaration['status'] ?? null, $statuses, true)));
    }
    return $raw;
}

// --- Archives and deletion when due (FR-052 to FR-054) ---

// Whether an accepted declaration left the current lists: accounted for, and the year of its last
// step (waiver, acceptance, accounting) is over. Until it is accounted for, something remains to do.
function app_mileage_is_archived(array $declaration, DateTimeImmutable $today): bool
{
    if ($declaration['status'] !== 'accepted' || $declaration['accounted_on'] === null) {
        return false;
    }
    $years = array_map(static fn (mixed $date): int => is_string($date) ? (int) substr($date, 0, 4) : 0, [
        $declaration['waiver']['at'] ?? null, $declaration['review']['at'] ?? null, $declaration['accounted_on'],
    ]);
    return max($declaration['year'], ...$years) < (int) $today->format('Y');
}

// Last day (Y-m-d) a declaration is kept: the end of the year after the trips, or for an accepted
// one $retentionYears after the acceptance. Null when it cannot be told: it is then kept.
function app_mileage_kept_until(array $declaration, int $retentionYears): ?string
{
    if ($declaration['status'] !== 'accepted') {
        return ($declaration['year'] + 1) . '-12-31';
    }
    // With a receipt, the period starts from the receipt, whose format is not defined yet.
    $accepted = app_parse_date(substr((string) ($declaration['review']['at'] ?? ''), 0, 10));
    return $accepted === null || $declaration['receipt'] !== null ? null
        : $accepted->modify('+' . max($retentionYears, MILEAGE_MIN_RETENTION_YEARS) . ' years')->format('Y-m-d');
}

// [$raw without the declarations no longer kept, their years]. What cannot be read stays as it is.
function app_mileage_purge(array $raw, DateTimeImmutable $today): array
{
    $retentionYears = app_mileage_normalize_settings($raw['settings'] ?? null)['retention_years'];
    $years = [];
    foreach (is_array($raw['declarations'] ?? null) ? $raw['declarations'] : [] as $index => $stored) {
        $declaration = is_array($stored) && in_array($stored['status'] ?? null, MILEAGE_DECLARATION_STATUSES, true) ? app_mileage_normalize_declaration($stored) : null;
        $until = $declaration !== null ? app_mileage_kept_until($declaration, $retentionYears) : null;
        if ($until !== null && $today->format('Y-m-d') > $until) {
            unset($raw['declarations'][$index]);
            $years[] = $declaration['year'];
        }
    }
    if ($years !== []) {
        $raw['declarations'] = array_values($raw['declarations']);
    }
    return [$raw, $years];
}

// At most once a day, when a page of the feature opens: the hosting may have no scheduled task.
function app_mileage_daily_purge(): void
{
    $path = app_data_path('mileage.json');
    $today = new DateTimeImmutable('today', new DateTimeZone('Europe/Paris'));
    $day = $today->format('Y-m-d');
    $stored = read_json_file($path);
    if ($stored === [] || ($stored['purged_on'] ?? null) === $day) {
        return;
    }
    update_json_file($path, static function (array $raw) use ($today, $day): array {
        if (($raw['purged_on'] ?? null) === $day) {
            return $raw;
        }
        [$raw, $years] = app_mileage_purge($raw, $today);
        // One entry per year, without the members: their data is what goes away.
        app_attendance_log_append(array_map(
            static fn (int $year): array => app_mileage_log_entry('purge', $year, null, ['id' => '', 'username' => 'Deizi']),
            array_values(array_unique($years))
        ));
        return ['purged_on' => $day] + $raw;
    });
}

// Checks a town typed by a member: [town or null, error, notice]. $current is the town it replaces,
// kept without asking the service again when nothing changed.
function app_mileage_resolve_city(string $postcode, string $name, ?array $current): array
{
    if ($postcode === '' && $name === '') {
        return [null, null, null];
    }
    if (preg_match('/^\d{5}$/', $postcode) !== 1 || $name === '') {
        return [null, __('mileage_ville_incomplete'), null];
    }
    if ($current !== null && $current['coordinates'] !== '' && $current['postcode'] === $postcode && $current['name'] === $name) {
        return [$current, null, null];
    }
    $communes = app_mileage_communes($postcode);
    if ($communes === null) {
        // Typed freely: without a position, the member enters the distances.
        return [['name' => $name, 'postcode' => $postcode, 'insee' => '', 'coordinates' => ''], null, __('mileage_ville_non_verifiee')];
    }
    $city = app_mileage_find_commune($communes, $name);
    return [$city, match (true) {
        $communes === [] => __('mileage_code_postal_inconnu'),
        $city === null => __('mileage_choisir_commune') . ' ' . implode(', ', array_column($communes, 'name')),
        default => null,
    }, null];
}

// --- Distances ---

const MILEAGE_ROUTE_URL = 'https://data.geopf.fr/navigation/itineraire';
// The service answers without error for a place it cannot reach, but stops elsewhere (at the border
// for a place abroad): farther than this from the place asked, the answer is refused.
const MILEAGE_ROUTE_MAX_GAP_KM = 2.0;
// Counted distance, in tenths of a kilometre, above which a trip needs a justification.
const MILEAGE_LONG_TRIP = 15000;

// Kilometres between two positions, as the crow flies.
function app_mileage_gap_km(array $from, array $to): float
{
    $a = sin(deg2rad($to[0] - $from[0]) / 2) ** 2 + cos(deg2rad($from[0])) * cos(deg2rad($to[0])) * sin(deg2rad($to[1] - $from[1]) / 2) ** 2;
    return 2 * 6371 * asin(min(1.0, sqrt($a)));
}

function app_mileage_route_key(array $from, array $to): string
{
    return sprintf('%.4F,%.4F>%.4F,%.4F', $from[0], $from[1], $to[0], $to[1]);
}

// One-way distance of an answer of the service, in tenths of a kilometre; null when it is refused.
function app_mileage_parse_route(?array $answer, array $from, array $to): ?int
{
    $distance = $answer['distance'] ?? null;
    if (!is_int($distance) && !is_float($distance) || $distance < 0) {
        return null;
    }
    foreach (['start' => $from, 'end' => $to] as $key => $asked) {
        // Longitude, then latitude.
        $point = is_string($answer[$key] ?? null) ? array_map('floatval', explode(',', $answer[$key])) : [];
        if (count($point) !== 2 || app_mileage_gap_km($asked, [$point[1], $point[0]]) > MILEAGE_ROUTE_MAX_GAP_KM) {
            return null;
        }
    }
    return (int) round($distance * 10);
}

// Departure and arrival of a trip: [position, position], or null when one of them has no position.
// By bus, the member drives to the headquarters, wherever the date takes place.
function app_mileage_trip_ends(array $settings, array $trip, array $event): ?array
{
    if (!in_array($trip['mode'], ['car', 'bus'], true)) {
        return null;
    }
    $from = app_parse_coordinates($trip['departure']['coordinates'] ?? '');
    $to = $trip['mode'] === 'bus' ? app_parse_coordinates($settings['headquarters']['coordinates']) : app_event_position($event);
    return $from === null || $to === null ? null : [$from, $to];
}

// Distance already known for a trip; null when it must be fetched or typed.
function app_mileage_known_distance(array $data, array $trip, array $event): ?int
{
    $ends = app_mileage_trip_ends($data['settings'], $trip, $event);
    if ($ends === null) {
        return null;
    }
    $key = app_mileage_route_key(...$ends);
    [$from, $to] = explode('>', $key);
    return $from === $to ? 0 : ($data['distances'][$key]['distance'] ?? null);
}

// Asks the service for the distances of $trips [event id => trip] not known yet: entries to add to
// "distances" in mileage.json. What the service does not give stays out, and is asked again later.
function app_mileage_fetch_distances(array $data, array $trips, array $events): array
{
    $missing = [];
    foreach ($trips as $id => $trip) {
        $ends = app_mileage_trip_ends($data['settings'], $trip, $events[$id] ?? []);
        if ($ends !== null && app_mileage_known_distance($data, $trip, $events[$id]) === null) {
            $missing[app_mileage_route_key(...$ends)] = $ends;
        }
    }
    $point = static fn (array $position): string => sprintf('%.6F,%.6F', $position[1], $position[0]);
    $answers = app_mileage_http_json(array_map(static fn (array $ends): string => MILEAGE_ROUTE_URL . '?' . http_build_query([
        'resource' => 'bdtopo-osrm', 'profile' => 'car', 'optimization' => 'fastest', 'start' => $point($ends[0]), 'end' => $point($ends[1]),
        'getSteps' => 'false', 'getBbox' => 'false', 'distanceUnit' => 'kilometer',
    ]), $missing));
    $found = [];
    foreach ($missing as $key => $ends) {
        $distance = app_mileage_parse_route($answers[$key], ...$ends);
        if ($distance !== null) {
            $found[$key] = ['distance' => $distance, 'at' => date('Y-m-d')];
        }
    }
    return $found;
}

// "54,7" => 547 tenths of a kilometre; null when empty, false when invalid.
function app_mileage_parse_distance(mixed $value): int|false|null
{
    $value = is_string($value) ? trim($value) : '';
    if ($value === '') {
        return null;
    }
    return preg_match('/^(\d{1,4})(?:[.,](\d))?$/', $value, $match) === 1 ? (int) $match[1] * 10 + (int) ($match[2] ?? 0) : false;
}

function app_mileage_format_distance(int $tenths): string
{
    return number_format($tenths / 10, $tenths % 10 === 0 ? 0 : 1, ',', "\u{00A0}") . "\u{00A0}km";
}

// --- Declaration of a member for a year ---

const MILEAGE_MODE_LABELS = ['car' => 'Ma voiture', 'bus' => 'Bus (départ du siège)', 'none' => 'Sans ma voiture'];
const MILEAGE_DIRECTION_LABELS = ['round' => 'Aller-retour', 'out' => 'Aller', 'back' => 'Retour'];
const MILEAGE_STATUS_LABELS = ['draft' => 'Brouillon', 'submitted' => 'Transmise', 'returned' => 'À corriger', 'accepted' => 'Acceptée'];
const MILEAGE_GAP_LABELS = ['location' => 'Lieu non précisé', 'status' => 'Date non validée', 'response' => 'Réponse non précisée'];
// What the member certifies; the waiver is always recorded in French (FR-007).
const MILEAGE_ATTESTATIONS = ['waiver', 'truth', 'no_compensation', 'owner'];
const MILEAGE_WAIVER_TEXT = 'Je soussigné(e) {name} certifie renoncer au remboursement des frais ci-dessus et les laisser à l’association en tant que don.';

function app_mileage_full_name(array $user): string
{
    $first = trim((string) ($user['first_name'] ?? ''));
    $last = trim((string) ($user['last_name'] ?? ''));
    return $first !== '' && $last !== '' ? $first . ' ' . $last : '';
}

function app_mileage_declaration_of(array $data, string $userId, int $year): ?array
{
    foreach ($data['declarations'] as $declaration) {
        if ($declaration['user_id'] === $userId && $declaration['year'] === $year) {
            return $declaration;
        }
    }
    return null;
}

// Declaration of $user for $year as it stands today: 'ready' [id => event] and 'incomplete' [id =>
// [event, gaps]] dates, 'trips' of the ready dates, 'orphans' (ids of trips whose date is no longer
// offered at all), 'totals', and 'twins' (ids of dates on the same day at the same place).
function app_mileage_declaration_view(array $data, array $user, array $events, int $year, DateTimeImmutable $today): array
{
    $declaration = app_mileage_declaration_of($data, (string) $user['id'], $year);
    $profile = $data['profiles'][$user['id']] ?? ['city' => null, 'vehicles' => []];
    $view = ['declaration' => $declaration, 'profile' => $profile, 'scale' => app_mileage_active_scale($data, $year), 'ready' => [], 'incomplete' => [], 'trips' => [], 'orphans' => [], 'twins' => []];
    $places = [];
    foreach (app_mileage_year_events($events, $year) as $event) {
        $gaps = app_mileage_event_gaps($user, $event, $year, $today);
        if ($gaps === []) {
            $view['ready'][$event['id']] = $event;
            $places[$event['date'] . ' ' . app_ascii(trim($event['location']))][] = $event['id'];
        } elseif ($gaps !== null) {
            $view['incomplete'][$event['id']] = [$event, $gaps];
        }
    }
    $view['twins'] = array_merge([], ...array_values(array_filter($places, static fn (array $ids): bool => count($ids) > 1)));
    $stored = $declaration['trips'] ?? [];
    $view['orphans'] = array_values(array_map('strval', array_keys(array_diff_key($stored, $view['ready'], $view['incomplete']))));
    $counted = [];
    foreach ($view['ready'] as $id => $event) {
        $trip = $stored[$id] ?? app_mileage_normalize_trip([]);
        $trip['departure'] ??= $profile['city'];
        if ($trip['vehicle_id'] === '' && count($profile['vehicles']) === 1) {
            $trip['vehicle_id'] = (string) array_key_first($profile['vehicles']);
        }
        $trip['computed'] = app_mileage_known_distance($data, $trip, $event);
        $view['trips'][$id] = $trip;
        $distance = $trip['corrected'] ?? $trip['computed'];
        if ($trip['mode'] === 'none' || ($trip['mode'] !== null && $distance !== null && isset($profile['vehicles'][$trip['vehicle_id']]))) {
            $counted[$id] = $trip + ['distance' => $distance ?? 0];
        }
    }
    $view['totals'] = app_mileage_totals($counted, $profile['vehicles'], $view['scale']);
    return $view;
}

// What a trip lacks before the declaration can be submitted.
function app_mileage_trip_problems(array $view, string|int $id): array
{
    $trip = $view['trips'][$id];
    if ($trip['mode'] === null) {
        return ['mode'];
    }
    if ($trip['mode'] === 'none') {
        return [];
    }
    $distance = $trip['corrected'] ?? $trip['computed'];
    $vehicle = $view['profile']['vehicles'][$trip['vehicle_id']] ?? null;
    return array_keys(array_filter([
        'vehicle' => $vehicle === null,
        // The scale does not cover this vehicle (no active scale at all is reported once, apart).
        'vehicle_scale' => $vehicle !== null && $view['scale'] !== [] && app_mileage_vehicle_amount($view['scale'], $vehicle, 0) === null,
        'mission' => $trip['mission'] === '',
        'distance' => $distance === null,
        'reason' => $distance !== null && $trip['reason'] === ''
            && (($trip['corrected'] !== null && $trip['computed'] !== null && $trip['corrected'] !== $trip['computed'])
                || app_mileage_counted_distance($trip['mode'], $trip['direction'], $distance) > MILEAGE_LONG_TRIP),
    ]));
}

// What prevents $user from submitting the declaration as a whole; the trips are checked apart.
function app_mileage_submission_problems(array $data, array $user, array $view, int $year, DateTimeImmutable $today): array
{
    $trips = array_filter(array_keys($view['trips']), static fn (string|int $id): bool => app_mileage_trip_problems($view, $id) !== []);
    return array_keys(array_filter([
        'closed' => !app_can_declare_mileage($user) || !app_mileage_is_open($data),
        'status' => !app_mileage_is_editable($view['declaration']),
        'deadline' => $today->format('Y-m-d') > app_mileage_deadline($data, $year),
        'name' => app_mileage_full_name($user) === '',
        'city' => $view['profile']['city'] === null,
        'vehicle' => $view['profile']['vehicles'] === [],
        'scale' => $view['scale'] === [],
        'orphans' => $view['orphans'] !== [],
        'trips' => $trips !== [],
        'empty' => $view['totals']['distance'] === 0,
    ]));
}

function app_mileage_is_editable(?array $declaration): bool
{
    return $declaration === null || in_array($declaration['status'], ['draft', 'returned'], true);
}

// Copy frozen when the declaration is submitted: later changes of the dates, profile, scale or
// settings no longer matter (FR-012).
function app_mileage_snapshot(array $data, array $user, array $view): array
{
    $trips = [];
    foreach ($view['trips'] as $id => $trip) {
        $event = $view['ready'][$id];
        $trips[] = [
            'event_id' => (string) $id,
            'title' => (string) ($event['title'] ?? ''),
            'date' => $event['date'],
            'end_date' => (string) ($event['end_date'] ?? ''),
            'location' => trim((string) $event['location']),
            'arrival' => $trip['mode'] === 'bus' ? $data['settings']['headquarters']['label'] : trim((string) $event['location']),
        ] + $trip + $view['totals']['trips'][$id];
    }
    return [
        'member' => ['id' => (string) $user['id'], 'username' => (string) $user['username'], 'first_name' => (string) $user['first_name'], 'last_name' => (string) $user['last_name'], 'city' => $view['profile']['city']],
        'vehicles' => array_intersect_key($view['profile']['vehicles'], $view['totals']['vehicles']),
        'scale' => $view['scale'],
        'headquarters' => $data['settings']['headquarters'],
        'trips' => $trips,
        'totals' => array_diff_key($view['totals'], ['trips' => true]),
    ];
}

// Years whose declaration $user can open, the most recent first: the current and previous ones when
// they have dates, and those of their declarations. A former declarant only keeps the accepted ones.
function app_mileage_declaration_years(array $data, array $user, array $events, DateTimeImmutable $today): array
{
    $declares = app_can_declare_mileage($user);
    $current = (int) $today->format('Y');
    $years = $declares ? array_intersect([$current, $current - 1], app_mileage_years($data, $events, $today)) : [];
    foreach ($data['declarations'] as $declaration) {
        if ($declaration['user_id'] === $user['id'] && ($declares || $declaration['status'] === 'accepted')) {
            $years[] = $declaration['year'];
        }
    }
    $years = array_values(array_unique($years));
    rsort($years);
    return $years;
}

// Year shown first: the previous one as long as something can still be submitted for it.
function app_mileage_default_year(array $data, array $user, array $events, DateTimeImmutable $today): int
{
    $year = (int) $today->format('Y');
    $view = app_mileage_declaration_view($data, $user, $events, $year - 1, $today);
    $pending = app_mileage_is_editable($view['declaration'])
        && ($view['ready'] !== [] || $view['incomplete'] !== [])
        && ($today->format('Y-m-d') <= app_mileage_deadline($data, $year - 1) || ($view['declaration']['status'] ?? '') === 'returned');
    return $pending ? $year - 1 : $year;
}

// A trip as posted by mileage.php: [trip, errors]. What is invalid keeps its stored value.
// $resolveCity(postcode, name, current town) answers like app_mileage_resolve_city().
function app_mileage_parse_trip(array $input, array $stored, array $profile, array $missions, callable $resolveCity): array
{
    $errors = [];
    $choice = static fn (string $key, array $allowed, mixed $default): mixed => in_array($input[$key] ?? null, $allowed, true) ? $input[$key] : $default;
    $trip = [
        'mode' => $choice('mode', MILEAGE_MODES, null),
        'direction' => $choice('direction', MILEAGE_DIRECTIONS, 'round'),
        'vehicle_id' => $choice('vehicle_id', array_map('strval', array_keys($profile['vehicles'])), ''),
        'mission' => $choice('mission', array_filter([...$missions, $stored['mission']]), ''),
        'mission_note' => app_clean_line($input['mission_note'] ?? '', 200),
        'reason' => app_clean_line($input['reason'] ?? '', 300),
    ];
    $corrected = app_mileage_parse_distance($input['corrected'] ?? null);
    if ($corrected === false) {
        $errors[] = __('mileage_distance_invalide');
        $corrected = $stored['corrected'];
    } elseif ($stored['mode'] !== null && $trip['mode'] !== $stored['mode'] && $corrected !== null && $corrected === $stored['corrected']) {
        // Another mode, another arrival: the former correction no longer applies.
        $corrected = null;
        $trip['reason'] = $trip['reason'] === $stored['reason'] ? '' : $trip['reason'];
    }
    $current = $stored['departure'] ?? $profile['city'];
    [$departure, $error, $notice] = $resolveCity(app_clean_line($input['postcode'] ?? '', 10), app_clean_line($input['city'] ?? '', 100), $current);
    if ($error !== null || $notice !== null) {
        $errors[] = $error ?? $notice;
    }
    // Kept with the trip: a later move does not change it.
    $departure = $error !== null ? $current : ($departure ?? $profile['city']);
    return [$trip + ['departure' => in_array($trip['mode'], ['car', 'bus'], true) ? $departure : null, 'corrected' => $corrected, 'excluded' => null], $errors];
}

// --- Display of a declaration ---

// Rate of a vehicle for its yearly distance: "0,665 €/km"; '' without a scale.
function app_mileage_rate_text(array $scale, array $vehicle, int $distance): string
{
    if (app_mileage_vehicle_amount($scale, $vehicle, $distance) === null) {
        return '';
    }
    $cell = app_mileage_scale_cell($scale, $vehicle['type'], app_mileage_scale_row($vehicle['type'], $vehicle['power']), $distance);
    return app_mileage_rate_input($cell['rate']) . "\u{00A0}€/km";
}

// Calculation of a vehicle for its year: "6 000 km × 0,374 €/km + 1 457,00 €", then the electric increase.
function app_mileage_formula(array $scale, array $vehicle, int $distance): string
{
    $rate = app_mileage_rate_text($scale, $vehicle, $distance);
    if ($rate === '') {
        return '';
    }
    $cell = app_mileage_scale_cell($scale, $vehicle['type'], app_mileage_scale_row($vehicle['type'], $vehicle['power']), $distance);
    $text = app_mileage_format_distance($distance) . ' × ' . $rate . ($cell['fixed'] > 0 ? ' + ' . app_format_amount($cell['fixed']) : '');
    return $vehicle['electric'] ? '(' . $text . ') + ' . $scale['electric_percent'] . "\u{00A0}%" : $text;
}

function app_mileage_vehicle_text(array $vehicle): string
{
    return implode(' · ', array_filter([
        $vehicle['label'],
        app_label(MILEAGE_VEHICLE_TYPES[$vehicle['type']] ?? ''),
        $vehicle['power'] !== null ? $vehicle['power'] . "\u{00A0}CV" : '',
        $vehicle['electric'] ? __('mileage_electrique') : '',
    ]));
}

function app_mileage_problem_text(string $problem): string
{
    return match ($problem) {
        'closed' => __('mileage_pas_ouvert'),
        'status' => __('mileage_pb_statut'),
        'deadline' => __('mileage_pb_delai'),
        'name' => __('mileage_pb_nom'),
        'city' => __('mileage_pb_ville'),
        'vehicle' => __('mileage_pb_vehicule'),
        'vehicle_scale' => __('mileage_pb_vehicule_bareme'),
        'scale' => __('mileage_pb_bareme'),
        'orphans' => __('mileage_pb_retires'),
        'trips' => __('mileage_pb_trajets'),
        'empty' => __('mileage_pb_vide'),
        'mode' => __('mileage_pb_mode'),
        'mission' => __('mileage_pb_mission'),
        'distance' => __('mileage_pb_distance'),
        'reason' => __('mileage_pb_justification'),
        default => $problem,
    };
}

function app_mileage_attestation_text(string $name): string
{
    return match ($name) {
        'waiver' => __('mileage_atteste_renonciation'),
        'truth' => __('mileage_atteste_exactitude'),
        'no_compensation' => __('mileage_atteste_sans_contrepartie'),
        'owner' => __('mileage_atteste_proprietaire'),
        default => $name,
    };
}

// How the personal data is used (FR-055), where it is collected: "Mes frais kilométriques" and the declaration.
function app_render_mileage_privacy(array $settings): void
{
    ?>
          <details class="mileage-privacy">
            <summary><?= app_escape(__('mileage_rgpd_titre')) ?></summary>
            <ul>
              <li><?= app_escape(__('mileage_rgpd_responsable', ['name' => $settings['data_controller'], 'contact' => $settings['data_contact']])) ?></li>
              <li><?= app_escape(__('mileage_rgpd_finalite')) ?></li>
              <li><?= app_escape(__('mileage_rgpd_facultatif')) ?></li>
              <li><?= app_escape(__('mileage_rgpd_destinataires')) ?></li>
              <li><?= app_escape(__('mileage_rgpd_services')) ?></li>
              <li><?= app_escape(__('mileage_rgpd_duree', ['n' => $settings['retention_years']])) ?></li>
              <li><?= app_escape(__('mileage_rgpd_droits')) ?></li>
            </ul>
          </details>
<?php
}

// Totals per vehicle, then for the year. $totals: see app_mileage_totals().
function app_render_mileage_totals(array $totals, array $vehicles, array $scale): void
{
    ?>
            <ul class="mileage-totals">
              <?php foreach ($totals['vehicles'] as $id => $total): ?>
              <li><strong><?= app_escape($vehicles[$id]['label'] ?? '') ?></strong> <span><?= app_escape(app_mileage_formula($scale, $vehicles[$id] ?? [], $total['distance']) ?: app_mileage_format_distance($total['distance'])) ?></span> <span><?= app_escape($total['amount'] === null ? '—' : app_format_amount($total['amount'])) ?></span></li>
              <?php endforeach; ?>
              <li class="mileage-total"><strong><?= app_escape(__('total')) ?></strong> <span><?= app_escape(app_mileage_format_distance($totals['distance'])) ?></span> <span><?= app_escape($totals['amount'] === null ? '—' : app_format_amount($totals['amount'])) ?></span></li>
            </ul>
<?php
}

// Declaration as submitted (frozen copy), for the member and the controllers. $tripExtra(trip) adds
// to the cell of a trip; $closing() adds after the waiver, in the block that stays on one page.
function app_render_mileage_snapshot(array $declaration, ?callable $tripExtra = null, ?callable $closing = null): void
{
    $snapshot = $declaration['snapshot'] ?? [];
    $waiver = $declaration['waiver'] ?? [];
    $totals = ($snapshot['totals'] ?? []) + ['distance' => 0, 'amount' => 0, 'vehicles' => []];
    $vehicles = $snapshot['vehicles'] ?? [];
    $scale = $snapshot['scale'] ?? [];
    ?>
          <div class="log-scroll">
            <table class="log-table">
              <thead>
                <tr>
                  <th scope="col"><?= app_escape(__('date')) ?></th>
                  <th scope="col"><?= app_escape(__('mileage_trajet')) ?></th>
                  <th scope="col"><?= app_escape(__('mileage_distance_comptee')) ?></th>
                  <th scope="col"><?= app_escape(__('montant')) ?></th>
                  <th scope="col"><?= app_escape(__('mileage_mission')) ?></th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($snapshot['trips'] ?? [] as $trip): ?>
                <?php
                    $moves = $trip['mode'] !== 'none';
                    $excluded = is_array($trip['excluded'] ?? null);
                    $counted = $moves && !$excluded;
                    $vehicle = $vehicles[$trip['vehicle_id']] ?? null;
                ?>
                <tr<?= $excluded ? ' class="mileage-excluded"' : '' ?>>
                  <td><?= app_escape(app_parse_date($trip['date'])?->format('d/m/Y') ?? '') ?></td>
                  <td>
                    <strong class="mileage-trip-cell"><?= app_escape($trip['title']) ?></strong><br><?= app_escape(app_label(MILEAGE_MODE_LABELS[$trip['mode']])) ?><?php if ($moves): ?> · <?= app_escape(($trip['departure']['name'] ?? '') . ' → ' . $trip['arrival']) ?> · <?= app_escape(app_label(MILEAGE_DIRECTION_LABELS[$trip['direction']])) ?><?php if (count($vehicles) > 1 && $vehicle !== null): ?> · <?= app_escape($vehicle['label']) ?><?php endif; ?><?php endif; ?>
                    <?php if ($excluded): ?><span class="mileage-gap"><?= app_escape(__('mileage_ecarte') . ' ' . $trip['excluded']['reason']) ?></span><?php endif; ?>
                    <?php if ($tripExtra !== null) { $tripExtra($trip); } ?>
                  </td>
                  <td><?php if ($counted): ?><?= app_escape(app_mileage_format_distance($trip['distance'])) ?><?php if ($trip['corrected'] !== null && $trip['corrected'] !== $trip['computed']): ?><span class="mileage-gap"><?= app_escape(__('mileage_corrigee') . ' ' . $trip['reason']) ?></span><?php endif; ?><?php else: ?>—<?php endif; ?></td>
                  <td><?php if ($counted): ?><?= app_escape(app_format_amount($trip['amount'])) ?><?php if ($vehicle !== null): ?><span class="log-sub"><?= app_escape(app_mileage_rate_text($scale, $vehicle, $totals['vehicles'][$trip['vehicle_id']]['distance'] ?? 0)) ?></span><?php endif; ?><?php else: ?>—<?php endif; ?></td>
                  <td><?= $moves ? app_escape(implode(' — ', array_filter([$trip['mission'], $trip['mission_note']]))) : '—' ?></td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <div class="mileage-closing">
          <?php app_render_mileage_totals($totals, $vehicles, $scale); ?>
          <?php if ($waiver !== []): ?>
          <blockquote class="mileage-waiver" lang="fr"><?= app_escape((string) ($waiver['text'] ?? '')) ?></blockquote>
          <?php $signed = date_create_immutable((string) ($waiver['at'] ?? '')); ?>
          <?php if ($signed !== false): ?><p class="muted-copy"><?= app_escape(__('mileage_signee_le', ['name' => (string) ($waiver['name'] ?? ''), 'time' => $signed->setTimezone(new DateTimeZone('Europe/Paris'))->format('d/m/Y H:i')])) ?></p><?php endif; ?>
          <?php if (($waiver['amount'] ?? $totals['amount']) !== $totals['amount']): ?><p class="muted-copy"><?= app_escape(__('mileage_montant_signe', ['amount' => app_format_amount($waiver['amount'])])) ?></p><?php endif; ?>
          <?php endif; ?>
          <?php if ($closing !== null) { $closing(); } ?>
          </div>
<?php
}

// --- Control of the submitted declarations ---

// Whether $user may control a declaration: a controller, for someone else, in their own name.
function app_mileage_can_review(array $user, array $declaration, ?array $impersonator): bool
{
    return in_array($user['role'] ?? null, LOGISTICS_ROLES, true) && $impersonator === null && $declaration['user_id'] !== (string) $user['id'];
}

// Whether $user may print a declaration: submitted or accepted, theirs or as a controller. A former
// declarant only keeps the accepted ones.
function app_mileage_can_print(array $user, array $declaration): bool
{
    $allowed = in_array($user['role'] ?? null, LOGISTICS_ROLES, true)
        || ($declaration['user_id'] === (string) $user['id'] && ($declaration['status'] === 'accepted' || app_can_declare_mileage($user)));
    return $allowed && $declaration['snapshot'] !== null && in_array($declaration['status'], ['submitted', 'accepted'], true);
}

// Totals of the trips of a frozen copy that are not set aside. $distance(trip) gives the one-way
// distance, that of the copy by default.
function app_mileage_snapshot_totals(array $snapshot, array $scale, ?callable $distance = null): array
{
    $trips = [];
    foreach ($snapshot['trips'] as $index => $trip) {
        if (!is_array($trip['excluded'] ?? null)) {
            $oneWay = $distance !== null ? $distance($trip) : null;
            $trips[$index] = ['distance' => $oneWay ?? $trip['corrected'] ?? $trip['computed'] ?? 0] + $trip;
        }
    }
    return app_mileage_totals($trips, $snapshot['vehicles'], $scale);
}

// CSV rows of the accepted declarations among $declarations, by member: "trips", one per trip that
// counts, or "accounting", one per declaration. Kilometres and euros are written as "107,8", for a
// spreadsheet.
function app_mileage_export_rows(array $declarations, string $kind): array
{
    $decimal = static fn (?int $value, int $decimals): string => $value === null ? '' : number_format($value / 10 ** $decimals, $decimals, ',', '');
    $day = static fn (?string $date): string => app_parse_date($date)?->format('d/m/Y') ?? '';
    $rows = [];
    foreach ($declarations as $declaration) {
        $snapshot = $declaration['snapshot'];
        if ($declaration['status'] !== 'accepted' || $snapshot === null) {
            continue;
        }
        $name = app_mileage_full_name($snapshot['member']) ?: $snapshot['member']['username'];
        $order = [app_ascii($name), $declaration['id']];
        if ($kind === 'accounting') {
            $at = (string) ($declaration['waiver']['at'] ?? '');
            $signed = $at !== '' ? date_create_immutable($at) : false;
            $signedOn = $signed !== false ? $signed->setTimezone(new DateTimeZone('Europe/Paris'))->format('d/m/Y') : '';
            $rows[] = [$order, [$name, $declaration['year'], $signedOn, $decimal($snapshot['totals']['amount'], 2), $day($declaration['accounted_on'])]];
            continue;
        }
        foreach ($snapshot['trips'] as $trip) {
            if ($trip['mode'] === 'none' || is_array($trip['excluded'] ?? null)) {
                continue;
            }
            $vehicle = $snapshot['vehicles'][$trip['vehicle_id']] ?? null;
            $rows[] = [[...$order, $trip['date']], [
                $name,
                $day($trip['date']),
                $trip['location'],
                implode(' — ', array_filter([$trip['mission'], $trip['mission_note']])),
                app_label(MILEAGE_MODE_LABELS[$trip['mode']]),
                app_label(MILEAGE_DIRECTION_LABELS[$trip['direction']]),
                trim(($trip['departure']['postcode'] ?? '') . ' ' . ($trip['departure']['name'] ?? '')),
                $trip['arrival'],
                // Both for the whole trip, so that they compare.
                $decimal($trip['computed'] === null ? null : app_mileage_counted_distance($trip['mode'], $trip['direction'], $trip['computed']), 1),
                $decimal($trip['distance'], 1),
                $trip['reason'],
                $vehicle['label'] ?? '',
                $vehicle['power'] ?? '',
                $decimal($trip['amount'], 2),
            ]];
        }
    }
    usort($rows, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
    return array_column($rows, 1);
}

// Frozen copy without one of its trips: the amount goes down, the waiver stays (FR-049). Null when
// the trip cannot be set aside.
function app_mileage_exclude_trip(array $snapshot, string $eventId, array $exclusion): ?array
{
    $index = array_search($eventId, array_column($snapshot['trips'], 'event_id'), true);
    if ($index === false || $snapshot['trips'][$index]['mode'] === 'none' || is_array($snapshot['trips'][$index]['excluded'] ?? null)) {
        return null;
    }
    $before = $snapshot['totals']['amount'];
    $snapshot['trips'][$index]['excluded'] = $exclusion;
    $totals = app_mileage_snapshot_totals($snapshot, $snapshot['scale']);
    // A scale with a falling bracket could make the amount rise.
    if ($totals['amount'] === null || $totals['amount'] > $before) {
        return null;
    }
    foreach ($snapshot['trips'] as $key => $trip) {
        $snapshot['trips'][$key] = ($totals['trips'][$key] ?? ['distance' => 0, 'amount' => 0]) + $trip;
    }
    $snapshot['totals'] = array_diff_key($totals, ['trips' => true]);
    return $snapshot;
}

// What a controller must look at in a submitted declaration: 'trips' [event id => codes], 'general'
// codes, 'added' (dates that could be declared since) and 'current', the amount as it would be
// calculated today. $member is null when the account no longer exists.
function app_mileage_review_alerts(array $data, array $declaration, ?array $member, array $events, DateTimeImmutable $today): array
{
    $snapshot = $declaration['snapshot'];
    $year = $declaration['year'];
    $events = array_column($events, null, 'id');
    $alerts = ['trips' => [], 'general' => [], 'added' => 0, 'current' => null];
    $places = [];
    foreach ($snapshot['trips'] as $trip) {
        if ($trip['mode'] !== 'none' && !is_array($trip['excluded'] ?? null)) {
            $places[] = $trip['date'] . ' ' . app_ascii($trip['location']);
        }
    }
    $places = array_count_values($places);
    foreach ($snapshot['trips'] as $trip) {
        if ($trip['mode'] === 'none' || is_array($trip['excluded'] ?? null)) {
            continue;
        }
        $event = $events[$trip['event_id']] ?? null;
        $gaps = $event === null || $member === null ? [] : app_mileage_event_gaps($member, $event, $year, $today);
        $codes = array_keys(array_filter([
            'gone' => $event === null,
            'not_offered' => $gaps === null,
            'incomplete' => $gaps !== null && $gaps !== [],
            'moved' => $event !== null && ($event['date'] !== $trip['date'] || trim((string) ($event['location'] ?? '')) !== $trip['location']),
            'typed' => $trip['computed'] === null,
            'corrected' => $trip['computed'] !== null && $trip['corrected'] !== null && $trip['corrected'] !== $trip['computed'],
            'long' => $trip['distance'] > MILEAGE_LONG_TRIP,
            'zero' => $trip['distance'] === 0,
            'twins' => $places[$trip['date'] . ' ' . app_ascii($trip['location'])] > 1,
        ]));
        if ($codes !== []) {
            $alerts['trips'][$trip['event_id']] = $codes;
        }
    }
    // Today's scale, headquarters and places, when the distance is already known.
    $alerts['current'] = app_mileage_snapshot_totals($snapshot, app_mileage_active_scale($data, $year), static fn (array $trip): ?int => $trip['mode'] === 'none'
        ? 0 : $trip['corrected'] ?? app_mileage_known_distance($data, $trip, $events[$trip['event_id']] ?? []))['amount'];
    if ($member !== null) {
        $declared = array_column($snapshot['trips'], 'event_id');
        foreach (app_mileage_year_events(array_values($events), $year) as $event) {
            $alerts['added'] += !in_array((string) $event['id'], $declared, true) && app_mileage_event_gaps($member, $event, $year, $today) === [] ? 1 : 0;
        }
    }
    $signed = date_create_immutable((string) ($declaration['waiver']['at'] ?? ''));
    $amount = $snapshot['totals']['amount'];
    $alerts['general'] = array_keys(array_filter([
        'no_scale' => $alerts['current'] === null,
        'higher' => $alerts['current'] !== null && $alerts['current'] > $amount,
        'lower' => $alerts['current'] !== null && $alerts['current'] < $amount,
        'late' => $signed !== false && (int) $signed->setTimezone(new DateTimeZone('Europe/Paris'))->format('Y') > $year,
        'added' => $alerts['added'] > 0,
        'no_member' => $member === null,
    ]));
    return $alerts;
}

// Why a submitted declaration cannot be accepted with what the controller confirmed; null when it can.
function app_mileage_acceptance_problem(array $settings, array $declaration, array $alerts, array $confirmed): ?string
{
    return match (true) {
        $declaration['snapshot']['totals']['distance'] === 0 => 'empty',
        in_array('higher', $alerts['general'], true) => 'higher',
        !in_array('power', $confirmed, true) => 'power',
        $settings['signed_copy'] && !in_array('signed_copy', $confirmed, true) => 'signed_copy',
        ($alerts['trips'] !== [] || $alerts['general'] !== []) && !in_array('alerts', $confirmed, true) => 'alerts',
        default => null,
    };
}

function app_mileage_alert_text(string $code, array $alerts = []): string
{
    return match ($code) {
        'gone' => __('mileage_alerte_supprimee'),
        'not_offered' => __('mileage_alerte_plus_proposee'),
        'incomplete' => __('mileage_alerte_incomplete'),
        'moved' => __('mileage_alerte_deplacee'),
        'typed' => __('mileage_alerte_saisie'),
        'corrected' => __('mileage_alerte_corrigee'),
        'long' => __('mileage_alerte_longue'),
        'zero' => __('mileage_alerte_nulle'),
        'twins' => __('mileage_alerte_double'),
        'no_scale' => __('mileage_alerte_sans_bareme'),
        'higher' => __('mileage_alerte_hausse', ['amount' => app_format_amount($alerts['current'] ?? null)]),
        'lower' => __('mileage_alerte_baisse', ['amount' => app_format_amount($alerts['current'] ?? null)]),
        'late' => __('mileage_alerte_annee'),
        'added' => __n('mileage_alerte_ajout_une', 'mileage_alerte_ajout_plusieurs', $alerts['added'] ?? 0),
        'no_member' => __('mileage_alerte_compte'),
        default => $code,
    };
}
