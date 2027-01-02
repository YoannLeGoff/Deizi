<?php
declare(strict_types=1);

// "Frais kilométriques" (logisticians and administrators): what a year needs before expenses can be
// declared. Tabs (?onglet=): "eligibilite", the dates that count; "declarations", those of the
// members, to control one by one (&id=); "baremes", the scale of the year; "archives", the accepted
// declarations of the closed years, found by member (&membre=) or year, each reading being recorded;
// "reglages", headquarters, deadline, missions, and the opening confirmed by an administrator.
// Changes are made by mileage-admin-action.php.
require __DIR__ . '/lib/bootstrap.php';
$user = app_require_roles(LOGISTICS_ROLES);
app_mileage_daily_purge();

$tab = is_string($_GET['onglet'] ?? null) && isset(MILEAGE_TABS[$_GET['onglet']]) ? $_GET['onglet'] : 'eligibilite';
$tabUrl = static fn (string $name, int $forYear): string => 'mileage-admin.php?onglet=' . $name . '&annee=' . $forYear;
$data = app_mileage_read();
// Only the years that have dates.
$today = new DateTimeImmutable('today', new DateTimeZone('Europe/Paris'));
$years = app_mileage_years($data, read_json_file(app_data_path('events.json')), $today);
$year = filter_var($_GET['annee'] ?? null, FILTER_VALIDATE_INT);
if (!in_array($year, $years, true)) {
    $year = app_mileage_nearest_year($years, (int) $today->format('Y'));
}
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
$archives = array_filter($data['declarations'], static fn (array $declaration): bool => app_mileage_is_archived($declaration, $today));
$yearDeclarations = array_filter(array_diff_key($data['declarations'], $archives), static fn (array $declaration): bool => $declaration['year'] === $year);
$toReview = count(array_filter($yearDeclarations, static fn (array $declaration): bool => $declaration['status'] === 'submitted'));
$reviewed = null;
if (in_array($tab, ['declarations', 'archives'], true) && isset($_GET['id'])) {
    $reviewed = is_string($_GET['id']) ? ($tab === 'archives' ? $archives : $yearDeclarations)[$_GET['id']] ?? null : null;
    if ($reviewed === null) {
        http_response_code(404);
        exit(__('demande_invalide_phrase'));
    }
    if ($tab === 'archives' && $reviewed['user_id'] !== (string) $user['id']) {
        app_attendance_log_append([app_mileage_log_entry('archive', $reviewed['year'], $reviewed['snapshot']['member'] ?? null, $user, app_impersonator())]);
    }
}

