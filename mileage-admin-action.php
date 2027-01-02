<?php
declare(strict_types=1);

// Changes made from the "Frais kilométriques" page (mileage-admin.php): eligibility of the dates,
// scales, settings and opening of the declarations; control of the submitted ones and CSV exports
// of the accepted ones.
require __DIR__ . '/lib/bootstrap.php';
$user = app_require_roles(LOGISTICS_ROLES);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit(__('methode_non_autorisee_phrase'));
}

app_verify_csrf();
$action = $_POST['action'] ?? '';
$year = filter_var($_POST['year'] ?? null, FILTER_VALIDATE_INT);
if (!in_array($action, ['set_eligibility', 'save_scale', 'copy_scale', 'save_settings', 'save_opening', 'accept', 'return', 'exclude_trip', 'set_accounted', 'export'], true) || !app_mileage_is_year($year)) {
    http_response_code(400);
    exit(__('demande_invalide_phrase'));
}
if ($action === 'save_opening' && $user['role'] !== 'admin') {
    http_response_code(403);
    exit(__('vous_navez_pas_droits_necessaires_page'));
}
// Only the years that have dates, as on the page.
if (!in_array($year, app_mileage_years(app_mileage_read(), read_json_file(app_data_path('events.json')), new DateTimeImmutable('today', new DateTimeZone('Europe/Paris'))), true)) {
    http_response_code(400);
    exit(__('demande_invalide_phrase'));
}
$impersonator = app_impersonator();
$now = (new DateTimeImmutable('now', new DateTimeZone('Europe/Paris')))->format(DATE_ATOM);
$path = app_data_path('mileage.json');
$tabUrl = static fn (string $tab): string => 'mileage-admin.php?onglet=' . $tab . '&annee=' . $year;
$fail = static function (string $message, string $url): never {
    app_flash($message, 'error');
    app_redirect($url);
};
$revision = filter_var($_POST['revision'] ?? null, FILTER_VALIDATE_INT);

if (in_array($action, ['accept', 'return', 'exclude_trip', 'set_accounted'], true)) {
    $id = is_string($_POST['id'] ?? null) ? $_POST['id'] : '';
    $declaration = app_mileage_read()['declarations'][$id] ?? null;
    if ($declaration === null || $declaration['year'] !== $year) {
        http_response_code(404);
        exit(__('demande_invalide_phrase'));
    }
    if (!app_mileage_can_review($user, $declaration, $impersonator)) {
        http_response_code(403);
        exit(__('mileage_controle_soi_meme'));
    }
    if (app_mileage_is_archived($declaration, new DateTimeImmutable('today', new DateTimeZone('Europe/Paris')))) {
        $fail(__('mileage_archive_figee'), $tabUrl('archives') . '&id=' . rawurlencode($id));
    }
    $url = $tabUrl('declarations') . '&id=' . rawurlencode($id);
    $reason = app_clean_line($_POST['reason'] ?? '', 500);
    $eventId = is_string($_POST['event_id'] ?? null) ? $_POST['event_id'] : '';
    $confirmed = is_array($_POST['confirm'] ?? null) ? $_POST['confirm'] : [];
    $accountedInput = is_string($_POST['accounted_on'] ?? null) ? trim($_POST['accounted_on']) : '';
    $accounted = app_parse_date($accountedInput)?->format('Y-m-d');
    $today = new DateTimeImmutable('today', new DateTimeZone('Europe/Paris'));
    if (in_array($action, ['return', 'exclude_trip'], true) && $reason === '') {
        $fail(__('mileage_motif_manquant'), $url);
    }
    if ($action === 'set_accounted' && $accountedInput !== '' && ($accounted === null || $accounted > $today->format('Y-m-d'))) {
        $fail(__('mileage_comptabilise_invalide'), $url);
    }
    $member = null;
    foreach (read_json_file(app_data_path('users.json')) as $candidate) {
        if (is_array($candidate) && ($candidate['id'] ?? null) === $declaration['user_id']) {
            $member = $candidate;
        }
    }
    $events = read_json_file(app_data_path('events.json'));
    $outcome = 'stale';
    update_json_file($path, static function (array $raw) use ($action, $id, $revision, $user, $member, $events, $today, $now, $reason, $eventId, $confirmed, $accounted, $year, &$outcome): array {
        $data = app_mileage_normalize($raw);
        $declaration = $data['declarations'][$id] ?? null;
        $expected = $action === 'set_accounted' ? 'accepted' : 'submitted';
        if ($declaration === null || $declaration['revision'] !== $revision || $declaration['status'] !== $expected || $declaration['snapshot'] === null) {
            return $raw;
        }
        $author = ['by_id' => (string) $user['id'], 'by' => (string) $user['username'], 'at' => $now];
        $changes = [];
        if ($action === 'accept') {
            $problem = app_mileage_acceptance_problem($data['settings'], $declaration, app_mileage_review_alerts($data, $declaration, $member, $events, $today), $confirmed);
            if ($problem !== null) {
                $outcome = $problem;
                return $raw;
            }
            $changes = ['status' => 'accepted', 'review' => $author + ['reason' => '', 'signed_copy' => in_array('signed_copy', $confirmed, true), 'power_checked' => true]];
        } elseif ($action === 'return') {
            $changes = ['status' => 'returned', 'review' => $author + ['reason' => $reason]];
        } elseif ($action === 'exclude_trip') {
            $snapshot = app_mileage_exclude_trip($declaration['snapshot'], $eventId, ['reason' => $reason] + $author);
            if ($snapshot === null) {
                $outcome = 'not_excluded';
                return $raw;
            }
            $changes = ['snapshot' => $snapshot];
        } else {
            $changes = ['accounted_on' => $accounted];
        }
        foreach ($raw['declarations'] as $index => $entry) {
            if (is_array($entry) && ($entry['id'] ?? null) === $id) {
                $raw['declarations'][$index] = $changes + ['revision' => $declaration['revision'] + 1] + $entry;
                break;
            }
        }
        $logAction = ['exclude_trip' => 'exclude', 'set_accounted' => 'account'][$action] ?? $action;
        app_attendance_log_append([app_mileage_log_entry($logAction, $year, $member ?? $declaration['snapshot']['member'], $user)]);
        $outcome = 'done';
        return $raw;
    });
    if ($outcome !== 'done') {
        $fail(match ($outcome) {
            'empty' => __('mileage_acceptation_vide'),
            'higher' => __('mileage_acceptation_hausse'),
            'power', 'signed_copy', 'alerts' => __('mileage_acceptation_cases'),
            'not_excluded' => __('mileage_ecarter_impossible'),
            default => __('mileage_version_depassee'),
        }, $url);
    }
    app_flash(match ($action) {
        'accept' => __('mileage_acceptee_message'),
        'return' => __('mileage_renvoyee_message'),
        'exclude_trip' => __('mileage_ecarte_message'),
        default => __('mileage_comptabilise_message'),
    });
    app_redirect($url);
}

