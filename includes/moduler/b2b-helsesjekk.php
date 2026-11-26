<?php
/**
 * B2B-helsesjekk, første del (1.4.48). Del av B2B-modulen: lastes bare når B2B
 * er på — se includes/moduler.php.
 *
 * Bakgrunn: leveringsproduktet lå i papirkurven i en uke, og ingen bedrift fikk
 * velge levering. Ingenting i WordPress sa fra. Jobben her sjekker hvert 15.
 * minutt det fronten trenger for B2B, og sier fra på e-post når noe slutter å
 * virke — og når det virker igjen.
 *
 * Sjekkene:
 *   levering      Leveringsproduktet fra innstillingene (amendo_levering_produkt_id,
 *                 feltet «Leveringsprodukt (ID)») finnes, er publisert og har
 *                 pris. ⚠ ID-en leses alltid fra innstillingene, aldri en fast
 *                 ID. Bare når modulen «levering» er på; ellers «ikke i bruk».
 *   kundegrupper  `kundegruppe_config` i /settings er ikke tom. Tom = ingen har
 *                 lagret B2B → Kundegrupper, og fronten faller tilbake på sine
 *                 egne reserver. Regnes uten Tellix-kall: ID-ene fra tabellen,
 *                 den gamle tabellen, Helsebygget-lista og Tellix-kopien fra
 *                 1.4.45 — de samme kildene som /settings, med kopien i stedet
 *                 for et ferskt oppslag (en jobb hvert 15. minutt skal ikke
 *                 kalle Tellix; det tar vi i neste runde). Bare med
 *                 Frontend-URL: uten front leser ingen den.
 * En sjekk som ikke er i bruk (ok = null), teller som i orden. En B2B-butikk
 * uten front og uten levering får derfor aldri e-post herfra.
 *
 * Status lagres i `amendo_b2b_helse` (ikke autoload):
 *   { status: 'ok'|'feil', sjekker: { <navn>: { ok, kode, melding } }, tid,
 *     siden (da statusen sist skiftet), varslet: 'ok'|'feil' (statusen sist
 *     varslet), varslet_tid, epost_feil (tid, når wp_mail feilet) }
 *
 * E-POST BARE NÅR STATUSEN SKIFTER (ok → feil, feil → ok), sammenlignet med
 * statusen som sist ble VARSLET, ikke den forrige kjøringen. Da:
 *   - går ingenting tapt når wp_mail feiler — neste kjøring prøver igjen;
 *   - regnes en butikk som aldri er sjekket som ok, så en feil fra første
 *     kjøring varsles, og en første ok-kjøring gir ingen e-post;
 *   - gir en ny feil mens statusen allerede er «feil» ingen ny e-post.
 * Mottaker: feltet i kortet (`amendo_b2b_helse_epost`, kommaseparert), ellers
 * nettstedets admin-e-post.
 *
 * Jobben følger timesjobben i 1.4.45 (amendo_tellix_grupper_oppstart): planlagt
 * på `init` når den mangler, eget intervall `amendo_15_min` (900 s). Lås mot to
 * samtidige kjøringer (WP-cron kan starte to), som de andre jobbene.
 *
 * ⚠ Ingen butikknavn i koden, og ingenting i loggen.
 */

if (!defined('ABSPATH')) exit;

const AMENDO_B2B_HELSE_OPTION    = 'amendo_b2b_helse';
const AMENDO_B2B_HELSE_EPOST     = 'amendo_b2b_helse_epost';
const AMENDO_B2B_HELSE_JOBB      = 'amendo_b2b_helse_jobb';
const AMENDO_B2B_HELSE_INTERVALL = 'amendo_15_min';
const AMENDO_B2B_HELSE_LAS       = 'amendo_b2b_helse_las';

add_filter('cron_schedules', function($s) {
    $s[AMENDO_B2B_HELSE_INTERVALL] = ['interval' => 15 * MINUTE_IN_SECONDS, 'display' => 'Hvert 15. minutt (Amendo)'];
    return $s;
});

add_action(AMENDO_B2B_HELSE_JOBB, function() { amendo_b2b_helse_kjor(); });

add_action('init', function() {
    if (!wp_next_scheduled(AMENDO_B2B_HELSE_JOBB)) {
        wp_schedule_event(time() + 60, AMENDO_B2B_HELSE_INTERVALL, AMENDO_B2B_HELSE_JOBB);
    }
});

// ── Sjekkene ────────────────────────────────────────────────────────────────

function amendo_b2b_helse_resultat($ok, $kode, $melding) {
    return ['ok' => $ok === null ? null : (bool) $ok, 'kode' => (string) $kode, 'melding' => (string) $melding];
}

