<?php
declare(strict_types=1);

// "Mon compte": every member changes their own login and password (current password required).
// A change of login goes to the history of entries; a change of password logs the other devices
// kept logged in ("Rester connecté") out, this one staying logged in.
require __DIR__ . '/lib/bootstrap.php';
$user = app_require_login();
// An administrator acting as a member does not change the member's password.
$impersonating = app_impersonator() !== null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'username') {
    app_verify_csrf();
    $current = $_POST['current_password'] ?? '';
    $input = $_POST['username'] ?? '';
    $userId = (string) $user['id'];
    $newUsername = is_string($input) ? app_normalize_username($input) : '';
    $oldUsername = (string) $user['username'];
    $error = null;
    if ($impersonating) {
        $error = __('vous_agissez_tant_ce_membre_identifiant');
    } elseif (!is_string($current) || !app_is_valid_username($newUsername)) {
        $error = __('identifiant_invalide_rule_phrase', ['rule' => app_label(USERNAME_RULE)]);
    } elseif ($newUsername === $oldUsername) {
        $error = __('cest_deja_votre_identifiant_phrase');
    }
    if ($error === null) {
        update_json_file(app_data_path('users.json'), static function (array $users) use ($userId, $current, $newUsername, $oldUsername, &$error): array {
            $index = null;
            foreach ($users as $position => $account) {
                if (!is_array($account) || !is_string($account['username'] ?? null)) {
                    continue;
                }
                if (($account['id'] ?? null) === $userId) {
                    $index = $position;
                } elseif (app_username_key($account['username']) === app_username_key($newUsername)) {
                    // Logins are unique regardless of case and accents.
                    $error = __('cet_identifiant_deja_utilise_autre_compte');
                    return $users;
                }
            }
            if ($index === null) {
                $error = __('ce_compte_nexiste_plus_phrase');
                return $users;
            }
            if (!is_string($users[$index]['password_hash'] ?? null) || !password_verify($current, $users[$index]['password_hash'])) {
                $error = __('mot_passe_actuel_incorrect_phrase');
                return $users;
            }
            $users[$index]['username'] = $newUsername;
            // Traced in the history of entries, under the same lock as the change.
            app_attendance_log_append([app_account_log_entry($users[$index], 'rename', $oldUsername, $newUsername, $users[$index])]);
            return $users;
        });
    }
    if ($error !== null) {
        usleep(800000);
        app_flash($error, 'error');
        app_redirect('account.php');
    }
    app_flash(__('votre_identifiant_maintenant_name_utilisez_vous', ['name' => $newUsername]));
    app_redirect('account.php');
}

// Nickname of the member ("Pseudo"), the name shown to the others; "" goes back to the first name
// and initial of the last name, or to the login.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'nickname') {
    app_verify_csrf();
    $error = app_save_nickname((string) $user['id'], $_POST['nickname'] ?? '', $user, static fn (array $account): bool => true);
    app_flash($error ?? __('pseudo_enregistre'), $error === null ? 'success' : 'error');
    app_redirect('account.php');
}

// Language of the interface for this member ("" = the default language of the site).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'language') {
    app_verify_csrf();
    $language = app_is_language($_POST['language'] ?? null) ? $_POST['language'] : '';
    $userId = (string) $user['id'];
    update_json_file(app_data_path('users.json'), static function (array $users) use ($userId, $language): array {
        foreach ($users as &$account) {
            if (is_array($account) && ($account['id'] ?? null) === $userId) {
                if ($language === '') {
                    unset($account['language']);
                } else {
                    $account['language'] = $language;
                }
            }
        }
        unset($account);
        return $users;
    });
    app_redirect('account.php');
}

