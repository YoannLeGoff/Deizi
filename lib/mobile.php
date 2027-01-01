<?php
declare(strict_types=1);

// Phone layout (760 px and less): black header, navigation at the bottom, and the page of a date in
// a single view. Its blocks carry the class "m-only" (hidden on large screens by styles.css); what
// they replace carries "d-only" (hidden on phones). Styles: mobile.css.

const MOBILE_ICONS = [
    'agenda' => '<path d="M8 2v4M16 2v4M3 10h18"/><rect x="3" y="4" width="18" height="18" rx="2"/>',
    'menu' => '<path d="M4 6h16M4 12h16M4 18h16"/>',
    'back' => '<path d="m15 5-7 7 7 7"/>',
    'plus' => '<path d="M12 5v14M5 12h14"/>',
    'calendar-add' => '<path d="M12 21H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v6"/><path d="M8 2v4M16 2v4M3 10h18M16 22l6-6M17.5 16H22v4.5"/>',
    'phone' => '<path d="M5 3h4l2 5-2.5 1.5a11 11 0 0 0 6 6L16 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 5a2 2 0 0 1 2-2Z"/>',
    'chat' => '<path d="M21 12a8.5 8.5 0 0 1-12.6 7.4L3 21l1.6-5.2A8.5 8.5 0 1 1 21 12Z"/>',
    'chevron' => '<path d="m6 9 6 6 6-6"/>',
    // Marks of the member's own answer, on the group tab.
    'present' => '<path d="M5 12.5l4.5 4.5L19 7.5"/>',
    'absent' => '<path d="M7 7l10 10M17 7L7 17"/>',
    'undecided' => '<path d="M8.5 9a3.5 3.5 0 1 1 5.2 3c-1.1.7-1.7 1.3-1.7 2.5M12 18.4v.1"/>',
];

function app_mobile_icon(string $name, int $size = 22): string
{
    return '<svg class="m-icon" viewBox="0 0 24 24" width="' . $size . '" height="' . $size . '" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . (MOBILE_ICONS[$name] ?? MENU_ICONS[$name] ?? '') . '</svg>';
}

// Member whose page is being shown, kept by app_header() for the navigation printed by app_footer();
// null on the pages without it (logged-out pages, page of a date).
function app_mobile_nav_user(?array $set = null): ?array
{
    static $user = null;
    if ($set !== null) {
        $user = $set;
    }
    return $user;
}

// Navigation at the bottom of the screen; "Menu" opens the account menu (menu.js).
function app_mobile_nav(array $user): void
{
    $isManager = in_array($user['role'], EVENT_MANAGER_ROLES, true);
    $page = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    $tab = is_string($_GET['onglet'] ?? null) ? $_GET['onglet'] : '';
    $matrixUrl = app_matrix_tab_url();
    parse_str((string) parse_url($matrixUrl, PHP_URL_QUERY), $matrixQuery);
    $onMatrix = $page === parse_url($matrixUrl, PHP_URL_PATH) && $tab === ($matrixQuery['onglet'] ?? '');
    $links = array_filter([
        ['index.php', 'agenda', __('agenda'), in_array($page, ['index.php', 'agenda.php'], true)],
        ['reporting.php', 'planning', __('vues'), $page === 'reporting.php'],
        $isManager ? [$matrixUrl, 'grid-check', __('presences'), $onMatrix] : null,
        app_can_publish_announcements($user) ? ['announcements.php', 'megaphone', __('annonces'), $page === 'announcements.php'] : null,
        !$isManager ? ['trombinoscope.php', 'users', __('membres'), $page === 'trombinoscope.php'] : null,
    ]);
    ?>
    <nav class="m-only m-nav" aria-label="<?= app_escape(__('mobile_navigation_principale')) ?>">
      <?php foreach ($links as [$url, $icon, $label, $isCurrent]): ?>
      <a href="<?= app_escape($url) ?>"<?= $isCurrent ? ' aria-current="page"' : '' ?>><?= app_mobile_icon($icon, 21) ?><span><?= app_escape($label) ?></span></a>
      <?php endforeach; ?>
      <button type="button" data-menu-open aria-expanded="false" aria-controls="account-navigation"><?= app_mobile_icon('menu', 21) ?><span><?= app_escape(__('mobile_menu')) ?></span></button>
    </nav>
<?php
}

