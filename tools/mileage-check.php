<?php
declare(strict_types=1);

// Check of the mileage rules and calculations, from the command line only:
//   php tools/mileage-check.php
// Sample accounts and dates only. Nothing is written in data/; only the section tree may be read there.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/lib/bootstrap.php';

$checks = 0;
$failures = 0;
$check = static function (string $label, mixed $expected, mixed $actual) use (&$checks, &$failures): void {
    $checks++;
    if ($expected !== $actual) {
        $failures++;
        echo 'FAIL ', $label, ': expected ', json_encode($expected), ', got ', json_encode($actual), "\n";
    }
};

// Car scale of spec.md (FR-040): [rate, rate, fixed amount in euros, rate].
$car = [];
foreach ([3 => [529, 316, 1065, 370], 4 => [606, 340, 1330, 407], 5 => [636, 357, 1395, 427], 6 => [665, 374, 1457, 447], 7 => [697, 394, 1515, 470]] as $row => [$low, $middle, $fixed, $high]) {
    $car[$row] = [['rate' => $low, 'fixed' => 0], ['rate' => $middle, 'fixed' => $fixed * 100], ['rate' => $high, 'fixed' => 0]];
}
$scale = ['car' => $car, 'electric_percent' => 20];
$sixCv = ['type' => 'car', 'power' => 6, 'electric' => false];

// Amounts of quickstart.md.
foreach ([0 => 0, 1000 => 66500, 5000 => 332500, 6000 => 370100, 20000 => 893700, 20001 => 894045] as $km => $cents) {
    $check("6 CV, $km km", $cents, app_mileage_vehicle_amount($scale, $sixCv, $km * 10));
}
$check('6 CV electric, 1000 km', 79800, app_mileage_vehicle_amount($scale, ['electric' => true] + $sixCv, 10000));
$check('just above the first limit', 332704, app_mileage_vehicle_amount($scale, $sixCv, 50001));
foreach ([1 => 52900, 3 => 52900, 4 => 60600, 5 => 63600, 7 => 69700, 12 => 69700] as $power => $cents) {
    $check("$power CV, 1000 km", $cents, app_mileage_vehicle_amount($scale, ['power' => $power] + $sixCv, 10000));
}
$check('unknown power', null, app_mileage_vehicle_amount($scale, ['power' => null] + $sixCv, 10000));
$check('no motorcycle scale', null, app_mileage_vehicle_amount($scale, ['type' => 'motorcycle'] + $sixCv, 10000));
$check('no electric increase', null, app_mileage_vehicle_amount(['car' => $car], ['electric' => true] + $sixCv, 10000));
foreach ([1 => 1, 2 => 1, 3 => 3, 5 => 3, 6 => 6, 20 => 6] as $power => $row) {
    $check("motorcycle row, $power CV", $row, app_mileage_scale_row('motorcycle', $power));
}
$check('moped row', 0, app_mileage_scale_row('moped', null));

// Scale entry.
foreach (['0,529' => 529, '0.5' => 500, ' 1 ' => 1000, '' => null, '-0,5' => null, 'abc' => null, '0,5291' => null] as $text => $rate) {
    $check("rate \"$text\"", $rate, app_mileage_parse_rate((string) $text));
}
$check('complete table', true, app_mileage_table_is_complete('car', $car));
$check('no table', false, app_mileage_table_is_complete('car', null));
$incomplete = $car;
unset($incomplete[5][2]);
$check('incomplete table', false, app_mileage_table_is_complete('car', $incomplete));
$check('no jump in the published scale', [], app_mileage_table_jumps('car', $car));
$typo = $car;
$typo[4][1]['rate'] = 430;
$check('typing mistake', [[4, 5000], [4, 20000]], app_mileage_table_jumps('car', $typo));

// Distances and shares.
foreach ([['car', 'round', 600], ['car', 'out', 300], ['bus', 'back', 300], ['none', 'round', 0]] as [$mode, $direction, $distance]) {
    $check("$mode $direction, 30 km", $distance, app_mileage_counted_distance($mode, $direction, 300));
}
$check('equal shares', [34, 33, 33], array_values(app_mileage_share_amount(100, ['a' => 7, 'b' => 7, 'c' => 7])));
$check('no distance', ['a' => 0], app_mileage_share_amount(0, ['a' => 0]));

