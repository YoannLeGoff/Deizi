<?php
declare(strict_types=1);

// Changes made by a member to their own declaration (mileage.php): save, submit, delete the draft.
require __DIR__ . '/lib/bootstrap.php';
$user = app_require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit(__('methode_non_autorisee_phrase'));
}

app_verify_csrf();
$action = $_POST['action'] ?? '';
$year = filter_var($_POST['year'] ?? null, FILTER_VALIDATE_INT);
if (!in_array($action, ['save', 'submit', 'delete_draft'], true) || !app_mileage_is_year($year)) {
    http_response_code(400);
    exit(__('demande_invalide_phrase'));
}
$path = app_data_path('mileage.json');
$data = app_mileage_read();
// Nobody declares for someone else. A former declarant may only delete a draft.
if (app_impersonator() !== null || ($action !== 'delete_draft' && (!app_can_declare_mileage($user) || !app_mileage_is_open($data)))) {
    http_response_code(403);
    exit(__('vous_navez_pas_droits_necessaires_page'));
}
$userId = (string) $user['id'];
$today = new DateTimeImmutable('today', new DateTimeZone('Europe/Paris'));
$url = 'mileage.php?annee=' . $year;
$fail = static function (string $message, ?string $to = null) use ($url): never {
    app_flash($message, 'error');
    app_redirect($to ?? $url);
};
$revision = filter_var($_POST['revision'] ?? null, FILTER_VALIDATE_INT);
// Whether the declaration is still the one the page showed.
$isCurrent = static fn (array $data): bool => (app_mileage_declaration_of($data, $userId, $year)['revision'] ?? 0) === $revision;

if ($action === 'delete_draft') {
    $deleted = false;
    update_json_file($path, static function (array $raw) use ($userId, $year, $isCurrent, &$deleted): array {
        $data = app_mileage_normalize($raw);
        $declaration = app_mileage_declaration_of($data, $userId, $year);
        if ($declaration === null || !app_mileage_is_editable($declaration) || !$isCurrent($data)) {
            return $raw;
        }
        $deleted = true;
        $raw['declarations'] = array_values(array_filter($raw['declarations'], static fn (mixed $entry): bool => !is_array($entry) || ($entry['id'] ?? null) !== $declaration['id']));
        return $raw;
    });
    if (!$deleted) {
        $fail(__('mileage_declaration_depassee'), app_can_declare_mileage($user) ? null : 'account.php#mileage');
    }
    app_flash(__('mileage_brouillon_supprime'));
    app_redirect(app_can_declare_mileage($user) ? $url : 'account.php#mileage');
}

if (!in_array($year, app_mileage_declaration_years($data, $user, $today), true)) {
    http_response_code(400);
    exit(__('demande_invalide_phrase'));
}
// The last field of the form: missing when the server received only part of it.
if (($_POST['complete'] ?? '') !== '1') {
    $fail(__('mileage_formulaire_tronque'));
}
$events = read_json_file(app_data_path('events.json'));
$view = app_mileage_declaration_view($data, $user, $events, $year, $today);
if (!$isCurrent($data) || !app_mileage_is_editable($view['declaration'])) {
    $fail(__('mileage_declaration_depassee'));
}

// Trips posted, for the dates to declare only; the others keep what is stored.
$resolved = [];
$resolveCity = static function (string $postcode, string $name, ?array $current) use (&$resolved): array {
    // Asked once per town, even when the service does not answer.
    return $current !== null && $current['coordinates'] !== '' && $current['postcode'] === $postcode && $current['name'] === $name
        ? [$current, null, null]
        : $resolved[$postcode . '|' . $name] ??= app_mileage_resolve_city($postcode, $name, $current);
};
$trips = [];
$errors = [];
foreach (is_array($_POST['trips'] ?? null) ? $_POST['trips'] : [] as $id => $input) {
    if (!is_array($input) || !isset($view['ready'][$id])) {
        continue;
    }
    $stored = $view['declaration']['trips'][$id] ?? app_mileage_normalize_trip([]);
    [$trips[$id], $tripErrors] = app_mileage_parse_trip($input, $stored, $view['profile'], $data['settings']['missions'], $resolveCity);
    foreach ($tripErrors as $error) {
        $errors[] = ($view['ready'][$id]['title'] ?? '') . ' : ' . $error;
    }
}
// The other pages of the member do not wait for the distances.
session_write_close();
$distances = app_mileage_fetch_distances($data, $trips, $view['ready']);
session_start();

