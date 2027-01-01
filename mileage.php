<?php
declare(strict_types=1);

// Declaration of mileage expenses of the logged-in member for a calendar year (?annee=): the dates
// to declare, those that lack something, the amounts, then the waiver. Once submitted, the copy
// frozen that day is shown. Changes are made by mileage-action.php; mileage.js saves as one types.
require __DIR__ . '/lib/bootstrap.php';
$user = app_require_login();
$timezone = new DateTimeZone('Europe/Paris');
$today = new DateTimeImmutable('today', $timezone);
$data = app_mileage_read();
$years = app_mileage_declaration_years($data, $user, $today);
if ($years === []) {
    http_response_code(403);
    exit(__('vous_navez_pas_droits_necessaires_page'));
}
$declares = app_can_declare_mileage($user);
$events = read_json_file(app_data_path('events.json'));
$year = filter_var($_GET['annee'] ?? null, FILTER_VALIDATE_INT);
if (!in_array($year, $years, true)) {
    $year = $declares ? app_mileage_default_year($data, $user, $events, $today) : $years[0];
}
$settings = $data['settings'];
$view = app_mileage_declaration_view($data, $user, $events, $year, $today);
$declaration = $view['declaration'];
$editable = app_mileage_is_editable($declaration);
$status = $declaration['status'] ?? 'draft';
$deadline = app_mileage_deadline($data, $year);
$formatDate = static fn (string $date): string => app_parse_date($date)?->format('d/m/Y') ?? '';
$badges = ['draft' => 'pending', 'submitted' => 'information', 'returned' => 'cancelled', 'accepted' => 'confirmed'];