$vehicles = ['v1' => $sixCv, 'v2' => ['power' => 4] + $sixCv];
$trip = static fn (string $vehicle, int $distance, string $mode = 'car'): array => ['vehicle_id' => $vehicle, 'mode' => $mode, 'direction' => 'round', 'distance' => $distance];
$totals = app_mileage_totals(['a' => $trip('v1', 15000), 'b' => $trip('v1', 15000), 'c' => $trip('v2', 5000), 'd' => $trip('', 9999, 'none')], $vehicles, $scale);
$check('brackets by vehicle', ['v1' => ['distance' => 60000, 'amount' => 370100], 'v2' => ['distance' => 10000, 'amount' => 60600]], $totals['vehicles']);
$check('year', [70000, 430700], [$totals['distance'], $totals['amount']]);
$check('shares add up', $totals['amount'], array_sum(array_column($totals['trips'], 'amount')));
$check('trip without a car', ['distance' => 0, 'amount' => 0], $totals['trips']['d']);
$waiting = app_mileage_totals(['a' => $trip('v1', 300)], $vehicles, []);
$check('waiting for the scale', [600, null, null], [$waiting['distance'], $waiting['amount'], $waiting['trips']['a']['amount']]);

// Pilot phase.
foreach (['musician' => false, 'manager' => false, 'organizer' => false, 'logistician' => true, 'admin' => true] as $role => $allowed) {
    $check("$role declares", $allowed, app_can_declare_mileage(['role' => $role]));
}
$check('minor declares', false, app_can_declare_mileage(['role' => 'logistician', 'minor' => true]));

// Dates proposed. This logistician belongs to no section: only an answer makes a date theirs.
$user = ['id' => 'u1', 'role' => 'logistician', 'sections' => []];
$today = new DateTimeImmutable('2027-01-20', new DateTimeZone('Europe/Paris'));
$event = ['date' => '2026-12-20', 'status' => 'confirmed', 'location' => 'Vannes', 'mileage' => 'eligible', 'attendance' => ['u1' => 'present'], 'sections' => []];
$gaps = static fn (array $changes, int $year = 2026): ?array => app_mileage_event_gaps($user, $changes + $event, $year, $today);
$check('ready', [], $gaps([]));
$check('ready, completed', [], $gaps(['status' => 'completed']));
$check('other year', null, $gaps([], 2027));
$check('same season, next year', [], $gaps(['date' => '2027-01-10'], 2027));
$check('across two years', [], $gaps(['date' => '2026-12-31', 'end_date' => '2027-01-02']));
$check('not over', null, $gaps(['date' => '2027-01-19', 'end_date' => '2027-01-20'], 2027));
$check('today', null, $gaps(['date' => '2027-01-20'], 2027));
$check('to decide', null, $gaps(['mileage' => null]));
$check('not eligible', null, $gaps(['mileage' => 'not_eligible']));
$check('absent', null, $gaps(['attendance' => ['u1' => 'absent']]));
$check('cancelled', null, $gaps(['status' => 'cancelled']));
$check('refused', null, $gaps(['status' => 'refused']));
$check('no place, not validated', ['location', 'status'], $gaps(['location' => ' ', 'status' => 'pending']));
$check('not concerned, no answer', null, $gaps(['attendance' => []]));
// A concerned member without an answer: any leaf of the installed section tree will do.
$leaf = app_section_leaves()[0];
$member = ['sections' => [$leaf]] + $user;
foreach (['none' => [], 'undecided' => ['u1' => 'undecided']] as $label => $attendance) {
    $check("concerned, $label", ['response'], app_mileage_event_gaps($member, ['attendance' => $attendance, 'sections' => [$leaf]] + $event, 2026, $today));
}

// Stored data: missing, older or damaged data stays readable.
$empty = app_mileage_normalize([]);
$check('no file', [[], [], [], [], 6, true, false], [$empty['profiles'], $empty['scales'], $empty['declarations'], $empty['distances'], $empty['settings']['retention_years'], $empty['settings']['signed_copy'], app_mileage_is_open($empty)]);
$check('default deadline', '2027-12-31', app_mileage_deadline($empty, 2027));
$check('damaged file', $empty, app_mileage_normalize(['profiles' => 'x', 'scales' => ['abc' => []], 'declarations' => [1, ['id' => 'd0']], 'settings' => 3, 'distances' => [['distance' => -1]]]));