// Town of a date, from its free-text place: what follows the last comma, without the postcode
// ("Palais des congrès, 56300 Pontivy" gives "Pontivy"), or the whole place without a comma.
function app_event_city(array $event): string
{
    $location = is_string($event['location'] ?? null) ? trim($event['location']) : '';
    $parts = array_values(array_filter(array_map('trim', explode(',', $location)), static fn (string $part): bool => $part !== ''));
    if (count($parts) > 1 && mb_strtolower((string) end($parts)) === 'france') {
        array_pop($parts);
    }
    $city = trim((string) preg_replace('/^\d{5}\s+/', '', (string) end($parts)));
    return $city !== '' ? $city : $location;
}

// A line of the schedule of a roadmap as [time, text]; the time is "" when the line has none.
function app_schedule_step(string $line): array
{
    return preg_match('/^(\d{1,2}\s?[h:]\s?\d{0,2})\s*(?:[:\-–]\s*|\s+)(.+)$/iu', $line, $match) === 1
        ? [str_replace(' ', '', mb_strtolower($match[1])), $match[2]]
        : ['', $line];
}

// First step of the schedule that has a time, or null.
function app_first_step(array $roadmap): ?array
{
    foreach (app_text_lines($roadmap['schedule']) as $line) {
        $step = app_schedule_step($line);
        if ($step[0] !== '') {
            return $step;
        }
    }
    return null;
}

// Whether $user reads the roadmap of a date: managers and administrators beforehand, artists once
// it is confirmed, nobody when it is marked "not available".
function app_user_sees_roadmap(array $user, array $event): bool
{
    return app_roadmap_available($event)
        && (in_array($user['role'], EVENT_MANAGER_ROLES, true) || ($event['status'] ?? null) === 'confirmed');
}

// Map of the place of a date: the link of its roadmap, or a search of the place; '' without a place.
function app_event_map_url(array $event, ?array $roadmap): string
{
    if ($roadmap !== null && $roadmap['location_url'] !== '') {
        return $roadmap['location_url'];
    }
    $location = is_string($event['location'] ?? null) ? trim($event['location']) : '';
    return $location === '' ? '' : 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($location);
}

// The three answers as buttons; $hidden: hidden fields posted with the answer.
function app_mobile_answer_form(array $event, string $current, array $hidden): void
{
    ?>
        <form class="m-answers" method="post" action="attendance-action.php">
          <input type="hidden" name="csrf_token" value="<?= app_escape(app_csrf_token()) ?>">
          <input type="hidden" name="event_id" value="<?= app_escape((string) $event['id']) ?>">
          <?php foreach ($hidden as $name => $value): ?>
          <input type="hidden" name="<?= app_escape($name) ?>" value="<?= app_escape($value) ?>">
          <?php endforeach; ?>
          <?php foreach (app_attendance_responses() as $response => $label): ?>
          <button class="m-answer m-answer-<?= app_escape($response) ?><?= $current === $response ? ' is-selected' : '' ?>" type="submit" name="response" value="<?= app_escape($response) ?>" aria-pressed="<?= $current === $response ? 'true' : 'false' ?>"><?= app_escape($label) ?></button>
          <?php endforeach; ?>
        </form>
<?php
}

// Latest announcement of the home page: its title on one red line, the rest unfolded on demand.
function app_mobile_announcement(array $announcement, array $user, array $authors): void
{
    $author = $authors[$announcement['author']] ?? '';
    ?>
        <details class="m-only m-notice">
          <summary><?= app_mobile_icon('megaphone', 20) ?><span class="m-notice-title"><?= app_escape($announcement['title']) ?></span><span class="m-notice-read"><?= app_escape(__('mobile_lire')) ?></span><span class="m-notice-close"><?= app_escape(__('fermer')) ?></span></summary>
          <div class="m-notice-body">
            <?php if ($announcement['image'] !== null): ?>
            <a href="<?= app_escape(app_announcement_image_url($announcement)) ?>" target="_blank" rel="noopener"><img src="<?= app_escape(app_announcement_image_url($announcement)) ?>" alt="" loading="lazy"></a>
            <?php endif; ?>
            <?php if ($announcement['body'] !== ''): ?>
            <p><?= implode('<br>', array_map('app_linkify', app_text_lines($announcement['body']))) ?></p>
            <?php endif; ?>
            <?php if ($author !== ''): ?><p class="m-notice-author"><?= app_escape($author) ?></p><?php endif; ?>
            <div class="m-notice-actions">
              <?php if ($announcement['link_url'] !== ''): ?>
              <a href="<?= app_escape($announcement['link_url']) ?>" target="_blank" rel="noopener noreferrer"><?= app_escape($announcement['link_label'] !== '' ? $announcement['link_label'] : __('ouvrir_lien')) ?></a>
              <?php endif; ?>
              <?php if (app_can_edit_announcement($user, $announcement)): ?>
              <a href="announcements.php?modifier=<?= rawurlencode($announcement['id']) ?>"><?= app_escape(__('modifier')) ?></a>
              <?php endif; ?>
              <form method="post" action="announcement-action.php">
                <input type="hidden" name="csrf_token" value="<?= app_escape(app_csrf_token()) ?>">
                <input type="hidden" name="action" value="dismiss">
                <input type="hidden" name="id" value="<?= app_escape($announcement['id']) ?>">
                <button type="submit"><?= app_escape(__('masquer')) ?></button>
              </form>
            </div>
          </div>
        </details>
<?php
}

