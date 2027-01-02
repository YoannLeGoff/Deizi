<?php
declare(strict_types=1);

// Printable summary of a declaration (?id=): trips, amounts, waiver and room for a signature. Open
// as soon as it is submitted, since the signed copy comes before the acceptance. For the member and
// the controllers; anyone else gets a 404, which does not tell that the declaration exists.
require __DIR__ . '/lib/bootstrap.php';
$user = app_require_login();
$data = app_mileage_read();
$declaration = is_string($_GET['id'] ?? null) ? $data['declarations'][$_GET['id']] ?? null : null;
if ($declaration === null || app_impersonator() !== null || !app_mileage_can_print($user, $declaration)) {
    http_response_code(404);
    exit(__('demande_invalide_phrase'));
}
$isOwn = $declaration['user_id'] === (string) $user['id'];
$year = $declaration['year'];
$isArchived = app_mileage_is_archived($declaration, new DateTimeImmutable('today', new DateTimeZone('Europe/Paris')));
if ($isArchived && !$isOwn) {
    app_attendance_log_append([app_mileage_log_entry('archive', $year, $declaration['snapshot']['member'], $user)]);
}
$snapshot = $declaration['snapshot'];
$member = $snapshot['member'];
$scale = $snapshot['scale'];
$waiver = $declaration['waiver'] ?? [];
$review = $declaration['review'] ?? [];
$accepted = $declaration['status'] === 'accepted';
$formatTime = static fn (mixed $time): string => is_string($time) && ($moment = date_create_immutable($time)) !== false ? $moment->setTimezone(new DateTimeZone('Europe/Paris'))->format('d/m/Y H:i') : '';

app_header(__('mileage_recapitulatif'), $user);
?>
      <section class="management-section">
        <div class="eyebrow-row">
          <p class="eyebrow"><span class="eyebrow-line"></span> <?= app_escape(mb_strtoupper(__('mileage_frais'))) ?></p>
          <?php app_page_links([[__('mileage_retour_declaration'), $isOwn ? 'mileage.php?annee=' . $year : 'mileage-admin.php?onglet=' . ($isArchived ? 'archives' : 'declarations') . '&annee=' . $year . '&id=' . rawurlencode($declaration['id'])]]); ?>
        </div>
        <div class="section-heading">
          <div>
            <h1><?= app_escape(__('mileage_recapitulatif')) ?><span class="heading-dot">.</span></h1>
          </div>
          <div class="page-actions">
            <button class="primary-button compact-button" type="button" data-print><?= app_escape(__('imprimer_enregistrer_pdf')) ?></button>
          </div>
        </div>
        <?php
            // A document of the association: in the language of the site, whoever prints it.
            $readerLocale = app_locale();
            app_locale(app_site_language());
        ?>
        <article class="management-panel mileage-document" lang="<?= app_escape(app_locale()) ?>">
          <p class="mileage-document-issuer"><strong><?= app_escape($data['settings']['data_controller']) ?></strong><?php if ($snapshot['headquarters']['label'] !== ''): ?><br><?= app_escape($snapshot['headquarters']['label']) ?><?php endif; ?></p>
          <h2><?= app_escape(__('mileage_document_titre', ['year' => $year])) ?></h2>
          <p class="mileage-document-notice"><?= app_escape(__('mileage_pas_recu')) ?></p>
          <dl class="mileage-document-facts">
            <dt><?= app_escape(__('mileage_benevole')) ?></dt>
            <dd><?= app_escape(app_mileage_full_name($member)) ?><?php if ($member['city'] !== null): ?>, <?= app_escape($member['city']['postcode'] . ' ' . $member['city']['name']) ?><?php endif; ?></dd>
            <dt><?= app_escape(count($snapshot['vehicles']) > 1 ? __('mileage_vehicules') : __('mileage_vehicule')) ?></dt>
            <dd><?= implode('<br>', array_map(static fn (array $vehicle): string => app_escape(app_mileage_vehicle_text($vehicle)), array_values($snapshot['vehicles']))) ?></dd>
            <dt><?= app_escape(__('mileage_source')) ?></dt>
            <dd><?= app_escape($scale['source'] . ' (' . (app_parse_date($scale['published_on'])?->format('d/m/Y') ?? '') . ')') ?><?php if ($scale['provisional']): ?> — <?= app_escape(__('mileage_provisoire')) ?><?php endif; ?></dd>
            <dt><?= app_escape(__('statut')) ?></dt>
            <dd><?= app_escape($accepted ? __('mileage_acceptee_par', ['name' => (string) ($review['by'] ?? ''), 'time' => $formatTime($review['at'] ?? null)]) : __('mileage_document_non_acceptee')) ?></dd>
          </dl>
          <?php app_render_mileage_snapshot($declaration, null, static function () use ($waiver, $member): void { ?>
          <ul class="mileage-document-attestations">
            <?php foreach (MILEAGE_ATTESTATIONS as $attestation): ?>
            <?php if (in_array($attestation, $waiver['attestations'] ?? [], true)): ?><li><?= app_escape(app_mileage_attestation_text($attestation)) ?></li><?php endif; ?>
            <?php endforeach; ?>
          </ul>
          <div class="mileage-signature">
            <p><?= app_escape(__('mileage_date_signature')) ?></p>
            <p><?= app_escape(__('mileage_signature_de', ['name' => (string) ($waiver['name'] ?? app_mileage_full_name($member))])) ?></p>
          </div>
          <?php }); ?>
        </article>
        <?php app_locale($readerLocale); ?>
      </section>
<?php app_footer(); ?>
