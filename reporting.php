<?php
declare(strict_types=1);

// "Vues avancées" (menu "Vues"), for every member, one tab per view over 12 rolling months:
// the list of the dates, and the planning (one column per month, one page per six months).
// Logisticians and administrators also have the board view ("Conseil d'administration"): the
// upcoming dates, from today on, with their place, title, audience and comment. The map
// ("Carte") places the dates of the filters by their position, like the map of the Logistique report.
// As on the agenda, artists only see the dates and sections that concern them.
require __DIR__ . '/lib/bootstrap.php';
$user = app_require_login();

// Columns of the date list shown until a member chooses (Date, Événement and Statut always are).
const REPORTING_DEFAULT_COLUMNS = ['lieu', 'horaire'];
const REPORTING_VIEWS = [
    'liste' => 'Liste des dates',
    'planning' => 'Planning annuel',
    'ca' => 'Conseil d’administration',
    'carte' => 'Carte',
];

$timezone = new DateTimeZone('Europe/Paris');
$today = new DateTimeImmutable('today', $timezone);
$viewInput = $_GET['vue'] ?? '';
$view = is_string($viewInput) && isset(REPORTING_VIEWS[$viewInput]) ? $viewInput : 'liste';
// The board view shows the formulas (logistics data): logisticians and administrators only.
$canSeeLogistics = in_array($user['role'], LOGISTICS_ROLES, true);
$reportViews = array_keys(array_filter(REPORTING_VIEWS, static fn (string $label, string $key): bool => $key !== 'ca' || $canSeeLogistics, ARRAY_FILTER_USE_BOTH));
if (!in_array($view, $reportViews, true)) {
    $view = 'liste';
}
// The board view lists every date from today on, whatever the period.
$upcomingOnly = $view === 'ca';

// Period: 12 months from "debut" (YYYY-MM), from January of "annee" for older links, or from the current month.
$currentMonthStart = $today->modify('first day of this month');
$periodStart = $currentMonthStart;
$startInput = $_GET['debut'] ?? '';
$yearInput = $_GET['annee'] ?? '';
if (is_string($startInput) && preg_match('/^(\d{4})-(\d{2})$/', $startInput, $match) === 1 && (int) $match[1] >= 2000 && (int) $match[1] <= 2100 && (int) $match[2] >= 1 && (int) $match[2] <= 12) {
    $periodStart = new DateTimeImmutable($match[1] . '-' . $match[2] . '-01', $timezone);
} elseif (is_string($yearInput) && preg_match('/^\d{4}$/', $yearInput) === 1 && (int) $yearInput >= 2000 && (int) $yearInput <= 2100) {
    $periodStart = new DateTimeImmutable($yearInput . '-01-01', $timezone);
}
$periodEnd = $periodStart->modify('+12 months')->modify('-1 day');
// "Saison" filter ("saison" = year of its first day): a season of the group (Configuration >
// Saisons) replaces the 12 months from "debut". Offered: the seasons that have dates and the
// current one, from the oldest.
$seasonStartSetting = app_season_start();
$seasonOptions = [];
foreach (read_json_file(app_data_path('events.json')) as $seasonEvent) {
    $seasonDate = is_array($seasonEvent) ? app_parse_date($seasonEvent['date'] ?? null) : null;
    if ($seasonDate !== null) {
        $season = app_season_of($seasonDate, $seasonStartSetting);
        $seasonOptions[$season['key']] ??= $season;
    }
}
$currentSeason = app_season_of($today, $seasonStartSetting);
$seasonOptions[$currentSeason['key']] ??= $currentSeason;
$seasonInput = $_GET['saison'] ?? '';
$activeSeason = null;
if (!$upcomingOnly && is_string($seasonInput) && preg_match('/^\d{4}$/', $seasonInput) === 1 && (int) $seasonInput >= 2000 && (int) $seasonInput <= 2100) {
    $activeSeason = app_season_of($today->setDate((int) $seasonInput, $seasonStartSetting['month'], $seasonStartSetting['day']), $seasonStartSetting);
    $seasonOptions[$activeSeason['key']] ??= $activeSeason;
    $periodStart = $activeSeason['first'];
    $periodEnd = $activeSeason['last'];
}
ksort($seasonOptions, SORT_NUMERIC);
$activeSeasonKey = $activeSeason['key'] ?? null;
$months = [];
for ($first = $periodStart->modify('first day of this month'); $first <= $periodEnd; $first = $first->modify('+1 month')) {
    $months[$first->format('Y-m')] = $first;
}

// Filters shared by both tabs: statuses and sections, all checked by default except leads, cancelled and refused dates.
$sectionLabels = app_section_labels();
$tuttiColor = app_tutti_color();
// Every member sees the dates of all sections here (reserved dates aside); only the codes of the
// annual planning and the links to the date pages depend on their sub-sections.
$allLeaves = app_section_leaves();
$filterTree = [];
foreach (app_section_tree() as $branch => $definition) {
    $children = array_intersect_key($definition['children'], array_flip($allLeaves));
    if ($children !== []) {
        $filterTree[$branch] = ['children' => $children] + $definition;
    }
}
$defaultStatuses = array_values(array_diff(array_keys(EVENT_STATUSES), ['lead', 'cancelled', 'refused']));
// Preferences of the member kept in their account: filters ("reporting_filters") and columns
// ("reporting_columns"); null removes one.
$saveProfile = static function (string $key, ?array $value) use ($user): void {
    update_json_file(app_data_path('users.json'), static function (array $users) use ($user, $key, $value): array {
        foreach ($users as &$account) {
            if (is_array($account) && ($account['id'] ?? null) === $user['id']) {
                if ($value === null) {
                    unset($account[$key]);
                } else {
                    $account[$key] = $value;
                }
            }
        }
        unset($account);
        return $users;
    });
};
// Filters: those sent by the form, otherwise those kept in the account, otherwise the defaults
// below; "Réinitialiser" forgets the kept ones.
$storedFilters = is_array($user['reporting_filters'] ?? null) ? $user['reporting_filters'] : null;
if (($_GET['reinitialiser'] ?? '') === '1') {
    if ($storedFilters !== null) {
        $saveProfile('reporting_filters', null);
    }
    $filterInput = null;
} elseif (isset($_GET['filtre'])) {
    $filterInput = [
        'statut' => $_GET['statut'] ?? [],
        'section' => $_GET['section'] ?? [],
        'infos' => ($_GET['infos'] ?? '') === '1',
        'reservees' => ($_GET['reservees'] ?? '') === '1',
        // Only sent by the form of logisticians and administrators.
        'formule' => isset($_GET['formules_envoyees']) ? ($_GET['formule'] ?? []) : null,
    ];
} else {
    $filterInput = $storedFilters;
}
$filterActive = $filterInput !== null;
$selectedStatuses = $filterActive ? app_clean_choices($filterInput['statut'] ?? [], EVENT_STATUSES) : $defaultStatuses;
// Sections: a sub-section box shows the dates concerning it; a branch box ("section mère") shows the
// dates of the whole branch (all its sub-sections), independently of its sub-section boxes.
// By default: the member's own sub-sections and their branches (everything for an account without
// section), plus the "Information" dates of every section.
$allBranches = array_keys($filterTree);
$memberLeaves = array_values(array_intersect($allLeaves, app_expand_sections(app_user_sections($user))));
$defaultLeaves = $memberLeaves !== [] ? $memberLeaves : $allLeaves;
$defaultBranches = $memberLeaves !== []
    ? array_values(array_intersect($allBranches, array_map('app_section_branch', $memberLeaves)))
    : $allBranches;