if ($action === 'export') {
    $kind = $_POST['kind'] ?? '';
    if (!in_array($kind, ['trips', 'accounting'], true)) {
        http_response_code(400);
        exit(__('demande_invalide_phrase'));
    }
    $today = new DateTimeImmutable('today', new DateTimeZone('Europe/Paris'));
    $current = array_filter(app_mileage_read()['declarations'], static fn (array $declaration): bool => $declaration['year'] === $year && !app_mileage_is_archived($declaration, $today));
    $rows = app_mileage_export_rows($current, $kind);
    if ($rows === []) {
        $fail(__('mileage_export_vide', ['year' => $year]), $tabUrl('declarations'));
    }
    $amount = __('montant') . ' (€)';
    app_send_csv(
        ($kind === 'trips' ? 'frais-km-trajets-' : 'frais-km-comptabilite-') . $year . '.csv',
        $kind === 'trips'
            ? [__('membre'), __('date'), __('lieu'), __('mileage_mission'), __('mileage_mode'), __('mileage_sens'), __('mileage_export_depart'), __('mileage_export_arrivee'), __('mileage_export_km_calcules'), __('mileage_export_km_retenus'), __('mileage_justification'), __('mileage_vehicule'), __('mileage_puissance_fiscale'), $amount]
            : [__('membre'), __('mileage_export_annee'), __('mileage_renonciation_du'), $amount, __('mileage_comptabilise_le')],
        $rows
    );
}