// Top of the page of a date: day, title and town, then the tabs. $view: 'main' (roadmap or
// information), 'group', or '' on the other tabs, whose links are in $tabs ([label HTML, url, is
// current]). $response: the member's answer, '' when they are not asked.
function app_mobile_date_top(array $event, bool $hasRoadmap, string $view, array $tabs, string $mainUrl, string $groupUrl, string $response): void
{
    $date = app_parse_date($event['date']);
    $endDate = app_parse_date($event['end_date'] ?? null);
    $endDate = $endDate !== null && $endDate > $date ? $endDate : null;
    $city = app_event_city($event);
    $answered = isset(ATTENDANCE_RESPONSES[$response]);
    ?>
      <div class="m-only m-date-top">
        <div class="m-tile m-tile-sun" aria-hidden="true">
          <span><?= app_escape(app_ucfirst(app_weekday_short((int) $date->format('N')))) ?></span>
          <strong><?= $date->format('d') ?></strong>
          <span><?= app_escape(app_month_short((int) $date->format('n'))) ?></span>
          <?php if ($endDate !== null): ?><span>→ <?= $endDate->format('d/m') ?></span><?php endif; ?>
        </div>
        <div class="m-date-title<?= mb_strlen($event['title']) > 60 ? ' is-long' : '' ?>">
          <h1><?= app_escape($event['title']) ?></h1>
          <p class="sr-only"><?= app_escape(app_long_date($date)) ?></p>
          <?php if ($city !== ''): ?><p class="m-city"><?= app_mobile_icon('pin', 17) ?><?= app_escape($city) ?></p><?php endif; ?>
        </div>
      </div>
      <nav class="m-only m-tabs" aria-label="<?= app_escape(__('sections_page')) ?>">
        <div class="m-tabs-scroll">
          <a href="<?= app_escape($mainUrl) ?>"<?= $view === 'main' ? ' aria-current="page"' : '' ?>><?= app_escape($hasRoadmap ? __('feuille_route') : __('mobile_information')) ?></a>
          <?php foreach ($tabs as [$label, $url, $isCurrent]): ?>
          <a href="<?= app_escape($url) ?>"<?= $isCurrent ? ' aria-current="page"' : '' ?>><?= $label ?></a>
          <?php endforeach; ?>
        </div>
        <a class="m-group-tab" href="<?= app_escape($groupUrl) ?>"<?= $view === 'group' ? ' aria-current="page"' : '' ?> aria-label="<?= app_escape(__('mobile_groupe') . ($answered ? ', ' . mb_strtolower(__('ma_reponse')) . ' : ' . app_attendance_responses()[$response] : '')) ?>"><?= app_mobile_icon('users', 23) ?><?php if ($answered): ?><span class="m-mark m-answer-<?= app_escape($response) ?> is-selected"><?= app_mobile_icon($response, 12) ?></span><?php endif; ?></a>
      </nav>
<?php
}