app_header('Frais kilométriques', $user);
?>
      <section class="management-section">
        <div class="eyebrow-row">
          <p class="eyebrow"><span class="eyebrow-line"></span> <?= app_escape(mb_strtoupper(__('administration'))) ?></p>
          <?php app_page_links([['Logistique', 'logistics.php'], app_can_declare_mileage($user) ? [__('mileage_ouvrir_declaration'), 'mileage.php'] : null, ['Nettoyage des données', 'data-cleanse.php'], ['Retour à l’agenda', 'index.php']]); ?>
        </div>
        <div class="section-heading">
          <div>
            <h1><?= app_escape(__('mileage_frais')) ?><span class="heading-dot">.</span></h1>
          </div>
        </div>

        <?php if ($tab !== 'archives' && $years !== []): ?>
        <?php $position = array_search($year, $years, true); ?>
        <nav class="mileage-year" aria-label="<?= app_escape(__('mileage_annee')) ?>">
          <?php if (isset($years[$position - 1])): ?><a class="secondary-button compact-button" href="<?= app_escape($tabUrl($tab, $years[$position - 1])) ?>"><span aria-hidden="true">←</span> <?= $years[$position - 1] ?></a><?php endif; ?>
          <span aria-current="true"><?= app_escape(__('mileage_annee')) ?> <?= $year ?></span>
          <?php if (isset($years[$position + 1])): ?><a class="secondary-button compact-button" href="<?= app_escape($tabUrl($tab, $years[$position + 1])) ?>"><?= $years[$position + 1] ?> <span aria-hidden="true">→</span></a><?php endif; ?>
        </nav>
        <?php endif; ?>

        <nav class="detail-tabs" aria-label="<?= app_escape(__('mileage_frais')) ?>">
          <?php foreach (MILEAGE_TABS as $name => $label): ?>
          <a class="detail-tab" href="<?= app_escape($tabUrl($name, $year)) ?>"<?= $tab === $name ? ' aria-current="page"' : '' ?>><?= app_escape(app_label($label)) ?><?= $name === 'declarations' && $toReview > 0 ? ' (' . $toReview . ')' : '' ?></a>
          <?php endforeach; ?>
        </nav>

        <?php if ($years === [] && $tab !== 'archives'): ?>
        <section class="management-panel detail-panel has-tabs"><p class="muted-copy"><?= app_escape(__('mileage_sans_annee')) ?></p></section>
        <?php elseif ($tab === 'eligibilite'): ?>
        <?php
            $events = app_mileage_year_events(read_json_file(app_data_path('events.json')), $year);
            $eligibleCount = count(array_filter($events, static fn (array $event): bool => app_event_mileage($event) === 'eligible'));
            // A date nobody decided about counts as not eligible here: its box is not ticked.
            $states = array_diff_key(MILEAGE_ELIGIBILITY, ['undecided' => true]);
            $filterState = is_string($_GET['etat'] ?? null) && isset($states[$_GET['etat']]) ? $_GET['etat'] : '';
            $statuses = array_diff_key(app_statuses(), ['cancelled' => true, 'refused' => true]);
            $filterStatus = is_string($_GET['statut'] ?? null) && isset($statuses[$_GET['statut']]) ? $_GET['statut'] : '';
            $sectionLabels = app_section_labels();
            $filterSection = is_string($_GET['section'] ?? null) && isset($sectionLabels[$_GET['section']]) ? $_GET['section'] : '';
            $sectionLeaves = app_expand_sections($filterSection !== '' ? [$filterSection] : []);
            $shown = array_values(array_filter($events, static fn (array $event): bool => ($filterState === '' || (app_event_mileage($event) === 'eligible') === ($filterState === 'eligible'))
                && ($filterStatus === '' || ($event['status'] ?? 'pending') === $filterStatus)
                && ($filterSection === '' || array_intersect($sectionLeaves, app_event_leaves($event)) !== [])));
            $filters = array_filter(['etat' => $filterState, 'statut' => $filterStatus, 'section' => $filterSection], static fn (string $value): bool => $value !== '');
            $confirm = $_SESSION['mileage_confirm'] ?? null;
            unset($_SESSION['mileage_confirm']);
        ?>
        <?php if (is_array($confirm) && $confirm['year'] === $year): ?>
        <section class="management-panel" role="alert" aria-labelledby="mileage-confirm-title">
          <h2 class="detail-heading" id="mileage-confirm-title"><?= app_escape(__('mileage_confirmer_titre')) ?></h2>
          <p><?= app_escape(__n('mileage_confirmer_une', 'mileage_confirmer_plusieurs', $confirm['used'])) ?></p>
          <ul>
            <?php foreach ($events as $event): ?>
            <?php if (($confirm['changes'][$event['id']] ?? '') === 'not_eligible'): ?><li><?= app_escape($formatDate($event['date']) . ' — ' . ($event['title'] ?? '')) ?></li><?php endif; ?>
            <?php endforeach; ?>
          </ul>
          <form method="post" action="mileage-admin-action.php" class="form-actions">
            <?php $hidden('set_eligibility'); ?>
            <input type="hidden" name="confirmed" value="<?= (int) $confirm['used'] ?>">
            <?php foreach ($confirm['changes'] as $id => $state): ?><input type="hidden" name="dates[<?= app_escape((string) $id) ?>]" value="<?= $state === 'eligible' ? 'add' : 'remove' ?>"><?php endforeach; ?>
            <?php foreach ($confirm['filters'] as $name => $value): ?><input type="hidden" name="<?= app_escape($name) ?>" value="<?= app_escape($value) ?>"><?php endforeach; ?>
            <button class="primary-button" type="submit"><?= app_escape(__('mileage_confirmer')) ?></button>
            <a class="secondary-button" href="<?= app_escape($tabUrl('eligibilite', $year) . ($filters !== [] ? '&' . http_build_query($filters) : '')) ?>"><?= app_escape(__('annuler')) ?></a>
          </form>
        </section>
        <?php endif; ?>

        <section class="management-panel detail-panel has-tabs">
          <p class="muted-copy"><?= app_escape(__('mileage_eligibilite_aide')) ?></p>
          <p>
            <strong><?= app_escape(__n('mileage_eligible_une', 'mileage_eligibles_plusieurs', $eligibleCount, ['total' => count($events)])) ?></strong>
          </p>
          <form method="get" action="mileage-admin.php" class="log-filters">
            <input type="hidden" name="onglet" value="eligibilite">
            <input type="hidden" name="annee" value="<?= $year ?>">
            <?php foreach ([
                ['etat', __('mileage_eligibilite'), array_map('app_label', $states), $filterState, __('mileage_tous_etats')],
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
                    <th scope="col"><label class="mileage-eligible"><input type="checkbox" title="<?= app_escape(__('mileage_tout_selectionner')) ?>" aria-label="<?= app_escape(__('mileage_tout_selectionner')) ?>" onclick="this.form.querySelectorAll('tbody [type=checkbox]').forEach((box) => { box.checked = this.checked; });"> <?= app_escape(__('mileage_eligible')) ?></label></th>
                    <th scope="col"><?= app_escape(__('date')) ?></th>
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
                    <?php // The box replaces the hidden field when ticked: see mileage-admin-action.php. ?>
                    <td><label class="mileage-eligible"><input type="hidden" name="dates[<?= app_escape($event['id']) ?>]" value="<?= $state === 'eligible' ? 'remove' : '' ?>"><input type="checkbox" name="dates[<?= app_escape($event['id']) ?>]" value="<?= $state === 'eligible' ? '' : 'add' ?>"<?= $state === 'eligible' ? ' checked' : '' ?> aria-label="<?= app_escape(__('mileage_selectionner_date', ['title' => (string) ($event['title'] ?? '')])) ?>"></label></td>
                    <td><a class="log-event-link" href="event.php?id=<?= rawurlencode($event['id']) ?>"><?= app_escape((string) ($event['title'] ?? '')) ?></a><span class="log-sub"><?= app_escape($formatDate($event['date']) . (!empty($event['end_date']) ? ' – ' . $formatDate((string) $event['end_date']) : '')) ?></span><?php if ($gaps !== []): ?><span class="mileage-gap"><?= app_escape(implode(' · ', $gaps)) ?> <a href="manage-events.php?edit=<?= rawurlencode($event['id']) ?>"><?= app_escape(__('mileage_completer')) ?></a></span><?php endif; ?></td>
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
              <button class="primary-button" type="submit"><?= app_escape(__('enregistrer')) ?></button>
            </div>
          </form>
          <?php endif; ?>
        </section>

        <?php elseif ($tab === 'declarations' || $tab === 'archives'): ?>
        <?php
            $accounts = array_column(array_filter(read_json_file(app_data_path('users.json')), 'is_array'), null, 'id');
            $events = read_json_file(app_data_path('events.json'));
            $formatTime = static fn (mixed $time): string => is_string($time) && ($moment = date_create_immutable($time)) !== false ? $moment->setTimezone(new DateTimeZone('Europe/Paris'))->format('d/m/Y H:i') : '';
            // The name signed, otherwise that of the account.
            $nameOf = static function (array $declaration) use ($accounts): string {
                $account = $accounts[$declaration['user_id']] ?? null;
                $signed = $declaration['snapshot']['member'] ?? null;
                return ($signed !== null ? app_mileage_full_name($signed) : '') ?: ($account !== null ? app_mileage_full_name($account) ?: app_user_display_name($account) : __('mileage_compte_supprime'));
            };
            $badges = ['draft' => 'pending', 'submitted' => 'information', 'returned' => 'cancelled', 'accepted' => 'confirmed'];
        ?>
        <?php if ($reviewed !== null): ?>
        <?php
            $status = $reviewed['status'];
            $review = $reviewed['review'] ?? [];
            $canReview = app_mileage_can_review($user, $reviewed, app_impersonator());
            $controls = $status === 'submitted' && $reviewed['snapshot'] !== null;
            $alerts = $controls ? app_mileage_review_alerts($data, $reviewed, $accounts[$reviewed['user_id']] ?? null, $events, $today) : ['trips' => [], 'general' => []];
            $reviewFields = static function (string $action) use ($hidden, $reviewed): void {
                $hidden($action, $reviewed['revision']);
                echo '<input type="hidden" name="id" value="', app_escape($reviewed['id']), '">';
            };
            $snapshotMember = $reviewed['snapshot']['member'] ?? null;
        ?>
        <section class="management-panel detail-panel has-tabs">
          <p><a class="page-switch" href="<?= app_escape($tabUrl($tab, $year)) ?>"><span aria-hidden="true">←</span> <?= app_escape($tab === 'archives' ? __('mileage_archives_retour') : __('mileage_toutes_declarations')) ?></a></p>
          <h2 class="detail-heading"><?= app_escape($nameOf($reviewed)) ?> <span class="status-badge status-badge-<?= $badges[$status] ?>"><?= app_escape(app_label(MILEAGE_STATUS_LABELS[$status])) ?></span></h2>
          <?php if (($review['reason'] ?? '') !== ''): ?><p class="mileage-alert"><?= app_escape(__('mileage_renvoyee_par', ['name' => (string) ($review['by'] ?? ''), 'time' => $formatTime($review['at'] ?? null)]) . ' ' . $review['reason']) ?></p><?php endif; ?>
          <?php if ($status === 'accepted'): ?><p class="muted-copy"><?= app_escape(__('mileage_acceptee_par', ['name' => (string) ($review['by'] ?? ''), 'time' => $formatTime($review['at'] ?? null)])) ?></p><?php endif; ?>
          <?php if ($tab === 'archives'): ?><p class="muted-copy"><?= app_escape(__('mileage_comptabilise_le') . ' ' . $formatDate($reviewed['accounted_on'])) ?></p><?php endif; ?>
          <?php if (!in_array($status, ['submitted', 'accepted'], true) || $reviewed['snapshot'] === null): ?>
          <p class="muted-copy"><?= app_escape(__('mileage_chez_le_membre')) ?></p>
          <?php else: ?>
          <?php if ($snapshotMember !== null): ?>
          <ul class="mileage-facts">
            <?php if ($snapshotMember['city'] !== null): ?><li><?= app_escape($snapshotMember['city']['postcode'] . ' ' . $snapshotMember['city']['name']) ?></li><?php endif; ?>
            <?php foreach ($reviewed['snapshot']['vehicles'] as $vehicle): ?><li><?= app_escape(app_mileage_vehicle_text($vehicle)) ?></li><?php endforeach; ?>
          </ul>
          <?php endif; ?>
          <?php if ($alerts['general'] !== []): ?>
          <p><strong><?= app_escape(__('mileage_a_verifier')) ?></strong></p>
          <ul class="mileage-blockers"><?php foreach ($alerts['general'] as $code): ?><li><?= app_escape(app_mileage_alert_text($code, $alerts)) ?></li><?php endforeach; ?></ul>
          <?php endif; ?>
          <?php app_render_mileage_snapshot($reviewed, static function (array $trip) use ($alerts, $controls, $canReview, $reviewFields): void {
              ?>
                    <?php foreach ($alerts['trips'][$trip['event_id']] ?? [] as $code): ?><span class="mileage-gap"><?= app_escape(app_mileage_alert_text($code)) ?></span><?php endforeach; ?>
                    <?php if ($controls && $canReview && $trip['mode'] !== 'none' && !is_array($trip['excluded'] ?? null)): ?>
                    <details class="mileage-correct">
                      <summary><?= app_escape(__('mileage_ecarter')) ?></summary>
                      <form method="post" action="mileage-admin-action.php" class="form-stack">
                        <?php $reviewFields('exclude_trip'); ?>
                        <input type="hidden" name="event_id" value="<?= app_escape($trip['event_id']) ?>">
                        <input name="reason" maxlength="500" required aria-label="<?= app_escape(__('mileage_motif')) ?>" placeholder="<?= app_escape(__('mileage_motif')) ?>">
                        <div class="form-actions"><button class="secondary-button compact-button" type="submit"><?= app_escape(__('mileage_ecarter')) ?></button></div>
                      </form>
                    </details>
                    <?php endif; ?>
<?php
          }); ?>
          <div class="form-actions"><a class="secondary-button" href="mileage-print.php?id=<?= rawurlencode($reviewed['id']) ?>"><?= app_escape(__('mileage_imprimer_recapitulatif')) ?></a></div>
          <?php endif; ?>
        </section>

        <?php if ($tab === 'archives'): // Read only. ?>
        <?php elseif (($controls || $status === 'accepted') && !$canReview): ?>
        <section class="management-panel"><p class="muted-copy"><?= app_escape(__('mileage_controle_soi_meme')) ?></p></section>
        <?php elseif ($controls): ?>
        <section class="management-panel" aria-labelledby="mileage-accept-title">
          <h2 class="detail-heading" id="mileage-accept-title"><?= app_escape(__('mileage_accepter')) ?></h2>
          <?php if (in_array('higher', $alerts['general'], true) || $reviewed['snapshot']['totals']['distance'] === 0): ?>
          <p class="mileage-alert"><?= app_escape($reviewed['snapshot']['totals']['distance'] === 0 ? __('mileage_acceptation_vide') : __('mileage_acceptation_hausse')) ?></p>
          <?php else: ?>
          <form method="post" action="mileage-admin-action.php" class="mileage-sign">
            <?php $reviewFields('accept'); ?>
            <?php if ($settings['signed_copy']): ?><label><input type="checkbox" name="confirm[]" value="signed_copy" required> <?= app_escape(__('mileage_confirme_exemplaire')) ?></label><?php endif; ?>
            <label><input type="checkbox" name="confirm[]" value="power" required> <?= app_escape(__('mileage_confirme_puissance')) ?></label>
            <?php if ($alerts['trips'] !== [] || $alerts['general'] !== []): ?><label><input type="checkbox" name="confirm[]" value="alerts" required> <?= app_escape(__('mileage_confirme_alertes')) ?></label><?php endif; ?>
            <div class="form-actions"><button class="primary-button" type="submit"><?= app_escape(__('mileage_accepter_montant', ['amount' => app_format_amount($reviewed['snapshot']['totals']['amount'])])) ?></button></div>
          </form>
          <?php endif; ?>
        </section>
        <section class="management-panel" aria-labelledby="mileage-return-title">
          <h2 class="detail-heading" id="mileage-return-title"><?= app_escape(__('mileage_renvoyer')) ?></h2>
          <p class="muted-copy"><?= app_escape(__('mileage_renvoyer_aide')) ?></p>
          <?php if ($today->format('Y-m-d') > app_mileage_deadline($data, $year)): ?><p class="mileage-alert"><?= app_escape(__('mileage_renvoyer_delai')) ?> <a class="page-switch" href="<?= app_escape($tabUrl('reglages', $year)) ?>"><?= app_escape(__('mileage_onglet_reglages')) ?></a></p><?php endif; ?>
          <form method="post" action="mileage-admin-action.php" class="form-stack">
            <?php $reviewFields('return'); ?>
            <label for="mileage-reason"><?= app_escape(__('mileage_motif')) ?></label>
            <input id="mileage-reason" name="reason" maxlength="500" required>
            <div class="form-actions"><button class="secondary-button" type="submit"><?= app_escape(__('mileage_renvoyer')) ?></button></div>
          </form>
        </section>
        <?php elseif ($status === 'accepted'): ?>
        <section class="management-panel" aria-labelledby="mileage-accounted-title">
          <h2 class="detail-heading" id="mileage-accounted-title"><?= app_escape(__('mileage_comptabilisation')) ?></h2>
          <form method="post" action="mileage-admin-action.php" class="form-stack">
            <?php $reviewFields('set_accounted'); ?>
            <label for="mileage-accounted"><?= app_escape(__('mileage_comptabilise_le')) ?></label>
            <input id="mileage-accounted" name="accounted_on" type="date" max="<?= $today->format('Y-m-d') ?>" value="<?= app_escape((string) $reviewed['accounted_on']) ?>">
            <div class="form-actions"><button class="secondary-button" type="submit"><?= app_escape(__('enregistrer')) ?></button></div>
          </form>
        </section>
        <?php endif; ?>

        <?php elseif ($tab === 'archives'): ?>
        <?php
            // Nothing is listed before a search: an archive is opened for a precise need.
            $searched = isset($_GET['membre']);
            $filterMember = app_clean_line($_GET['membre'] ?? '', 100);
            $archiveYears = array_values(array_unique(array_column($archives, 'year')));
            rsort($archiveYears);
            $filterYear = $searched && in_array((int) ($_GET['annee'] ?? 0), $archiveYears, true) ? (int) $_GET['annee'] : null;
            $found = $filterMember === '' && $filterYear === null ? [] : array_filter($archives, static fn (array $declaration): bool => ($filterYear === null || $declaration['year'] === $filterYear)
                && ($filterMember === '' || str_contains(app_ascii($nameOf($declaration) . ' ' . ($declaration['snapshot']['member']['username'] ?? '')), app_ascii($filterMember))));
            uasort($found, static fn (array $a, array $b): int => [-$a['year'], app_ascii($nameOf($a))] <=> [-$b['year'], app_ascii($nameOf($b))]);
        ?>
        <section class="management-panel detail-panel has-tabs">
          <p class="muted-copy"><?= app_escape(__('mileage_archives_aide')) ?></p>
          <?php if ($archives === []): ?>
          <p><?= app_escape(__('mileage_archives_vides')) ?></p>
          <?php else: ?>
          <form method="get" action="mileage-admin.php" class="log-filters">
            <input type="hidden" name="onglet" value="archives">
            <div>
              <label for="mileage-archive-member"><?= app_escape(__('membre')) ?></label>
              <input id="mileage-archive-member" name="membre" maxlength="100" value="<?= app_escape($filterMember) ?>">
            </div>
            <div>
              <label for="mileage-archive-year"><?= app_escape(__('mileage_export_annee')) ?></label>
              <select id="mileage-archive-year" name="annee">
                <option value=""><?= app_escape(__('mileage_toutes_annees')) ?></option>
                <?php foreach ($archiveYears as $option): ?><option value="<?= $option ?>"<?= $option === $filterYear ? ' selected' : '' ?>><?= $option ?></option><?php endforeach; ?>
              </select>
            </div>
            <div class="form-actions"><button class="primary-button compact-button" type="submit"><?= app_escape(__('rechercher')) ?></button></div>
          </form>
          <?php if ($searched && $filterMember === '' && $filterYear === null): ?>
          <p class="mileage-alert"><?= app_escape(__('mileage_archives_critere')) ?></p>
          <?php elseif ($searched && $found === []): ?>
          <p class="muted-copy"><?= app_escape(__('mileage_aucune_declaration')) ?></p>
          <?php elseif ($found !== []): ?>
          <div class="log-scroll">
            <table class="log-table">
              <thead>
                <tr>
                  <th scope="col"><?= app_escape(__('membre')) ?></th>
                  <th scope="col"><?= app_escape(__('mileage_export_annee')) ?></th>
                  <th scope="col"><?= app_escape(__('mileage_conservee_jusquau')) ?></th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($found as $declaration): ?>
                <tr>
                  <td><a class="log-event-link" href="<?= app_escape($tabUrl('archives', $declaration['year']) . '&id=' . rawurlencode($declaration['id'])) ?>"><?= app_escape($nameOf($declaration)) ?></a></td>
                  <td><?= $declaration['year'] ?></td>
                  <td><?= app_escape($formatDate((string) app_mileage_kept_until($declaration, $settings['retention_years'])) ?: '—') ?></td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <?php endif; ?>
          <?php endif; ?>
        </section>

        <?php else: ?>
        <?php
            $filterState = is_string($_GET['etat'] ?? null) && isset(MILEAGE_STATUS_LABELS[$_GET['etat']]) ? $_GET['etat'] : '';
            $shown = array_filter($yearDeclarations, static fn (array $declaration): bool => $filterState === '' || $declaration['status'] === $filterState);
            // Those to control first, then by name.
            uasort($shown, static fn (array $a, array $b): int => [$a['status'] !== 'submitted', app_ascii($nameOf($a))] <=> [$b['status'] !== 'submitted', app_ascii($nameOf($b))]);
            $sum = ['submitted' => 0, 'accepted' => 0];
            foreach ($yearDeclarations as $declaration) {
                if (isset($sum[$declaration['status']])) {
                    $sum[$declaration['status']] += $declaration['snapshot']['totals']['amount'] ?? 0;
                }
            }
        ?>
        <section class="management-panel detail-panel has-tabs">
          <p><strong><?= app_escape(__n('mileage_a_controler_une', 'mileage_a_controler_plusieurs', $toReview)) ?></strong> · <?= app_escape(__('mileage_sommes', ['submitted' => app_format_amount($sum['submitted']), 'accepted' => app_format_amount($sum['accepted'])])) ?></p>
          <nav class="mileage-year" aria-label="<?= app_escape(__('statut')) ?>">
            <?php foreach (['' => __('mileage_tous_etats')] + array_map('app_label', MILEAGE_STATUS_LABELS) as $value => $label): ?>
            <a class="secondary-button compact-button" href="<?= app_escape($tabUrl('declarations', $year) . ($value !== '' ? '&etat=' . $value : '')) ?>"<?= $filterState === $value ? ' aria-current="true"' : '' ?>><?= app_escape($label) ?></a>
            <?php endforeach; ?>
          </nav>
          <?php if ($shown === []): ?>
          <p class="muted-copy"><?= app_escape(__('mileage_aucune_declaration')) ?></p>
          <?php else: ?>
          <div class="log-scroll">
            <table class="log-table mileage-list">
              <thead>
                <tr>
                  <th scope="col"><?= app_escape(__('membre')) ?></th>
                  <th scope="col"><?= app_escape(__('statut')) ?></th>
                  <th scope="col" class="amount-cell"><?= app_escape(__('montant')) ?></th>
                  <th scope="col" class="amount-cell"><?= app_escape(__('mileage_distance_comptee')) ?></th>
                  <th scope="col"><?= app_escape(__('mileage_renonciation_du')) ?></th>
                  <th scope="col"><?= app_escape(__('mileage_comptabilise_le')) ?></th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($shown as $declaration): ?>
                <?php
                    // A draft or a returned declaration is not final: no amount.
                    $final = isset($sum[$declaration['status']]) && $declaration['snapshot'] !== null;
                    $alerts = $declaration['status'] === 'submitted' && $final ? app_mileage_review_alerts($data, $declaration, $accounts[$declaration['user_id']] ?? null, $events, $today) : null;
                    $alertCount = $alerts === null ? 0 : count($alerts['general']) + array_sum(array_map('count', $alerts['trips']));
                ?>
                <tr>
                  <td><a class="log-event-link" href="<?= app_escape($tabUrl('declarations', $year) . '&id=' . rawurlencode($declaration['id'])) ?>"><?= app_escape($nameOf($declaration)) ?></a><?php if ($alertCount > 0): ?><span class="mileage-gap"><?= app_escape(__n('mileage_point_a_verifier', 'mileage_points_a_verifier', $alertCount)) ?></span><?php endif; ?></td>
                  <td><span class="status-badge status-badge-<?= $badges[$declaration['status']] ?>"><?= app_escape(app_label(MILEAGE_STATUS_LABELS[$declaration['status']])) ?></span></td>
                  <td class="amount-cell"><?= $final ? app_escape(app_format_amount($declaration['snapshot']['totals']['amount'])) : '—' ?></td>
                  <td class="amount-cell"><?= $final ? app_escape(app_mileage_format_distance($declaration['snapshot']['totals']['distance'])) : '—' ?></td>
                  <td><?= $final ? app_escape($formatTime($declaration['waiver']['at'] ?? null)) : '—' ?></td>
                  <td><?= $declaration['accounted_on'] !== null ? app_escape($formatDate($declaration['accounted_on'])) : '—' ?></td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <?php endif; ?>
          <?php if (in_array('accepted', array_column($yearDeclarations, 'status'), true)): ?>
          <form method="post" action="mileage-admin-action.php">
            <?php $hidden('export'); ?>
            <p class="field-help"><?= app_escape(__('mileage_export_aide', ['year' => $year])) ?></p>
            <div class="form-actions">
              <button class="secondary-button compact-button" type="submit" name="kind" value="trips"><?= app_escape(__('mileage_export_trajets')) ?></button>
              <button class="secondary-button compact-button" type="submit" name="kind" value="accounting"><?= app_escape(__('mileage_export_comptable')) ?></button>
            </div>
          </form>
          <?php endif; ?>
        </section>
        <?php endif; ?>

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