/** Leveringsproduktet. ok = null når levering ikke er i bruk. */
function amendo_b2b_helse_levering() {
    if (!amendo_modul_aktiv('levering')) return amendo_b2b_helse_resultat(null, 'ikke_i_bruk', 'Levering er ikke slått på under Moduler.');
    $id = amendo_levering_produkt_id();
    if (!$id) return amendo_b2b_helse_resultat(false, 'ikke_valgt', 'Leveringsproduktet er ikke valgt (feltet «Leveringsprodukt (ID)»).');
    $p = function_exists('wc_get_product') ? wc_get_product($id) : null;
    if (!$p) return amendo_b2b_helse_resultat(false, 'finnes_ikke', sprintf('Leveringsproduktet (ID %d) finnes ikke.', $id));
    // WooCommerce lagrer navnet HTML-kodet («&amp;»), og wc_price() gir HTML
    // med tegnkoder («&#107;&#114;» = «kr»). Meldingen er ren tekst: e-posten
    // sender den som den er, og kortet escaper den.
    $tekst = function($html) { return trim(html_entity_decode(wp_strip_all_tags((string) $html), ENT_QUOTES | ENT_HTML5, 'UTF-8')); };
    $navn = $tekst($p->get_name());
    $hva = sprintf('Leveringsproduktet «%s» (ID %d)', $navn, $id);
    $status = (string) $p->get_status();
    if ($status === 'trash') return amendo_b2b_helse_resultat(false, 'papirkurv', $hva . ' ligger i papirkurven.');
    if ($status !== 'publish') return amendo_b2b_helse_resultat(false, 'ikke_publisert', $hva . ' er ikke publisert (status: ' . $status . ').');
    $pris = $p->get_price();
    if ($pris === '' || $pris === null || !is_numeric($pris)) return amendo_b2b_helse_resultat(false, 'uten_pris', $hva . ' har ingen pris.');
    return amendo_b2b_helse_resultat(true, 'ok', $hva . ' er publisert og koster ' . str_replace("\xc2\xa0", ' ', $tekst(wc_price((float) $pris))) . '.');
}

/** Gruppe-ID-ene /settings ville hatt i kundegruppe_config, uten Tellix-kall. */
function amendo_b2b_helse_gruppe_ider() {
    if (amendo_kg_lagret() === null && !amendo_kg_gammel()) return [];
    $kopi = function_exists('amendo_tellix_kopi_les') ? (array) (amendo_tellix_kopi_les()['grupper'] ?? []) : [];
    $ider = array_merge(array_keys($kopi), array_keys(amendo_kg_lagret() ?? []), array_keys(amendo_kg_gammel()), array_keys(amendo_helsebygget_lagret() ?? []));
    return array_values(array_unique(array_filter(array_map('intval', $ider), function($id) { return $id > 0; })));
}

function amendo_b2b_helse_kundegrupper() {
    // Bare fronten leser kundegruppe_config. Uten Frontend-URL (vanlig tema,
    // 1.4.43) er en tom tabell ingen feil.
    if (amendo_frontend_url() === '') return amendo_b2b_helse_resultat(null, 'ikke_i_bruk', 'Ingen Frontend-URL: kundegruppe_config brukes ikke.');
    $n = count(amendo_b2b_helse_gruppe_ider());
    if ($n === 0) return amendo_b2b_helse_resultat(false, 'tom', 'kundegruppe_config er tom: B2B → Kundegrupper er ikke lagret. Nettsiden bruker da sine egne reserver for faktura, levering og rabatt.');
    return amendo_b2b_helse_resultat(true, 'ok', sprintf('kundegruppe_config har %d %s.', $n, $n === 1 ? 'gruppe' : 'grupper'));
}

/** Alle sjekkene. Endrer ingenting. */
function amendo_b2b_helse_sjekker() {
    return [
        'levering'     => amendo_b2b_helse_levering(),
        'kundegrupper' => amendo_b2b_helse_kundegrupper(),
    ];
}

const AMENDO_B2B_HELSE_NAVN = ['levering' => 'Leveringsprodukt', 'kundegrupper' => 'Kundegrupper'];

// ── Kjøringen ───────────────────────────────────────────────────────────────

function amendo_b2b_helse_status() {
    $s = get_option(AMENDO_B2B_HELSE_OPTION, null);
    return is_array($s) && isset($s['status'], $s['sjekker']) ? $s : null;
}

/** Mottakerne: feltet i kortet, ellers admin-e-posten. */
function amendo_b2b_helse_mottakere() {
    $ut = amendo_b2b_helse_adresser((string) get_option(AMENDO_B2B_HELSE_EPOST, ''));
    if (!$ut && is_email((string) get_option('admin_email'))) $ut = [(string) get_option('admin_email')];
    return $ut;
}

