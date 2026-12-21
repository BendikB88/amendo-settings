<?php
/**
 * «Om oss» i Amendo-admin (1.4.48), fanen 📖 Om oss.
 *
 * Fronten på garcon.no (garcon-b2b src/app/om-oss/page.tsx) leser `fields`
 * fra GET /amendo-settings/v1/side/om-oss, med AKKURAT disse navnene (oppgitt
 * 24.11.2026):
 *
 *     hero_tittel, hero_undertekst, hero_bilde (URL)
 *     historie_etikett, historie_tittel, historie_tekst (HTML), historie_bilde (URL),
 *     historie_stat_tall, historie_stat_tekst
 *     verdier_etikett, verdier_tittel, verdier_kort[] { ikon (emoji), tittel, tekst }
 *     team_etikett, team_tittel, team_medlemmer[] { navn, rolle, bilde (URL) }
 *     cta_tittel, cta_tekst, cta_knapp_tekst, cta_knapp_lenke
 *
 * ⚠ Bilder er alltid ferdige URL-er, aldri en vedlegg-ID eller et ACF-objekt —
 * også når verdien kommer fra ACF (array → url, ID → wp_get_attachment_url).
 *
 * ⚠ AMENDO FØRST, FELT FOR FELT. ACF Pro er installert på garcon.no, men
 * brukes ikke til dette — og pluginens egen ACF-gruppe for «om-oss»
 * (acf-fields.php) har `hero_tittel` med standardverdien «Vår historie», som
 * ligger lagret på siden så snart noen har lagret den i WP. Derfor: et
 * Amendo-felt med innhold vinner; et tomt Amendo-felt er ikke med, og da
 * svarer ruten med ACF-verdien (eller ingenting) som før. Lister (kort, team)
 * er ett felt: en ikke-tom Amendo-liste erstatter hele lista.
 *
 * «Hent tekst fra WP-siden Om oss» fyller skjemaet (lagrer IKKE) fra innholdet
 * på siden /side/om-oss leser (amendo_finn_side('om-oss'), aldri en fast ID):
 * tittel → hero_tittel, utdrag → hero_undertekst, fremhevet bilde →
 * hero_bilde, innholdet → historie_tekst og første bilde i innholdet →
 * historie_bilde. Ikke ACF. Bare feltene siden har noe i, fylles; de andre
 * står som lagret. Forslaget ligger i 10 minutter per bruker; Lagre lagrer det.
 *
 * Lagres som én option (`amendo_om_oss`, JSON) med markør og flagg — se
 * includes/lagring.php.
 */

if (!defined('ABSPATH')) exit;

const AMENDO_OM_OSS_TEKST = ['hero_tittel', 'hero_undertekst', 'historie_etikett', 'historie_tittel', 'historie_stat_tall', 'historie_stat_tekst',
    'verdier_etikett', 'verdier_tittel', 'team_etikett', 'team_tittel', 'cta_tittel', 'cta_tekst', 'cta_knapp_tekst'];
const AMENDO_OM_OSS_BILDER = ['hero_bilde', 'historie_bilde'];
const AMENDO_OM_OSS_MAKS_KORT = 12;
const AMENDO_OM_OSS_MAKS_TEAM = 30;

add_filter('amendo_lagring_deler', function($deler) { return $deler + ['om_oss' => 'amendo_om_oss']; });
add_filter('amendo_lagring_navn', function($navn) { return $navn + ['om_oss' => 'Om oss']; });

/** Bilde-URL: bare http(s), ellers ''. */
function amendo_om_oss_url($v) {
    $v = is_scalar($v) ? trim((string) $v) : '';
    if ($v === '' || !preg_match('~^https?://~i', $v)) return '';
    return esc_url_raw($v, ['http', 'https']);
}