if ($action === 'set_eligibility') {
    $filters = [];
    foreach (['etat', 'statut', 'section'] as $filter) {
        if (is_string($_POST[$filter] ?? null) && $_POST[$filter] !== '') {
            $filters[$filter] = $_POST[$filter];
        }
    }
    $url = $tabUrl('eligibilite') . ($filters !== [] ? '&' . http_build_query($filters) : '');
    // Each line sends what was changed on it, "add" or "remove", and nothing when left as shown: the
    // changes made by someone else in the meantime stay.
    $asked = is_array($_POST['dates'] ?? null) ? $_POST['dates'] : [];
    $changes = [];
    foreach (app_mileage_year_events(read_json_file(app_data_path('events.json')), $year) as $event) {
        $isEligible = app_event_mileage($event) === 'eligible';
        $change = $asked[$event['id']] ?? '';
        if ($change === 'add' && !$isEligible || $change === 'remove' && $isEligible) {
            $changes[$event['id']] = $change === 'add' ? 'eligible' : 'not_eligible';
        }
    }
    if ($changes === []) {
        $fail(__('mileage_aucune_date_choisie'), $url);
    }
    $removed = array_map('strval', array_keys($changes, 'not_eligible', true));
    $used = app_mileage_declarations_using(app_mileage_read(), $removed);
    if ($used > 0 && ($_POST['confirmed'] ?? '') !== (string) $used) {
        // Asked on the page; asked again if the number changed in the meantime.
        $_SESSION['mileage_confirm'] = ['year' => $year, 'changes' => $changes, 'used' => $used, 'filters' => $filters];
        app_redirect($url);
    }
    $changed = 0;
    update_json_file(app_data_path('events.json'), static function (array $events) use ($changes, $user, $impersonator, &$changed): array {
        $entries = [];
        foreach ($events as $index => $event) {
            if (!is_array($event) || !isset($changes[$event['id'] ?? ''])) {
                continue;
            }
            $events[$index] = app_mileage_set_eligibility($event, $changes[$event['id']]);
            $entry = app_event_log_entry($event, $events[$index], $user, $impersonator);
            if ($entry !== null) {
                $entries[] = $entry;
            }
        }
        $changed = count($entries);
        app_attendance_log_append($entries);
        return $events;
    });
    app_flash(__n('mileage_date_enregistree', 'mileage_dates_enregistrees', $changed));
    app_redirect($url);
}

if ($action === 'copy_scale') {
    $copied = null;
    update_json_file($path, static function (array $raw) use ($year, $user, $impersonator, $now, &$copied): array {
        $scales = app_mileage_normalize($raw)['scales'];
        $earlier = array_filter(array_keys($scales), static fn (int $candidate): bool => $candidate < $year);
        if (isset($scales[$year]) || $earlier === []) {
            return $raw;
        }
        $copied = max($earlier);
        // To be checked: a draft, marked as the last published scale until its source is updated.
        $raw['scales'][$year] = ['status' => 'draft', 'provisional' => true, 'updated_at' => $now, 'updated_by' => (string) $user['username'], 'revision' => 1] + $scales[$copied];
        app_attendance_log_append([app_mileage_log_entry('scale', $year, null, $user, $impersonator)]);
        return $raw;
    });
    if ($copied === null) {
        $fail(__('mileage_copie_impossible'), $tabUrl('baremes'));
    }
    app_flash(__('mileage_bareme_copie', ['year' => $copied]));
    app_redirect($tabUrl('baremes'));
}

if ($action === 'save_scale') {
    $activate = ($_POST['status'] ?? '') === 'active';
    $published = app_parse_date($_POST['published_on'] ?? null);
    $percentInput = is_string($_POST['electric_percent'] ?? null) ? trim($_POST['electric_percent']) : '';
    $percent = $percentInput === '' ? null : filter_var($percentInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100]]);
    $scale = [
        'status' => $activate ? 'active' : 'draft',
        'source' => app_clean_line($_POST['source'] ?? '', 300),
        'published_on' => $published?->format('Y-m-d') ?? '',
        'applies_to' => app_clean_line($_POST['applies_to'] ?? '', 120),
        'provisional' => ($_POST['provisional'] ?? '') === '1',
        'electric_percent' => $percent === false ? null : $percent,
    ];
    $states = [];
    foreach (array_keys(MILEAGE_SCALE_ROWS) as $type) {
        [$scale[$type], $states[$type]] = app_mileage_parse_table($type, $_POST[$type] ?? null);
    }
    $error = match (true) {
        in_array('invalid', $states, true) || $percent === false => __('mileage_bareme_valeur_invalide'),
        !$activate => null,
        $states['car'] !== 'complete' => __('mileage_bareme_voiture_incomplet'),
        in_array('partial', $states, true) => __('mileage_bareme_autre_incomplet'),
        !app_mileage_scale_can_be_active($scale) => __('mileage_bareme_source_manquante'),
        default => null,
    };
    $stale = false;
    if ($error === null) {
        update_json_file($path, static function (array $raw) use ($year, $scale, $revision, $user, $impersonator, $now, &$stale): array {
            $current = app_mileage_normalize($raw)['scales'][$year]['revision'] ?? 0;
            if ($current !== $revision) {
                $stale = true;
                return $raw;
            }
            $raw['scales'][$year] = $scale + ['updated_at' => $now, 'updated_by' => (string) $user['username'], 'revision' => $current + 1];
            app_attendance_log_append([app_mileage_log_entry('scale', $year, null, $user, $impersonator)]);
            return $raw;
        });
    }
    if ($stale) {
        $fail(__('mileage_version_depassee'), $tabUrl('baremes'));
    }
    if ($error !== null) {
        // The values typed are shown again.
        $_SESSION['mileage_scale_input'] = ['year' => $year, 'input' => array_intersect_key($_POST, array_flip(['revision', 'source', 'published_on', 'applies_to', 'provisional', 'electric_percent', ...array_keys(MILEAGE_SCALE_ROWS)]))];
        $fail($error, $tabUrl('baremes'));
    }
    app_flash($activate ? __('mileage_bareme_en_service', ['year' => $year]) : __('mileage_bareme_enregistre', ['year' => $year]));
    app_redirect($tabUrl('baremes'));
}