$published = $scale + ['status' => 'active', 'source' => 'Service Public', 'published_on' => '2026-04-09', 'applies_to' => '2025'];
// Through JSON, as in the file: the years and rows come back as array keys.
$stored = json_decode(json_encode(['scales' => ['2026' => $published, '2027' => ['source' => ''] + $published, '2028' => ['car' => $incomplete] + $published]]), true);
$data = app_mileage_normalize($stored);
$check('scale states', ['active', 'draft', 'draft'], array_column($data['scales'], 'status'));
$check('amount from the stored scale', 370100, app_mileage_vehicle_amount(app_mileage_active_scale($data, 2026), $sixCv, 60000));
$check('draft scale not used', null, app_mileage_vehicle_amount(app_mileage_active_scale($data, 2027), $sixCv, 60000));

$declaration = ['id' => 'd1', 'user_id' => 'u1', 'year' => 2026, 'status' => 'draft', 'trips' => ['e1' => ['mode' => 'plane', 'computed' => 547], 'e2' => 'x']];
$data = app_mileage_normalize(['declarations' => [$declaration, ['id' => 'd2', 'status' => 'accepted'] + $declaration, ['id' => 'd3', 'user_id' => 'u2', 'status' => '?'] + $declaration]]);
$check('one declaration per year, unknown status locked', ['d1' => 'draft', 'd3' => 'submitted'], array_column($data['declarations'], 'status', 'id'));
$check('trip defaults', [['e1'], null, 'round', 547], [array_keys($data['declarations']['d1']['trips']), $data['declarations']['d1']['trips']['e1']['mode'], $data['declarations']['d1']['trips']['e1']['direction'], $data['declarations']['d1']['trips']['e1']['computed']]);

$profile = ['city' => ['name' => 'Pontivy', 'postcode' => '56300', 'coordinates' => '999,0'], 'vehicles' => [['id' => 'v1', 'type' => 'car', 'power' => 120], ['id' => 'v2', 'type' => 'boat'], ['id' => 'v3', 'type' => 'car', 'power' => 6]]];
$data = app_mileage_normalize(['profiles' => ['u1' => $profile]])['profiles']['u1'];
$check('profile', ['', ['v1' => null, 'v3' => 6]], [$data['city']['coordinates'], array_column($data['vehicles'], 'power', 'id')]);

$opening = ['eligible' => true, 'decision_on' => '2026-12-01', 'decision_reference' => 'CA', 'confirmed_by' => 'u1', 'confirmed_at' => '2027-01-01T10:00:00+01:00'];
$privacy = ['data_controller' => 'Association', 'data_contact' => 'contact@example.org'];
$check('open', true, app_mileage_is_open(app_mileage_normalize(['settings' => $privacy + ['opening' => $opening]])));
$check('closed without the information of members', ['privacy'], app_mileage_opening_gaps(app_mileage_normalize(['settings' => ['opening' => $opening]])));
foreach (array_keys($opening) as $missing) {
    $check("closed without $missing", false, app_mileage_is_open(app_mileage_normalize(['settings' => $privacy + ['opening' => array_diff_key($opening, [$missing => true])]])));
}
$check('retention is never shortened', [6, 10], array_map(static fn (int $years): int => app_mileage_normalize(['settings' => ['retention_years' => $years]])['settings']['retention_years'], [2, 10]));

// Administration page: scale as typed, dates of a year, dates used by declarations.
$typed = [];
foreach ($car as $row => $cells) {
    foreach ($cells as $bracket => $value) {
        $typed[$row][$bracket] = ['rate' => app_mileage_rate_input($value['rate']), 'fixed' => app_amount_input($value['fixed'])];
    }
}
$check('typed scale', [$car, 'complete'], app_mileage_parse_table('car', $typed));
$check('nothing typed', 'empty', app_mileage_parse_table('moped', null)[1]);
$check('partly typed', 'partial', app_mileage_parse_table('moped', [[['rate' => '0,3']]])[1]);
foreach (['-1', 'abc', '0'] as $value) {
    $check("rate $value refused", 'invalid', app_mileage_parse_table('moped', [[['rate' => $value]]])[1]);
}
$check('fixed amount refused', 'invalid', app_mileage_parse_table('moped', [[1 => ['rate' => '0,1', 'fixed' => '-5']]])[1]);
$dates = [['id' => 'b', 'date' => '2026-05-01'], ['id' => 'a', 'date' => '2026-02-01'], ['id' => 'c', 'date' => '2026-03-01', 'status' => 'refused'], ['id' => 'd', 'date' => '2027-01-01'], 'x'];
$check('dates of a year', ['a', 'b'], array_column(app_mileage_year_events($dates, 2026), 'id'));
$data = app_mileage_normalize(['declarations' => [$declaration, ['id' => 'd2', 'user_id' => 'u2', 'status' => 'accepted'] + $declaration]]);
$check('declarations using a date', [1, 0], [app_mileage_declarations_using($data, ['e1']), app_mileage_declarations_using($data, ['e9'])]);
$check('eligibility set and removed', ['not_eligible', false], [app_mileage_set_eligibility(['mileage' => 'eligible'], 'not_eligible')['mileage'], isset(app_mileage_set_eligibility(['mileage' => 'eligible'], 'undecided')['mileage'])]);