/** Alle feltene, renset. Tomme felter er '' / []. */
function amendo_om_oss_rens($inn) {
    $inn = is_array($inn) ? $inn : [];
    $ut = [];
    foreach (AMENDO_OM_OSS_TEKST as $k) $ut[$k] = sanitize_text_field((string) (is_scalar($inn[$k] ?? null) ? $inn[$k] : ''));
    foreach (AMENDO_OM_OSS_BILDER as $k) $ut[$k] = amendo_om_oss_url($inn[$k] ?? '');
    $ut['historie_tekst'] = wp_kses_post((string) (is_scalar($inn['historie_tekst'] ?? null) ? $inn['historie_tekst'] : ''));
    $ut['cta_knapp_lenke'] = function_exists('amendo_saniter_lenke') ? (string) amendo_saniter_lenke($inn['cta_knapp_lenke'] ?? '') : '';
    $rad = function($r, array $tekst) {
        $r = is_array($r) ? $r : [];
        $o = [];
        foreach ($tekst as $k) $o[$k] = $k === 'tekst' ? sanitize_textarea_field((string) (is_scalar($r[$k] ?? null) ? $r[$k] : '')) : sanitize_text_field((string) (is_scalar($r[$k] ?? null) ? $r[$k] : ''));
        if (in_array('navn', $tekst, true)) $o['bilde'] = amendo_om_oss_url($r['bilde'] ?? '');
        return $o;
    };
    $ut['verdier_kort'] = [];
    foreach (array_values(is_array($inn['verdier_kort'] ?? null) ? $inn['verdier_kort'] : []) as $r) {
        $o = $rad($r, ['ikon', 'tittel', 'tekst']);
        if ($o['tittel'] === '' && $o['tekst'] === '') continue;
        if (count($ut['verdier_kort']) < AMENDO_OM_OSS_MAKS_KORT) $ut['verdier_kort'][] = $o;
    }
    $ut['team_medlemmer'] = [];
    foreach (array_values(is_array($inn['team_medlemmer'] ?? null) ? $inn['team_medlemmer'] : []) as $r) {
        $o = $rad($r, ['navn', 'rolle']);
        if ($o['navn'] === '') continue;
        if (count($ut['team_medlemmer']) < AMENDO_OM_OSS_MAKS_TEAM) $ut['team_medlemmer'][] = $o;
    }
    return $ut;
}

function amendo_om_oss_hent() {
    $raa = json_decode((string) get_option('amendo_om_oss', ''), true);
    return amendo_om_oss_rens(is_array($raa) ? $raa : []);
}

function amendo_om_oss_tom($v) {
    return $v === null || $v === '' || $v === false || $v === [] ;
}

/** En ACF-bildeverdi (URL, array eller vedlegg-ID) som URL. */
function amendo_om_oss_bilde_url($v) {
    if (is_array($v)) $v = $v['url'] ?? '';
    elseif (is_numeric($v) && (int) $v > 0) $v = (string) wp_get_attachment_url((int) $v);
    return is_string($v) ? $v : '';
}

/**
 * `fields` til /side/om-oss: Amendo-feltene med innhold, ellers ACF som før.
 * Bildene (også fra ACF) er URL-er.
 */
function amendo_om_oss_felter(array $acf) {
    $ut = $acf;
    foreach (amendo_om_oss_hent() as $k => $v) {
        if (!amendo_om_oss_tom($v)) $ut[$k] = $v;
    }
    foreach (AMENDO_OM_OSS_BILDER as $k) if (array_key_exists($k, $ut)) $ut[$k] = amendo_om_oss_bilde_url($ut[$k]);
    if (isset($ut['team_medlemmer']) && is_array($ut['team_medlemmer'])) {
        $ut['team_medlemmer'] = array_map(function($m) {
            if (is_array($m) && array_key_exists('bilde', $m)) $m['bilde'] = amendo_om_oss_bilde_url($m['bilde']);
            return $m;
        }, $ut['team_medlemmer']);
    }
    return $ut;
}

// ── «Hent tekst fra WP-siden Om oss» ────────────────────────────────────────