app_header(__('mileage_declaration_titre'), $user);
?>
      <section class="management-section">
        <div class="eyebrow-row">
          <p class="eyebrow"><span class="eyebrow-line"></span> <?= app_escape(mb_strtoupper(__('mileage_mes_frais'))) ?></p>
          <?php app_page_links([[__('mon_compte'), 'account.php#mileage'], ['Retour à l’agenda', 'index.php']]); ?>
        </div>
        <div class="section-heading">
          <div>
            <h1><?= app_escape(__('mileage_declaration_titre')) ?> <?= $year ?><span class="heading-dot">.</span></h1>
            <?php if ($declaration !== null || $editable): ?><span class="status-badge status-badge-<?= $badges[$status] ?>"><?= app_escape(app_label(MILEAGE_STATUS_LABELS[$status])) ?></span><?php endif; ?>
          </div>
        </div>
        <?php if (count($years) > 1): ?>
        <nav class="mileage-year" aria-label="<?= app_escape(__('mileage_annee')) ?>">
          <?php foreach ($years as $other): ?>
          <a class="secondary-button compact-button" href="mileage.php?annee=<?= $other ?>"<?= $other === $year ? ' aria-current="page"' : '' ?>><?= $other ?></a>
          <?php endforeach; ?>
        </nav>
        <?php endif; ?>

        <?php if (app_impersonator() !== null): ?>
        <section class="management-panel"><p class="muted-copy"><?= app_escape(__('mileage_profil_impersonation')) ?></p></section>

        <?php elseif (!$editable): ?>
        <?php
            $snapshot = $declaration['snapshot'] ?? [];
            $waiver = $declaration['waiver'] ?? [];
            $totals = ($snapshot['totals'] ?? []) + ['distance' => 0, 'amount' => 0, 'vehicles' => []];
            $vehicles = $snapshot['vehicles'] ?? [];
            $scale = $snapshot['scale'] ?? [];
        ?>
        <section class="management-panel">
          <p><?= app_escape($status === 'accepted' ? __('mileage_acceptee_aide') : __('mileage_transmise_aide')) ?></p>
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
                <?php $counted = $trip['mode'] !== 'none'; $vehicle = $vehicles[$trip['vehicle_id']] ?? null; ?>
                <tr>
                  <td><?= app_escape($formatDate($trip['date'])) ?></td>
                  <td><strong><?= app_escape($trip['title']) ?></strong><br><?= app_escape(app_label(MILEAGE_MODE_LABELS[$trip['mode']])) ?><?php if ($counted): ?> · <?= app_escape(($trip['departure']['name'] ?? '') . ' → ' . $trip['arrival']) ?> · <?= app_escape(app_label(MILEAGE_DIRECTION_LABELS[$trip['direction']])) ?><?php endif; ?></td>
                  <td><?php if ($counted): ?><?= app_escape(app_mileage_format_distance($trip['distance'])) ?><?php if ($trip['corrected'] !== null && $trip['corrected'] !== $trip['computed']): ?><span class="mileage-gap"><?= app_escape(__('mileage_corrigee') . ' ' . $trip['reason']) ?></span><?php endif; ?><?php else: ?>—<?php endif; ?></td>
                  <td><?php if ($counted): ?><?= app_escape(app_format_amount($trip['amount'])) ?><?php if ($vehicle !== null): ?><span class="log-sub"><?= app_escape(app_mileage_rate_text($scale, $vehicle, $totals['vehicles'][$trip['vehicle_id']]['distance'] ?? 0)) ?></span><?php endif; ?><?php else: ?>—<?php endif; ?></td>
                  <td><?= $counted ? app_escape(implode(' — ', array_filter([$trip['mission'], $trip['mission_note']]))) : '—' ?></td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <?php app_render_mileage_totals($totals, $vehicles, $scale); ?>
          <?php if ($waiver !== []): ?>
          <blockquote class="mileage-waiver" lang="fr"><?= app_escape((string) ($waiver['text'] ?? '')) ?></blockquote>
          <?php $signed = date_create_immutable((string) ($waiver['at'] ?? '')); ?>
          <?php if ($signed !== false): ?><p class="muted-copy"><?= app_escape(__('mileage_signee_le', ['name' => (string) ($waiver['name'] ?? ''), 'time' => $signed->setTimezone($timezone)->format('d/m/Y H:i')])) ?></p><?php endif; ?>
          <?php endif; ?>
        </section>

        <?php elseif (!app_mileage_is_open($data)): ?>
        <section class="management-panel"><p class="muted-copy"><?= app_escape(__('mileage_pas_ouvert')) ?> <a class="page-switch" href="mileage-admin.php?onglet=reglages"><?= app_escape(__('mileage_voir_conditions')) ?></a></p></section>

        <?php else: ?>
        <?php
            $profile = $view['profile'];
            $problems = app_mileage_submission_problems($data, $user, $view, $year, $today);
            // After a refused submission, the dates without a mode are pointed out too.
            $flagAll = ($_GET['verifier'] ?? '') === '1';
            $revision = $declaration['revision'] ?? 0;
            $currentYear = (int) $today->format('Y');
        ?>
        <?php if ($status === 'returned'): ?>
        <section class="management-panel" role="note"><h2 class="detail-heading"><?= app_escape(__('mileage_renvoyee_titre')) ?></h2><p><?= app_escape((string) ($declaration['review']['reason'] ?? '')) ?></p></section>
        <?php endif; ?>
        <section class="management-panel">
          <p><strong><?= app_escape(__('mileage_date_limite')) ?> : <?= app_escape($formatDate($deadline)) ?></strong><?php if ($currentYear === $year): ?>. <?= app_escape(__('mileage_delai_consequence')) ?><?php endif; ?></p>
          <?php if ($currentYear > $year): ?><p class="mileage-alert"><?= app_escape(__('mileage_prolongation', ['year' => $currentYear])) ?></p><?php endif; ?>
          <p><?= app_escape(__('mileage_choix_remboursement')) ?></p>
          <p><?= app_escape(__('mileage_propre_pratique')) ?></p>
          <?php app_render_mileage_privacy($settings); ?>
          <h2 class="detail-heading"><?= app_escape(__('mileage_mes_informations')) ?></h2>
          <ul class="mileage-facts">
            <li><?= app_escape(app_mileage_full_name($user) ?: __('mileage_pb_nom')) ?></li>
            <li><?= app_escape($profile['city'] !== null ? $profile['city']['postcode'] . ' ' . $profile['city']['name'] : __('mileage_pb_ville')) ?></li>
            <?php foreach ($profile['vehicles'] as $vehicle): ?><li><?= app_escape(app_mileage_vehicle_text($vehicle)) ?></li><?php endforeach; ?>
            <?php if ($profile['vehicles'] === []): ?><li><?= app_escape(__('mileage_pb_vehicule')) ?></li><?php endif; ?>
          </ul>
          <a class="page-switch" href="account.php#mileage"><?= app_escape(__('mileage_modifier_informations')) ?></a>
        </section>

        <form method="post" action="mileage-action.php" autocomplete="off" data-mileage-form>
          <input type="hidden" name="csrf_token" value="<?= app_escape(app_csrf_token()) ?>">
          <input type="hidden" name="year" value="<?= $year ?>">
          <input type="hidden" name="revision" value="<?= $revision ?>">
          <?php // Enter in a field saves; it never submits the declaration. ?>
          <button type="submit" name="action" value="save" hidden></button>

          <section class="management-panel" aria-labelledby="mileage-ready-title">
            <h2 class="detail-heading" id="mileage-ready-title"><?= app_escape(__('mileage_a_declarer')) ?> (<?= count($view['ready']) ?>)</h2>
            <p class="muted-copy"><?= app_escape($view['ready'] === [] ? __('mileage_rien_a_declarer') : __('mileage_a_declarer_aide')) ?></p>
            <?php if ($view['orphans'] !== []): ?><p class="mileage-alert"><?= app_escape(__n('mileage_retire_un', 'mileage_retires_plusieurs', count($view['orphans']))) ?></p><?php endif; ?>
            <?php foreach ($view['ready'] as $id => $event): ?>
            <?php
                $trip = $view['trips'][$id];
                $name = 'trips[' . app_escape((string) $id) . ']';
                $field = 'mileage-' . app_escape((string) $id);
                $tripProblems = app_mileage_trip_problems($view, $id);
                $shownProblems = $flagAll || $trip['mode'] !== null ? $tripProblems : [];
                $oneWay = $trip['corrected'] ?? $trip['computed'];
                $counted = $view['totals']['trips'][$id] ?? null;
                $moves = in_array($trip['mode'], ['car', 'bus'], true);
                $arrival = $trip['mode'] === 'bus' ? ($settings['headquarters']['label'] ?: __('mileage_siege')) : trim((string) $event['location']);
                $vehicle = $profile['vehicles'][$trip['vehicle_id']] ?? null;
                $missions = array_values(array_unique(array_filter([...$settings['missions'], $trip['mission']])));
            ?>
            <fieldset class="mileage-trip" data-mileage-trip="<?= app_escape((string) $id) ?>">
              <legend><?= app_escape(app_long_date(app_parse_date($event['date']) ?? $today)) ?></legend>
              <p class="mileage-trip-title"><a href="event.php?id=<?= rawurlencode((string) $id) ?>"><?= app_escape((string) ($event['title'] ?? '')) ?></a> <span><?= app_escape(trim((string) $event['location'])) ?></span></p>
              <?php if (in_array($id, $view['twins'], true)): ?><p class="mileage-alert"><?= app_escape(__('mileage_meme_jour')) ?></p><?php endif; ?>
              <div class="mileage-modes" role="radiogroup" aria-label="<?= app_escape(__('mileage_mode')) ?>">
                <?php foreach (MILEAGE_MODE_LABELS as $mode => $label): ?>
                <label><input type="radio" name="<?= $name ?>[mode]" value="<?= $mode ?>"<?= $trip['mode'] === $mode ? ' checked' : '' ?>> <?= app_escape(app_label($label)) ?></label>
                <?php endforeach; ?>
              </div>
              <div class="mileage-trip-fields form-stack">
                <div class="mileage-trip-grid">
                  <div>
                    <label for="<?= $field ?>-direction"><?= app_escape(__('mileage_sens')) ?></label>
                    <select id="<?= $field ?>-direction" name="<?= $name ?>[direction]">
                      <?php foreach (MILEAGE_DIRECTION_LABELS as $direction => $label): ?><option value="<?= $direction ?>"<?= $trip['direction'] === $direction ? ' selected' : '' ?>><?= app_escape(app_label($label)) ?></option><?php endforeach; ?>
                    </select>
                  </div>
                  <div>
                    <label for="<?= $field ?>-vehicle"><?= app_escape(__('mileage_vehicule')) ?></label>
                    <select id="<?= $field ?>-vehicle" name="<?= $name ?>[vehicle_id]">
                      <option value=""><?= app_escape(__('mileage_choisir')) ?></option>
                      <?php foreach ($profile['vehicles'] as $vehicleId => $option): ?><option value="<?= app_escape((string) $vehicleId) ?>"<?= (string) $vehicleId === $trip['vehicle_id'] ? ' selected' : '' ?>><?= app_escape($option['label']) ?></option><?php endforeach; ?>
                    </select>
                  </div>
                  <div>
                    <label for="<?= $field ?>-mission"><?= app_escape(__('mileage_mission')) ?></label>
                    <select id="<?= $field ?>-mission" name="<?= $name ?>[mission]">
                      <option value=""><?= app_escape(__('mileage_choisir')) ?></option>
                      <?php foreach ($missions as $mission): ?><option<?= $mission === $trip['mission'] ? ' selected' : '' ?>><?= app_escape($mission) ?></option><?php endforeach; ?>
                    </select>
                  </div>
                  <div>
                    <label for="<?= $field ?>-note"><?= app_escape(__('mileage_mission_precision')) ?></label>
                    <input id="<?= $field ?>-note" name="<?= $name ?>[mission_note]" maxlength="200" value="<?= app_escape($trip['mission_note']) ?>">
                  </div>
                </div>
                <details class="mileage-correct" id="<?= $field ?>-correct"<?= $moves && array_intersect(['distance', 'reason'], $tripProblems) !== [] ? ' open' : '' ?>>
                  <summary><?= app_escape(__('mileage_corriger_trajet')) ?></summary>
                  <div class="mileage-trip-grid" data-mileage-town>
                    <div>
                      <label for="<?= $field ?>-postcode"><?= app_escape(__('mileage_depart_code_postal')) ?></label>
                      <input id="<?= $field ?>-postcode" name="<?= $name ?>[postcode]" inputmode="numeric" maxlength="5" data-mileage-postcode value="<?= app_escape($trip['departure']['postcode'] ?? '') ?>">
                    </div>
                    <div>
                      <label for="<?= $field ?>-city"><?= app_escape(__('mileage_depart_ville')) ?></label>
                      <input id="<?= $field ?>-city" name="<?= $name ?>[city]" maxlength="100" list="<?= $field ?>-cities" data-mileage-city value="<?= app_escape($trip['departure']['name'] ?? '') ?>">
                      <datalist id="<?= $field ?>-cities"></datalist>
                      <p class="field-help" aria-live="polite" data-mileage-city-status data-text-choose="<?= app_escape(__('mileage_choisir_commune')) ?>" data-text-unknown="<?= app_escape(__('mileage_code_postal_inconnu')) ?>" data-text-unavailable="<?= app_escape(__('mileage_service_communes_absent')) ?>"></p>
                    </div>
                    <div>
                      <label for="<?= $field ?>-corrected"><?= app_escape(__('mileage_km_aller')) ?></label>
                      <input id="<?= $field ?>-corrected" name="<?= $name ?>[corrected]" inputmode="decimal" maxlength="6" data-mileage-correction value="<?= $trip['corrected'] === null ? '' : app_escape(str_replace('.', ',', (string) ($trip['corrected'] / 10))) ?>">
                      <p class="field-help"><?= app_escape(__('mileage_km_aller_aide')) ?></p>
                    </div>
                    <div>
                      <label for="<?= $field ?>-reason"><?= app_escape(__('mileage_justification')) ?></label>
                      <input id="<?= $field ?>-reason" name="<?= $name ?>[reason]" maxlength="300" data-mileage-correction value="<?= app_escape($trip['reason']) ?>">
                    </div>
                  </div>
                </details>
              </div>
              <div id="<?= $field ?>-live" data-mileage-live>
                <?php if ($moves && $oneWay !== null): ?>
                <p class="mileage-detail"><?= app_escape(($trip['departure']['name'] ?? '?') . ' → ' . $arrival) ?> : <?= app_escape(app_mileage_format_distance($oneWay)) ?><?php if ($trip['corrected'] !== null && $trip['computed'] !== null && $trip['corrected'] !== $trip['computed']): ?> (<?= app_escape(__('mileage_distance_calculee', ['distance' => app_mileage_format_distance($trip['computed'])])) ?>)<?php endif; ?>
                  · <?= app_escape(app_label(MILEAGE_DIRECTION_LABELS[$trip['direction']])) ?> : <strong><?= app_escape(app_mileage_format_distance(app_mileage_counted_distance($trip['mode'], $trip['direction'], $oneWay))) ?></strong>
                  <?php if ($vehicle !== null && $counted !== null && $counted['amount'] !== null): ?>· <?= app_escape(app_mileage_rate_text($view['scale'], $vehicle, $view['totals']['vehicles'][$trip['vehicle_id']]['distance'])) ?> · <strong><?= app_escape(app_format_amount($counted['amount'])) ?></strong><?php endif; ?></p>
                <?php if ($oneWay === 0): ?><p class="mileage-alert"><?= app_escape(__('mileage_distance_nulle')) ?></p><?php endif; ?>
                <?php endif; ?>
                <?php foreach ($shownProblems as $problem): ?><p class="mileage-alert"><?= app_escape(app_mileage_problem_text($problem)) ?></p><?php endforeach; ?>
              </div>
            </fieldset>
            <?php endforeach; ?>
          </section>

          <?php if ($view['incomplete'] !== []): ?>
          <section class="management-panel" aria-labelledby="mileage-incomplete-title">
            <h2 class="detail-heading" id="mileage-incomplete-title"><?= app_escape(__('mileage_a_completer')) ?> (<?= count($view['incomplete']) ?>)</h2>
            <p class="muted-copy"><?= app_escape(__('mileage_a_completer_aide')) ?></p>
            <ul class="mileage-incomplete">
              <?php foreach ($view['incomplete'] as $id => [$event, $gaps]): ?>
              <li><a href="event.php?id=<?= rawurlencode((string) $id) ?>"><?= app_escape($formatDate($event['date']) . ' — ' . ($event['title'] ?? '')) ?></a><span class="mileage-gap"><?= app_escape(implode(' · ', array_map(static fn (string $gap): string => app_label(MILEAGE_GAP_LABELS[$gap]), $gaps))) ?></span></li>
              <?php endforeach; ?>
            </ul>
          </section>
          <?php endif; ?>

          <section class="management-panel" aria-labelledby="mileage-sign-title">
            <h2 class="detail-heading" id="mileage-sign-title"><?= app_escape(__('mileage_total_transmission')) ?></h2>
            <div id="mileage-summary" data-mileage-live aria-live="polite">
              <input type="hidden" name="seen_amount" value="<?= (string) $view['totals']['amount'] ?>">
              <input type="hidden" name="seen_distance" value="<?= $view['totals']['distance'] ?>">
              <?php app_render_mileage_totals($view['totals'], $profile['vehicles'], $view['scale']); ?>
              <?php if ($view['scale']['provisional'] ?? false): ?><p class="muted-copy"><?= app_escape(__('mileage_bareme_provisoire')) ?></p><?php endif; ?>
              <?php $blocking = array_diff($problems, ['orphans']); ?>
              <?php if ($blocking !== []): ?>
              <p><strong><?= app_escape(__('mileage_avant_transmettre')) ?></strong></p>
              <ul class="mileage-blockers"><?php foreach ($blocking as $problem): ?><li><?= app_escape(app_mileage_problem_text($problem)) ?></li><?php endforeach; ?></ul>
              <?php endif; ?>
            </div>
            <?php if ($view['incomplete'] !== []): ?><p class="mileage-alert"><?= app_escape(__n('mileage_reste_une', 'mileage_restent_plusieurs', count($view['incomplete']))) ?></p><?php endif; ?>
            <?php if ($currentYear === $year): ?><p class="mileage-alert"><?= app_escape(__('mileage_annee_en_cours', ['year' => $year])) ?></p><?php endif; ?>
            <div class="mileage-sign">
              <blockquote class="mileage-waiver" lang="fr"><?= app_escape(strtr(MILEAGE_WAIVER_TEXT, ['{name}' => app_mileage_full_name($user) ?: '…'])) ?></blockquote>
              <?php foreach (MILEAGE_ATTESTATIONS as $attestation): ?>
              <label><input type="checkbox" name="attest[]" value="<?= $attestation ?>"> <?= app_escape(app_mileage_attestation_text($attestation)) ?></label>
              <?php endforeach; ?>
            </div>
            <p class="mileage-status" role="status" data-mileage-status data-text-saving="<?= app_escape(__('mileage_enregistrement')) ?>" data-text-failed="<?= app_escape(__('mileage_enregistrement_echoue')) ?>" data-text-changed="<?= app_escape(__('mileage_total_change')) ?>"></p>
            <div class="form-actions">
              <button class="secondary-button" type="submit" name="action" value="save"><?= app_escape(__('mileage_enregistrer_brouillon')) ?></button>
              <button class="primary-button" type="submit" name="action" value="submit"><?= app_escape(__('mileage_transmettre')) ?></button>
              <?php if ($declaration !== null): ?><button class="secondary-button" type="submit" name="action" value="delete_draft" onclick="return confirm(<?= app_escape(json_encode(__('mileage_confirmer_brouillon'), JSON_UNESCAPED_UNICODE)) ?>);"><?= app_escape(__('mileage_supprimer_brouillon')) ?></button><?php endif; ?>
            </div>
          </section>
          <input type="hidden" name="complete" value="1">
        </form>
        <script src="<?= app_escape(app_asset_url('mileage.js')) ?>" defer></script>
        <?php endif; ?>
      </section>
<?php app_footer(); ?>