$attested = is_array($_POST['attest'] ?? null) ? array_values(array_intersect(MILEAGE_ATTESTATIONS, $_POST['attest'])) : [];
$outcome = 'stale';
update_json_file($path, static function (array $raw) use ($action, $user, $userId, $year, $today, $events, $trips, $distances, $attested, $errors, $isCurrent, &$outcome): array {
    $data = app_mileage_normalize($raw);
    $declaration = app_mileage_declaration_of($data, $userId, $year);
    if (!$isCurrent($data) || !app_mileage_is_editable($declaration)) {
        return $raw;
    }
    $raw['declarations'] = array_values(array_filter(is_array($raw['declarations'] ?? null) ? $raw['declarations'] : [], 'is_array'));
    $index = $declaration === null ? false : array_search($declaration['id'], array_column($raw['declarations'], 'id'), true);
    if ($index === false) {
        $index = count($raw['declarations']);
        $raw['declarations'][] = ['id' => bin2hex(random_bytes(16)), 'user_id' => $userId, 'year' => $year, 'status' => 'draft', 'revision' => 0, 'trips' => []];
    }
    $entry = &$raw['declarations'][$index];
    // Dates that are no longer offered leave the declaration.
    $orphans = app_mileage_declaration_view($data, $user, $events, $year, $today)['orphans'];
    $all = array_diff_key($trips + ($declaration['trips'] ?? []), array_flip($orphans));
    // A date left untouched does not count as used by the declaration.
    $entry['trips'] = array_filter($all, static fn (array $trip): bool => $trip['mode'] !== null || $trip['mission'] !== '' || $trip['mission_note'] !== '' || $trip['corrected'] !== null || $trip['reason'] !== '');
    $entry['revision'] = ($declaration['revision'] ?? 0) + 1;
    $raw['distances'] = $distances + (is_array($raw['distances'] ?? null) ? $raw['distances'] : []);
    $outcome = 'saved';
    if ($action !== 'submit' || $errors !== []) {
        return $raw;
    }

    $data = app_mileage_normalize($raw);
    $view = app_mileage_declaration_view($data, $user, $events, $year, $today);
    $problems = app_mileage_submission_problems($data, $user, $view, $year, $today);
    if ($problems !== []) {
        $outcome = $problems;
    } elseif ((string) $view['totals']['amount'] !== ($_POST['seen_amount'] ?? null) || (string) $view['totals']['distance'] !== ($_POST['seen_distance'] ?? null)) {
        // What is given up must be what was on the screen.
        $outcome = 'changed';
    } elseif ($attested !== MILEAGE_ATTESTATIONS) {
        $outcome = 'unattested';
    } else {
        $name = app_mileage_full_name($user);
        $entry['status'] = 'submitted';
        $entry['snapshot'] = app_mileage_snapshot($data, $user, $view);
        $entry['waiver'] = [
            'text' => strtr(MILEAGE_WAIVER_TEXT, ['{name}' => $name]),
            'name' => $name,
            'attestations' => $attested,
            'at' => (new DateTimeImmutable('now', new DateTimeZone('Europe/Paris')))->format(DATE_ATOM),
            'distance' => $view['totals']['distance'],
            'amount' => $view['totals']['amount'],
        ];
        $entry['membership'] = 'unchecked';
        app_attendance_log_append([app_mileage_log_entry('submit', $year, $user, $user)]);
        $outcome = 'submitted';
    }
    return $raw;
});

if ($outcome === 'stale') {
    $fail(__('mileage_declaration_depassee'));
}
if ($errors !== []) {
    $fail(__('mileage_enregistre_sauf') . ' ' . implode(' ', array_slice(array_unique($errors), 0, 5)));
}
if (is_array($outcome)) {
    $fail(__('mileage_non_transmise') . ' ' . implode(' ', array_map('app_mileage_problem_text', $outcome)), $url . '&verifier=1');
}
if ($outcome === 'changed') {
    $fail(__('mileage_total_change'));
}
if ($outcome === 'unattested') {
    $fail(__('mileage_attestations_manquantes'));
}
app_flash($outcome === 'submitted' ? __('mileage_transmise_message') : __('mileage_brouillon_enregistre'));
app_redirect($url);