$sectionInput = $filterActive && is_array($filterInput['section'] ?? null) ? array_filter($filterInput['section'], 'is_string') : [];
$selectedLeaves = $filterActive ? array_values(array_intersect($allLeaves, $sectionInput)) : $defaultLeaves;
$selectedBranches = $filterActive ? array_values(array_intersect($allBranches, $sectionInput)) : $defaultBranches;
// "Information" dates of every section, whatever the section boxes.
$showAllInformation = !$filterActive || ($filterInput['infos'] ?? false) === true;
// Reserved dates (shown only to those who may see them, app_user_can_see_event()) can be left out.
$showReserved = !$filterActive || ($filterInput['reservees'] ?? false) === true;
// Formulas of the dates (logistics): logisticians and administrators can keep only some of them;
// "_none" stands for the dates without formula. All are shown by default.
$formulaOptions = $canSeeLogistics ? app_logistics_formulas() + ['_none' => __('sans_formule')] : [];
$selectedFormulas = $filterActive && is_array($filterInput['formule'] ?? null)
    ? app_clean_choices($filterInput['formule'], $formulaOptions)
    : array_keys($formulaOptions);
$filtersFormulas = $canSeeLogistics && $selectedFormulas !== array_keys($formulaOptions);
// Optional columns of the date list, chosen by each member and kept in their account
// ("reporting_columns"); the formula and the fee (logistics) are offered to logisticians and
// administrators only. Listed in the order of the table's columns.
$columnChoices = array_filter([
    'lieu' => __('lieu'),
    'sections' => __('diffusion'),
    'formule' => $canSeeLogistics ? __('formule') : null,
    'horaire' => __('horaire'),
    'cachet' => $canSeeLogistics ? __('cachet') : null,
], static fn (?string $label): bool => $label !== null);
$storedColumns = is_array($user['reporting_columns'] ?? null) ? $user['reporting_columns'] : REPORTING_DEFAULT_COLUMNS;
$shownColumns = array_values(array_intersect(array_keys($columnChoices), $storedColumns));
if (($_GET['colonnes_envoyees'] ?? '') === '1') {
    $postedColumns = app_clean_choices($_GET['colonne'] ?? [], $columnChoices);
    if ($postedColumns !== $shownColumns) {
        // Columns the member may not choose (the fee for an organizer…) are kept as they were.
        $kept = array_values(array_diff($storedColumns, array_keys($columnChoices)));
        $saveProfile('reporting_columns', array_values(array_unique([...$kept, ...$postedColumns])));
        $shownColumns = $postedColumns;
    }
}
$showColumn = static fn (string $column): bool => in_array($column, $shownColumns, true);
// Formula and fee of each date for their columns (logistics data, read only when shown); the
// formulas are named by the association (Paramètres des devis › Formules).
$logistics = $showColumn('formule') || $showColumn('cachet') || $filtersFormulas ? app_logistics_read() : [];
$formulaLabels = $showColumn('formule') ? app_logistics_formulas() : [];
// Map view: the dates of the filters placed by their position; 'mapUnplaced' counts the others.
$mapPoints = [];
$mapUnplaced = 0;

$isDefaultFilter = $selectedStatuses === $defaultStatuses && $selectedLeaves === $defaultLeaves
    && $selectedBranches === $defaultBranches && $showAllInformation && $showReserved && !$filtersFormulas;
// Filters sent by the form are kept for the next visits (none kept when they are the defaults,
// which then follow the member's sections).
if (isset($_GET['filtre']) && ($_GET['reinitialiser'] ?? '') !== '1') {
    $chosenFilters = $isDefaultFilter ? null : [
        'statut' => $selectedStatuses,
        'section' => [...$selectedBranches, ...$selectedLeaves],
        'infos' => $showAllInformation,
        'reservees' => $showReserved,
    ] + ($filtersFormulas ? ['formule' => $selectedFormulas] : []);
    if ($chosenFilters !== $storedFilters) {
        $saveProfile('reporting_filters', $chosenFilters);
    }
}
// Whether a date passes the section filter.
$matchesSections = static function (array $event) use ($selectedLeaves, $selectedBranches, $showAllInformation): bool {
    $leaves = app_event_leaves($event);
    if (array_intersect($leaves, $selectedLeaves) !== []) {
        return true;
    }
    if ($showAllInformation && ($event['status'] ?? null) === 'information') {
        return true;
    }
    foreach ($selectedBranches as $branch) {
        if (array_diff(array_keys(app_section_tree()[$branch]['children']), $leaves) === []) {
            return true;
        }
    }
    return false;
};