// Vehicles and town ("Mon compte").
$answer = [['nom' => 'Saint-Thuriau', 'code' => '56237', 'centre' => ['coordinates' => [-2.9438, 48.02]]], ['nom' => 'Malguénac', 'code' => '56125'], ['code' => '1'], 'x'];
$communes = app_mileage_parse_communes($answer, '56300');
$check('towns, latitude first', [['Saint-Thuriau', '48.020000,-2.943800'], ['Malguénac', '']], array_map(static fn (array $city): array => [$city['name'], $city['coordinates']], $communes));
foreach (['st thuriau' => '56237', 'MALGUENAC' => '56125', 'Pontivy' => null] as $name => $insee) {
    $check("town $name", $insee, app_mileage_find_commune($communes, $name)['insee'] ?? null);
}
$row = ['id' => 'v1', 'label' => 'Clio', 'type' => 'car', 'power' => '5'];
[$vehicles, $error] = app_mileage_parse_vehicles([$row, ['id' => '', 'label' => '', 'type' => 'car', 'power' => ''], ['id' => 'foreign', 'label' => 'Solex', 'type' => 'moped', 'power' => '3']], ['v1']);
$check('vehicles', [null, 2, 'v1', 5, false, false], [$error, count($vehicles), $vehicles[0]['id'], $vehicles[0]['power'], isset($vehicles[1]['power']), $vehicles[1]['id'] === 'foreign']);
$check('vehicle deleted', [[], null], app_mileage_parse_vehicles([['delete' => '1'] + $row], ['v1']));
foreach (['power' => ['power' => '0'], 'label' => ['label' => ' ']] as $expected => $change) {
    $check("vehicle without $expected", $expected, app_mileage_parse_vehicles([$change + $row], ['v1'])[1]);
}
$raw = ['profiles' => ['u1' => [], 'u2' => []], 'declarations' => [$declaration, ['status' => 'accepted', 'id' => 'd2', 'year' => 2025] + $declaration, ['user_id' => 'u2'] + $declaration]];
$check('copy of their own data only', 2, count(app_mileage_member_data($raw, 'u1')['declarations']));
$check('no data', null, app_mileage_member_data($raw, 'u3'));
$erased = app_mileage_erase_member($raw, 'u1');
$check('drafts erased, the rest kept', [['u2'], ['accepted', 'draft']], [array_keys($erased['profiles']), array_column($erased['declarations'], 'status')]);
$statuses = array_map(static fn (string $status): array => ['id' => $status, 'status' => $status] + $declaration, ['draft', 'submitted', 'returned', 'accepted']);
$erased = app_mileage_erase_member(['profiles' => ['u1' => []], 'declarations' => [...$statuses, ['user_id' => 'u2'] + $declaration]], 'u1', MILEAGE_ERASED_WITH_ACCOUNT);
$check('account deleted: accepted ones kept', [[], ['accepted', 'd1']], [$erased['profiles'], array_column($erased['declarations'], 'id')]);

// Distances.
[$pontivy, $vannes, $madrid] = [[48.0663, -2.9697], [47.6559, -2.7599], [40.4168, -3.7038]];
$check('route', 547, app_mileage_parse_route(['distance' => 54.71, 'start' => '-2.969305,48.066237', 'end' => '-2.759705,47.655909'], $pontivy, $vannes));
$check('route stopped at the border', null, app_mileage_parse_route(['distance' => 777.111, 'start' => '-2.969305,48.066237', 'end' => '-1.467267,43.033277'], $pontivy, $madrid));
foreach ([null, [], ['distance' => -1, 'start' => '-2.9697,48.0663', 'end' => '-2.7599,47.6559'], ['distance' => 5]] as $answer) {
    $check('route refused ' . json_encode($answer), null, app_mileage_parse_route($answer, $pontivy, $vannes));
}
foreach (['54,7' => 547, '30' => 300, '' => null, '-3' => false, '1,55' => false, 'x' => false] as $text => $distance) {
    $check("distance \"$text\"", $distance, app_mileage_parse_distance((string) $text));
}