// Mileage expenses (lib/mileage.php): vehicles and town of a declarant, once the declarations are
// open; copy and deletion of their data for whoever has some, even after a change of role.
$mileageRaw = read_json_file(app_data_path('mileage.json'));
$mileageData = app_mileage_normalize($mileageRaw);
$mileageStored = app_mileage_member_data($mileageRaw, (string) $user['id']);
$mileageDeclares = app_can_declare_mileage($user);
$mileageOpen = $mileageDeclares && app_mileage_is_open($mileageData);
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
        app_redirect('account.php');
    }

    $postcode = app_clean_line($_POST['postcode'] ?? '', 10);
    $cityName = app_clean_line($_POST['city'] ?? '', 100);
    $city = $mileageProfile['city'];
    $notice = null;
    [$vehicles, $vehicleError] = app_mileage_parse_vehicles($_POST['vehicles'] ?? null, array_map('strval', array_keys($mileageProfile['vehicles'])));
    $error = match ($vehicleError) {
        'label' => __('mileage_vehicule_designation_manquante'),
        'power' => __('mileage_vehicule_puissance_invalide'),
        'count' => __('mileage_vehicules_trop', ['n' => MILEAGE_VEHICLES_MAX]),
        default => null,
    };
    if ($error === null && $postcode === '' && $cityName === '') {
        $city = null;
    } elseif ($error === null && (preg_match('/^\d{5}$/', $postcode) !== 1 || $cityName === '')) {
        $error = __('mileage_ville_incomplete');
    } elseif ($error === null && ($city === null || $city['coordinates'] === '' || $city['postcode'] !== $postcode || $city['name'] !== $cityName)) {
        $communes = app_mileage_communes($postcode);
        if ($communes === null) {
            // Typed freely: without a position, the member will enter the distances.
            $city = ['name' => $cityName, 'postcode' => $postcode];
            $notice = __('mileage_ville_non_verifiee');
        } elseif ($communes === []) {
            $error = __('mileage_code_postal_inconnu');
        } else {
            $city = app_mileage_find_commune($communes, $cityName);
            $error = $city === null ? __('mileage_choisir_commune') . ' ' . implode(', ', array_column($communes, 'name')) : null;
        }
    }
    if ($error !== null) {
        // What was typed is shown again.
        $_SESSION['mileage_profile_input'] = ['postcode' => $postcode, 'city' => $cityName, 'vehicles' => is_array($_POST['vehicles'] ?? null) ? $_POST['vehicles'] : []];
        app_flash($error, 'error');
        app_redirect('account.php#mileage');
    }
    update_json_file(app_data_path('mileage.json'), static function (array $raw) use ($userId, $city, $vehicles): array {
        $raw['profiles'][$userId] = ['city' => $city, 'vehicles' => $vehicles];
        return $raw;
    });
    app_flash(__('mileage_profil_enregistre') . ($notice !== null ? ' ' . $notice : ''));
    app_redirect('account.php#mileage');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    app_verify_csrf();
    $current = $_POST['current_password'] ?? '';
    $new = $_POST['new_password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';
    $userId = (string) $user['id'];
    $error = null;
    if ($impersonating) {
        $error = __('vous_agissez_tant_ce_membre_mot');
    } elseif (!is_string($current) || !is_string($new) || !is_string($confirm)) {
        $error = __('demande_invalide_phrase');
    } elseif (strlen($new) < 12 || strlen($new) > 200) {
        $error = __('nouveau_mot_passe_doit_compter_12');
    } elseif ($new !== $confirm) {
        $error = __('deux_saisies_nouveau_mot_passe_sont');
    } elseif ($new === $current) {
        $error = __('nouveau_mot_passe_doit_etre_different');
    }
    if ($error === null) {
        update_json_file(app_data_path('users.json'), static function (array $users) use ($userId, $current, $new, &$error): array {
            foreach ($users as &$account) {
                if (!is_array($account) || ($account['id'] ?? null) !== $userId) {
                    continue;
                }
                if (!is_string($account['password_hash'] ?? null) || !password_verify($current, $account['password_hash'])) {
                    $error = __('mot_passe_actuel_incorrect_phrase');
                    return $users;
                }
                $account['password_hash'] = password_hash($new, PASSWORD_DEFAULT);
                return $users;
            }
            $error = __('ce_compte_nexiste_plus_phrase');
            return $users;
        });
    }
    if ($error !== null) {
        // Slows down repeated guesses of the current password.
        usleep(800000);
        app_flash($error, 'error');
        app_redirect('account.php');
    }
    // Every "Rester connecté" of the account ends; this device keeps it if it had one.
    $remembered = is_string($_COOKIE[REMEMBER_COOKIE] ?? null);
    app_remember_forget_user($userId);
    if ($remembered) {
        app_remember_issue($userId);
    }
    session_regenerate_id(true);
    app_flash(__('votre_mot_passe_ete_change_vos'));
    app_redirect('account.php');
}