// Dates of the period (a date over several days counts if one of its days falls in it), or the
// upcoming ones for the board view, and the same dates by day ("Y-m-d" => list) for the planning.
$rangeStart = $upcomingOnly ? $today : $periodStart;
$rangeEnd = $upcomingOnly ? null : $periodEnd;
$periodEvents = [];
$eventsByDay = [];
$statusCounts = array_fill_keys(array_keys(EVENT_STATUSES), 0);
// Dates of the period left out by the "Formules" filter only (shown in a notice).
$formulaHidden = 0;
$monthCounts = array_fill_keys(array_keys($months), 0);
$sourceEvents = read_json_file(app_data_path('events.json'));
// Codes written in the planning labels: every concerned section for organizers and administrators;
// for the others, only their own concerned sub-sections (no code when none is theirs).
$seesAllCodes = in_array($user['role'], ALL_SECTIONS_ROLES, true);
$seenState = app_seen_state($user);
// Sorted first so that several dates on the same day appear by start time in the planning cells.
usort($sourceEvents, 'app_compare_events');
foreach ($sourceEvents as $event) {
    $start = is_array($event) ? app_parse_date($event['date'] ?? null) : null;
    if ($start === null || !is_string($event['id'] ?? null) || !is_string($event['title'] ?? null)) {
        continue;
    }
    if (
        !$matchesSections($event)
        || (app_event_is_reserved($event) && (!$showReserved || !app_user_can_see_event($user, $event)))
    ) {
        continue;
    }
    $end = app_parse_date($event['end_date'] ?? null);
    $end = $end !== null && $end >= $start ? $end : $start;
    if ($end < $rangeStart || ($rangeEnd !== null && $start > $rangeEnd)) {
        continue;
    }
    $status = is_string($event['status'] ?? null) && isset(EVENT_STATUSES[$event['status']]) ? $event['status'] : 'pending';
    // Every status is counted in the summary, even those hidden by the filter.
    $statusCounts[$status]++;
    if (!in_array($status, $selectedStatuses, true)) {
        continue;
    }
    if ($filtersFormulas && !in_array(app_event_logistics($logistics, $event['id'])['formula'] ?? '_none', $selectedFormulas, true)) {
        $formulaHidden++;
        continue;
    }
    if ($view === 'carte') {
        $point = app_event_coordinates($event) ?? app_map_coordinates(app_event_roadmap($event)['location_url']);
        if ($point === null) {
            $mapUnplaced++;
        } else {
            $mapPoints[] = [
                'lat' => round($point[0], 6),
                'lng' => round($point[1], 6),
                'title' => $event['title'],
                'date' => $start->format('d/m/Y'),
                'location' => is_string($event['location'] ?? null) ? trim($event['location']) : '',
                'status' => app_statuses()[$status],
                // Confirmed and completed dates are filled discs, the others hollow ones.
                'proposal' => !in_array($status, ['confirmed', 'completed'], true),
                'url' => app_user_can_see_event($user, $event) ? 'event.php?' . http_build_query(['id' => $event['id']]) : '',
            ];
        }
    }
    $displaySections = app_section_display_items(app_event_leaves($event));
    $isTutti = ($event['tutti'] ?? false) === true;
    $codedSections = $isTutti ? [] : ($seesAllCodes
        ? $displaySections
        : app_section_display_items(array_values(array_intersect(app_event_leaves($event), $memberLeaves))));
    $location = is_string($event['location'] ?? null) ? trim($event['location']) : '';
    // Planning label, e.g. "[B+b.ig] Pontivy, Fêtes de la musique".
    $label = ($isTutti ? '[Tutti] ' : ($codedSections !== [] ? '[' . implode('+', array_map('app_section_code', $codedSections)) . '] ' : ''))
        . ($location !== '' ? $location . ', ' : '') . $event['title'];
    // Dates of other sub-sections are listed for artists, without a link to a page they cannot open.
    $item = ['id' => $event['id'], 'title' => $event['title'], 'status' => $status, 'label' => $label, 'linked' => app_user_can_see_event($user, $event)];
    // "Nouveau" / "Modifié" only on the dates the member can open.
    $item['change'] = $item['linked'] ? app_event_change_notice($event, $user, $seenState) : null;
    $shown = false;
    for ($day = max($start, $periodStart); !$upcomingOnly && $day <= min($end, $periodEnd, $start->modify('+60 days')); $day = $day->modify('+1 day')) {
        // The label is written on the first day of the date within the period; following days are only coloured.
        $eventsByDay[$day->format('Y-m-d')][] = $item + ['first' => !$shown];
        $shown = true;
    }
    $listedMonth = max($start, $rangeStart)->format('Y-m');
    $monthCounts[$listedMonth] = ($monthCounts[$listedMonth] ?? 0) + 1;
    $periodEvents[] = $item + [
        'start' => $start,
        'sort' => app_event_sort_key($event),
        'end' => $end > $start ? $end : null,
        'month' => $listedMonth,
        'all_day' => ($event['all_day'] ?? false) === true,
        'time' => app_event_time_range($event),
        'location' => $location,
        'sections' => $displaySections,
        // Sections whose code is written in the planning label (none for a "Tutti" date).
        'coded_sections' => $codedSections,
        'tutti' => $isTutti,
        'comment' => app_event_comment($event),
    ];
}
usort($periodEvents, static fn (array $first, array $second): int => $first['sort'] <=> $second['sort']);
$totalEvents = count($periodEvents);

// Public holidays and school holidays of the years covered, administered from the Configuration.
$calendarSettings = app_calendar_settings();
$holidays = [];
$schoolHolidayDays = [];
foreach (array_unique([(int) $periodStart->format('Y'), (int) $periodEnd->format('Y')]) as $coveredYear) {
    $holidays += app_public_holidays($coveredYear, $calendarSettings);
    $schoolHolidayDays += app_school_holiday_days($coveredYear, $calendarSettings);
}

// Month titles of the planning: in French, bilingual Breton / French as on the group's paper
// planning; texts of their own, so that each installation can adapt them (Configuration > Langues).
$monthNames = ['', __('planning_mois_1'), __('planning_mois_2'), __('planning_mois_3'), __('planning_mois_4'), __('planning_mois_5'), __('planning_mois_6'),
    __('planning_mois_7'), __('planning_mois_8'), __('planning_mois_9'), __('planning_mois_10'), __('planning_mois_11'), __('planning_mois_12')];
// In the planning, the year is shown on the first month of each page and on January.
$monthTitle = static fn (DateTimeImmutable $month, bool $withYear): string => $monthNames[(int) $month->format('n')] . ($withYear ? ' ' . $month->format('Y') : '');
$monthYear = static fn (DateTimeImmutable $month): string => app_month_name((int) $month->format('n')) . ' ' . $month->format('Y');
$periodLabel = $activeSeason !== null ? $activeSeason['label'] : $monthYear($periodStart) . ' – ' . $monthYear($periodEnd);
// Links keep the period and, when they differ from the defaults, the filters.
$filterQuery = $isDefaultFilter ? [] : ['filtre' => '1', 'statut' => $selectedStatuses, 'section' => [...$selectedBranches, ...$selectedLeaves]]
    + ($showAllInformation ? ['infos' => '1'] : []) + ($showReserved ? ['reservees' => '1'] : []);