// Declaration: a logistician present at two eligible dates, with everything needed to submit.
$member = ['id' => 'u1', 'username' => 'a', 'first_name' => 'Anna', 'last_name' => 'Le Gall', 'role' => 'logistician', 'sections' => []];
$city = ['name' => 'Pontivy', 'postcode' => '56300', 'insee' => '56178', 'coordinates' => '48.066300,-2.969700'];
$stored = [
    'profiles' => ['u1' => ['city' => $city, 'vehicles' => [['id' => 'v1', 'label' => 'Clio', 'type' => 'car', 'power' => 6]]]],
    'scales' => [2026 => $published],
    'settings' => $privacy + ['opening' => $opening, 'headquarters' => ['label' => 'Siège', 'coordinates' => '48.1,-2.9'], 'deadlines' => [2026 => '2027-02-15']],
    'distances' => [app_mileage_route_key($pontivy, $vannes) => ['distance' => 547], app_mileage_route_key($pontivy, [48.1, -2.9]) => ['distance' => 70]],
    'declarations' => [['id' => 'd1', 'user_id' => 'u1', 'year' => 2026, 'status' => 'draft', 'trips' => [
        'e1' => ['mode' => 'car', 'vehicle_id' => 'v1', 'mission' => 'Encadrement', 'departure' => $city],
        'e2' => ['mode' => 'bus', 'direction' => 'out', 'vehicle_id' => 'v1', 'mission' => 'Encadrement', 'departure' => $city],
    ]]],
];
$agenda = [['id' => 'e1', 'title' => 'A', 'coordinates' => '47.6559,-2.7599'] + $event, ['id' => 'e2', 'title' => 'B', 'date' => '2026-11-02'] + $event, ['id' => 'e3', 'title' => 'C', 'location' => ''] + $event];
// Applies changes to the trips, the stored data and the agenda, then lists what prevents submitting.
$problems = static function (array $trips = [], array $changes = [], ?array $dates = null, string $day = '2027-01-20', array $who = []) use ($stored, $agenda, $member): array {
    $raw = array_replace_recursive($stored, $changes);
    foreach ($trips as $id => $trip) {
        $raw['declarations'][0]['trips'][$id] = $trip + $raw['declarations'][0]['trips'][$id];
    }
    $data = app_mileage_normalize($raw);
    $now = new DateTimeImmutable($day, new DateTimeZone('Europe/Paris'));
    $view = app_mileage_declaration_view($data, $who + $member, $dates ?? $agenda, 2026, $now);
    $found = app_mileage_submission_problems($data, $who + $member, $view, 2026, $now);
    foreach (array_keys($view['trips']) as $id) {
        foreach (app_mileage_trip_problems($view, $id) as $problem) {
            $found[] = "$id:$problem";
        }
    }
    return $found;
};
$check('can be submitted', [], $problems());
$data = app_mileage_normalize($stored);
$view = app_mileage_declaration_view($data, $member, $agenda, 2026, $today);
$check('lists', [['e2', 'e1'], ['e3']], [array_keys($view['ready']), array_keys($view['incomplete'])]);
// Round trip by car 109.4 km, one way to the headquarters 7 km: 116.4 × 0.665.
$check('totals', [1164, 7741], [$view['totals']['distance'], $view['totals']['amount']]);
$snapshot = app_mileage_snapshot($data, $member, $view);
$check('snapshot', [['Siège', 'Vannes'], 7741, 7741], [array_column($snapshot['trips'], 'arrival'), $snapshot['totals']['amount'], array_sum(array_column($snapshot['trips'], 'amount'))]);
$check('no mode', ['trips', 'e1:mode'], $problems(['e1' => ['mode' => null]]));
$check('no mission', ['trips', 'e1:mission'], $problems(['e1' => ['mission' => '']]));
$check('unknown vehicle', ['trips', 'e1:vehicle'], $problems(['e1' => ['vehicle_id' => 'v9']]));
$check('corrected without a reason', ['trips', 'e1:reason'], $problems(['e1' => ['corrected' => 600]]));
$check('corrected with a reason', [], $problems(['e1' => ['corrected' => 600, 'reason' => 'Travaux']]));
$check('same distance typed', [], $problems(['e1' => ['corrected' => 547]]));
$check('no position', ['trips', 'e1:distance'], $problems([], [], [['coordinates' => ''] + $agenda[0], $agenda[1]]));
$check('no position, typed distance', [], $problems(['e1' => ['corrected' => 7500]], [], [['coordinates' => ''] + $agenda[0], $agenda[1]]));
$check('over 1500 km', ['trips', 'e1:reason'], $problems(['e1' => ['corrected' => 7501]], [], [['coordinates' => ''] + $agenda[0], $agenda[1]]));
$check('without a car only', ['empty'], $problems(['e1' => ['mode' => 'none'], 'e2' => ['mode' => 'none']]));
$check('past the deadline', ['deadline'], $problems([], [], null, '2027-02-16'));
$check('last day', [], $problems([], [], null, '2027-02-15'));
$check('no full name', ['name'], $problems([], [], null, '2027-01-20', ['last_name' => '']));
$check('no longer eligible', ['orphans'], $problems([], [], [['mileage' => 'not_eligible'] + $agenda[0], $agenda[1]]));
$check('place removed: kept, not counted', [], $problems([], [], [['location' => ''] + $agenda[0], $agenda[1]]));
$check('draft scale', ['scale'], $problems([], ['scales' => [2026 => ['status' => 'draft']]]));
$check('already submitted', ['status'], $problems([], ['declarations' => [['status' => 'submitted']]]));
$check('not open', ['closed'], $problems([], ['settings' => ['opening' => ['eligible' => false]]]));
$check('role outside the pilot', ['closed'], $problems([], [], null, '2027-01-20', ['role' => 'organizer']));
$check('minor', ['closed'], $problems([], [], null, '2027-01-20', ['minor' => true]));
$check('vehicle outside the scale', ['trips', 'e2:vehicle_scale', 'e1:vehicle_scale'], $problems([], ['profiles' => ['u1' => ['vehicles' => [['type' => 'motorcycle']]]]]));