// "Feuille de route" (or "Information") view of a date: first meeting, quick actions, facts,
// comment, then the schedule and the folded parts of the roadmap. $roadmap: null when the member
// has no roadmap to read.
function app_mobile_date_main(array $event, array $user, ?array $roadmap, bool $canEdit, ?array $changeNotice, string $adminNoteHtml): void
{
    $isEmpty = $roadmap === null || app_roadmap_is_empty($roadmap);
    $first = $isEmpty ? null : app_first_step($roadmap);
    $mapUrl = app_event_map_url($event, $roadmap);
    $contacts = $isEmpty ? [] : $roadmap['contacts'];
    $hasPhone = str_contains(implode('', array_map(static fn (array $contact): string => app_linkify($contact['details']), $contacts)), 'href="tel:');
    $qr = $isEmpty ? null : app_roadmap_qr($roadmap, app_settings());
    $comment = app_event_comment($event);
    $location = is_string($event['location'] ?? null) ? trim($event['location']) : '';
    $endDate = app_parse_date($event['end_date'] ?? null);
    $status = is_string($event['status'] ?? null) && isset(EVENT_STATUSES[$event['status']]) ? $event['status'] : 'pending';
    $time = ($event['all_day'] ?? false) === true ? __('journee_entiere') : app_event_time_range($event);
    $chosen = static fn (array $options, array $values): string => implode(', ', array_intersect_key(app_translated($options), array_flip($values)));
    $url = app_clean_url($event['url'] ?? '');
    // [label, HTML]; empty ones are left out, apart from the time and the place.
    $facts = array_filter([
        $endDate !== null && $endDate > app_parse_date($event['date']) ? [__('date'), app_escape(app_long_date(app_parse_date($event['date'])) . ' → ' . app_long_date($endDate))] : null,
        [__('horaire'), app_escape($time !== '' ? $time : __('non_precise'))],
        [__('lieu'), app_escape($location !== '' ? $location : __('non_precise')) . (!$isEmpty && $roadmap['location_note'] !== '' ? '<br>' . app_escape($roadmap['location_note']) : '')],
        !$isEmpty && $roadmap['transport'] !== [] ? [__('transport'), app_escape($chosen(ROADMAP_TRANSPORT, $roadmap['transport']))] : null,
        !$isEmpty && $roadmap['meals'] !== '' ? [__('repas'), nl2br(app_linkify($roadmap['meals']), false)] : null,
        !$isEmpty && $roadmap['outfit'] !== [] ? [__('tenue'), app_escape($chosen(ROADMAP_OUTFITS, $roadmap['outfit']))] : null,
        [__('statut'), app_escape(app_statuses()[$status])],
        app_can_manage_logistics($user) ? [__('formule'), app_escape(($formula = app_event_logistics(app_logistics_read(), $event['id'])['formula']) !== null ? app_logistics_formulas()[$formula] : __('sans_formule'))] : null,
        $url !== '' ? [__('lien'), '<a href="' . app_escape($url) . '" target="_blank" rel="noopener noreferrer">' . app_escape(__('savoir_plus')) . '</a>'] : null,
    ]);
    ?>
      <div class="m-only m-date">
        <?php if ($changeNotice !== null): ?>
        <p class="m-changed"><?= app_escape($changeNotice['type'] === 'new' ? __('nouvelle_date_depuis_votre_derniere_visite_phrase') : __('modifie_depuis_votre_derniere_consultation_fields_phrase', ['fields' => implode(', ', array_map('app_label', $changeNotice['fields']))])) ?></p>
        <?php endif; ?>
        <?php if ($first !== null): ?>
        <section class="m-first">
          <h2><?= app_escape(__('mobile_premier_rdv')) ?></h2>
          <p><strong><?= app_escape($first[0]) ?></strong><span><?= app_linkify($first[1]) ?></span></p>
        </section>
        <?php endif; ?>
        <?php if ($mapUrl !== '' || $contacts !== [] || ($qr !== null && $qr['link'] !== '')): ?>
        <div class="m-actions">
          <?php if ($mapUrl !== ''): ?><a href="<?= app_escape($mapUrl) ?>" target="_blank" rel="noopener noreferrer"><?= app_mobile_icon('pin', 19) ?><?= app_escape(__('mobile_itineraire')) ?></a><?php endif; ?>
          <?php if ($contacts !== []): ?><button type="button" data-m-toggle="m-contacts" aria-expanded="false" aria-controls="m-contacts"><?= app_mobile_icon('phone', 19) ?><?= app_escape($hasPhone ? __('mobile_appeler') : __('contacts')) ?></button><?php endif; ?>
          <?php if ($qr !== null && $qr['link'] !== ''): ?><a href="<?= app_escape($qr['link']) ?>" target="_blank" rel="noopener noreferrer"><?= app_mobile_icon('chat', 19) ?><span><?= preg_match('#^https?://([a-z0-9-]+\.)*(whatsapp\.com|wa\.me)/#i', $qr['link']) === 1 ? 'WhatsApp' : app_escape($qr['caption'] !== '' ? $qr['caption'] : __('lien')) ?></span></a><?php endif; ?>
        </div>
        <?php endif; ?>
        <?php if ($contacts !== []): ?>
        <section class="m-contacts" id="m-contacts" aria-label="<?= app_escape(__('contacts')) ?>" hidden>
          <?php foreach ($contacts as $contact): ?>
          <?php if ($contact['label'] !== ''): ?><h3><?= app_escape($contact['label']) ?></h3><?php endif; ?>
          <?php foreach (app_text_lines($contact['details']) as $line): ?>
          <p><?= app_linkify($line) ?></p>
          <?php endforeach; ?>
          <?php endforeach; ?>
        </section>
        <?php endif; ?>
        <div class="m-date-body">
          <?php if ($roadmap !== null && $isEmpty): ?>
          <section class="m-waiting">
            <h2><?= app_escape(__('mobile_feuille_route_vide')) ?></h2>
            <p><?= app_escape(__('mobile_feuille_route_attente')) ?></p>
            <?php if ($canEdit): ?><a class="m-main-button" href="manage-events.php?edit=<?= rawurlencode($event['id']) ?>#roadmap"><?= app_escape(__('mobile_feuille_route_remplir')) ?></a><?php endif; ?>
          </section>
          <?php endif; ?>
          <dl class="m-facts">
            <?php foreach ($facts as [$label, $html]): ?>
            <dt><?= app_escape($label) ?></dt>
            <dd><?= $html ?></dd>
            <?php endforeach; ?>
          </dl>
          <?php if ($comment !== ''): ?>
          <?php $isLong = mb_strlen($comment) > 220; ?>
          <section class="m-comment">
            <h2><?= app_escape(__('commentaire')) ?></h2>
            <p id="m-comment"<?= $isLong ? ' class="is-folded"' : '' ?>><?= nl2br(app_linkify($comment), false) ?></p>
            <?php if ($isLong): ?><button type="button" data-m-unfold="m-comment"><?= app_escape(__('mobile_lire_suite')) ?></button><?php endif; ?>
          </section>
          <?php endif; ?>
          <?= $adminNoteHtml ?>
          <?php if (!$isEmpty): ?>
          <?php $schedule = app_text_lines($roadmap['schedule']); ?>
          <?php if ($schedule !== []): ?>
          <section class="m-schedule">
            <h2><?= app_escape(__('mobile_deroule')) ?></h2>
            <ol>
              <?php foreach ($schedule as $line): ?>
              <?php [$stepTime, $stepText] = app_schedule_step($line); ?>
              <li><?php if ($stepTime !== ''): ?><strong><?= app_escape($stepTime) ?></strong><?php endif; ?><span><?= app_linkify($stepText) ?></span></li>
              <?php endforeach; ?>
            </ol>
          </section>
          <?php endif; ?>
          <?php foreach ([[__('note'), $roadmap['notes']], [__('note_penn'), $roadmap['penn_notes']]] as [$label, $text]): ?>
          <?php if (trim($text) !== ''): ?>
          <section class="m-note">
            <h2><?= app_escape($label) ?></h2>
            <p><?= implode('<br>', array_map('app_linkify', app_text_lines($text))) ?></p>
          </section>
          <?php endif; ?>
          <?php endforeach; ?>
          <?php
              $leaves = app_event_leaves($event);
              $repertoires = array_filter(app_event_repertoire_sections($leaves), static fn (string $id): bool => ($roadmap['repertoire'][$id] ?? []) !== [], ARRAY_FILTER_USE_KEY);
          ?>
          <?php if ($repertoires !== []): ?>
          <details class="m-fold">
            <summary><span><?= app_escape(__('repertoire')) ?></span><small><?= array_sum(array_map(static fn (string $id): int => count($roadmap['repertoire'][$id]), array_keys($repertoires))) ?></small><?= app_mobile_icon('chevron', 18) ?></summary>
            <?php foreach ($repertoires as $id => $label): ?>
            <h3><?= app_escape($label) ?></h3>
            <ul><?php foreach ($roadmap['repertoire'][$id] as $piece): ?><li><?= app_escape($piece) ?></li><?php endforeach; ?></ul>
            <?php endforeach; ?>
          </details>
          <?php endif; ?>
          <?php if ($roadmap['documents'] !== []): ?>
          <details class="m-fold">
            <summary><span><?= app_escape(__('documents')) ?></span><small><?= count($roadmap['documents']) ?></small><?= app_mobile_icon('chevron', 18) ?></summary>
            <?php foreach ($roadmap['documents'] as $document): ?>
            <a class="m-document" href="<?= app_escape(app_roadmap_document_url($event, $document)) ?>" target="_blank" rel="noopener"><span><?= app_escape($document['label']) ?></span><small><?= $document['file'] !== null ? app_escape(strtoupper(pathinfo($document['file'], PATHINFO_EXTENSION))) : app_escape((string) parse_url($document['url'], PHP_URL_HOST)) ?></small></a>
            <?php endforeach; ?>
          </details>
          <?php endif; ?>
          <?php endif; ?>
          <?php if ($roadmap !== null) { app_mobile_share($event, $user); } ?>
          <?php $updatedAt = $isEmpty ? null : app_change_time($event['roadmap_updated_at'] ?? null); ?>
          <?php if ($updatedAt !== null): ?>
          <?php $updated = (new DateTimeImmutable('@' . $updatedAt))->setTimezone(new DateTimeZone('Europe/Paris')); ?>
          <p class="m-updated"><?= __('informations_mises_jour_date', ['date' => app_escape(__('date_time', ['date' => app_long_date($updated, true, true, false), 'time' => app_time($updated)]))]) ?></p>
          <?php endif; ?>
        </div>
      </div>
<?php
}

