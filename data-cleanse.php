<?php
declare(strict_types=1);

// "Nettoyage des données" (Configuration, logisticians and administrators): data to complete. For
// now, the dates without a location: no place written, or a place that is not on the map (distances
// and maps then leave the date out). Read only: each line leads to the form of the date.
require __DIR__ . '/lib/bootstrap.php';
$user = app_require_roles(LOGISTICS_ROLES);

$toLocate = app_events_to_locate(read_json_file(app_data_path('events.json')));
$years = array_unique(array_map(static fn (array $event): string => substr($event['date'], 0, 4), $toLocate));
rsort($years);
$filterYear = is_string($_GET['annee'] ?? null) && in_array($_GET['annee'], $years, true) ? $_GET['annee'] : '';
$filterGap = is_string($_GET['manque'] ?? null) && isset(EVENT_LOCATION_GAPS[$_GET['manque']]) ? $_GET['manque'] : '';
$shown = array_values(array_filter($toLocate, static fn (array $event): bool => ($filterYear === '' || str_starts_with($event['date'], $filterYear))
    && ($filterGap === '' || app_event_location_gap($event) === $filterGap)));
$counts = array_count_values(array_map('app_event_location_gap', $toLocate));

app_header('Nettoyage des données', $user);
?>
      <section class="management-section">
        <div class="eyebrow-row">
          <p class="eyebrow"><span class="eyebrow-line"></span> <?= app_escape(__('configuration_suivi_securite_majuscules')) ?></p>
          <?php app_page_links([['Configuration', 'settings.php'], ['Frais kilométriques', 'mileage-admin.php'], ['Logistique', 'logistics.php']]); ?>
        </div>
        <div class="section-heading">
          <div>
            <h1><?= app_escape(__('nettoyage_donnees')) ?><span class="heading-dot">.</span></h1>
          </div>
        </div>
        <?php app_settings_nav('suivi', 'data-cleanse.php', $user); ?>

        <section class="management-panel" aria-labelledby="locate-title">
          <h2 class="detail-heading" id="locate-title"><?= app_escape(__('nettoyage_sans_localisation')) ?> <span class="count-badge"><?= count($shown) ?></span></h2>
          <p class="muted-copy"><?= app_escape(__('nettoyage_localisation_aide')) ?></p>
          <?php if ($toLocate !== []): ?>
          <form method="get" action="data-cleanse.php" class="log-filters">
            <div>
              <label for="cleanse-year"><?= app_escape(__('mileage_annee')) ?></label>
              <select id="cleanse-year" name="annee">
                <option value=""><?= app_escape(__('nettoyage_toutes_annees')) ?></option>
                <?php foreach ($years as $year): ?>
                <option value="<?= app_escape($year) ?>"<?= $filterYear === $year ? ' selected' : '' ?>><?= app_escape($year) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div>
              <label for="cleanse-gap"><?= app_escape(__('nettoyage_manque')) ?></label>
              <select id="cleanse-gap" name="manque">
                <option value=""><?= app_escape(__('nettoyage_tous_manques')) ?></option>
                <?php foreach (EVENT_LOCATION_GAPS as $gap => $label): ?>
                <option value="<?= $gap ?>"<?= $filterGap === $gap ? ' selected' : '' ?>><?= app_escape(app_label($label)) ?> (<?= $counts[$gap] ?? 0 ?>)</option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="form-actions">
              <button class="secondary-button compact-button" type="submit"><?= app_escape(__('filtrer')) ?></button>
              <?php if ($filterYear !== '' || $filterGap !== ''): ?><a class="section-note page-switch" href="data-cleanse.php"><?= app_escape(__('effacer_filtres')) ?></a><?php endif; ?>
            </div>
          </form>
          <?php endif; ?>
          <?php if ($shown === []): ?>
          <p class="muted-copy"><?= app_escape(__('nettoyage_rien')) ?></p>
          <?php else: ?>
          <div class="log-scroll">
            <table class="log-table">
              <thead>
                <tr>
                  <th scope="col"><?= app_escape(__('date')) ?></th>
                  <th scope="col"><?= app_escape(__('nettoyage_manque')) ?></th>
                  <th scope="col"><?= app_escape(__('lieu')) ?></th>
                  <th scope="col"><?= app_escape(__('statut')) ?></th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($shown as $event): ?>
                <?php $status = isset(EVENT_STATUSES[$event['status'] ?? '']) ? $event['status'] : 'pending'; ?>
                <?php $location = trim((string) ($event['location'] ?? '')); ?>
                <tr>
                  <td><a class="log-event-link" href="event.php?id=<?= rawurlencode($event['id']) ?>"><?= app_escape((string) ($event['title'] ?? '')) ?></a><span class="log-sub"><?= app_escape(app_parse_date($event['date'])->format('d/m/Y')) ?></span></td>
                  <td><?= app_escape(app_label(EVENT_LOCATION_GAPS[app_event_location_gap($event)])) ?><br><a class="page-switch" href="manage-events.php?edit=<?= rawurlencode($event['id']) ?>"><?= app_escape(__('mileage_completer')) ?></a></td>
                  <td><?= app_escape($location !== '' ? $location : '—') ?></td>
                  <td><span class="status-badge status-badge-<?= app_escape($status) ?>"><?= app_escape(app_statuses()[$status]) ?></span></td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <?php endif; ?>
        </section>
      </section>
<?php app_footer(); ?>
