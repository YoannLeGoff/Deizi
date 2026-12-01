<?php
declare(strict_types=1);

// "Feuille de route" (Configuration): default QR code and contact, repertoires; formulas of the
// dates (what the group offers: key "logistics_formulas") in the "Formules" tab
// (?onglet=formules), for logisticians and administrators.
require __DIR__ . '/lib/bootstrap.php';
$admin = app_require_roles(ACCOUNT_MANAGER_ROLES);
$canManageFormulas = app_can_manage_logistics($admin);
$formulasUrl = 'roadmap-settings.php?onglet=formules';
$tab = $canManageFormulas && ($_GET['onglet'] ?? '') === 'formules' ? 'formules' : 'reglages';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_formulas') {
    app_verify_csrf();
    if (!$canManageFormulas) {
        http_response_code(403);
        exit(__('vous_navez_pas_droits_necessaires_page'));
    }
    // Rows in the order of their position; empty new rows are ignored, ticked rows deleted.
    $rows = [];
    foreach (is_array($_POST['formulas'] ?? null) ? array_values($_POST['formulas']) : [] as $index => $row) {
        if (!is_array($row) || ($row['delete'] ?? '') === '1') {
            continue;
        }
        $key = is_string($row['key'] ?? null) && preg_match('/^[a-z0-9_-]{1,40}$/', $row['key']) === 1 ? $row['key'] : '';
        $label = app_clean_line($row['label'] ?? '', 60);
        if ($label === '') {
            if ($key !== '') {
                app_flash(__('chaque_formule_libelle_cochez_supprimer_retirer'), 'error');
                app_redirect($formulasUrl);
            }
            continue;
        }
        $position = is_string($row['position'] ?? null) && is_numeric($row['position']) ? (float) $row['position'] : 999.0;
        $rows[] = [$position, $index, ['key' => $key !== '' ? $key : 'formula-' . bin2hex(random_bytes(4)), 'label' => $label]];
    }
    usort($rows, static fn (array $first, array $second): int => [$first[0], $first[1]] <=> [$second[0], $second[1]]);
    $list = array_column($rows, 2);
    $labels = array_map(static fn (string $label): string => function_exists('mb_strtolower') ? mb_strtolower($label) : strtolower($label), array_column($list, 'label'));
    if (count($labels) !== count(array_unique($labels)) || app_logistics_parse_formulas($list) === null) {
        app_flash(__('deux_formules_peuvent_avoir_meme_libelle', ['n' => LOGISTICS_FORMULA_MAX]), 'error');
        app_redirect($formulasUrl);
    }
    update_json_file(app_data_path('settings.json'), static function (array $settings) use ($list): array {
        $settings['logistics_formulas'] = $list;
        return $settings;
    });
    app_flash(__('formules_ont_ete_enregistrees_phrase'));
    app_redirect($formulasUrl);
}
// Default tariff of a formula: lines without description are ignored; no line and no notes
// remove the tariff.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_quote_template') {
    app_verify_csrf();
    if (!$canManageFormulas) {
        http_response_code(403);
        exit(__('vous_navez_pas_droits_necessaires_page'));
    }
    $formula = $_POST['formula'] ?? '';
    if (!is_string($formula) || !isset(app_logistics_formulas()[$formula])) {
        app_flash(__('cette_formule_nexiste_plus_phrase'), 'error');
        app_redirect($formulasUrl);
    }
    $tariffUrl = $formulasUrl . '&tarif=' . rawurlencode($formula);
    $lines = [];
    foreach (array_slice(is_array($_POST['lines'] ?? null) ? array_values($_POST['lines']) : [], 0, QUOTE_MAX_LINES) as $line) {
        $label = app_clean_line(is_array($line) ? ($line['label'] ?? '') : '', 200);
        if ($label === '') {
            continue;
        }
        $quantityInput = $line['quantity'] ?? '1';
        $quantity = is_string($quantityInput) && ctype_digit(trim($quantityInput)) ? (int) trim($quantityInput) : 0;
        $unit = app_parse_amount($line['unit'] ?? '');
        if ($quantity < 1 || $quantity > 999 || $unit === false || $unit === null) {
            app_flash(__('ligne_label_indiquez_quantite_1_999', ['label' => $label]), 'error');
            app_redirect($tariffUrl);
        }
        $lines[] = ['label' => $label, 'detail' => app_clean_text($line['detail'] ?? '', 400), 'quantity' => $quantity, 'unit' => $unit];
    }
    if (app_quote_lines_total($lines) > LOGISTICS_MAX_CENTS) {
        app_flash(__('montant_dune_option_trop_eleve_phrase'), 'error');
        app_redirect($tariffUrl);
    }
    $notes = app_clean_text($_POST['notes'] ?? '', QUOTE_TEMPLATE_NOTES_MAX);
    update_json_file(app_data_path('settings.json'), static function (array $settings) use ($formula, $lines, $notes): array {
        $templates = is_array($settings['quote_templates'] ?? null) ? $settings['quote_templates'] : [];
        // Tariffs of the formulas deleted since are dropped.
        $templates = array_intersect_key($templates, app_logistics_formulas());
        if ($lines === [] && $notes === '') {
            unset($templates[$formula]);
        } else {
            $templates[$formula] = ['lines' => $lines, 'notes' => $notes];
        }
        $settings['quote_templates'] = $templates;
        return $settings;
    });
    app_flash(__('tarif_formule_formula_enregistre_phrase', ['formula' => app_logistics_formulas()[$formula]]));
    app_redirect($formulasUrl);
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    app_verify_csrf();
    $linkInput = app_clean_line($_POST['qr_link'] ?? '', 2000);
    if ($linkInput !== '' && !app_is_http_url($linkInput)) {
        app_flash(__('lien_qr_code_doit_etre_adresse'), 'error');
        app_redirect('roadmap-settings.php');
    }
    try {
        $uploaded = app_store_uploaded_image($_FILES['qr_image'] ?? null);
    } catch (InvalidArgumentException $exception) {
        app_flash($exception->getMessage(), 'error');
        app_redirect('roadmap-settings.php');
    }
    $resetImage = ($_POST['qr_reset'] ?? '') === '1';
    $caption = app_clean_line($_POST['qr_caption'] ?? '', 80);
    $repertoires = [];
    foreach (app_repertoire_sections() as $key => $label) {
        $repertoires[$key] = app_clean_lines($_POST['repertoires'][$key] ?? '', REPERTOIRE_MAX_PIECES, 120);
    }
    $defaultContact = [
        'label' => app_clean_line($_POST['default_contact']['label'] ?? '', 80),
        'details' => app_clean_text($_POST['default_contact']['details'] ?? '', 600),
    ];

    $previousImage = app_settings()['qr']['image'];
    update_json_file(app_data_path('settings.json'), static function (array $settings) use ($caption, $linkInput, $uploaded, $resetImage, $previousImage, $repertoires, $defaultContact): array {
        $settings['qr'] = [
            'caption' => $caption !== '' ? $caption : app_default_settings()['qr']['caption'],
            'link' => $linkInput,
            'image' => $uploaded ?? ($resetImage ? null : $previousImage),
        ];
        $settings['default_contact'] = $defaultContact;
        // The lists of sections whose repertoire is turned off are kept for when it is turned on again.
        $settings['repertoires'] = array_merge(is_array($settings['repertoires'] ?? null) ? $settings['repertoires'] : [], $repertoires);
        return $settings;
    });
    if ($previousImage !== null && ($uploaded !== null || $resetImage)) {
        app_delete_upload($previousImage);
    }
    app_flash(__('reglages_feuille_route_ont_ete_enregistres'));
    app_redirect('roadmap-settings.php');
}