$reportUrl = static fn (string $targetView, DateTimeImmutable $targetStart, ?string $targetSeason = null): string => 'reporting.php?'
    . http_build_query(['vue' => $targetView, 'debut' => $targetStart->format('Y-m')] + ($targetSeason !== null ? ['saison' => $targetSeason] : []) + $filterQuery);
$sectionSummary = $selectedLeaves === $allLeaves && $selectedBranches === $allBranches
    ? __('toutes_sections_2')
    : ($selectedLeaves === [] && $selectedBranches === []
        ? __('aucune_section_2')
        : implode(', ', [
            ...array_map(static fn (string $id): string => __('section_toute_branche_2', ['section' => $sectionLabels[$id]]), $selectedBranches),
            ...array_map(static fn (string $id): string => $sectionLabels[$id], $selectedLeaves),
        ]));
$sectionSummary .= $showAllInformation && ($selectedLeaves !== $allLeaves) ? __('dates_information_de_toutes_les_sections') : '';
$sectionSummary .= $showReserved ? '' : __('sans_dates_reservees');
$sectionSummary .= $filtersFormulas ? __('formules_resume', ['n' => count($selectedFormulas), 'total' => count($formulaOptions)]) : '';

// Names of the views, in the language of the page.
$viewLabel = static fn (string $view): string => match ($view) {
    'planning' => __('planning_annuel'),
    'ca' => __('conseil_administration'),
    'carte' => __('carte'),
    default => __('liste_dates'),
};