/** Forslaget fra siden, eller null når siden ikke finnes. Endrer ingenting. */
function amendo_om_oss_fra_side() {
    $side = amendo_finn_side('om-oss');
    if (!$side) return null;
    $f = [];
    $innhold = trim((string) $side->post_content);
    if (function_exists('do_blocks')) $innhold = do_blocks($innhold);
    $innhold = trim(wpautop(strip_shortcodes($innhold)));
    if (!isset($f['hero_tittel'])) $f['hero_tittel'] = (string) $side->post_title;
    if (!isset($f['hero_undertekst']) && trim((string) $side->post_excerpt) !== '') $f['hero_undertekst'] = (string) $side->post_excerpt;
    if (!isset($f['hero_bilde']) && has_post_thumbnail($side)) $f['hero_bilde'] = (string) get_the_post_thumbnail_url($side, 'full');
    if (!isset($f['historie_tekst']) && $innhold !== '') $f['historie_tekst'] = $innhold;
    if (!isset($f['historie_bilde']) && preg_match('~<img[^>]+src=["\']([^"\']+)["\']~i', $innhold, $m)) $f['historie_bilde'] = html_entity_decode($m[1]);
    // Bare feltene siden har noe i, fylles; resten står som lagret.
    $fra_side = amendo_om_oss_rens($f);
    $ut = amendo_om_oss_hent();
    $fylt = [];
    foreach ($fra_side as $k => $v) if (!amendo_om_oss_tom($v)) { $ut[$k] = $v; $fylt[] = $k; }
    return ['id' => (int) $side->ID, 'felter' => $ut, 'fylt' => $fylt];
}

function amendo_om_oss_forslag_nokkel() {
    return 'amendo_om_oss_forslag_' . get_current_user_id();
}

add_action('admin_post_amendo_om_oss_hent', function() {
    if (!current_user_can(amendo_settings_kapabilitet())) wp_die('Ingen tilgang', 403);
    check_admin_referer('amendo_om_oss_hent');
    $f = amendo_om_oss_fra_side();
    if ($f) set_transient(amendo_om_oss_forslag_nokkel(), $f, 10 * MINUTE_IN_SECONDS);
    wp_redirect(admin_url('admin.php?page=amendo-settings&om_oss=' . ($f ? 'hentet' : 'ingen_side') . '#om-oss'));
    exit;
});

add_action('amendo_admin_etter_skjema', function() {
    ?>
    <form id="amendo-om-oss-hent" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('amendo_om_oss_hent'); ?>
        <input type="hidden" name="action" value="amendo_om_oss_hent">
    </form>
    <?php
});

// ── Lagring ─────────────────────────────────────────────────────────────────

add_action('amendo_lagre_innstillinger', function(array $post) {
    $inn = $post['om_oss'] ?? null;
    if (!is_array($inn) || empty($inn['finnes']) || !amendo_lagring_skal_lagre($post, 'om_oss')) return;
    update_option('amendo_om_oss', wp_json_encode(amendo_om_oss_rens($inn), JSON_UNESCAPED_UNICODE));
    delete_transient(amendo_om_oss_forslag_nokkel());
});

// ── Admin ───────────────────────────────────────────────────────────────────

add_action('amendo_admin_faner', function() {
    echo '<button type="button" class="amendo-tab" data-tab="om-oss">📖 Om oss</button>';
}, 5);

function amendo_om_oss_felt($k, $etikett, $v, $placeholder = '') {
    printf('<div class="amendo-field"><label for="om-oss-%1$s">%2$s</label><input type="text" id="om-oss-%1$s" name="om_oss[%1$s]" value="%3$s" placeholder="%4$s"></div>',
        esc_attr($k), esc_html($etikett), esc_attr($v), esc_attr($placeholder));
}