$settings = app_settings();

app_header('Feuille de route', $admin);
?>
      <section class="management-section">
        <div class="eyebrow-row">
          <p class="eyebrow"><span class="eyebrow-line"></span> <?= app_escape(__('configuration_documents_majuscules')) ?></p>
          <?php app_page_links([['Configuration', 'settings.php']]); ?>
        </div>
        <div class="section-heading">
          <div>
            <h1><?= app_escape(__('feuille_route')) ?><span class="heading-dot">.</span></h1>
          </div>
        </div>
        <?php app_settings_nav('documents', 'roadmap-settings.php', $admin); ?>

        <?php if ($canManageFormulas): ?>
        <nav class="detail-tabs" aria-label="<?= app_escape(__('feuille_route')) ?>">
          <a class="detail-tab" href="roadmap-settings.php"<?= $tab === 'reglages' ? ' aria-current="page"' : '' ?>><?= app_escape(__('feuille_route')) ?></a>
          <a class="detail-tab" href="<?= app_escape($formulasUrl) ?>"<?= $tab === 'formules' ? ' aria-current="page"' : '' ?>><?= app_escape(__('formules')) ?> <span class="count-badge"><?= count(app_logistics_formulas()) ?></span></a>
        </nav>
        <?php endif; ?>

        <?php if ($tab === 'formules'): ?>
        <?php
            // Number of dates of each formula.
            $formulaUsage = [];
            $logisticsData = app_logistics_read();
            foreach (array_keys($logisticsData) as $eventId) {
                $formula = app_event_logistics($logisticsData, (string) $eventId)['formula'];
                if ($formula !== null) {
                    $formulaUsage[$formula] = ($formulaUsage[$formula] ?? 0) + 1;
                }
            }
            $formulaRows = [];
            foreach (app_logistics_formulas() as $key => $label) {
                $formulaRows[] = ['key' => $key, 'label' => $label];
            }
        ?>
        <?php
            $tariffFormula = is_string($_GET['tarif'] ?? null) && isset(app_logistics_formulas()[$_GET['tarif']]) ? $_GET['tarif'] : null;
        ?>
        <?php if ($tariffFormula !== null): ?>
        <?php
            $template = app_quote_templates()[$tariffFormula] ?? ['lines' => [], 'notes' => ''];
            $emptyLine = ['label' => '', 'detail' => '', 'quantity' => 1, 'unit' => null];
            $tariffLines = array_slice([...$template['lines'], ...array_fill(0, 3, $emptyLine)], 0, max(QUOTE_MAX_LINES, count($template['lines'])));
        ?>
        <section class="management-panel detail-panel has-tabs" aria-labelledby="tariff-title">
          <h2 class="detail-heading" id="tariff-title"><?= app_escape(__('tarif_par_defaut_formula', ['formula' => app_logistics_formulas()[$tariffFormula]])) ?></h2>
          <p class="muted-copy"><?= app_escape(__('tarif_formule_aide')) ?></p>
          <form method="post" action="roadmap-settings.php">
            <input type="hidden" name="csrf_token" value="<?= app_escape(app_csrf_token()) ?>">
            <input type="hidden" name="formula" value="<?= app_escape($tariffFormula) ?>">
            <div class="log-scroll">
              <table class="log-table quote-tariff-table">
                <thead>
                  <tr>
                    <th scope="col"><?= app_escape(__('description')) ?></th>
                    <th scope="col"><?= app_escape(__('detail_facultatif_petit_sous_ligne')) ?></th>
                    <th scope="col"><?= app_escape(__('qte')) ?></th>
                    <th scope="col"><?= app_escape(__('prix_unitaire_2')) ?></th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($tariffLines as $index => $line): ?>
                  <tr<?= $line['label'] === '' ? ' class="is-new-row"' : '' ?>>
                    <td><input name="lines[<?= $index ?>][label]" maxlength="200" aria-label="<?= app_escape(__('description')) ?>" value="<?= app_escape($line['label']) ?>"></td>
                    <td><input name="lines[<?= $index ?>][detail]" maxlength="400" aria-label="<?= app_escape(__('detail_facultatif_petit_sous_ligne')) ?>" value="<?= app_escape($line['detail']) ?>"></td>
                    <td><input class="tariff-quantity" name="lines[<?= $index ?>][quantity]" type="number" min="1" max="999" step="1" aria-label="<?= app_escape(__('qte')) ?>" value="<?= (int) $line['quantity'] ?>"></td>
                    <td><input class="tariff-amount" name="lines[<?= $index ?>][unit]" inputmode="decimal" aria-label="<?= app_escape(__('prix_unitaire_2')) ?>" value="<?= app_escape(app_amount_input($line['unit'])) ?>"></td>
                  </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
            <div class="form-stack tariff-notes">
              <label for="tariff-notes"><?= app_escape(__('conditions_application_tarif')) ?></label>
              <textarea id="tariff-notes" name="notes" rows="4" maxlength="<?= QUOTE_TEMPLATE_NOTES_MAX ?>"><?= app_escape($template['notes']) ?></textarea>
              <p class="field-help"><?= app_escape(__('conditions_application_tarif_aide')) ?></p>
            </div>
            <div class="form-actions">
              <button class="primary-button" type="submit" name="action" value="save_quote_template"><?= app_escape(__('enregistrer_tarif')) ?></button>
              <a class="secondary-button" href="<?= app_escape($formulasUrl) ?>"><?= app_escape(__('retour_formules')) ?></a>
            </div>
          </form>
        </section>
        <?php else: ?>
        <section class="management-panel detail-panel has-tabs" aria-labelledby="formulas-title">
          <h2 class="detail-heading" id="formulas-title"><?= app_escape(__('formules')) ?></h2>
          <p class="muted-copy"><?= app_escape(__('formule_decrit_ce_groupe_propose_date')) ?></p>
          <form method="post" action="roadmap-settings.php">
            <input type="hidden" name="csrf_token" value="<?= app_escape(app_csrf_token()) ?>">
            <div class="log-scroll">
              <table class="log-table logistics-statuses-table">
                <thead>
                  <tr>
                    <th scope="col"><?= app_escape(__('position')) ?></th>
                    <th scope="col"><?= app_escape(__('formule')) ?></th>
                    <th scope="col"><?= app_escape(__('dates')) ?></th>
                    <th scope="col"><?= app_escape(__('tarif_par_defaut')) ?></th>
                    <th scope="col"><?= app_escape(__('supprimer')) ?></th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ([...$formulaRows, ...array_fill(0, 3, null)] as $index => $row): ?>
                  <tr<?= $row === null ? ' class="is-new-row"' : '' ?>>
                    <td>
                      <input type="hidden" name="formulas[<?= $index ?>][key]" value="<?= app_escape($row['key'] ?? '') ?>">
                      <input class="logistics-position" name="formulas[<?= $index ?>][position]" type="number" step="1" min="1" max="999" aria-label="<?= app_escape(__('position')) ?>" value="<?= $row !== null ? ($index + 1) * 10 : '' ?>" placeholder="<?= $row === null ? 'Pos.' : '' ?>">
                    </td>
                    <td><input name="formulas[<?= $index ?>][label]" maxlength="60" aria-label="<?= app_escape(__('formule')) ?>" value="<?= app_escape($row['label'] ?? '') ?>"<?= $row === null ? ' placeholder="Nouvelle formule"' : '' ?>></td>
                    <td><?= $row !== null ? ($formulaUsage[$row['key']] ?? 0) : '' ?></td>
                    <td>
                      <?php if ($row !== null): ?>
                      <?php $template = app_quote_templates()[$row['key']] ?? null; ?>
                      <?php if ($template !== null && $template['lines'] !== []): ?><?= app_escape(app_format_amount(app_quote_lines_total($template['lines']))) ?> · <?php endif; ?>
                      <a href="<?= app_escape($formulasUrl . '&tarif=' . rawurlencode($row['key'])) ?>"><?= app_escape($template !== null ? __('modifier') : __('definir_tarif')) ?></a>
                      <?php endif; ?>
                    </td>
                    <td><?php if ($row !== null): ?><label class="active-toggle"><input type="checkbox" name="formulas[<?= $index ?>][delete]" value="1"> <span class="sr-only"><?= app_escape(__('supprimer')) ?></span></label><?php endif; ?></td>
                  </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
            <p class="field-help"><?= app_escape(__('positions_10_10_position_intermediaire_25_insere_formule')) ?></p>
            <div class="form-actions"><button class="primary-button" type="submit" name="action" value="save_formulas"><?= app_escape(__('enregistrer_formules')) ?></button></div>
          </form>
        </section>
        <?php endif; ?>
        <?php else: ?>
        <form method="post" action="roadmap-settings.php" enctype="multipart/form-data" class="form-stack">
          <input type="hidden" name="csrf_token" value="<?= app_escape(app_csrf_token()) ?>">

          <section class="management-panel" aria-labelledby="roadmap-qr-title">
            <h2 class="detail-heading" id="roadmap-qr-title"><?= app_escape(__('qr_code_defaut')) ?></h2>
            <p class="muted-copy"><?= app_escape(__('affiche_dans_cadre_contacts_chaque_feuille')) ?></p>
            <div class="qr-settings-layout">
              <figure class="qr-preview">
                <?php if ($settings['qr']['image'] !== null): ?>
                <img src="<?= app_escape((string) app_upload_url($settings['qr']['image'])) ?>" alt="<?= app_escape(__('qr_code_actuel')) ?>" width="120" height="120">
                <figcaption><?= app_escape(__('image_personnalisee')) ?></figcaption>
                <?php else: ?>
                <figcaption><?= app_escape(__('aucune_image_feuille_route_naffiche_qr')) ?></figcaption>
                <?php endif; ?>
              </figure>
              <div class="form-stack">
                <label for="qr-caption"><?= app_escape(__('libelle')) ?></label>
                <input id="qr-caption" name="qr_caption" maxlength="80" value="<?= app_escape($settings['qr']['caption']) ?>">
                <label for="qr-link"><?= app_escape(__('lien_ouvert_libelle')) ?></label>
                <input id="qr-link" name="qr_link" type="url" maxlength="2000" placeholder="https://chat.whatsapp.com/…" value="<?= app_escape($settings['qr']['link']) ?>">
                <label for="qr-image"><?= app_escape(__('nouvelle_image_qr_code_png_jpeg')) ?></label>
                <input id="qr-image" name="qr_image" type="file" accept="image/png,image/jpeg,image/gif,image/webp">
                <p class="field-help"><?= app_escape(__('limage_nest_generee_partir_lien_si')) ?></p>
                <?php if ($settings['qr']['image'] !== null): ?>
                <label class="active-toggle"><input type="checkbox" name="qr_reset" value="1"> <?= app_escape(__('retirer_limage')) ?></label>
                <?php endif; ?>
              </div>
            </div>
          </section>

          <section class="management-panel" aria-labelledby="roadmap-contact-title">
            <h2 class="detail-heading" id="roadmap-contact-title"><?= app_escape(__('contact_defaut')) ?></h2>
            <p class="muted-copy"><?= app_escape(__('pre_rempli_comme_premier_contact_dans')) ?></p>
            <div class="roadmap-row roadmap-row-contacts">
              <div class="form-stack">
                <label for="default-contact-label"><?= app_escape(__('role')) ?></label>
                <input id="default-contact-label" name="default_contact[label]" maxlength="80" value="<?= app_escape($settings['default_contact']['label']) ?>">
              </div>
              <div class="form-stack">
                <label for="default-contact-details"><?= app_escape(__('coordonnees')) ?></label>
                <textarea id="default-contact-details" name="default_contact[details]" rows="<?= max(2, substr_count($settings['default_contact']['details'], "\n") + 1) ?>" placeholder="<?= app_escape(__('nom_telephone_e_mail')) ?>"><?= app_escape($settings['default_contact']['details']) ?></textarea>
              </div>
            </div>
          </section>

          <section class="management-panel" aria-labelledby="roadmap-repertoires-title">
            <h2 class="detail-heading" id="roadmap-repertoires-title"><?= app_escape(__('repertoires')) ?></h2>
            <p class="muted-copy"><?= app_escape(__('morceaux_proposes_cocher_dans_formulaire_dune')) ?> <a href="sections-settings.php"><?= app_escape(__('configuration_sections')) ?></a><?= app_escape(__('date_affiche_repertoires_sections_sortie_bagad')) ?></p>
            <?php if ($settings['repertoires'] === []): ?>
            <p class="muted-copy"><?= app_escape(__('aucune_section_na_repertoire_moment_phrase')) ?></p>
            <?php endif; ?>
            <div class="form-grid">
              <?php foreach (app_repertoire_sections() as $key => $label): ?>
              <div>
                <label for="repertoire-<?= app_escape($key) ?>"><?= app_escape($label) ?></label>
                <textarea id="repertoire-<?= app_escape($key) ?>" name="repertoires[<?= app_escape($key) ?>]" rows="8"><?= app_escape(implode("\n", $settings['repertoires'][$key])) ?></textarea>
              </div>
              <?php endforeach; ?>
            </div>
          </section>

          <div class="form-actions">
            <button class="primary-button" type="submit"><?= app_escape(__('enregistrer_reglages')) ?></button>
            <a class="secondary-button" href="settings.php"><?= app_escape(__('annuler')) ?></a>
          </div>
        </form>
        <?php endif; ?>
      </section>
<?php app_footer(); ?>
