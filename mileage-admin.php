<?php
declare(strict_types=1);

// "Frais kilométriques" (logisticians and administrators): what a year needs before expenses can be
// declared. Tabs (?onglet=): "eligibilite", the dates that count; "baremes", the scale of the year;
// "reglages", headquarters, deadline, missions, and the opening confirmed by an administrator.
// Changes are made by mileage-admin-action.php.
require __DIR__ . '/lib/bootstrap.php';
$user = app_require_roles(LOGISTICS_ROLES);

$tab = is_string($_GET['onglet'] ?? null) && isset(MILEAGE_TABS[$_GET['onglet']]) ? $_GET['onglet'] : 'eligibilite';
$year = filter_var($_GET['annee'] ?? null, FILTER_VALIDATE_INT);
if (!app_mileage_is_year($year)) {
    $year = (int) (new DateTimeImmutable('now', new DateTimeZone('Europe/Paris')))->format('Y');
}
$tabUrl = static fn (string $name, int $forYear): string => 'mileage-admin.php?onglet=' . $name . '&annee=' . $forYear;
$data = app_mileage_read();
$settings = $data['settings'];
$isAdmin = $user['role'] === 'admin';
$hidden = static function (string $action, ?int $revision = null) use ($year): void {
    ?>
            <input type="hidden" name="csrf_token" value="<?= app_escape(app_csrf_token()) ?>">
            <input type="hidden" name="action" value="<?= $action ?>">
            <input type="hidden" name="year" value="<?= $year ?>">
            <?php if ($revision !== null): ?><input type="hidden" name="revision" value="<?= $revision ?>"><?php endif; ?>
<?php
};
$formatDate = static fn (string $date): string => app_parse_date($date)?->format('d/m/Y') ?? '';