function amendo_om_oss_kort_rad($i, array $r) {
    $p = 'om_oss[verdier_kort][' . $i . ']';
    ?>
    <div class="amendo-repeter-rad om-oss-kort">
        <div class="amendo-grid-2">
            <div class="amendo-field"><label>Tittel</label><input type="text" name="<?php echo esc_attr($p); ?>[tittel]" value="<?php echo esc_attr($r['tittel'] ?? ''); ?>"></div>
            <div class="amendo-field"><label>Ikon (emoji, valgfritt)</label><input type="text" name="<?php echo esc_attr($p); ?>[ikon]" value="<?php echo esc_attr($r['ikon'] ?? ''); ?>"></div>
        </div>
        <div class="amendo-field"><label>Tekst</label><textarea name="<?php echo esc_attr($p); ?>[tekst]" rows="2"><?php echo esc_textarea($r['tekst'] ?? ''); ?></textarea></div>
        <button type="button" class="amendo-btn-danger amendo-slett-rad">Slett kort</button>
    </div>
    <?php
}

function amendo_om_oss_team_rad($i, array $r) {
    $p = 'om_oss[team_medlemmer][' . $i . ']';
    ?>
    <div class="amendo-repeter-rad om-oss-team">
        <div class="amendo-grid-2">
            <div class="amendo-field"><label>Navn</label><input type="text" name="<?php echo esc_attr($p); ?>[navn]" value="<?php echo esc_attr($r['navn'] ?? ''); ?>"></div>
            <div class="amendo-field"><label>Rolle</label><input type="text" name="<?php echo esc_attr($p); ?>[rolle]" value="<?php echo esc_attr($r['rolle'] ?? ''); ?>"></div>
        </div>
        <?php amendo_forside_media($p . '[bilde]', 'Bilde', (string) ($r['bilde'] ?? '')); ?>
        <button type="button" class="amendo-btn-danger amendo-slett-rad">Slett person</button>
    </div>
    <?php
}