/** «a@x.no, b@y.no» (komma, semikolon, mellomrom, linjeskift) → gyldige, unike, maks 5. */
function amendo_b2b_helse_adresser($tekst) {
    $ut = [];
    foreach (preg_split('/[\s,;]+/', (string) $tekst) ?: [] as $a) {
        $a = sanitize_email($a);
        if ($a !== '' && is_email($a) && !in_array(strtolower($a), array_map('strtolower', $ut), true)) $ut[] = $a;
    }
    return array_slice($ut, 0, 5);
}

/**
 * Én kjøring: sjekk, lagre status, varsle ved skifte. Returnerer statusen, eller
 * null når en annen kjøring holder på.
 */
function amendo_b2b_helse_kjor() {
    if (!add_option(AMENDO_B2B_HELSE_LAS, (string) time(), '', false)) {
        if (time() - (int) get_option(AMENDO_B2B_HELSE_LAS) <= 120) return null;
        delete_option(AMENDO_B2B_HELSE_LAS);
        if (!add_option(AMENDO_B2B_HELSE_LAS, (string) time(), '', false)) return null;
    }
    try {
        $naa = time();
        $sjekker = amendo_b2b_helse_sjekker();
        $feil = array_filter($sjekker, function($s) { return $s['ok'] === false; });
        $status = $feil ? 'feil' : 'ok';
        $for = amendo_b2b_helse_status();
        $ny = [
            'status'      => $status,
            'sjekker'     => $sjekker,
            'tid'         => $naa,
            'siden'       => $for && $for['status'] === $status ? (int) ($for['siden'] ?? $naa) : $naa,
            'varslet'     => $for['varslet'] ?? 'ok',
            'varslet_tid' => $for['varslet_tid'] ?? null,
            'epost_feil'  => null,
        ];
        if ($ny['varslet'] !== $status) {
            if (amendo_b2b_helse_varsle($ny)) {
                $ny['varslet'] = $status;
                $ny['varslet_tid'] = $naa;
            } else {
                $ny['epost_feil'] = $naa;
            }
        }
        update_option(AMENDO_B2B_HELSE_OPTION, $ny, false);
        return $ny;
    } finally {
        delete_option(AMENDO_B2B_HELSE_LAS);
    }
}

/** E-posten om skiftet. true når wp_mail godtok den. */
function amendo_b2b_helse_varsle(array $s) {
    $til = amendo_b2b_helse_mottakere();
    if (!$til) return false;
    $butikk = trim(preg_replace('/[\r\n]+/', ' ', wp_specialchars_decode((string) get_option('amendo_butikk_navn', '') ?: (string) get_bloginfo('name'), ENT_QUOTES)));
    $feil = $s['status'] === 'feil';
    $emne = ($butikk !== '' ? $butikk . ': ' : '') . ($feil ? 'B2B-helsesjekken feiler' : 'B2B-helsesjekken er i orden igjen');
    $linjer = [$feil ? 'B2B-helsesjekken har funnet noe som ikke virker:' : 'Alt B2B-helsesjekken ser på, virker igjen.', ''];
    foreach ($s['sjekker'] as $navn => $r) {
        $merke = $r['ok'] === null ? '–' : ($r['ok'] ? 'OK' : 'FEIL');
        $linjer[] = sprintf('%s  %s: %s', $merke, AMENDO_B2B_HELSE_NAVN[$navn] ?? $navn, $r['melding']);
    }
    $linjer[] = '';
    $linjer[] = 'Sjekket ' . wp_date('d.m.Y H:i', (int) $s['tid']) . '. Du får ny e-post først når statusen endrer seg.';
    $linjer[] = 'Se status: ' . admin_url('admin.php?page=amendo-settings#b2b');
    return (bool) wp_mail($til, $emne, implode("\n", $linjer));
}

// ── Admin ───────────────────────────────────────────────────────────────────

add_action('admin_post_amendo_b2b_helse', function() {
    if (!current_user_can(amendo_settings_kapabilitet())) wp_die('Ingen tilgang', 403);
    check_admin_referer('amendo_b2b_helse');
    $p = wp_unslash($_POST);
    $svar = 'ukjent';
    if (($p['b2b_helse'] ?? '') === 'lagre') {
        $tekst = is_scalar($p['b2b_helse_epost'] ?? null) ? (string) $p['b2b_helse_epost'] : '';
        $adresser = amendo_b2b_helse_adresser($tekst);
        if (trim($tekst) !== '' && !$adresser) {
            $svar = 'ugyldig';
        } else {
            update_option(AMENDO_B2B_HELSE_EPOST, implode(', ', $adresser), false);
            $svar = 'lagret';
        }
    } elseif (($p['b2b_helse'] ?? '') === 'sjekk') {
        $svar = amendo_b2b_helse_kjor() ? 'sjekket' : 'opptatt';
    }
    wp_redirect(admin_url('admin.php?page=amendo-settings&b2b_helse=' . rawurlencode($svar) . '#b2b'));
    exit;
});