app_header(__('vues_avancees_view', ['view' => $viewLabel($view)]), $user);
?>
      <section class="management-section reporting">
        <div class="eyebrow-row">
          <p class="eyebrow"><span class="eyebrow-line"></span> <?= app_escape(__('agenda_majuscules')) ?></p>
          <?php app_page_links([['Retour à l’agenda', 'index.php']]); ?>
        </div>
        <div class="section-heading">
          <div>
            <h1><?= app_escape(__('vues_avancees_2')) ?><span class="print-only"> — <?= app_escape($viewLabel($view)) ?></span><span class="heading-dot">.</span></h1>
          </div>
          <div class="page-actions">
            <button class="secondary-button compact-button" type="button" data-print><?= app_escape(__('imprimer')) ?></button>
          </div>
        </div>

        <?php if ($activeSeason !== null): ?>
        <?php
            $previousSeason = app_season_of($activeSeason['first']->modify('-1 day'), $seasonStartSetting);
            $nextSeason = app_season_of($activeSeason['last']->modify('+1 day'), $seasonStartSetting);
        ?>
        <div class="planning-toolbar">
          <nav class="planning-years" aria-label="<?= app_escape(__('changer_saison')) ?>">
            <a class="secondary-button compact-button" href="<?= app_escape($reportUrl($view, $previousSeason['first'], $previousSeason['key'])) ?>" title="<?= app_escape($previousSeason['label']) ?>"><?= app_escape(__('saison_precedente')) ?></a>
            <strong class="planning-year planning-period" title="<?= app_escape(app_season_range($activeSeason)) ?>"><?= app_escape($periodLabel) ?></strong>
            <a class="secondary-button compact-button" href="<?= app_escape($reportUrl($view, $nextSeason['first'], $nextSeason['key'])) ?>" title="<?= app_escape($nextSeason['label']) ?>"><?= app_escape(__('saison_suivante')) ?></a>
            <a class="section-note page-switch planning-reset" href="<?= app_escape($reportUrl($view, $currentMonthStart)) ?>"><?= app_escape(__('revenir_mois_cours')) ?></a>
          </nav>
        </div>
        <?php elseif (!$upcomingOnly): ?>
        <div class="planning-toolbar">
          <nav class="planning-years" aria-label="<?= app_escape(__('changer_periode')) ?>">
            <a class="secondary-button compact-button" href="<?= app_escape($reportUrl($view, $periodStart->modify('-12 months'))) ?>" title="<?= app_escape(__('reculer_dun_an')) ?>"><?= app_escape(__('1_an_2')) ?></a>
            <a class="secondary-button compact-button" href="<?= app_escape($reportUrl($view, $periodStart->modify('-1 month'))) ?>" title="<?= app_escape(__('reculer_dun_mois')) ?>"><?= app_escape(__('1_mois_2')) ?></a>
            <strong class="planning-year planning-period"><?= app_escape($periodLabel) ?></strong>
            <a class="secondary-button compact-button" href="<?= app_escape($reportUrl($view, $periodStart->modify('+1 month'))) ?>" title="<?= app_escape(__('avancer_dun_mois')) ?>"><?= app_escape(__('1_mois')) ?></a>
            <a class="secondary-button compact-button" href="<?= app_escape($reportUrl($view, $periodStart->modify('+12 months'))) ?>" title="<?= app_escape(__('avancer_dun_an')) ?>"><?= app_escape(__('1_an')) ?></a>
            <?php if ($periodStart != $currentMonthStart): ?>
            <a class="section-note page-switch planning-reset" href="<?= app_escape($reportUrl($view, $currentMonthStart)) ?>"><?= app_escape(__('revenir_mois_cours')) ?></a>
            <?php endif; ?>
          </nav>
        </div>
        <?php endif; ?>

        <?php // Kept open after a change of the filter (each box applies it at once, see menu.js). ?>
        <details class="report-filters"<?= isset($_GET['ouvert']) ? ' open' : '' ?>>
          <summary>
            <span class="report-filters-title"><?= app_escape(__('filtres')) ?></span>
            <span class="report-filters-summary"><?= $activeSeason !== null ? app_escape($activeSeason['label']) . ' · ' : '' ?><?= app_escape(__n('statut_total', 'statuts_total', count($selectedStatuses), ['total' => count(EVENT_STATUSES)])) ?> · <?= app_escape($sectionSummary) ?></span>
          </summary>
          <form class="report-filters-form" method="get" action="reporting.php" data-autosubmit>
            <input type="hidden" name="ouvert" value="1">
            <input type="hidden" name="vue" value="<?= $view ?>">
            <input type="hidden" name="debut" value="<?= $periodStart->format('Y-m') ?>">
            <input type="hidden" name="filtre" value="1">
            <?php if (!$upcomingOnly): ?>
            <?php // One button per season (links: the other filters are kept, and the box stays open). ?>
            <div class="report-filter-row">
              <span class="report-filter-label"><?= app_escape(__('saison_label')) ?></span>
              <div class="report-filter-options report-season-buttons">
                <a class="filter-button<?= $activeSeason === null ? ' is-active' : '' ?>" href="<?= app_escape($reportUrl($view, $activeSeason !== null ? $currentMonthStart : $periodStart) . '&ouvert=1') ?>"<?= $activeSeason === null ? ' aria-current="page"' : '' ?>><?= app_escape(__('douze_mois_periode_choisie')) ?></a>
                <?php foreach ($seasonOptions as $seasonKey => $season): ?>
                <?php $isActiveSeason = (string) $seasonKey === $activeSeasonKey; ?>
                <a class="filter-button<?= $isActiveSeason ? ' is-active' : '' ?>" href="<?= app_escape($reportUrl($view, $season['first'], (string) $seasonKey) . '&ouvert=1') ?>" title="<?= app_escape(app_season_range($season)) ?>"<?= $isActiveSeason ? ' aria-current="page"' : '' ?>><?= app_escape($season['label']) ?><?= (string) $seasonKey === $currentSeason['key'] ? ' ' . app_escape(__('en_cours_parentheses')) : '' ?></a>
                <?php endforeach; ?>
              </div>
            </div>
            <?php // The chosen season goes along with the other filters when they change. ?>
            <?php if ($activeSeasonKey !== null): ?><input type="hidden" name="saison" value="<?= app_escape($activeSeasonKey) ?>"><?php endif; ?>
            <?php endif; ?>
            <fieldset class="report-filter-row">
              <legend class="report-filter-label"><?= app_escape(__('statut_label')) ?></legend>
              <div class="report-filter-options">
                <?php foreach (app_statuses() as $status => $label): ?>
                <label class="section-assignment-option"><input type="checkbox" name="statut[]" value="<?= $status ?>"<?= in_array($status, $selectedStatuses, true) ? ' checked' : '' ?>> <span class="planning-dot planning-dot-<?= $status ?>" aria-hidden="true"></span><?= app_escape($label) ?></label>
                <?php endforeach; ?>
              </div>
            </fieldset>
            <fieldset class="report-filter-row">
              <legend class="report-filter-label"><?= app_escape(__('sections_label')) ?></legend>
              <div class="report-filter-sections">
                <?php // Ticks or unticks every branch and sub-section at once (menu.js, data-check-all). ?>
                <label class="section-assignment-option report-filter-all"><input type="checkbox" data-check-all="section[]"<?= $selectedLeaves === $allLeaves && $selectedBranches === $allBranches ? ' checked' : '' ?>> <strong><?= app_escape(__('toutes_sections')) ?></strong></label>
                <div class="report-filter-branches">
                  <?php foreach ($filterTree as $branch => $definition): ?>
                  <div class="section-assignment-group report-filter-branch">
                    <label class="section-assignment-option section-assignment-parent" title="<?= app_escape(__('dates_concernant_toute_branche')) ?>"><input type="checkbox" name="section[]" value="<?= app_escape($branch) ?>"<?= in_array($branch, $selectedBranches, true) ? ' checked' : '' ?>> <?= app_escape($definition['label']) ?> <span class="field-optional"><?= app_escape(__('toute_branche_parentheses')) ?></span> :</label>
                    <div class="section-assignment-children">
                      <?php foreach ($definition['children'] as $leaf => $label): ?>
                      <label class="section-assignment-option"><input type="checkbox" name="section[]" value="<?= app_escape($leaf) ?>"<?= in_array($leaf, $selectedLeaves, true) ? ' checked' : '' ?>> <?= app_escape($label) ?></label>
                      <?php endforeach; ?>
                    </div>
                  </div>
                  <?php endforeach; ?>
                </div>
              </div>
            </fieldset>
            <fieldset class="report-filter-row">
              <legend class="report-filter-label"><?= app_escape(__('informations_label')) ?></legend>
              <div class="report-filter-options">
                <label class="section-assignment-option"><input type="checkbox" name="infos" value="1"<?= $showAllInformation ? ' checked' : '' ?>> <?= app_escape(__('dates_information_toutes_sections')) ?></label>
              </div>
            </fieldset>
            <fieldset class="report-filter-row">
              <legend class="report-filter-label"><?= app_escape(__('dates_reservees_label')) ?></legend>
              <div class="report-filter-options">
                <label class="section-assignment-option"><input type="checkbox" name="reservees" value="1"<?= $showReserved ? ' checked' : '' ?>> <?= app_escape(__('afficher_dates_reservees')) ?> <span class="field-optional"><?= app_escape(__('seulement_celles_vous_pouvez_voir_parentheses')) ?></span></label>
              </div>
            </fieldset>
            <?php if ($canSeeLogistics && $formulaOptions !== []): ?>
            <fieldset class="report-filter-row">
              <legend class="report-filter-label"><?= app_escape(__('formules_label')) ?></legend>
              <input type="hidden" name="formules_envoyees" value="1">
              <div class="report-filter-options">
                <?php foreach ($formulaOptions as $formulaKey => $formulaLabel): ?>
                <label class="section-assignment-option"><input type="checkbox" name="formule[]" value="<?= app_escape($formulaKey) ?>"<?= in_array($formulaKey, $selectedFormulas, true) ? ' checked' : '' ?>> <?= app_escape($formulaLabel) ?></label>
                <?php endforeach; ?>
              </div>
            </fieldset>
            <?php endif; ?>
            <?php if ($view === 'liste'): ?>
            <fieldset class="report-filter-row">
              <legend class="report-filter-label"><?= app_escape(__('colonnes_label')) ?></legend>
              <input type="hidden" name="colonnes_envoyees" value="1">
              <div class="report-filter-options">
                <?php foreach ($columnChoices as $column => $label): ?>
                <label class="section-assignment-option"><input type="checkbox" name="colonne[]" value="<?= $column ?>"<?= $showColumn($column) ? ' checked' : '' ?>> <?= app_escape($label) ?></label>
                <?php endforeach; ?>
                <span class="log-sub"><?= app_escape(__('colonnes_memorisees_compte')) ?></span>
              </div>
            </fieldset>
            <?php endif; ?>
            <div class="report-filter-actions">
              <button class="primary-button compact-button" type="submit" data-autosubmit-button><?= app_escape(__('appliquer')) ?></button>
              <?php if (!$isDefaultFilter): ?>
              <a class="section-note page-switch" href="reporting.php?<?= app_escape(http_build_query(['vue' => $view, 'debut' => $periodStart->format('Y-m')] + ($activeSeasonKey !== null ? ['saison' => $activeSeasonKey] : []) + ['reinitialiser' => '1'])) ?>"><?= app_escape(__('reinitialiser')) ?></a>
              <?php endif; ?>
            </div>
          </form>
        </details>

        <nav class="detail-tabs" aria-label="<?= app_escape(__('rapports')) ?>">
          <?php foreach ($reportViews as $tabView): ?>
          <a class="detail-tab" href="<?= app_escape($reportUrl($tabView, $periodStart, $activeSeasonKey)) ?>"<?= $view === $tabView ? ' aria-current="page"' : '' ?>><?= app_escape($viewLabel($tabView)) ?></a>
          <?php endforeach; ?>
        </nav>

        <section class="management-panel detail-panel has-tabs reporting-panel" aria-label="<?= app_escape($viewLabel($view)) ?>">
          <div class="planning-summary">
            <p><?= app_escape($upcomingOnly ? __n('date_a_venir', 'dates_a_venir', $totalEvents) : __n('date_affichee_periode_period', 'dates_affichees_periode_period', $totalEvents, ['period' => $periodLabel])) ?> · <?= app_escape($sectionSummary) ?></p>
            <?php if ($formulaHidden > 0): ?>
            <?php // Same filters with every formula ticked ("Sans formule" included). ?>
            <?php $allFormulasUrl = 'reporting.php?' . http_build_query(['vue' => $view, 'debut' => $periodStart->format('Y-m')] + ($activeSeasonKey !== null ? ['saison' => $activeSeasonKey] : []) + ['filtre' => '1', 'statut' => $selectedStatuses, 'section' => [...$selectedBranches, ...$selectedLeaves]] + ($showAllInformation ? ['infos' => '1'] : []) + ($showReserved ? ['reservees' => '1'] : []) + ['formules_envoyees' => '1', 'formule' => array_keys($formulaOptions)]); ?>
            <p class="report-formula-notice" role="status"><?= app_escape(__n('date_masquee_filtre_formules', 'dates_masquees_filtre_formules', $formulaHidden)) ?> <a class="page-switch" href="<?= app_escape($allFormulasUrl) ?>"><?= app_escape(__('afficher_toutes_formules')) ?></a></p>
            <?php endif; ?>
            <ul class="planning-legend" aria-label="<?= app_escape(__('legende_statuts')) ?>">
              <?php foreach (app_statuses() as $status => $label): ?>
              <li class="<?= in_array($status, $selectedStatuses, true) ? '' : 'is-hidden-status' ?>"<?= in_array($status, $selectedStatuses, true) ? '' : ' title="' . app_escape(__('masque_filtre')) . '"' ?>><span class="planning-dot planning-dot-<?= $status ?>" aria-hidden="true"></span><?= app_escape($label) ?> <span class="planning-legend-count"><?= $statusCounts[$status] ?></span></li>
              <?php endforeach; ?>
            </ul>
          </div>

          <?php if ($view === 'ca'): ?>
          <?php if ($periodEvents === []): ?>
          <p class="muted-copy"><?= app_escape(__('aucune_date_a_venir_filtres')) ?></p>
          <?php else: ?>
          <div class="log-scroll">
            <table class="report-list report-board">
              <thead>
                <tr>
                  <th scope="col"><?= app_escape(__('date')) ?></th>
                  <th scope="col"><?= app_escape(__('lieu')) ?></th>
                  <th scope="col"><?= app_escape(__('evenement')) ?></th>
                  <th scope="col"><?= app_escape(__('diffusion')) ?></th>
                  <th scope="col"><?= app_escape(__('commentaire')) ?></th>
                </tr>
              </thead>
              <?php $currentMonth = null; ?>
              <?php foreach ($periodEvents as $item): ?>
              <?php if ($item['month'] !== $currentMonth): ?>
              <?php if ($currentMonth !== null): ?></tbody><?php endif; ?>
              <?php $currentMonth = $item['month']; ?>
              <tbody>
                <tr class="report-month-row"><th scope="rowgroup" colspan="5"><?= app_escape($monthNames[(int) substr($currentMonth, 5)] . ' ' . substr($currentMonth, 0, 4)) ?> <span><?= app_escape(__n('date_2', 'n_dates', $monthCounts[$currentMonth])) ?></span></th></tr>
              <?php endif; ?>
                <tr class="report-row status-<?= $item['status'] ?>">
                  <td class="report-date">
                    <?= app_escape(app_weekday_short((int) $item['start']->format('N')) . ' ' . $item['start']->format('d/m/Y')) ?>
                    <?php if ($item['end'] !== null): ?><span class="log-sub">→ <?= app_escape(app_weekday_short((int) $item['end']->format('N')) . ' ' . $item['end']->format('d/m/Y')) ?></span><?php endif; ?>
                  </td>
                  <td><?= $item['location'] !== '' ? app_escape($item['location']) : '<span class="log-sub">—</span>' ?></td>
                  <td><?php if ($item['linked']): ?><a class="event-title-link" href="event.php?id=<?= rawurlencode($item['id']) ?>"><?= app_escape($item['title']) ?></a><?php else: ?><?= app_escape($item['title']) ?><?php endif; ?><?= app_change_badge($item['change']) ?></td>
                  <td>
                    <div class="report-sections">
                      <?php if ($item['tutti']): ?>
                      <span class="section-tag tag-tutti tag-<?= app_escape($tuttiColor) ?>"><?= app_escape(__('tutti')) ?></span>
                      <?php else: ?>
                      <?php foreach ($item['sections'] as $sectionId): ?>
                      <span class="section-tag <?= app_escape(app_section_css_class($sectionId)) ?>"><?= app_escape($sectionLabels[$sectionId]) ?></span>
                      <?php endforeach; ?>
                      <?php endif; ?>
                    </div>
                  </td>
                  <td class="report-comment"><?= $item['comment'] !== '' ? nl2br(app_escape($item['comment']), false) : '<span class="log-sub">—</span>' ?></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <?php endif; ?>

          <?php elseif ($view === 'carte'): ?>
          <p class="field-help"><?= app_escape(__('carte_dates_aide')) ?><?php if ($mapUnplaced > 0): ?> <strong><?= app_escape(__n('date_sans_lieu_geolocalise', 'dates_sans_lieu_geolocalise', $mapUnplaced)) ?></strong><?php endif; ?></p>
          <?php if ($mapPoints === []): ?>
          <p class="muted-copy"><?= app_escape(__('aucune_date_geolocalisee_phrase')) ?></p>
          <?php endif; ?>
          <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="">
          <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin="" defer></script>
          <script src="<?= app_escape(app_asset_url('logistics-map.js')) ?>" defer></script>
          <div class="report-map reporting-map" data-report-map="<?= app_escape(json_encode($mapPoints, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) ?>" data-attribution="<?= app_escape('&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>') ?>" role="region" aria-label="<?= app_escape(__('carte')) ?>"></div>

          <?php elseif ($view === 'liste'): ?>
          <?php if ($periodEvents === []): ?>
          <p class="muted-copy"><?= app_escape(__('aucune_date_correspond_filtres_periode_period', ['period' => $periodLabel])) ?></p>
          <?php else: ?>
          <div class="log-scroll">
            <table class="report-list">
              <thead>
                <tr>
                  <th scope="col"><?= app_escape(__('date')) ?></th>
                  <?php if ($showColumn('lieu')): ?><th scope="col"><?= app_escape(__('lieu')) ?></th><?php endif; ?>
                  <th scope="col"><?= app_escape(__('evenement')) ?></th>
                  <?php if ($showColumn('sections')): ?><th scope="col"><?= app_escape(__('diffusion')) ?></th><?php endif; ?>
                  <?php if ($showColumn('formule')): ?><th scope="col"><?= app_escape(__('formule')) ?></th><?php endif; ?>
                  <?php if ($showColumn('horaire')): ?><th scope="col"><?= app_escape(__('horaire')) ?></th><?php endif; ?>
                  <th scope="col"><?= app_escape(__('statut')) ?></th>
                  <?php if ($showColumn('cachet')): ?><th scope="col" class="amount-cell"><?= app_escape(__('cachet')) ?></th><?php endif; ?>
                </tr>
              </thead>
              <?php $currentMonth = null; ?>
              <?php foreach ($periodEvents as $item): ?>
              <?php if ($item['month'] !== $currentMonth): ?>
              <?php if ($currentMonth !== null): ?></tbody><?php endif; ?>
              <?php $currentMonth = $item['month']; ?>
              <tbody>
                <tr class="report-month-row"><th scope="rowgroup" colspan="<?= 3 + count($shownColumns) ?>"><?= app_escape($monthNames[(int) substr($currentMonth, 5)] . ' ' . substr($currentMonth, 0, 4)) ?> <span><?= app_escape(__n('date_2', 'n_dates', $monthCounts[$currentMonth])) ?></span></th></tr>
              <?php endif; ?>
                <tr class="report-row status-<?= $item['status'] ?>">
                  <td class="report-date">
                    <?= app_escape(app_weekday_short((int) $item['start']->format('N')) . ' ' . $item['start']->format('d/m/Y')) ?>
                    <?php if ($item['end'] !== null): ?><span class="log-sub">→ <?= app_escape(app_weekday_short((int) $item['end']->format('N')) . ' ' . $item['end']->format('d/m/Y')) ?></span><?php endif; ?>
                  </td>
                  <?php if ($showColumn('lieu')): ?><td><?= $item['location'] !== '' ? app_escape($item['location']) : '<span class="log-sub">—</span>' ?></td><?php endif; ?>
                  <td><?php if ($item['linked']): ?><a class="event-title-link" href="event.php?id=<?= rawurlencode($item['id']) ?>"><?= app_escape($item['title']) ?></a><?php else: ?><?= app_escape($item['title']) ?><?php endif; ?><?= app_change_badge($item['change']) ?></td>
                  <?php $followUp = $logistics !== [] ? app_event_logistics($logistics, $item['id']) : null; ?>
                  <?php if ($showColumn('sections')): ?>
                  <td>
                    <div class="report-sections">
                      <?php if ($item['tutti']): ?>
                      <span class="section-tag tag-tutti tag-<?= app_escape($tuttiColor) ?>"><?= app_escape(__('tutti')) ?></span>
                      <?php else: ?>
                      <?php foreach ($item['sections'] as $sectionId): ?>
                      <span class="section-tag <?= app_escape(app_section_css_class($sectionId)) ?>"><?= app_escape($sectionLabels[$sectionId]) ?></span>
                      <?php endforeach; ?>
                      <?php endif; ?>
                    </div>
                  </td>
                  <?php endif; ?>
                  <?php if ($showColumn('formule')): ?>
                  <td><?= $followUp['formula'] !== null ? app_escape($formulaLabels[$followUp['formula']] ?? '') : '<span class="log-sub">—</span>' ?></td>
                  <?php endif; ?>
                  <?php if ($showColumn('horaire')): ?><td class="report-nowrap"><?= $item['all_day'] ? app_escape(__('journee_entiere')) : ($item['time'] !== '' ? app_escape($item['time']) : '<span class="log-sub">—</span>') ?></td><?php endif; ?>
                  <td><span class="status-badge status-badge-<?= $item['status'] ?>"><?= app_escape(app_statuses()[$item['status']]) ?></span></td>
                  <?php if ($showColumn('cachet')): ?>
                  <td class="amount-cell report-nowrap"><?= $followUp['fee'] !== null ? app_escape(app_format_amount($followUp['fee'])) : '<span class="log-sub">—</span>' ?></td>
                  <?php endif; ?>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <?php endif; ?>

          <?php else: ?>
          <?php $weekdayLetters = ['', __('planning_lettre_lundi'), __('planning_lettre_mardi'), __('planning_lettre_mercredi'), __('planning_lettre_jeudi'), __('planning_lettre_vendredi'), __('planning_lettre_samedi'), __('planning_lettre_dimanche')]; ?>
          <?php foreach (array_chunk($months, 6, true) as $pageIndex => $pageMonths): ?>
          <?php $pageFirst = reset($pageMonths); $pageLast = end($pageMonths); ?>
          <section class="semester" aria-label="<?= app_escape($monthYear($pageFirst) . ' – ' . $monthYear($pageLast)) ?>">
            <div class="semester-heading">
              <h2 class="semester-title"><?= app_escape(app_site_title()) ?> <span><?= app_escape($monthYear($pageFirst) . ' – ' . $monthYear($pageLast)) ?></span></h2>
              <ul class="semester-legend" aria-label="<?= app_escape(__('legende')) ?>">
                <li><span class="semester-swatch semester-swatch-confirmed"></span><?= app_escape(app_statuses()['confirmed']) ?></li>
                <li><span class="semester-swatch semester-swatch-lead"></span><?= app_escape(app_statuses()['lead']) ?></li>
                <li><span class="semester-swatch semester-swatch-pending"></span><?= app_escape(app_statuses()['pending']) ?></li>
                <li><span class="semester-swatch semester-swatch-information"></span><?= app_escape(app_statuses()['information']) ?></li>
                <li><span class="semester-swatch semester-swatch-holiday"></span><?= app_escape(__('jour_ferie')) ?></li>
                <li><span class="semester-swatch semester-swatch-school"></span><?= app_escape(__('vacances_scolaires')) ?></li>
              </ul>
            </div>
            <div class="semester-scroll">
              <table class="semester-table">
                <colgroup>
                  <?php // A narrow empty column separates the months. ?>
                  <?php foreach (array_values($pageMonths) as $monthIndex => $monthStart): ?>
                  <?php if ($monthIndex > 0): ?><col class="semester-col-gap"><?php endif; ?>
                  <col class="semester-col-day"><col class="semester-col-events">
                  <?php endforeach; ?>
                </colgroup>
                <thead>
                  <tr>
                    <?php foreach ($pageMonths as $monthKey => $monthStart): ?>
                    <?php if ($monthStart != $pageFirst): ?><td class="semester-gap" aria-hidden="true"></td><?php endif; ?>
                    <th scope="colgroup" colspan="2" class="semester-month semester-month-<?= (int) $monthStart->format('n') ?>"><?= app_escape($monthTitle($monthStart, $monthStart == $pageFirst || $monthStart->format('n') === '1')) ?><?= $monthCounts[$monthKey] > 0 ? ' <span>' . $monthCounts[$monthKey] . '</span>' : '' ?></th>
                    <?php endforeach; ?>
                  </tr>
                </thead>
                <tbody>
                  <?php for ($dayNumber = 1; $dayNumber <= 31; $dayNumber++): ?>
                  <tr>
                    <?php foreach ($pageMonths as $monthStart): ?>
                    <?php if ($monthStart != $pageFirst): ?><td class="semester-gap" aria-hidden="true"></td><?php endif; ?>
                    <?php
                        if ($dayNumber > (int) $monthStart->format('t')) {
                            echo '<td class="semester-day is-empty"></td><td class="semester-events is-empty"></td>';
                            continue;
                        }
                        $day = $monthStart->setDate((int) $monthStart->format('Y'), (int) $monthStart->format('n'), $dayNumber);
                        $dayKey = $day->format('Y-m-d');
                        $dayEvents = $eventsByDay[$dayKey] ?? [];
                        $dayClasses = ['semester-day'];
                        // A solid line closes each month under its last day.
                        $lastDayClass = $dayNumber === (int) $monthStart->format('t') ? ' is-last-day' : '';
                        if ((int) $day->format('N') >= 6) {
                            $dayClasses[] = 'is-weekend';
                        }
                        if (isset($holidays[$dayKey])) {
                            $dayClasses[] = 'is-holiday';
                        }
                        $dayTitle = implode(' · ', array_filter([isset($holidays[$dayKey]) ? app_label($holidays[$dayKey]) : null, $schoolHolidayDays[$dayKey] ?? null]));
                        if ($dayKey === $today->format('Y-m-d')) {
                            $dayClasses[] = 'is-today';
                        }
                        $cellStatus = $dayEvents !== [] ? ' status-' . $dayEvents[0]['status'] : '';
                    ?>
                    <td class="<?= implode(' ', $dayClasses) . $lastDayClass ?>"<?= $dayTitle !== '' ? ' title="' . app_escape($dayTitle) . '"' : '' ?>><span class="semester-weekday"><?= $weekdayLetters[(int) $day->format('N')] ?></span> <span class="semester-day-number"<?= $dayKey === $today->format('Y-m-d') ? ' title="Aujourd’hui"' : '' ?>><?= $dayNumber ?></span></td>
                    <td class="semester-events<?= $cellStatus ?><?= (int) $day->format('N') >= 6 ? ' is-weekend' : '' ?><?= isset($schoolHolidayDays[$dayKey]) ? ' is-school-holiday' : '' ?><?= $lastDayClass ?>"<?= isset($schoolHolidayDays[$dayKey]) ? ' title="' . app_escape($schoolHolidayDays[$dayKey]) . '"' : '' ?>>
                      <?php foreach ($dayEvents as $item): ?>
                      <?php [$tag, $href] = $item['linked'] ? ['a', ' href="event.php?id=' . rawurlencode($item['id']) . '"'] : ['span', '']; ?>
                      <?php if ($item['first']): ?>
                      <<?= $tag ?> class="semester-event status-<?= $item['status'] ?>"<?= $href ?> title="<?= app_escape($item['label'] . ' — ' . app_statuses()[$item['status']]) ?>"><?= app_escape($item['label']) ?></<?= $tag ?>>
                      <?php else: ?>
                      <<?= $tag ?> class="semester-event semester-continued status-<?= $item['status'] ?>"<?= $href ?> title="<?= app_escape(__('label_suite', ['label' => $item['label']]) . ' — ' . app_statuses()[$item['status']]) ?>"><span class="sr-only"><?= app_escape(__('label_suite', ['label' => $item['title']])) ?></span></<?= $tag ?>>
                      <?php endif; ?>
                      <?php endforeach; ?>
                    </td>
                    <?php endforeach; ?>
                  </tr>
                  <?php endfor; ?>
                </tbody>
              </table>
            </div>
            <?php
                // Legend of the codes written in this semester's labels only.
                $usedSections = [];
                foreach ($periodEvents as $periodEvent) {
                    if (isset($pageMonths[$periodEvent['month']])) {
                        $usedSections += array_flip($periodEvent['coded_sections']);
                    }
                }
                $codeGroups = [];
                foreach (app_section_tree() as $branch => $definition) {
                    $codes = isset($usedSections[$branch]) ? ['<b>' . app_escape($definition['code']) . '</b> ' . app_escape($definition['label'])] : [];
                    foreach ($definition['children'] as $leaf => $leafLabel) {
                        if (isset($usedSections[$leaf])) {
                            $codes[] = '<b>' . app_escape($definition['child_codes'][$leaf]) . '</b> ' . app_escape($leafLabel);
                        }
                    }
                    if ($codes !== []) {
                        $codeGroups[] = implode(' · ', $codes);
                    }
                }
            ?>
            <?php if ($codeGroups !== []): ?>
            <p class="semester-codes"><strong><?= app_escape(__('codes_label')) ?></strong>
              <?php foreach ($codeGroups as $codeGroup): ?>
              <span class="semester-code-group"><?= $codeGroup ?></span>
              <?php endforeach; ?>
            </p>
            <?php endif; ?>
          </section>
          <?php endforeach; ?>
          <?php endif; ?>
        </section>
      </section>
<?php app_footer(); ?>