add_action('amendo_admin_paneler', function() {
    $forslag = get_transient(amendo_om_oss_forslag_nokkel());
    $f = is_array($forslag) ? $forslag['felter'] : amendo_om_oss_hent();
    $status = (string) ($_GET['om_oss'] ?? '');
    ?>
    <div class="amendo-panel" id="tab-om-oss">
        <div class="amendo-card" id="om-oss" data-amendo-del="om_oss">
            <?php if (is_array($forslag)): ?>
                <input type="hidden" class="amendo-endret" name="amendo_endret[om_oss]" value="1"><input type="hidden" name="amendo_versjon[om_oss]" value="<?php echo esc_attr(amendo_lagring_versjon('om_oss')); ?>">
            <?php else: amendo_lagring_felt('om_oss'); endif; ?>
            <input type="hidden" name="om_oss[finnes]" value="1">
            <h2>Om oss</h2>
            <p class="amendo-desc amendo-om-oss-her"><strong>Det er her du fyller ut siden Om oss på nettsiden (/om-oss).</strong> Når siden har innhold, kommer lenken «Om oss» i menyen av seg selv — du trenger ikke legge den inn under Meny.</p>
            <p class="amendo-desc">Feltene her går foran ACF-feltene på WP-siden. Tomme felt viser det nettsiden viser i dag. Endringer vises på nettsiden innen 5 minutter.</p>
            <?php if (is_array($forslag)): ?>
                <div class="amendo-b2b-melding amendo-b2b-melding-ok" id="om-oss-hentet">Feltene er fylt fra WP-siden «Om oss» (ID <?php echo (int) $forslag['id']; ?>). Ingenting er lagret ennå — se over og trykk Lagre.</div>
            <?php elseif ($status === 'ingen_side'): ?>
                <div class="amendo-b2b-melding amendo-b2b-melding-feil" id="om-oss-ingen-side">Fant ingen publisert WP-side med adressen «om-oss».</div>
            <?php endif; ?>
            <p class="b2b-knapper"><button type="button" data-skjema="amendo-om-oss-hent" class="amendo-btn-secondary" id="om-oss-hent">Hent tekst fra WP-siden Om oss</button>
                <span class="field-help">Fyller feltene under fra WP-siden. Ingenting lagres før du trykker Lagre.</span></p>

            <h3>Toppbilde</h3>
            <?php amendo_om_oss_felt('hero_tittel', 'Tittel', $f['hero_tittel'], 'Om oss'); ?>
            <div class="amendo-field"><label for="om-oss-hero_undertekst">Tekst</label><textarea id="om-oss-hero_undertekst" name="om_oss[hero_undertekst]" rows="2"><?php echo esc_textarea($f['hero_undertekst']); ?></textarea></div>
            <?php amendo_forside_media('om_oss[hero_bilde]', 'Bilde', $f['hero_bilde']); ?>

            <h3>Historie</h3>
            <div class="amendo-grid-2"><?php amendo_om_oss_felt('historie_etikett', 'Etikett', $f['historie_etikett'], 'Vår historie'); amendo_om_oss_felt('historie_tittel', 'Tittel', $f['historie_tittel']); ?></div>
            <div class="amendo-field"><label for="om-oss-historie_tekst">Tekst</label><textarea id="om-oss-historie_tekst" name="om_oss[historie_tekst]" rows="8"><?php echo esc_textarea($f['historie_tekst']); ?></textarea><p class="field-help">Avsnitt med &lt;p&gt;, fet skrift med &lt;strong&gt;.</p></div>
            <?php amendo_forside_media('om_oss[historie_bilde]', 'Bilde', $f['historie_bilde']); ?>
            <div class="amendo-grid-2"><?php amendo_om_oss_felt('historie_stat_tall', 'Tall i merket', $f['historie_stat_tall'], '1997'); amendo_om_oss_felt('historie_stat_tekst', 'Tekst i merket', $f['historie_stat_tekst'], 'Året vi startet'); ?></div>

            <h3>Verdier</h3>
            <div class="amendo-grid-2"><?php amendo_om_oss_felt('verdier_etikett', 'Etikett', $f['verdier_etikett']); amendo_om_oss_felt('verdier_tittel', 'Tittel', $f['verdier_tittel']); ?></div>
            <div class="amendo-repeter" data-repeter="verdier_kort" data-repeter-rot="om_oss">
                <div class="amendo-repeter-liste"><?php foreach ($f['verdier_kort'] as $i => $r) amendo_om_oss_kort_rad($i, $r); ?></div>
                <button type="button" class="amendo-btn-secondary amendo-legg-til-rad">+ Legg til verdikort</button>
                <template class="amendo-repeter-mal"><?php amendo_om_oss_kort_rad('__i__', []); ?></template>
            </div>

            <h3>Team</h3>
            <div class="amendo-grid-2"><?php amendo_om_oss_felt('team_etikett', 'Etikett', $f['team_etikett']); amendo_om_oss_felt('team_tittel', 'Tittel', $f['team_tittel']); ?></div>
            <div class="amendo-repeter" data-repeter="team_medlemmer" data-repeter-rot="om_oss">
                <div class="amendo-repeter-liste"><?php foreach ($f['team_medlemmer'] as $i => $r) amendo_om_oss_team_rad($i, $r); ?></div>
                <button type="button" class="amendo-btn-secondary amendo-legg-til-rad">+ Legg til person</button>
                <template class="amendo-repeter-mal"><?php amendo_om_oss_team_rad('__i__', []); ?></template>
            </div>

            <h3>Oppfordring nederst</h3>
            <?php amendo_om_oss_felt('cta_tittel', 'Tittel', $f['cta_tittel'], 'Stikk innom'); ?>
            <?php amendo_om_oss_felt('cta_tekst', 'Tekst', $f['cta_tekst']); ?>
            <div class="amendo-grid-2"><?php amendo_om_oss_felt('cta_knapp_tekst', 'Knappetekst', $f['cta_knapp_tekst']); amendo_om_oss_felt('cta_knapp_lenke', 'Knappelenke', $f['cta_knapp_lenke'], '/kontakt'); ?></div>
        </div>
    </div>
    <?php
}, 5);