add_action('amendo_admin_etter_skjema', function() {
    ?>
    <form id="amendo-b2b-helse" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('amendo_b2b_helse'); ?>
        <input type="hidden" name="action" value="amendo_b2b_helse">
    </form>
    <?php
});

const AMENDO_B2B_HELSE_MELDINGER = [
    'lagret'  => ['ok', 'Mottakeren for helsesjekken er lagret.'],
    'sjekket' => ['ok', 'Helsesjekken er kjørt. Se statusen under.'],
    'ugyldig' => ['feil', 'Ingen gyldige e-postadresser. Ingenting er lagret.'],
    'opptatt' => ['feil', 'Helsesjekken kjører allerede. Last siden på nytt om litt.'],
    'ukjent'  => ['feil', 'Ukjent handling.'],
];

/** Kortet øverst i B2B → Bedrifter, med statuslinjen. */
function amendo_b2b_helse_kort() {
    $s = amendo_b2b_helse_status();
    $melding = AMENDO_B2B_HELSE_MELDINGER[(string) ($_GET['b2b_helse'] ?? '')] ?? null;
    $mottakere = (string) get_option(AMENDO_B2B_HELSE_EPOST, '');
    $tid = function($t) { return esc_html(wp_date('d.m.Y H:i', (int) $t)); };
    ?>
    <div class="amendo-card" id="b2b-helse">
        <h2>Helsesjekk</h2>
        <?php if ($melding): ?>
            <div class="amendo-b2b-melding amendo-b2b-melding-<?php echo esc_attr($melding[0]); ?>" id="b2b-helse-melding"><?php echo esc_html($melding[1]); ?></div>
        <?php endif; ?>
        <?php if (!$s): ?>
            <p class="amendo-helse-linje amendo-helse-ukjent">Ikke sjekket ennå. Sjekken kjører hvert 15. minutt.</p>
        <?php elseif ($s['status'] === 'ok'): ?>
            <p class="amendo-helse-linje amendo-helse-ok">✓ I orden siden <?php echo $tid($s['siden']); ?>. Sist sjekket <?php echo $tid($s['tid']); ?>.</p>
        <?php else: ?>
            <p class="amendo-helse-linje amendo-helse-feil amendo-advarsel">⚠ Feiler siden <?php echo $tid($s['siden']); ?>. Sist sjekket <?php echo $tid($s['tid']); ?>.</p>
        <?php endif; ?>
        <?php if ($s): ?>
        <ul class="amendo-helse-sjekker">
            <?php foreach ($s['sjekker'] as $navn => $r): ?>
            <li class="amendo-helse-sjekk amendo-helse-<?php echo esc_attr($r['ok'] === null ? 'av' : ($r['ok'] ? 'ok' : 'feil')); ?>" data-sjekk="<?php echo esc_attr($navn); ?>"><?php echo $r['ok'] === null ? '–' : ($r['ok'] ? '✓' : '✗'); ?> <strong><?php echo esc_html(AMENDO_B2B_HELSE_NAVN[$navn] ?? $navn); ?>:</strong> <?php echo esc_html($r['melding']); ?></li>
            <?php endforeach; ?>
        </ul>
        <?php if (!empty($s['epost_feil'])): ?>
            <p class="field-help amendo-helse-epost-feil">⚠ E-posten om endringen kunne ikke sendes (<?php echo $tid($s['epost_feil']); ?>). Neste kjøring prøver igjen.</p>
        <?php endif; ?>
        <?php endif; ?>
        <p><label for="b2b_helse_epost">Send e-post til</label><br>
            <input type="text" id="b2b_helse_epost" form="amendo-b2b-helse" name="b2b_helse_epost" class="regular-text" value="<?php echo esc_attr($mottakere); ?>" placeholder="<?php echo esc_attr((string) get_option('admin_email')); ?>"><br>
            <span class="field-help">Én eller flere adresser, skilt med komma. Tomt = nettstedets admin-e-post. E-post sendes bare når statusen endrer seg: når noe slutter å virke, og når det virker igjen.</span></p>
        <p class="b2b-knapper">
            <button type="submit" form="amendo-b2b-helse" name="b2b_helse" value="lagre" class="amendo-btn-secondary b2b-lagre">Lagre</button>
            <button type="submit" form="amendo-b2b-helse" name="b2b_helse" value="sjekk" class="amendo-btn-secondary">Sjekk nå</button>
        </p>
    </div>
    <?php
}
