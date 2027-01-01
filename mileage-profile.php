<?php
declare(strict_types=1);

// "Mes frais kilométriques", opened from "Mon compte": vehicles and town of a declarant, once the
// declarations are open; copy and deletion of their data for whoever has some, even after a change
// of role. The declaration itself is mileage.php.
require __DIR__ . '/lib/bootstrap.php';
$user = app_require_login();
app_mileage_daily_purge();
// Nobody changes this information for someone else.
$impersonating = app_impersonator() !== null;
$mileageRaw = read_json_file(app_data_path('mileage.json'));
$mileageData = app_mileage_normalize($mileageRaw);
$mileageStored = app_mileage_member_data($mileageRaw, (string) $user['id']);
$mileageDeclares = app_can_declare_mileage($user);
$mileageOpen = $mileageDeclares && app_mileage_is_open($mileageData);
if (!$mileageDeclares && $mileageStored === null) {
    http_response_code(403);
    exit(__('vous_navez_pas_droits_necessaires_page'));
}
$mileageProfile = $mileageData['profiles'][$user['id']] ?? ['city' => null, 'vehicles' => []];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['mileage_profile', 'mileage_export', 'mileage_delete'], true)) {
    app_verify_csrf();
    $userId = (string) $user['id'];
    if ($impersonating || ($_POST['action'] === 'mileage_profile' ? !$mileageOpen : $mileageStored === null)) {
        http_response_code(403);
        exit(__('vous_navez_pas_droits_necessaires_page'));
    }
    if ($_POST['action'] === 'mileage_export') {
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="frais-kilometriques.json"');
        header('Cache-Control: no-store');
        exit(json_encode($mileageStored, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
    if ($_POST['action'] === 'mileage_delete') {
        update_json_file(app_data_path('mileage.json'), static fn (array $raw): array => app_mileage_erase_member($raw, $userId));
        app_flash(__('mileage_donnees_supprimees'));
        app_redirect($mileageDeclares ? 'mileage-profile.php' : 'account.php');
    }

    $postcode = app_clean_line($_POST['postcode'] ?? '', 10);
    $cityName = app_clean_line($_POST['city'] ?? '', 100);
    [$vehicles, $vehicleError] = app_mileage_parse_vehicles($_POST['vehicles'] ?? null, array_map('strval', array_keys($mileageProfile['vehicles'])));
    $error = match ($vehicleError) {
        'label' => __('mileage_vehicule_designation_manquante'),
        'power' => __('mileage_vehicule_puissance_invalide'),
        'count' => __('mileage_vehicules_trop', ['n' => MILEAGE_VEHICLES_MAX]),
        default => null,
    };
    $notice = null;
    if ($error === null) {
        [$city, $error, $notice] = app_mileage_resolve_city($postcode, $cityName, $mileageProfile['city']);
    }
    if ($error !== null) {
        // What was typed is shown again.
        $_SESSION['mileage_profile_input'] = ['postcode' => $postcode, 'city' => $cityName, 'vehicles' => is_array($_POST['vehicles'] ?? null) ? $_POST['vehicles'] : []];
        app_flash($error, 'error');
        app_redirect('mileage-profile.php');
    }
    update_json_file(app_data_path('mileage.json'), static function (array $raw) use ($userId, $city, $vehicles): array {
        $raw['profiles'][$userId] = ['city' => $city, 'vehicles' => $vehicles];
        return $raw;
    });
    app_flash(__('mileage_profil_enregistre') . ($notice !== null ? ' ' . $notice : ''));
    app_redirect('mileage-profile.php');
}

app_header(__('mileage_mes_frais'), $user);
?>
      <section class="management-section">
        <div class="eyebrow-row">
          <p class="eyebrow"><span class="eyebrow-line"></span> <?= app_escape(mb_strtoupper(__('mon_compte'))) ?></p>
          <?php app_page_links([[__('mon_compte'), 'account.php?onglet=frais'], ['Retour à l’agenda', 'index.php']]); ?>
        </div>
        <div class="section-heading">
          <div>
            <h1><?= app_escape(__('mileage_mes_frais')) ?><span class="heading-dot">.</span></h1>
          </div>
        </div>

        <?php
            $typed = $_SESSION['mileage_profile_input'] ?? null;
            unset($_SESSION['mileage_profile_input']);
            $rows = array_values(is_array($typed) ? array_filter($typed['vehicles'], 'is_array') : $mileageProfile['vehicles']);
            // One empty row to add a vehicle.
            if (!is_array($typed) && count($rows) < MILEAGE_VEHICLES_MAX) {
                $rows[] = [];
            }
            $text = static fn (mixed $value): string => is_scalar($value) ? (string) $value : '';
            $settings = $mileageData['settings'];
        ?>
        <section class="management-panel account-self">
          <?php if ($impersonating): ?>
          <p class="muted-copy"><?= app_escape(__('mileage_profil_impersonation')) ?></p>
          <?php else: ?>
          <?php if ($mileageOpen): ?>
          <p class="muted-copy"><?= app_escape(__('mileage_profil_aide')) ?> <a class="page-switch" href="mileage.php"><?= app_escape(__('mileage_ouvrir_declaration')) ?></a></p>
          <?php app_render_mileage_privacy($settings); ?>
          <form method="post" action="mileage-profile.php" class="form-stack account-password-form">
            <input type="hidden" name="csrf_token" value="<?= app_escape(app_csrf_token()) ?>">
            <input type="hidden" name="action" value="mileage_profile">
            <label for="mileage-postcode"><?= app_escape(__('mileage_code_postal')) ?></label>
            <input id="mileage-postcode" name="postcode" inputmode="numeric" pattern="[0-9]{5}" maxlength="5" autocomplete="off" data-mileage-postcode value="<?= app_escape(is_array($typed) ? $typed['postcode'] : ($mileageProfile['city']['postcode'] ?? '')) ?>">
            <label for="mileage-city"><?= app_escape(__('mileage_ville')) ?></label>
            <input id="mileage-city" name="city" maxlength="100" list="mileage-cities" autocomplete="off" aria-describedby="mileage-city-status" data-mileage-city value="<?= app_escape(is_array($typed) ? $typed['city'] : ($mileageProfile['city']['name'] ?? '')) ?>">
            <datalist id="mileage-cities"></datalist>
            <p class="field-help" id="mileage-city-status" aria-live="polite" data-mileage-city-status data-text-choose="<?= app_escape(__('mileage_choisir_commune')) ?>" data-text-unknown="<?= app_escape(__('mileage_code_postal_inconnu')) ?>" data-text-unavailable="<?= app_escape(__('mileage_service_communes_absent')) ?>"></p>
            <?php foreach ($rows as $index => $row): ?>
            <?php $isNew = $text($row['id'] ?? '') === ''; $name = 'vehicles[' . $index . ']'; $field = 'mileage-vehicle-' . $index; ?>
            <fieldset class="section-options form-stack">
              <legend><?= app_escape($isNew ? __('mileage_ajouter_vehicule') : $text($row['label'] ?? '')) ?></legend>
              <input type="hidden" name="<?= $name ?>[id]" value="<?= app_escape($text($row['id'] ?? '')) ?>">
              <label for="<?= $field ?>-label"><?= app_escape(__('mileage_marque_modele')) ?></label>
              <input id="<?= $field ?>-label" name="<?= $name ?>[label]" maxlength="60" value="<?= app_escape($text($row['label'] ?? '')) ?>">
              <label for="<?= $field ?>-type"><?= app_escape(__('mileage_type_vehicule')) ?></label>
              <select id="<?= $field ?>-type" name="<?= $name ?>[type]">
                <?php foreach (MILEAGE_VEHICLE_TYPES as $type => $label): ?>
                <option value="<?= $type ?>"<?= ($row['type'] ?? 'car') === $type ? ' selected' : '' ?>><?= app_escape(app_label($label)) ?></option>
                <?php endforeach; ?>
              </select>
              <label for="<?= $field ?>-power"><?= app_escape(__('mileage_puissance_fiscale')) ?></label>
              <input id="<?= $field ?>-power" name="<?= $name ?>[power]" type="number" min="1" max="99" step="1" value="<?= app_escape($text($row['power'] ?? '')) ?>">
              <p class="field-help"><?= app_escape(__('mileage_puissance_aide')) ?></p>
              <label class="active-toggle"><input type="checkbox" name="<?= $name ?>[electric]" value="1"<?= in_array($row['electric'] ?? false, [true, '1'], true) ? ' checked' : '' ?>> <?= app_escape(__('mileage_electrique')) ?></label>
              <?php if (!$isNew): ?><label class="active-toggle"><input type="checkbox" name="<?= $name ?>[delete]" value="1"<?= ($row['delete'] ?? '') === '1' ? ' checked' : '' ?>> <?= app_escape(__('mileage_supprimer_vehicule')) ?></label><?php endif; ?>
            </fieldset>
            <?php endforeach; ?>
            <div class="form-actions">
              <button class="primary-button" type="submit"><?= app_escape(__('enregistrer')) ?></button>
            </div>
          </form>
          <script src="<?= app_escape(app_asset_url('mileage.js')) ?>" defer></script>
          <?php elseif ($mileageDeclares): ?>
          <p class="muted-copy"><?= app_escape(__('mileage_pas_ouvert')) ?> <a class="page-switch" href="mileage-admin.php?onglet=reglages"><?= app_escape(__('mileage_voir_conditions')) ?></a></p>
          <?php endif; ?>
          <?php if ($mileageStored !== null): ?>
          <p class="field-help"><?= app_escape(__('mileage_donnees_aide')) ?></p>
          <form method="post" action="mileage-profile.php" class="form-actions">
            <input type="hidden" name="csrf_token" value="<?= app_escape(app_csrf_token()) ?>">
            <button class="secondary-button" type="submit" name="action" value="mileage_export"><?= app_escape(__('mileage_telecharger_donnees')) ?></button>
            <button class="secondary-button" type="submit" name="action" value="mileage_delete" onclick="return confirm(<?= app_escape(json_encode(__('mileage_confirmer_suppression'), JSON_UNESCAPED_UNICODE)) ?>);"><?= app_escape(__('mileage_supprimer_donnees')) ?></button>
          </form>
          <?php endif; ?>
          <?php endif; ?>
        </section>
      </section>
<?php app_footer(); ?>