app_header('Frais kilométriques', $user);
?>
      <section class="management-section">
        <div class="eyebrow-row">
          <p class="eyebrow"><span class="eyebrow-line"></span> <?= app_escape(mb_strtoupper(__('administration'))) ?></p>
          <?php app_page_links([['Logistique', 'logistics.php'], ['Nettoyage des données', 'data-cleanse.php'], ['Retour à l’agenda', 'index.php']]); ?>
        </div>
        <div class="section-heading">
          <div>
            <h1><?= app_escape(__('mileage_frais')) ?><span class="heading-dot">.</span></h1>
          </div>
        </div>

        <nav class="mileage-year" aria-label="<?= app_escape(__('mileage_annee')) ?>">
          <a class="secondary-button compact-button" href="<?= app_escape($tabUrl($tab, $year - 1)) ?>"><span aria-hidden="true">←</span> <?= $year - 1 ?></a>
          <span aria-current="true"><?= app_escape(__('mileage_annee')) ?> <?= $year ?></span>
          <a class="secondary-button compact-button" href="<?= app_escape($tabUrl($tab, $year + 1)) ?>"><?= $year + 1 ?> <span aria-hidden="true">→</span></a>
        </nav>

        <nav class="detail-tabs" aria-label="<?= app_escape(__('mileage_frais')) ?>">
          <?php foreach (MILEAGE_TABS as $name => $label): ?>
          <a class="detail-tab" href="<?= app_escape($tabUrl($name, $year)) ?>"<?= $tab === $name ? ' aria-current="page"' : '' ?>><?= app_escape(app_label($label)) ?></a>
          <?php endforeach; ?>
        </nav>

        <?php if ($tab === 'eligibilite'): ?>
        <?php
            $events = app_mileage_year_events(read_json_file(app_data_path('events.json')), $year);
            $undecided = count(array_filter($events, static fn (array $event): bool => app_event_mileage($event) === 'undecided'));
            $filterState = is_string($_GET['etat'] ?? null) && isset(MILEAGE_ELIGIBILITY[$_GET['etat']]) ? $_GET['etat'] : '';
            $statuses = array_diff_key(app_statuses(), ['cancelled' => true, 'refused' => true]);
            $filterStatus = is_string($_GET['statut'] ?? null) && isset($statuses[$_GET['statut']]) ? $_GET['statut'] : '';
            $sectionLabels = app_section_labels();
            $filterSection = is_string($_GET['section'] ?? null) && isset($sectionLabels[$_GET['section']]) ? $_GET['section'] : '';
            $sectionLeaves = app_expand_sections($filterSection !== '' ? [$filterSection] : []);
            $shown = array_values(array_filter($events, static fn (array $event): bool => ($filterState === '' || app_event_mileage($event) === $filterState)
                && ($filterStatus === '' || ($event['status'] ?? 'pending') === $filterStatus)
                && ($filterSection === '' || array_intersect($sectionLeaves, app_event_leaves($event)) !== [])));
            $filters = array_filter(['etat' => $filterState, 'statut' => $filterStatus, 'section' => $filterSection], static fn (string $value): bool => $value !== '');
            $confirm = $_SESSION['mileage_confirm'] ?? null;
            unset($_SESSION['mileage_confirm']);
        ?>
        <?php if (is_array($confirm) && $confirm['year'] === $year): ?>
        <section class="management-panel" role="alert" aria-labelledby="mileage-confirm-title">
          <h2 class="detail-heading" id="mileage-confirm-title"><?= app_escape(__('mileage_confirmer_titre')) ?></h2>
          <p><?= app_escape(__n('mileage_confirmer_une', 'mileage_confirmer_plusieurs', $confirm['used'], ['state' => app_label(MILEAGE_ELIGIBILITY[$confirm['eligibility']])])) ?></p>
          <ul>
            <?php foreach ($events as $event): ?>
            <?php if (in_array($event['id'], $confirm['events'], true)): ?><li><?= app_escape($formatDate($event['date']) . ' — ' . ($event['title'] ?? '')) ?></li><?php endif; ?>
            <?php endforeach; ?>
          </ul>
          <form method="post" action="mileage-admin-action.php" class="form-actions">
            <?php $hidden('set_eligibility'); ?>
            <input type="hidden" name="eligibility" value="<?= app_escape($confirm['eligibility']) ?>">
            <input type="hidden" name="confirmed" value="<?= (int) $confirm['used'] ?>">
            <?php foreach ($confirm['events'] as $id): ?><input type="hidden" name="events[]" value="<?= app_escape($id) ?>"><?php endforeach; ?>
            <?php foreach ($confirm['filters'] as $name => $value): ?><input type="hidden" name="<?= app_escape($name) ?>" value="<?= app_escape($value) ?>"><?php endforeach; ?>
            <button class="primary-button" type="submit"><?= app_escape(__('mileage_confirmer')) ?></button>
            <a class="secondary-button" href="<?= app_escape($tabUrl('eligibilite', $year) . ($filters !== [] ? '&' . http_build_query($filters) : '')) ?>"><?= app_escape(__('annuler')) ?></a>
          </form>
        </section>
        <?php endif; ?>

        <section class="management-panel detail-panel has-tabs">
          <p class="muted-copy"><?= app_escape(__('mileage_eligibilite_aide')) ?></p>
          <p>
            <strong><?= app_escape(__n('mileage_a_decider_une', 'mileage_a_decider_plusieurs', $undecided, ['total' => count($events)])) ?></strong>
            <?php if ($undecided > 0 && $filterState !== 'undecided'): ?><a class="page-switch" href="<?= app_escape($tabUrl('eligibilite', $year) . '&etat=undecided') ?>"><?= app_escape(__('mileage_afficher_a_decider')) ?></a><?php endif; ?>
          </p>
          <form method="get" action="mileage-admin.php" class="log-filters">
            <input type="hidden" name="onglet" value="eligibilite">
            <input type="hidden" name="annee" value="<?= $year ?>">
            <?php foreach ([
                ['etat', __('mileage_eligibilite'), array_map('app_label', MILEAGE_ELIGIBILITY), $filterState, __('mileage_tous_etats')],
                ['statut', __('statut'), $statuses, $filterStatus, __('tous_statuts')],
                ['section', __('section'), $sectionLabels, $filterSection, __('toutes_sections')],
            ] as [$name, $label, $options, $selected, $all]): ?>
            <div>
              <label for="mileage-<?= $name ?>"><?= app_escape($label) ?></label>
              <select id="mileage-<?= $name ?>" name="<?= $name ?>">
                <option value=""><?= app_escape($all) ?></option>
                <?php foreach ($options as $value => $text): ?>
                <option value="<?= app_escape((string) $value) ?>"<?= $selected === (string) $value ? ' selected' : '' ?>><?= app_escape($text) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <?php endforeach; ?>
            <div class="form-actions">
              <button class="secondary-button compact-button" type="submit"><?= app_escape(__('filtrer')) ?></button>
              <?php if ($filters !== []): ?><a class="section-note page-switch" href="<?= app_escape($tabUrl('eligibilite', $year)) ?>"><?= app_escape(__('effacer_filtres')) ?></a><?php endif; ?>
            </div>
          </form>

          <?php if ($shown === []): ?>
          <p class="muted-copy"><?= app_escape(__('mileage_aucune_date')) ?></p>
          <?php else: ?>
          <form method="post" action="mileage-admin-action.php">
            <?php $hidden('set_eligibility'); ?>
            <?php foreach ($filters as $name => $value): ?><input type="hidden" name="<?= $name ?>" value="<?= app_escape($value) ?>"><?php endforeach; ?>
            <div class="log-scroll">
              <table class="log-table">
                <thead>
                  <tr>
                    <th scope="col"><input type="checkbox" aria-label="<?= app_escape(__('mileage_tout_selectionner')) ?>" onclick="this.form.querySelectorAll('[name=\'events[]\']').forEach((box) => { box.checked = this.checked; });"></th>
                    <th scope="col"><?= app_escape(__('date')) ?></th>
                    <th scope="col"><?= app_escape(__('mileage_eligibilite')) ?></th>
                    <th scope="col"><?= app_escape(__('lieu')) ?></th>
                    <th scope="col"><?= app_escape(__('statut')) ?></th>
                    <th scope="col"><?= app_escape(__('sections')) ?></th>
                    <th scope="col"><?= app_escape(__('mileage_presents')) ?></th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($shown as $event): ?>
                  <?php
                      $status = isset($statuses[$event['status'] ?? '']) ? $event['status'] : 'pending';
                      $state = app_event_mileage($event);
                      $location = trim((string) ($event['location'] ?? ''));
                      $present = count(array_keys(is_array($event['attendance'] ?? null) ? $event['attendance'] : [], 'present', true));
                      $gaps = array_filter([$location === '' ? __('mileage_lieu_manquant') : '', in_array($status, ['lead', 'pending'], true) ? __('mileage_date_non_validee') : '']);
                  ?>
                  <tr>
                    <td><input type="checkbox" name="events[]" value="<?= app_escape($event['id']) ?>" aria-label="<?= app_escape(__('mileage_selectionner_date', ['title' => (string) ($event['title'] ?? '')])) ?>"></td>
                    <td><a class="log-event-link" href="event.php?id=<?= rawurlencode($event['id']) ?>"><?= app_escape((string) ($event['title'] ?? '')) ?></a><span class="log-sub"><?= app_escape($formatDate($event['date']) . (!empty($event['end_date']) ? ' – ' . $formatDate((string) $event['end_date']) : '')) ?></span></td>
                    <td>
                      <span class="mileage-state-<?= $state ?>"><?= app_escape(app_label(MILEAGE_ELIGIBILITY[$state])) ?></span>
                      <?php if ($gaps !== []): ?><span class="mileage-gap"><?= app_escape(implode(' · ', $gaps)) ?> <a href="manage-events.php?edit=<?= rawurlencode($event['id']) ?>"><?= app_escape(__('mileage_completer')) ?></a></span><?php endif; ?>
                    </td>
                    <td><?= app_escape($location !== '' ? $location : '—') ?></td>
                    <td><span class="status-badge status-badge-<?= app_escape($status) ?>"><?= app_escape($statuses[$status]) ?></span></td>
                    <td><?= app_escape(app_describe_sections(is_array($event['sections'] ?? null) ? array_filter($event['sections'], 'is_string') : [])) ?></td>
                    <td><?= $present ?></td>
                  </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
            <p class="field-help"><?= app_escape(__('mileage_lot_aide')) ?></p>
            <div class="form-actions">
              <button class="primary-button" type="submit" name="eligibility" value="eligible"><?= app_escape(__('mileage_eligible')) ?></button>
              <button class="secondary-button" type="submit" name="eligibility" value="not_eligible"><?= app_escape(__('mileage_non_eligible')) ?></button>
              <button class="secondary-button" type="submit" name="eligibility" value="undecided"><?= app_escape(__('mileage_a_decider')) ?></button>
            </div>
          </form>
          <?php endif; ?>
        </section>

        <?php elseif ($tab === 'baremes'): ?>
        <?php
            $scale = $data['scales'][$year] ?? null;
            $earlier = array_filter(array_keys($data['scales']), static fn (int $candidate): bool => $candidate < $year);
            $revision = $scale['revision'] ?? 0;
            $typed = $_SESSION['mileage_scale_input'] ?? null;
            unset($_SESSION['mileage_scale_input']);
            $typed = is_array($typed) && $typed['year'] === $year ? $typed['input'] : null;
            if ($typed !== null) {
                $revision = (int) ($typed['revision'] ?? 0);
            }
            // Value of a field: as just typed after an error, otherwise as stored.
            $field = static fn (string $name, string $stored): string => $typed === null ? $stored : (is_string($typed[$name] ?? null) ? $typed[$name] : '');
            $cell = static function (string $type, int $row, int $bracket, string $key) use ($scale, $typed): string {
                if ($typed !== null) {
                    $value = $typed[$type][$row][$bracket][$key] ?? '';
                    return is_string($value) ? $value : '';
                }
                $value = $scale[$type][$row][$bracket][$key] ?? null;
                return $key === 'rate' ? app_mileage_rate_input($value) : app_amount_input($value);
            };
            $rowLabels = [
                'car' => [3 => __('mileage_cv_et_moins', ['n' => 3]), 4 => '4 CV', 5 => '5 CV', 6 => '6 CV', 7 => __('mileage_cv_et_plus', ['n' => 7])],
                'motorcycle' => [1 => '1-2 CV', 3 => '3-5 CV', 6 => __('mileage_cv_plus_de', ['n' => 5])],
                'moped' => [0 => __('mileage_toutes_puissances')],
            ];
            $typeLabels = ['car' => __('mileage_voitures'), 'motorcycle' => __('mileage_motos'), 'moped' => __('mileage_cyclomoteurs')];
            $number = static fn (int $km): string => number_format($km, 0, ',', "\u{00A0}");
        ?>
        <section class="management-panel detail-panel has-tabs" aria-labelledby="mileage-scale-title">
          <h2 class="detail-heading" id="mileage-scale-title"><?= app_escape(__('mileage_bareme_annee', ['year' => $year])) ?>
            <span class="status-badge status-badge-<?= ($scale['status'] ?? '') === 'active' ? 'confirmed' : 'pending' ?>"><?= app_escape($scale === null ? __('mileage_bareme_absent') : ($scale['status'] === 'active' ? __('mileage_en_service') : __('mileage_en_preparation'))) ?></span>
          </h2>
          <p class="muted-copy"><?= app_escape(__('mileage_bareme_aide')) ?></p>
          <?php if ($scale !== null && $scale['updated_by'] !== ''): ?>
          <p class="field-help"><?= app_escape(__('mileage_modifie_par', ['name' => $scale['updated_by'], 'time' => app_format_log_time($scale['updated_at'])])) ?></p>
          <?php endif; ?>
          <?php if ($scale === null && $earlier !== []): ?>
          <form method="post" action="mileage-admin-action.php">
            <?php $hidden('copy_scale'); ?>
            <button class="secondary-button" type="submit"><?= app_escape(__('mileage_copier_bareme', ['year' => max($earlier)])) ?></button>
          </form>
          <?php endif; ?>

          <form method="post" action="mileage-admin-action.php" class="form-stack">
            <?php $hidden('save_scale', $revision); ?>
            <div class="form-grid align-top">
              <div>
                <label for="scale-source"><?= app_escape(__('mileage_source')) ?></label>
                <input id="scale-source" name="source" maxlength="300" value="<?= app_escape($field('source', $scale['source'] ?? '')) ?>">
              </div>
              <div>
                <label for="scale-published"><?= app_escape(__('mileage_publie_le')) ?></label>
                <input id="scale-published" name="published_on" type="date" value="<?= app_escape($field('published_on', $scale['published_on'] ?? '')) ?>">
              </div>
              <div>
                <label for="scale-applies"><?= app_escape(__('mileage_revenus_vises')) ?></label>
                <input id="scale-applies" name="applies_to" maxlength="120" placeholder="<?= app_escape(__('mileage_revenus_vises_exemple', ['year' => $year])) ?>" value="<?= app_escape($field('applies_to', $scale['applies_to'] ?? '')) ?>">
              </div>
              <div>
                <label for="scale-electric"><?= app_escape(__('mileage_majoration')) ?></label>
                <input id="scale-electric" name="electric_percent" type="number" min="0" max="100" step="1" value="<?= app_escape($field('electric_percent', (string) ($scale['electric_percent'] ?? ''))) ?>">
              </div>
            </div>
            <label class="active-toggle"><input type="checkbox" name="provisional" value="1"<?= $field('provisional', ($scale['provisional'] ?? false) ? '1' : '') === '1' ? ' checked' : '' ?>> <?= app_escape(__('mileage_provisoire')) ?></label>

            <?php foreach (MILEAGE_SCALE_ROWS as $type => $rows): ?>
            <?php
                [$first, $second] = MILEAGE_SCALE_LIMITS[$type];
                $brackets = [__('mileage_jusqua', ['km' => $number($first)]), __('mileage_de_a', ['from' => $number($first + 1), 'to' => $number($second)]), __('mileage_au_dela', ['km' => $number($second)])];
                $jumps = $scale !== null && app_mileage_table_is_complete($type, $scale[$type]) ? app_mileage_table_jumps($type, $scale[$type]) : [];
            ?>
            <h3><?= app_escape($typeLabels[$type]) ?></h3>
            <?php foreach ($jumps as [$row, $limit]): ?>
            <p class="mileage-gap" role="note"><?= app_escape(__('mileage_saut', ['row' => $rowLabels[$type][$row], 'km' => $number($limit)])) ?></p>
            <?php endforeach; ?>
            <div class="log-scroll">
              <table class="log-table mileage-scale">
                <thead>
                  <tr>
                    <th scope="col"><?= app_escape(__('mileage_puissance')) ?></th>
                    <?php foreach ($brackets as $bracket): ?><th scope="col"><?= app_escape($bracket) ?></th><?php endforeach; ?>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($rows as $row): ?>
                  <tr>
                    <th scope="row"><?= app_escape($rowLabels[$type][$row]) ?></th>
                    <?php foreach ($brackets as $bracket => $bracketLabel): ?>
                    <?php $name = $type . '[' . $row . '][' . $bracket . ']'; $description = $rowLabels[$type][$row] . ', ' . $bracketLabel; ?>
                    <td>
                      d × <input name="<?= $name ?>[rate]" inputmode="decimal" maxlength="6" aria-label="<?= app_escape(__('mileage_taux_de', ['cell' => $description])) ?>" value="<?= app_escape($cell($type, $row, $bracket, 'rate')) ?>">
                      <?php if ($bracket === 1): ?>+ <input name="<?= $name ?>[fixed]" inputmode="decimal" maxlength="10" aria-label="<?= app_escape(__('mileage_fixe_de', ['cell' => $description])) ?>" value="<?= app_escape($cell($type, $row, $bracket, 'fixed')) ?>"> €<?php endif; ?>
                    </td>
                    <?php endforeach; ?>
                  </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
            <?php endforeach; ?>
            <p class="field-help"><?= app_escape(__('mileage_tableaux_aide')) ?></p>
            <div class="form-actions">
              <button class="primary-button" type="submit" name="status" value="active"><?= app_escape(__('mileage_mettre_en_service')) ?></button>
              <button class="secondary-button" type="submit" name="status" value="draft"><?= app_escape(__('mileage_garder_preparation')) ?></button>
            </div>
          </form>
        </section>

        <?php else: ?>
        <?php
            $opening = $settings['opening'];
            $gapLabels = ['eligible' => __('mileage_manque_eligible'), 'decision' => __('mileage_manque_decision'), 'confirmation' => __('mileage_manque_confirmation'), 'privacy' => __('mileage_manque_information')];
            $gaps = array_map(static fn (string $gap): string => $gapLabels[$gap], app_mileage_opening_gaps($data));
            $deadline = app_mileage_deadline($data, $year);
        ?>
        <form method="post" action="mileage-admin-action.php" class="management-panel detail-panel has-tabs form-stack">
          <?php $hidden('save_settings', $settings['revision']); ?>
          <h2 class="detail-heading"><?= app_escape(__('mileage_siege')) ?></h2>
          <label for="mileage-headquarters"><?= app_escape(__('mileage_siege_lieu')) ?></label>
          <input id="mileage-headquarters" name="headquarters" maxlength="300" value="<?= app_escape($settings['headquarters']['label']) ?>">
          <?php app_render_place_picker(app_parse_coordinates($settings['headquarters']['coordinates']), '', __('mileage_siege_aide'), 'mileage-headquarters'); ?>

          <h2 class="detail-heading"><?= app_escape(__('mileage_declarations_annee', ['year' => $year])) ?></h2>
          <label for="mileage-deadline"><?= app_escape(__('mileage_date_limite')) ?></label>
          <input id="mileage-deadline" name="deadline" type="date" min="<?= $year ?>-01-01" max="<?= $year + 1 ?>-12-31" value="<?= app_escape($deadline) ?>">
          <p class="field-help"><?= app_escape(__('mileage_date_limite_aide', ['year' => $year])) ?></p>
          <?php if ($deadline > $year . '-12-31'): ?><p class="mileage-gap" role="note"><?= app_escape(__('mileage_prolongation', ['year' => $year + 1])) ?></p><?php endif; ?>

          <h2 class="detail-heading"><?= app_escape(__('mileage_missions')) ?></h2>
          <label for="mileage-missions"><?= app_escape(__('mileage_missions_ligne')) ?></label>
          <textarea id="mileage-missions" name="missions" rows="6"><?= app_escape(implode("\n", $settings['missions'])) ?></textarea>

          <h2 class="detail-heading"><?= app_escape(__('mileage_donnees')) ?></h2>
          <div class="form-grid align-top">
            <div>
              <label for="mileage-controller"><?= app_escape(__('mileage_responsable_traitement')) ?></label>
              <input id="mileage-controller" name="data_controller" maxlength="200" value="<?= app_escape($settings['data_controller']) ?>">
            </div>
            <div>
              <label for="mileage-contact"><?= app_escape(__('mileage_contact_donnees')) ?></label>
              <input id="mileage-contact" name="data_contact" maxlength="200" value="<?= app_escape($settings['data_contact']) ?>">
            </div>
          </div>
          <div class="form-actions"><button class="primary-button" type="submit"><?= app_escape(__('enregistrer')) ?></button></div>
        </form>

        <section class="management-panel" aria-labelledby="mileage-opening-title">
          <h2 class="detail-heading" id="mileage-opening-title"><?= app_escape(__('mileage_ouverture')) ?>
            <span class="status-badge status-badge-<?= $gaps === [] ? 'confirmed' : 'pending' ?>"><?= app_escape($gaps === [] ? __('mileage_conditions_reunies') : __('mileage_conditions_manquantes')) ?></span>
          </h2>
          <?php if ($gaps !== []): ?>
          <p><?= app_escape(__('mileage_il_manque')) ?></p>
          <ul><?php foreach ($gaps as $gap): ?><li><?= app_escape($gap) ?></li><?php endforeach; ?></ul>
          <?php endif; ?>
          <?php if ($opening['confirmed_by'] !== ''): ?><p class="field-help"><?= app_escape(__('mileage_confirme_par', ['name' => $opening['confirmed_by'], 'time' => app_format_log_time($opening['confirmed_at'])])) ?></p><?php endif; ?>
          <?php if (!$isAdmin): ?>
          <p class="muted-copy"><?= app_escape(__('mileage_ouverture_admin')) ?></p>
          <?php else: ?>
          <form method="post" action="mileage-admin-action.php" class="form-stack">
            <?php $hidden('save_opening', $settings['revision']); ?>
            <label class="active-toggle"><input type="checkbox" name="eligible" value="1"<?= $opening['eligible'] ? ' checked' : '' ?>> <?= app_escape(__('mileage_confirmer_eligible')) ?></label>
            <p class="field-help"><?= app_escape(__('mileage_decision_aide')) ?></p>
            <div class="form-grid align-top">
              <div>
                <label for="mileage-decision"><?= app_escape(__('mileage_decision_date')) ?></label>
                <input id="mileage-decision" name="decision_on" type="date" value="<?= app_escape($opening['decision_on']) ?>">
              </div>
              <div>
                <label for="mileage-reference"><?= app_escape(__('mileage_decision_reference')) ?></label>
                <input id="mileage-reference" name="decision_reference" maxlength="200" value="<?= app_escape($opening['decision_reference']) ?>">
              </div>
              <div>
                <label for="mileage-retention"><?= app_escape(__('mileage_conservation')) ?></label>
                <input id="mileage-retention" name="retention_years" type="number" min="<?= MILEAGE_MIN_RETENTION_YEARS ?>" max="50" required value="<?= $settings['retention_years'] ?>">
              </div>
            </div>
            <label class="active-toggle"><input type="checkbox" name="signed_copy" value="1"<?= $settings['signed_copy'] ? ' checked' : '' ?>> <?= app_escape(__('mileage_exemplaire_signe')) ?></label>
            <div class="form-actions"><button class="primary-button" type="submit"><?= app_escape(__('enregistrer')) ?></button></div>
          </form>
          <?php endif; ?>
        </section>
        <?php endif; ?>
      </section>
<?php app_footer(); ?>