// Control of a submitted declaration.
$submitted = ['status' => 'submitted', 'snapshot' => $snapshot, 'waiver' => ['at' => '2026-12-30T10:00:00+01:00', 'amount' => 7741]] + app_mileage_normalize($stored)['declarations']['d1'];
$controller = ['id' => 'u2', 'role' => 'logistician'];
$check('controls someone else', true, app_mileage_can_review($controller, $submitted, null));
$check('never their own', false, app_mileage_can_review($member, $submitted, null));
$check('never for someone else', false, app_mileage_can_review($controller, $submitted, ['id' => 'u3']));
$check('not an organizer', false, app_mileage_can_review(['role' => 'organizer'] + $controller, $submitted, null));
foreach (['submitted' => [true, true, false], 'accepted' => [true, true, true], 'returned' => [false, false, false]] as $status => $expected) {
    $check("print, $status: member, controller, former declarant", $expected, array_map(static fn (array $who): bool => app_mileage_can_print($who, ['status' => $status] + $submitted), [$member, $controller, ['role' => 'musician'] + $member]));
}
$check('print: someone else', false, app_mileage_can_print(['id' => 'u9', 'role' => 'organizer'], ['status' => 'accepted'] + $submitted));
$check('print: never submitted', false, app_mileage_can_print($member, ['snapshot' => null] + $submitted));
$alerts = static fn (array $changes = [], ?array $dates = null, array $declaration = [], ?array $who = null): array => app_mileage_review_alerts(app_mileage_normalize(array_replace_recursive($stored, $changes)), $declaration + $submitted, $who ?? $member, $dates ?? $agenda, $today);
$check('nothing to check', [[], [], 7741], [$alerts()['trips'], $alerts()['general'], $alerts()['current']]);
$check('date deleted', ['e1' => ['gone']], $alerts([], [$agenda[1]])['trips']);
$check('date no longer eligible', ['e1' => ['not_offered']], $alerts([], [['mileage' => 'not_eligible'] + $agenda[0], $agenda[1]])['trips']);
$check('place removed', ['e1' => ['incomplete', 'moved']], $alerts([], [['location' => ''] + $agenda[0], $agenda[1]])['trips']);
$check('date completed since', ['added'], $alerts([], [$agenda[0], $agenda[1], ['location' => 'Auray', 'coordinates' => ''] + $agenda[2]])['general']);
$check('signed the next year', ['late'], $alerts([], null, ['waiver' => ['at' => '2027-01-10T10:00:00+01:00']])['general']);
$check('scale withdrawn', ['no_scale'], $alerts(['scales' => [2026 => ['status' => 'draft']]])['general']);
$check('scale raised', ['higher'], $alerts(['scales' => [2026 => ['car' => [6 => [['rate' => 700]]]]]])['general']);
$check('scale lowered', ['lower'], $alerts(['scales' => [2026 => ['car' => [6 => [['rate' => 600]]]]]])['general']);
$confirm = static fn (array $confirmed, array $changes = [], array $settings = []): ?string => app_mileage_acceptance_problem($settings + $data['settings'], $submitted, $alerts($changes), $confirmed);
$data = app_mileage_normalize($stored);
$check('accepted', null, $confirm(['power', 'signed_copy']));
$check('power not checked', 'power', $confirm(['signed_copy']));
$check('no signed copy', 'signed_copy', $confirm(['power']));
$check('signed copy not required', null, $confirm(['power'], [], ['signed_copy' => false]));
$lower = ['scales' => [2026 => ['car' => [6 => [['rate' => 600]]]]]];
$check('alerts not seen', ['alerts', null], [$confirm(['power', 'signed_copy'], $lower), $confirm(['power', 'signed_copy', 'alerts'], $lower)]);
$check('never a higher amount', 'higher', $confirm(['power', 'signed_copy', 'alerts'], ['scales' => [2026 => ['car' => [6 => [['rate' => 700]]]]]]));
// Without the 109.4 km by car: 7 km × 0.665.
$reduced = app_mileage_exclude_trip($snapshot, 'e1', ['reason' => 'x']);
$check('trip set aside', [70, 466, [466, 0]], [$reduced['totals']['distance'], $reduced['totals']['amount'], array_column($reduced['trips'], 'amount')]);
$check('set aside once', null, app_mileage_exclude_trip($reduced, 'e1', ['reason' => 'x']));
$check('unknown trip', null, app_mileage_exclude_trip($snapshot, 'e9', ['reason' => 'x']));
$check('nothing left', 'empty', app_mileage_acceptance_problem($data['settings'], ['snapshot' => app_mileage_exclude_trip($reduced, 'e2', ['reason' => 'x'])] + $submitted, $alerts(), ['power', 'signed_copy']));