// Settings (controllers) and opening of the declarations (administrators).
$changes = [];
if ($action === 'save_settings') {
    $deadlineInput = is_string($_POST['deadline'] ?? null) ? $_POST['deadline'] : '';
    $deadline = app_parse_date($deadlineInput);
    if ($deadlineInput !== '' && ($deadline === null || $deadline->format('Y-m-d') < $year . '-01-01' || $deadline->format('Y-m-d') > ($year + 1) . '-12-31')) {
        $fail(__('mileage_date_limite_invalide'), $tabUrl('reglages'));
    }
    $coordinates = app_parse_coordinates($_POST['coordinates'] ?? '');
    $changes = [
        'headquarters' => [
            'label' => app_clean_line($_POST['headquarters'] ?? '', 300),
            'coordinates' => $coordinates !== null ? app_format_coordinates($coordinates) : '',
        ],
        'missions' => app_clean_lines($_POST['missions'] ?? '', 30, 80),
        'data_controller' => app_clean_line($_POST['data_controller'] ?? '', 200),
        'data_contact' => app_clean_line($_POST['data_contact'] ?? '', 200),
    ];
} else {
    $retention = filter_var($_POST['retention_years'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => MILEAGE_MIN_RETENTION_YEARS, 'max_range' => 50]]);
    if ($retention === false) {
        $fail(__('mileage_conservation_invalide', ['n' => MILEAGE_MIN_RETENTION_YEARS]), $tabUrl('reglages'));
    }
    $decision = app_parse_date($_POST['decision_on'] ?? null);
    $opening = [
        'eligible' => ($_POST['eligible'] ?? '') === '1',
        'decision_on' => $decision?->format('Y-m-d') ?? '',
        'decision_reference' => app_clean_line($_POST['decision_reference'] ?? '', 200),
    ];
    if ($opening['eligible'] && in_array('', $opening, true)) {
        $fail(__('mileage_decision_manquante'), $tabUrl('reglages'));
    }
    $changes = ['retention_years' => $retention, 'signed_copy' => ($_POST['signed_copy'] ?? '') === '1', 'opening' => $opening];
}
$stale = false;
update_json_file($path, static function (array $raw) use ($action, $changes, $year, $revision, $user, $impersonator, $now, &$stale): array {
    $current = app_mileage_normalize($raw)['settings'];
    if ($current['revision'] !== $revision) {
        $stale = true;
        return $raw;
    }
    if ($action === 'save_opening') {
        // The author and date of the confirmation only change with what is confirmed.
        $previous = $current['opening'];
        $same = array_intersect_key($previous, $changes['opening']) === $changes['opening'] && $previous['confirmed_at'] !== '';
        $changes['opening'] += !$changes['opening']['eligible']
            ? ['confirmed_by' => '', 'confirmed_at' => '']
            : ($same ? ['confirmed_by' => $previous['confirmed_by'], 'confirmed_at' => $previous['confirmed_at']]
                : ['confirmed_by' => (string) ($impersonator ?? $user)['username'], 'confirmed_at' => $now]);
    }
    $raw['settings'] = ['revision' => $current['revision'] + 1] + $changes + (is_array($raw['settings'] ?? null) ? $raw['settings'] : []);
    if ($action === 'save_settings') {
        $deadline = app_parse_date($_POST['deadline'] ?? null)?->format('Y-m-d');
        unset($raw['settings']['deadlines'][$year]);
        if ($deadline !== null && $deadline !== $year . '-12-31') {
            $raw['settings']['deadlines'][$year] = $deadline;
        }
    }
    app_attendance_log_append([app_mileage_log_entry('settings', $year, null, $user, $impersonator)]);
    return $raw;
});
if ($stale) {
    $fail(__('mileage_version_depassee'), $tabUrl('reglages'));
}
app_flash(__('mileage_reglages_enregistres'));
app_redirect($tabUrl('reglages'));