// Public link of the roadmap, folded: to copy it, and for managers to create, renew or turn it off.
function app_mobile_share(array $event, array $user): void
{
    $token = app_roadmap_share_token($event);
    $isManager = in_array($user['role'], EVENT_MANAGER_ROLES, true);
    if ($token === null && !$isManager) {
        return;
    }
    $form = static function (string $action, string $label, string $confirm = '') use ($event): void {
        ?>
            <form method="post" action="roadmap-share-action.php"<?= $confirm !== '' ? ' onsubmit="return confirm(' . app_escape(json_encode($confirm, JSON_UNESCAPED_UNICODE)) . ');"' : '' ?>>
              <input type="hidden" name="csrf_token" value="<?= app_escape(app_csrf_token()) ?>">
              <input type="hidden" name="event_id" value="<?= app_escape($event['id']) ?>">
              <input type="hidden" name="action" value="<?= $action ?>">
              <button class="m-button<?= $action === 'revoke' ? ' is-red' : '' ?>" type="submit"><?= app_escape($label) ?></button>
            </form>
<?php
    };
    ?>
          <details class="m-fold">
            <summary><span><?= app_escape(__('lien_public')) ?></span><?= app_mobile_icon('chevron', 18) ?></summary>
            <p><?= app_escape($token !== null ? __('toute_personne_ce_lien_peut_consulter') : __('aucun_lien_public_linstant_phrase')) ?></p>
            <?php if ($token !== null): ?>
            <label class="sr-only" for="m-share-url"><?= app_escape(__('lien_public_feuille_route')) ?></label>
            <input class="m-share-url" id="m-share-url" type="url" readonly value="<?= app_escape(app_roadmap_share_url($token)) ?>">
            <?php endif; ?>
            <div class="m-buttons">
              <?php if ($token !== null): ?><button class="m-button" type="button" data-copy="m-share-url"><?= app_escape(__('copier_lien')) ?></button><?php endif; ?>
              <?php if ($isManager && $token === null) { $form('create', __('creer_lien_public')); } ?>
              <?php if ($isManager && $token !== null) { $form('renew', __('renouveler_lien'), __('creer_nouveau_lien_lancien_cessera_fonctionner')); } ?>
              <?php if ($isManager && $token !== null) { $form('revoke', __('desactiver_lien'), __('desactiver_lien_public_cessera_fonctionner')); } ?>
            </div>
          </details>
<?php
}