// CSV exports: accepted declarations only, without the trips set aside.
$accepted = ['status' => 'accepted', 'accounted_on' => '2027-01-15'] + $submitted;
$corrected = $accepted;
$corrected['snapshot']['trips'][1] = ['corrected' => 600, 'distance' => 1200, 'reason' => 'Déviation'] + $corrected['snapshot']['trips'][1];
$rows = app_mileage_export_rows([$accepted], 'trips');
$check('export: one row per trip, by date', [['7,0', '7,0', 6, '4,66'], ['109,4', '109,4', 6, '72,75']], array_map(static fn (array $row): array => [$row[8], $row[9], $row[12], $row[13]], $rows));
$check('export: computed and counted, both ways', ['109,4', '120,0', 'Déviation'], array_slice(app_mileage_export_rows([$corrected], 'trips')[1], 8, 3));
$check('export: accounting', [['Anna Le Gall', 2026, '30/12/2026', '77,41', '15/01/2027']], app_mileage_export_rows([$accepted], 'accounting'));
$check('export: without the trip set aside', [['4,66'], '4,66'], [array_column(app_mileage_export_rows([['snapshot' => $reduced] + $accepted], 'trips'), 13), app_mileage_export_rows([['snapshot' => $reduced] + $accepted], 'accounting')[0][3]]);
$check('export: nothing that is not accepted', [[], []], [app_mileage_export_rows([$submitted, ['status' => 'returned'] + $submitted], 'trips'), app_mileage_export_rows([$submitted], 'accounting')]);

