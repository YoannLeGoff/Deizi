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
require_once dirname(__DIR__) . '/lib/mileage.php';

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

echo $checks, ' checks, ', $failures, " failed\n";
exit($failures > 0 ? 1 : 0);