// Group view of a date: the member's own answer (once given), its sections, the answers of each
// sub-section and, for managers, the results of the polls. $responses: names by sub-section and
// answer; $totals: members by answer, each counted once.
function app_mobile_date_group(array $event, array $user, array $responses, array $totals, string $response, bool $locked, array $polls, int $concerned): void
{
    $sectionLabels = app_section_labels();
    $answers = app_attendance_responses() + [ATTENDANCE_NO_RESPONSE => app_no_response_label()];
    $me = app_user_display_name($user);
    $mySections = app_expand_sections(app_user_sections($user));
    ?>
      <div class="m-only m-date m-group">
        <?php if (isset(ATTENDANCE_RESPONSES[$response])): ?>
        <section class="m-mine" aria-label="<?= app_escape(__('ma_reponse')) ?>">
          <div class="m-mine-line">
            <h2><?= app_escape(__('ma_reponse')) ?></h2>
            <span class="m-pill m-answer-<?= app_escape($response) ?> is-selected"><?= app_escape($answers[$response]) ?></span>
            <?php if (!$locked): ?><button type="button" data-m-toggle="m-my-answer" aria-expanded="false" aria-controls="m-my-answer"><?= app_escape(__('mobile_changer')) ?></button><?php endif; ?>
          </div>
          <?php if (!$locked): ?>
          <div id="m-my-answer" hidden><?php app_mobile_answer_form($event, $response, ['return_page' => 'event', 'return_tab' => 'groupe', 'section' => '']); ?></div>
          <?php endif; ?>
        </section>
        <?php endif; ?>
        <section>
          <h2><?= app_escape(__('sections_concernees')) ?></h2>
          <div class="m-tags">
            <?php foreach (app_section_display_items(array_keys($responses)) as $section): ?>
            <span><?= app_escape($sectionLabels[$section]) ?></span>
            <?php endforeach; ?>
            <?php if (app_event_is_reserved($event)): ?><span class="is-reserved"><?= app_escape(__('reservee')) ?></span><?php endif; ?>
          </div>
        </section>
        <section>
          <h2><?= app_escape(__('presences')) ?></h2>
          <div class="m-count m-count-head" aria-hidden="true">
            <span><?= app_escape(__('sous_section')) ?></span>
            <?php foreach ($answers as $label): ?><span><?= app_escape($label) ?></span><?php endforeach; ?>
            <span></span>
          </div>
          <?php foreach ($responses as $leaf => $names): ?>
          <details class="m-count-row">
            <summary class="m-count">
              <strong><?= app_escape($sectionLabels[$leaf]) ?></strong>
              <?php foreach ($answers as $key => $label): ?><span><span class="sr-only"><?= app_escape($label) ?> : </span><?= count($names[$key]) ?></span><?php endforeach; ?>
              <?= app_mobile_icon('chevron', 14) ?>
            </summary>
            <?php foreach ($answers as $key => $label): ?>
            <?php if ($names[$key] !== []): ?>
            <?php $own = $key === $response && in_array($leaf, $mySections, true) ? array_search($me, $names[$key], true) : false; ?>
            <p><strong><?= app_escape($label) ?> :</strong> <?= app_escape(implode(', ', array_map(static fn (int $index, string $name): string => $index === $own ? __('mobile_vous', ['name' => $name]) : $name, array_keys($names[$key]), $names[$key]))) ?></p>
            <?php endif; ?>
            <?php endforeach; ?>
          </details>
          <?php endforeach; ?>
          <?php if (count($responses) > 1): ?>
          <div class="m-count m-count-total">
            <strong><?= app_escape(__('total')) ?></strong>
            <?php foreach ($answers as $key => $label): ?><span><span class="sr-only"><?= app_escape($label) ?> : </span><?= count($totals[$key]) ?></span><?php endforeach; ?>
            <span></span>
          </div>
          <?php endif; ?>
        </section>
        <?php if (in_array($user['role'], EVENT_MANAGER_ROLES, true) && $polls !== []): ?>
        <section>
          <h2><?= app_escape(__('mobile_reponses_sondages')) ?></h2>
          <?php foreach ($polls as $poll): ?>
          <div class="m-poll">
            <a href="event.php?id=<?= rawurlencode($event['id']) ?>&amp;tab=sondage-<?= rawurlencode($poll['id']) ?>"><strong><?= app_escape($poll['question']) ?></strong><small><?= count($poll['responses']) ?> / <?= $concerned ?></small></a>
            <?php $counts = array_count_values(array_map('strval', $poll['responses'])); ?>
            <dl>
              <?php foreach ($poll['options'] as $optionId => $label): ?>
              <dt><?= app_escape($label) ?></dt><dd><?= $counts[(string) $optionId] ?? 0 ?></dd>
              <?php endforeach; ?>
            </dl>
          </div>
          <?php endforeach; ?>
        </section>
        <?php endif; ?>
      </div>
<?php
}