app_header('Mon compte', $user);
?>
      <section class="management-section">
        <div class="eyebrow-row">
          <p class="eyebrow"><span class="eyebrow-line"></span> <?= app_escape(mb_strtoupper(__('mon_compte'))) ?></p>
          <?php app_page_links([['Retour à l’agenda', 'index.php']]); ?>
        </div>
        <div class="section-heading">
          <div>
            <h1><?= app_escape(__('mon_compte')) ?><span class="heading-dot">.</span></h1>
          </div>
        </div>

        <section class="management-panel account-self" aria-labelledby="account-identity-title">
          <h2 class="detail-heading" id="account-identity-title"><?= app_escape(app_user_display_name($user)) ?></h2>
          <p class="muted-copy"><?= app_escape(app_user_role_label($user)) ?> · <?= app_escape(app_describe_sections(app_user_sections($user))) ?></p>
          <p class="muted-copy"><?= app_escape(__('votre_role_vos_sections_sont_geres')) ?></p>
        </section>

        <section class="management-panel account-self" aria-labelledby="account-language-title">
          <h2 class="detail-heading" id="account-language-title"><?= app_escape(__('langue')) ?></h2>
          <form method="post" action="account.php" class="form-stack account-password-form">
            <input type="hidden" name="csrf_token" value="<?= app_escape(app_csrf_token()) ?>">
            <input type="hidden" name="action" value="language">
            <label for="account-language"><?= app_escape(__('langue_lapplication')) ?></label>
            <select id="account-language" name="language">
              <option value=""><?= app_escape(__('langue_site_language', ['language' => app_languages()[app_site_language()]])) ?></option>
              <?php foreach (app_languages() as $code => $name): ?>
              <option value="<?= $code ?>" lang="<?= $code ?>"<?= ($user['language'] ?? '') === $code ? ' selected' : '' ?>><?= app_escape($name) ?></option>
              <?php endforeach; ?>
            </select>
            <div class="form-actions">
              <button class="primary-button" type="submit"><?= app_escape(__('enregistrer')) ?></button>
            </div>
          </form>
        </section>

        <?php app_photo_panel($user, $user, 'account.php', __('ma_photo')); ?>

        <section class="management-panel account-self" aria-labelledby="account-nickname-title">
          <h2 class="detail-heading" id="account-nickname-title"><?= app_escape(__('pseudo_membre')) ?></h2>
          <form method="post" action="account.php" class="form-stack account-password-form">
            <input type="hidden" name="csrf_token" value="<?= app_escape(app_csrf_token()) ?>">
            <input type="hidden" name="action" value="nickname">
            <label for="account-nickname"><?= app_escape(__('pseudo_membre')) ?> <span class="field-optional"><?= app_escape(__('facultatif_parentheses')) ?></span></label>
            <input id="account-nickname" name="nickname" maxlength="<?= USER_NICKNAME_MAX_LENGTH ?>" autocomplete="nickname" value="<?= app_escape((string) ($user['nickname'] ?? '')) ?>">
            <p class="field-help"><?= app_escape(__('pseudo_membre_aide')) ?></p>
            <div class="form-actions">
              <button class="primary-button" type="submit"><?= app_escape(__('enregistrer')) ?></button>
            </div>
          </form>
        </section>

        <?php if ($mileageDeclares || $mileageStored !== null): ?>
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
        <section class="management-panel account-self" id="mileage" aria-labelledby="account-mileage-title">
          <h2 class="detail-heading" id="account-mileage-title"><?= app_escape(__('mileage_mes_frais')) ?></h2>
          <?php if ($impersonating): ?>
          <p class="muted-copy"><?= app_escape(__('mileage_profil_impersonation')) ?></p>
          <?php else: ?>
          <?php if ($mileageOpen): ?>
          <p class="muted-copy"><?= app_escape(__('mileage_profil_aide')) ?></p>
          <details class="mileage-privacy">
            <summary><?= app_escape(__('mileage_rgpd_titre')) ?></summary>
            <ul>
              <li><?= app_escape(__('mileage_rgpd_responsable', ['name' => $settings['data_controller'], 'contact' => $settings['data_contact']])) ?></li>
              <li><?= app_escape(__('mileage_rgpd_finalite')) ?></li>
              <li><?= app_escape(__('mileage_rgpd_facultatif')) ?></li>
              <li><?= app_escape(__('mileage_rgpd_destinataires')) ?></li>
              <li><?= app_escape(__('mileage_rgpd_services')) ?></li>
              <li><?= app_escape(__('mileage_rgpd_duree', ['n' => $settings['retention_years']])) ?></li>
              <li><?= app_escape(__('mileage_rgpd_droits')) ?></li>
            </ul>
          </details>
          <form method="post" action="account.php" class="form-stack account-password-form">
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
          <form method="post" action="account.php" class="form-actions">
            <input type="hidden" name="csrf_token" value="<?= app_escape(app_csrf_token()) ?>">
            <button class="secondary-button" type="submit" name="action" value="mileage_export"><?= app_escape(__('mileage_telecharger_donnees')) ?></button>
            <button class="secondary-button" type="submit" name="action" value="mileage_delete" onclick="return confirm(<?= app_escape(json_encode(__('mileage_confirmer_suppression'), JSON_UNESCAPED_UNICODE)) ?>);"><?= app_escape(__('mileage_supprimer_donnees')) ?></button>
          </form>
          <?php endif; ?>
          <?php endif; ?>
        </section>
        <?php endif; ?>

        <section class="management-panel account-self" aria-labelledby="account-username-title">
          <h2 class="detail-heading" id="account-username-title"><?= app_escape(__('changer_mon_identifiant')) ?></h2>
          <?php if ($impersonating): ?>
          <p class="muted-copy"><?= app_escape(__('vous_agissez_tant_ce_membre_identifiant')) ?></p>
          <?php else: ?>
          <form method="post" action="account.php" class="form-stack account-password-form">
            <input type="hidden" name="csrf_token" value="<?= app_escape(app_csrf_token()) ?>">
            <input type="hidden" name="action" value="username">
            <label for="new-username"><?= app_escape(__('nouvel_identifiant')) ?></label>
            <input id="new-username" name="username" required minlength="3" maxlength="32" autocomplete="username" value="<?= app_escape((string) $user['username']) ?>">
            <p class="field-help"><?= app_escape(app_ucfirst(app_label(USERNAME_RULE))) ?>. <?= app_escape(__('majuscules_accents_comptent_connexion')) ?></p>
            <label for="username-password"><?= app_escape(__('mot_passe_actuel')) ?></label>
            <div class="password-field">
              <input id="username-password" name="current_password" type="password" required maxlength="200" autocomplete="current-password">
              <button class="password-toggle" type="button" data-password-toggle aria-controls="username-password" aria-label="<?= app_escape(__('afficher_mot_passe')) ?>" aria-pressed="false"><?= app_escape(__('afficher')) ?></button>
            </div>
            <p class="field-help"><?= app_escape(__('changement_note_dans_journal_daudit_avec')) ?></p>
            <div class="form-actions">
              <button class="primary-button" type="submit"><?= app_escape(__('changer_mon_identifiant')) ?></button>
            </div>
          </form>
          <?php endif; ?>
        </section>

        <section class="management-panel account-self" aria-labelledby="account-password-title">
          <h2 class="detail-heading" id="account-password-title"><?= app_escape(__('changer_mon_mot_passe')) ?></h2>
          <?php if ($impersonating): ?>
          <p class="muted-copy"><?= app_escape(__('vous_agissez_tant_ce_membre_mot_passe_change')) ?></p>
          <?php else: ?>
          <form method="post" action="account.php" class="form-stack account-password-form">
            <input type="hidden" name="csrf_token" value="<?= app_escape(app_csrf_token()) ?>">
            <input type="hidden" name="action" value="password">
            <input type="text" name="username" value="<?= app_escape((string) $user['username']) ?>" autocomplete="username" hidden>
            <label for="current-password"><?= app_escape(__('mot_passe_actuel')) ?></label>
            <div class="password-field">
              <input id="current-password" name="current_password" type="password" required maxlength="200" autocomplete="current-password">
              <button class="password-toggle" type="button" data-password-toggle aria-controls="current-password" aria-label="<?= app_escape(__('afficher_mot_passe')) ?>" aria-pressed="false"><?= app_escape(__('afficher')) ?></button>
            </div>
            <label for="new-password"><?= app_escape(__('nouveau_mot_passe_12_caracteres_minimum')) ?></label>
            <div class="password-field">
              <input id="new-password" name="new_password" type="password" required minlength="12" maxlength="200" autocomplete="new-password">
              <button class="password-toggle" type="button" data-password-toggle aria-controls="new-password" aria-label="<?= app_escape(__('afficher_mot_passe')) ?>" aria-pressed="false"><?= app_escape(__('afficher')) ?></button>
            </div>
            <label for="confirm-password"><?= app_escape(__('nouveau_mot_passe_seconde_fois')) ?></label>
            <div class="password-field">
              <input id="confirm-password" name="confirm_password" type="password" required minlength="12" maxlength="200" autocomplete="new-password">
              <button class="password-toggle" type="button" data-password-toggle aria-controls="confirm-password" aria-label="<?= app_escape(__('afficher_mot_passe')) ?>" aria-pressed="false"><?= app_escape(__('afficher')) ?></button>
            </div>
            <p class="field-help"><?= app_escape(__('apres_changement_vos_autres_appareils_telephone')) ?></p>
            <div class="form-actions">
              <button class="primary-button" type="submit"><?= app_escape(__('changer_mon_mot_passe')) ?></button>
            </div>
          </form>
          <?php endif; ?>
        </section>
      </section>
<?php app_footer(); ?>