$day = static fn (string $date): DateTimeImmutable => new DateTimeImmutable($date, new DateTimeZone('Europe/Paris'));
// Years of the module: those with dates, or with a declaration still to process.
$agenda = [['id' => 'a', 'date' => '2024-05-01'], ['id' => 'b', 'date' => '2026-05-01'], ['id' => 'c', 'date' => '2026-12-31', 'end_date' => '2027-01-01'], ['id' => 'd', 'date' => '2028-01-01', 'status' => 'cancelled'], ['id' => 'e', 'date' => '2029-01-01', 'status' => 'refused'], ['id' => 'f', 'date' => '?'], 'x'];
$noData = app_mileage_normalize([]);
$check('years with dates', [2024, 2026], app_mileage_years($noData, $agenda, $day('2027-01-02')));
$check('no date, no year', [], app_mileage_years($noData, [], $day('2027-01-02')));
$of2025 = static fn (array $changes): array => ['declarations' => [$changes + ['year' => 2025, 'user_id' => 'u1'] + $submitted]] + $noData;
$check('a declaration to process keeps its year', [2024, 2025, 2026], app_mileage_years($of2025([]), $agenda, $day('2027-01-02')));
$check('an archived one does not', [2024, 2026], app_mileage_years($of2025(['status' => 'accepted', 'accounted_on' => '2026-01-10', 'waiver' => ['at' => '2025-12-30T10:00:00+01:00'], 'review' => ['at' => '2026-01-05T10:00:00+01:00']]), $agenda, $day('2027-01-02')));
$check('year shown first', [2027, 2026, 2028, 2027], [app_mileage_nearest_year([2026, 2027], 2027), app_mileage_nearest_year([2024, 2026, 2028], 2027), app_mileage_nearest_year([2028, 2029], 2027), app_mileage_nearest_year([], 2027)]);
$check('years of a member', [[2026], [2027, 2026], []], [app_mileage_declaration_years($noData, $user, $agenda, $day('2027-01-02')), app_mileage_declaration_years($noData, $user, [...$agenda, ['id' => 'g', 'date' => '2027-06-01']], $day('2027-01-02')), app_mileage_declaration_years($noData, $user, [], $day('2027-01-02'))]);
// Archives, then deletion when due.
$closed = ['review' => ['at' => '2027-01-20T10:00:00+01:00']] + $accepted;
$archived = static fn (array $declaration, string $date): bool => app_mileage_is_archived($declaration, $day($date));
$check('archived once the year of the last step is over', [false, true], [$archived($closed, '2027-12-31'), $archived($closed, '2028-01-01')]);
$check('not accounted for: stays in the list', false, $archived(['accounted_on' => null] + $closed, '2030-01-01'));
$check('not accepted: never archived', false, $archived(['status' => 'submitted'] + $closed, '2030-01-01'));
$kept = static fn (array $declarations, string $date, array $settings = []): array => array_column(app_mileage_purge(['declarations' => $declarations, 'settings' => $settings], $day($date))[0]['declarations'], 'id');
$pending = array_map(static fn (string $status): array => ['id' => $status, 'status' => $status] + $submitted, ['draft', 'submitted', 'returned']);
$check('not accepted: kept to the end of the next year', [['draft', 'submitted', 'returned'], []], [$kept($pending, '2027-12-31'), $kept($pending, '2028-01-01')]);
$check('accepted: six years', [['d1'], []], [$kept([$closed], '2033-01-20'), $kept([$closed], '2033-01-21')]);
$check('accepted: longer retention', [['d1'], []], [$kept([$closed], '2037-01-20', ['retention_years' => 10]), $kept([$closed], '2037-01-21', ['retention_years' => 10])]);
$check('retention never under six years', ['d1'], $kept([$closed], '2030-01-01', ['retention_years' => 1]));
$check('kept when the date is unknown', ['d1', 'd1', 'd1'], $kept([['review' => null] + $closed, ['receipt' => ['number' => 1]] + $closed, ['status' => '?'] + $closed], '2099-01-01'));
$check('years deleted, rest untouched', [[1 => 'x'], [2026]], [array_filter(app_mileage_purge(['declarations' => [$pending[0], 'y', 'x']], $day('2028-01-01'))[0]['declarations'], static fn (mixed $entry): bool => $entry === 'x'), app_mileage_purge(['declarations' => [$pending[0], 'y', 'x']], $day('2028-01-01'))[1]]);

// Dates without a location (data-cleanse.php).
$check('location', ['place', 'position', null, null], array_map('app_event_location_gap', [
    ['coordinates' => '47.6,-2.7'], ['location' => 'Vannes'], ['location' => 'Vannes', 'coordinates' => '47.6,-2.7'],
    ['location' => 'Vannes', 'roadmap' => ['location_url' => 'https://www.google.com/maps/@47.6,-2.7,15z']],
]));
$check('dates to locate, latest first', ['d', 'b', 'a'], array_column(app_events_to_locate($dates), 'id'));

// Audit journal.
$change = app_event_log_entry($event, ['mileage' => 'not_eligible'] + $event, ['id' => 'u1', 'username' => 'a']);
$check('eligibility in the journal', [['field' => 'mileage', 'from' => 'Eligible', 'to' => 'Not eligible']], $change['changes']);
$check('eligibility is not a change for members', false, isset(EVENT_CHANGE_FIELDS['mileage']));

echo $checks, ' checks, ', $failures, " failed\n";
exit($failures > 0 ? 1 : 0);
