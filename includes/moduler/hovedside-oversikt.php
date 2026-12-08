<?php
/**
 * Oversikt (1.4.54) — startsiden i modulen «Amendo som hovedside». Lastes fra
 * includes/moduler/hovedside.php, altså bare når modulen er på.
 *
 *  - Nettbutikken åpen/stengt. «Steng for bestilling til …» legger inn en
 *    stengt periode for ALLE avdelinger (`avdeling` ''), fra i dag til datoen
 *    — det eksisterende feltet, som fronten allerede bruker. «Åpne igjen»
 *    finnes bare for perioder laget her (label AMENDO_OVERSIKT_STENGT_LABEL).
 *  - I dag per avdeling: ordre laget i dag og hentinger/leveringer med
 *    `_hentedato` i dag (betalte: processing, completed, on-hold).
 *  - Sjekklisten i tre deler: A Oppsett, B Sider som bør endres og
 *    C Trenger behandling. Hvert punkt er en egen sjekk i registeret
 *    amendo_oversikt_sjekker() (filteret `amendo_oversikt_sjekker`): id =>
 *    { del, tittel, sjekk (callable → { status, antall?, tekst?, linjer?,
 *    lenke? }), lenke, manuell }. status: ok | mangler | ukjent | info |
 *    skjult. Et nytt punkt er én funksjon.
 *  - «Ferdig» / «Ikke aktuelt» lagres per butikk i `amendo_oversikt_valg`
 *    (hvem og når), med eget skjema — ikke hovedlagringen.
 *  - Siste bygg av nettsiden (includes/bygg.php).
 *
 * ⚠ RASKT: bare COUNT-spørringer (HPOS og innlegg), og alle sjekkene caches
 * samlet i 5 minutter (transient AMENDO_OVERSIKT_CACHE). Lagring av
 * innstillingene og skjemaene her tømmer cachen. Ny versjon leses av en
 * jobb to ganger i døgnet, aldri ved sidevisning.
 */

if (!defined('ABSPATH')) exit;

const AMENDO_OVERSIKT_CACHE = 'amendo_oversikt_v1';
const AMENDO_OVERSIKT_STENGT_LABEL = 'Stengt fra Oversikt';
const AMENDO_OVERSIKT_BETALT = ['wc-processing', 'wc-completed', 'wc-on-hold'];
/** Betalingsmåtene gatewayen sender til Tellix (Bendik, 08.12.2026). */
const AMENDO_OVERSIKT_TELLIX_GATEWAYS = ['amendo-adyen-terminal', 'amendo-invoice', 'amendo-adyen-card', 'amendo-adyen-vipps', 'amendo-adyen-klarna', 'amendo-vipps', 'amendo-cash'];
const AMENDO_OVERSIKT_VERSJON_KILDE = 'https://api.github.com/repos/BendikB88/amendo-settings/releases/latest';

// ── Hjelpere ────────────────────────────────────────────────────────────────

function amendo_oversikt_url($tab = 'oversikt', array $ekstra = []) {
    return add_query_arg(array_merge(['page' => 'amendo-settings', 'tab' => $tab], $ekstra), admin_url('admin.php'));
}

function amendo_oversikt_idag() {
    return wp_date('Y-m-d');
}

function amendo_oversikt_dato_pluss($dager, $fra = null) {
    $d = new DateTimeImmutable(($fra ?: amendo_oversikt_idag()) . ' 12:00', wp_timezone());
    return $d->modify(($dager >= 0 ? '+' : '') . (int) $dager . ' days')->format('Y-m-d');
}

/** Lokal dato (Y-m-d) → [start, slutt) i GMT som 'Y-m-d H:i:s'. */
function amendo_oversikt_dag_gmt($dato) {
    $start = new DateTimeImmutable($dato . ' 00:00:00', wp_timezone());
    $slutt = $start->modify('+1 day');
    $utc = new DateTimeZone('UTC');
    return [$start->setTimezone($utc)->format('Y-m-d H:i:s'), $slutt->setTimezone($utc)->format('Y-m-d H:i:s')];
}

function amendo_oversikt_in(array $verdier) {
    global $wpdb;
    return implode(',', array_map(function($v) use ($wpdb) { return $wpdb->prepare('%s', $v); }, $verdier));
}

function amendo_oversikt_avdelinger() {
    $a = json_decode((string) get_option('amendo_avdelinger', '[]'), true);
    return is_array($a) ? array_values(array_filter($a, 'is_array')) : [];
}

function amendo_oversikt_aapne_dager($avd) {
    $n = 0;
    foreach ((array) ($avd['åpningstider'] ?? []) as $t) if (is_array($t) && ($t['åpen'] ?? '0') === '1') $n++;
    return $n;
}

// ── Nettbutikken åpen/stengt ────────────────────────────────────────────────

/** { stengt_alle: periode|null, stengte_avdelinger: [navn] } for i dag. */
function amendo_oversikt_stengt_status() {
    $idag = amendo_oversikt_idag();
    $alle = null;
    $avd = [];
    foreach (amendo_stengte_perioder() as $p) {
        $fra = (string) ($p['fra'] ?? '');
        $til = (string) ($p['til'] ?? '');
        if ($fra === '' || $til === '' || $fra > $idag || $til < $idag) continue;
        if ($p['avdeling'] === '') {
            if (!$alle || $til > $alle['til']) $alle = $p;
        } elseif (!in_array($p['avdeling'], $avd, true)) {
            $avd[] = $p['avdeling'];
        }
    }
    return ['stengt_alle' => $alle, 'stengte_avdelinger' => $avd];
}

add_action('admin_post_amendo_oversikt_steng', function() {
    if (!current_user_can(amendo_settings_kapabilitet())) wp_die('Ingen tilgang', 403);
    check_admin_referer('amendo_oversikt_steng');
    $idag = amendo_oversikt_idag();
    $perioder = amendo_stengte_perioder();
    $handling = sanitize_key((string) ($_POST['handling'] ?? 'steng'));

    if ($handling === 'apne') {
        // Bare perioder laget her, og bare de som gjelder i dag.
        $ut = [];
        foreach ($perioder as $p) {
            $var_her = ($p['label'] ?? '') === AMENDO_OVERSIKT_STENGT_LABEL && $p['avdeling'] === '';
            $i_dag = ($p['fra'] ?? '') <= $idag && ($p['til'] ?? '') >= $idag;
            if ($var_her && $i_dag) {
                if (($p['fra'] ?? '') < $idag) { $p['til'] = amendo_oversikt_dato_pluss(-1); $ut[] = $p; }
                continue;
            }
            $ut[] = $p;
        }
        $melding = 'apnet';
    } else {
        $til = sanitize_text_field(wp_unslash((string) ($_POST['steng_til'] ?? '')));
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $til, wp_timezone());
        if (!$d || $d->format('Y-m-d') !== $til || $til < $idag || $til > amendo_oversikt_dato_pluss(366)) {
            wp_safe_redirect(amendo_oversikt_url('oversikt', ['oversikt' => 'ugyldig_dato']));
            exit;
        }
        $ut = $perioder;
        $ut[] = ['label' => AMENDO_OVERSIKT_STENGT_LABEL, 'fra' => $idag, 'til' => $til, 'avdeling' => ''];
        $melding = 'stengt';
    }
    update_option('amendo_stengte_perioder', wp_json_encode(array_values($ut)));
    delete_transient(AMENDO_OVERSIKT_CACHE);
    if (function_exists('amendo_revalider_etter_lagring')) amendo_revalider_etter_lagring();
    wp_safe_redirect(amendo_oversikt_url('oversikt', ['oversikt' => $melding]));
    exit;
});

// ── Tellinger (COUNT, HPOS og innlegg) ──────────────────────────────────────

/** [sted => antall] for betalte ordre laget i dag og med `_hentedato` i dag. */
function amendo_oversikt_idag_tall() {
    global $wpdb;
    $idag = amendo_oversikt_idag();
    [$fra, $til] = amendo_oversikt_dag_gmt($idag);
    $status = amendo_oversikt_in(AMENDO_OVERSIKT_BETALT);
    if (amendo_ordrer_hpos()) {
        $o = "{$wpdb->prefix}wc_orders"; $m = "{$wpdb->prefix}wc_orders_meta";
        $ordre = $wpdb->get_results($wpdb->prepare(
            "SELECT COALESCE(s.meta_value, '') AS sted, COUNT(DISTINCT o.id) AS n FROM $o o
             LEFT JOIN $m s ON s.order_id = o.id AND s.meta_key = '_hentested'
             WHERE o.type = 'shop_order' AND o.status IN ($status) AND o.date_created_gmt >= %s AND o.date_created_gmt < %s
             GROUP BY sted", $fra, $til), ARRAY_A);
        $hent = $wpdb->get_results($wpdb->prepare(
            "SELECT COALESCE(s.meta_value, '') AS sted, COUNT(DISTINCT o.id) AS n FROM $o o
             JOIN $m d ON d.order_id = o.id AND d.meta_key = '_hentedato' AND d.meta_value = %s
             LEFT JOIN $m s ON s.order_id = o.id AND s.meta_key = '_hentested'
             WHERE o.type = 'shop_order' AND o.status IN ($status)
             GROUP BY sted", $idag), ARRAY_A);
    } else {
        $ordre = $wpdb->get_results($wpdb->prepare(
            "SELECT COALESCE(s.meta_value, '') AS sted, COUNT(DISTINCT p.ID) AS n FROM {$wpdb->posts} p
             LEFT JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = '_hentested'
             WHERE p.post_type = 'shop_order' AND p.post_status IN ($status) AND p.post_date_gmt >= %s AND p.post_date_gmt < %s
             GROUP BY sted", $fra, $til), ARRAY_A);
        $hent = $wpdb->get_results($wpdb->prepare(
            "SELECT COALESCE(s.meta_value, '') AS sted, COUNT(DISTINCT p.ID) AS n FROM {$wpdb->posts} p
             JOIN {$wpdb->postmeta} d ON d.post_id = p.ID AND d.meta_key = '_hentedato' AND d.meta_value = %s
             LEFT JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = '_hentested'
             WHERE p.post_type = 'shop_order' AND p.post_status IN ($status)
             GROUP BY sted", $idag), ARRAY_A);
    }
    $tilListe = function($rader) {
        $ut = [];
        foreach ((array) $rader as $r) { $k = trim((string) $r['sted']); $ut[$k] = ($ut[$k] ?? 0) + (int) $r['n']; }
        return $ut;
    };
    return ['ordre' => $tilListe($ordre), 'hentinger' => $tilListe($hent)];
}

/**
 * Har gateway-pluginen markert noen ordre som sendt til Tellix? Bare da kan
 * «ikke sendt» telles (ellers ser alle ordre ut som ikke sendt).
 */
function amendo_oversikt_tellix_markerer() {
    global $wpdb;
    $tabell = amendo_ordrer_hpos() ? "{$wpdb->prefix}wc_orders_meta" : $wpdb->postmeta;
    return (bool) $wpdb->get_var("SELECT 1 FROM $tabell WHERE meta_key IN ('_tellix_sync_time', '_tellix_sent_receipt') LIMIT 1");
}

/**
 * Betalte ordre (processing, completed), laget de siste 14 dagene og for mer
 * enn 30 minutter siden, uten både `_tellix_sync_time` og
 * `_tellix_sent_receipt`. { ikke_sendt: med betalingsmåte i hvitelista,
 * aldri: andre betalingsmåter } — eller ID-ene når $ider er satt.
 */
function amendo_oversikt_tellix_tall($ider = null) {
    global $wpdb;
    $na = time();
    $fra = gmdate('Y-m-d H:i:s', $na - 14 * DAY_IN_SECONDS);
    $til = gmdate('Y-m-d H:i:s', $na - 30 * MINUTE_IN_SECONDS);
    $gw = amendo_oversikt_in(AMENDO_OVERSIKT_TELLIX_GATEWAYS);
    if (amendo_ordrer_hpos()) {
        $o = "{$wpdb->prefix}wc_orders"; $m = "{$wpdb->prefix}wc_orders_meta";
        $hvor = $wpdb->prepare("o.type = 'shop_order' AND o.status IN ('wc-processing', 'wc-completed') AND o.date_created_gmt >= %s AND o.date_created_gmt <= %s
            AND NOT EXISTS (SELECT 1 FROM $m t WHERE t.order_id = o.id AND t.meta_key IN ('_tellix_sync_time', '_tellix_sent_receipt') AND t.meta_value <> '')", $fra, $til);
        $metode = 'o.payment_method';
        $fraSql = "$o o";
        $id = 'o.id';
    } else {
        $hvor = $wpdb->prepare("o.post_type = 'shop_order' AND o.post_status IN ('wc-processing', 'wc-completed') AND o.post_date_gmt >= %s AND o.post_date_gmt <= %s
            AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} t WHERE t.post_id = o.ID AND t.meta_key IN ('_tellix_sync_time', '_tellix_sent_receipt') AND t.meta_value <> '')", $fra, $til);
        $metode = "COALESCE(pm.meta_value, '')";
        $fraSql = "{$wpdb->posts} o LEFT JOIN {$wpdb->postmeta} pm ON pm.post_id = o.ID AND pm.meta_key = '_payment_method'";
        $id = 'o.ID';
    }
    if ($ider !== null) {
        $tegn = $ider === 'aldri' ? 'NOT IN' : 'IN';
        return array_map('intval', (array) $wpdb->get_col("SELECT DISTINCT $id FROM $fraSql WHERE $hvor AND $metode $tegn ($gw) ORDER BY $id DESC LIMIT 500"));
    }
    $r = $wpdb->get_row("SELECT SUM(CASE WHEN $metode IN ($gw) THEN 1 ELSE 0 END) AS ikke_sendt, SUM(CASE WHEN $metode IN ($gw) THEN 0 ELSE 1 END) AS aldri FROM $fraSql WHERE $hvor", ARRAY_A);
    return ['ikke_sendt' => (int) ($r['ikke_sendt'] ?? 0), 'aldri' => (int) ($r['aldri'] ?? 0)];
}

/**
 * Publiserte produkter uten bilde, pris eller kategori (bare
 * «Ukategorisert» teller som ingen). Antall, eller ID-ene med $ider.
 */
function amendo_oversikt_produkt_sql($hva) {
    global $wpdb;
    $grunn = "p.post_type = 'product' AND p.post_status = 'publish'";
    switch ($hva) {
        case 'bilde':
            return "$grunn AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = '_thumbnail_id' AND m.meta_value <> '' AND m.meta_value <> '0')";
        case 'pris':
            return "$grunn AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = '_price' AND m.meta_value <> '')";
        case 'kategori':
            $standard = (int) get_option('default_product_cat', 0);
            return "$grunn AND NOT EXISTS (SELECT 1 FROM {$wpdb->term_relationships} tr JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
                WHERE tr.object_id = p.ID AND tt.taxonomy = 'product_cat' AND tt.term_id <> $standard)";
    }
    return '';
}

function amendo_oversikt_produkter_mangler($hva, $ider = false) {
    global $wpdb;
    $sql = amendo_oversikt_produkt_sql($hva);
    if ($sql === '') return $ider ? [] : 0;
    if ($ider) return array_map('intval', (array) $wpdb->get_col("SELECT p.ID FROM {$wpdb->posts} p WHERE $sql ORDER BY p.ID DESC LIMIT 1000"));
    return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} p WHERE $sql");
}

// Filtrene i produktlista og ordrelista, så knappene går rett til det som mangler.
add_action('pre_get_posts', function($q) {
    if (!is_admin() || !$q->is_main_query() || !current_user_can(amendo_settings_kapabilitet())) return;
    $type = $q->get('post_type');
    if ($type === 'product' && isset($_GET['amendo_mangler'])) {
        $hva = sanitize_key(wp_unslash((string) $_GET['amendo_mangler']));
        if (!in_array($hva, ['bilde', 'pris', 'kategori'], true)) return;
        $ider = amendo_oversikt_produkter_mangler($hva, true);
        $q->set('post_status', 'publish');
        // I WHERE for akkurat denne spørringen, ikke post__in: post__in for
        // produkter ble nullstilt etter denne kroken (målt i Playground).
        $liste = implode(',', array_map('intval', $ider ?: [0]));
        add_filter('posts_where', function($where, $query) use ($q, $liste) {
            global $wpdb;
            return $query === $q ? $where . " AND {$wpdb->posts}.ID IN ($liste)" : $where;
        }, 10, 2);
    }
    if ($type === 'shop_order' && isset($_GET['amendo_tellix'])) {
        $hva = sanitize_key(wp_unslash((string) $_GET['amendo_tellix']));
        if (!in_array($hva, ['ikke_sendt', 'aldri'], true)) return;
        $ider = amendo_oversikt_tellix_tall($hva);
        $q->set('post__in', $ider ?: [0]);
    }
});
// HPOS-ordrelista.
add_filter('woocommerce_orders_table_query_clauses', function($deler, $query, $args) {
    if (!is_admin() || !isset($_GET['amendo_tellix'], $_GET['page']) || $_GET['page'] !== 'wc-orders') return $deler;
    $hva = sanitize_key(wp_unslash((string) $_GET['amendo_tellix']));
    if (!in_array($hva, ['ikke_sendt', 'aldri'], true) || !current_user_can(amendo_settings_kapabilitet())) return $deler;
    global $wpdb;
    $ider = amendo_oversikt_tellix_tall($hva) ?: [0];
    $deler['where'] = ($deler['where'] ?? '1=1') . " AND {$wpdb->prefix}wc_orders.id IN (" . implode(',', array_map('intval', $ider)) . ')';
    return $deler;
}, 10, 3);

// ── Ny versjon (jobb, aldri ved sidevisning) ────────────────────────────────

add_action('init', function() {
    if (!wp_next_scheduled('amendo_versjon_sjekk')) wp_schedule_event(time() + 300, 'twicedaily', 'amendo_versjon_sjekk');
});
add_action('amendo_versjon_sjekk', 'amendo_oversikt_versjon_hent');

/** Leser siste GitHub Release. Uten nettstedets adresse i User-Agent. */
function amendo_oversikt_versjon_hent() {
    $svar = wp_remote_get((string) apply_filters('amendo_versjon_kilde', AMENDO_OVERSIKT_VERSJON_KILDE), [
        'timeout'    => 10,
        'user-agent' => 'amendo-settings',
        'headers'    => ['Accept' => 'application/vnd.github+json'],
    ]);
    if (is_wp_error($svar) || (int) wp_remote_retrieve_response_code($svar) !== 200) return;
    $d = json_decode((string) wp_remote_retrieve_body($svar), true);
    $versjon = ltrim((string) ($d['tag_name'] ?? ''), 'vV');
    if (!preg_match('/^\d+(\.\d+){1,3}$/', $versjon)) return;
    $url = (string) ($d['html_url'] ?? '');
    if (strpos($url, 'https://github.com/') !== 0) $url = '';
    update_option('amendo_versjon_siste', ['versjon' => $versjon, 'url' => $url, 'tid' => time()], false);
    delete_transient(AMENDO_OVERSIKT_CACHE);
}

// ── Sjekkene ────────────────────────────────────────────────────────────────

function amendo_oversikt_sjekker() {
    $b2b = amendo_modul_aktiv('b2b');
    $liste = [
        // A. Oppsett
        'butikkinfo'  => ['del' => 'A', 'tittel' => 'Butikkinformasjon', 'sjekk' => 'amendo_oversikt_sjekk_butikkinfo', 'lenke' => amendo_oversikt_url('butikk'), 'manuell' => true],
        'logo'        => ['del' => 'A', 'tittel' => 'Logo for mørk og lys bakgrunn', 'sjekk' => 'amendo_oversikt_sjekk_logo', 'lenke' => amendo_oversikt_url('butikk'), 'manuell' => true],
        'avdeling'    => ['del' => 'A', 'tittel' => 'Minst én avdeling med åpningstider', 'sjekk' => 'amendo_oversikt_sjekk_avdeling', 'lenke' => amendo_oversikt_url('avdelinger'), 'manuell' => true],
        'hentetider'  => ['del' => 'A', 'tittel' => 'Hentetider og «Kan bestilles inntil» for hver avdeling', 'sjekk' => 'amendo_oversikt_sjekk_hentetider', 'lenke' => amendo_oversikt_url('avdelinger'), 'manuell' => true],
        'forside'     => ['del' => 'A', 'tittel' => 'Forsidebilde og -tekst endret fra standard', 'sjekk' => 'amendo_oversikt_sjekk_forside', 'lenke' => amendo_oversikt_url('forside'), 'manuell' => true],
        'om_oss'      => ['del' => 'A', 'tittel' => 'Om oss utfylt', 'sjekk' => 'amendo_oversikt_sjekk_om_oss', 'lenke' => amendo_oversikt_url('om-oss'), 'manuell' => true],
        'sosiale'     => ['del' => 'A', 'tittel' => 'Sosiale medier', 'sjekk' => 'amendo_oversikt_sjekk_sosiale', 'lenke' => amendo_oversikt_url('sosiale'), 'manuell' => true],
        'produkt'     => ['del' => 'A', 'tittel' => 'Minst ett publisert produkt', 'sjekk' => 'amendo_oversikt_sjekk_produkt', 'lenke' => admin_url('edit.php?post_type=product'), 'manuell' => true],
        'betaling'    => ['del' => 'A', 'tittel' => 'Minst én aktiv Amendo-betalingsmetode', 'sjekk' => 'amendo_oversikt_sjekk_betaling', 'lenke' => admin_url('admin.php?page=wc-settings&tab=checkout'), 'manuell' => true],
        'tellix'      => ['del' => 'A', 'tittel' => 'Tellix-kobling satt opp', 'sjekk' => 'amendo_oversikt_sjekk_tellix', 'lenke' => admin_url('plugins.php'), 'manuell' => true],
        'avsender'    => ['del' => 'A', 'tittel' => 'Avsender for e-post satt', 'sjekk' => 'amendo_oversikt_sjekk_avsender', 'lenke' => admin_url('admin.php?page=wc-settings&tab=email'), 'manuell' => true],
        'live'        => ['del' => 'A', 'tittel' => 'Nettbutikken er live', 'sjekk' => 'amendo_oversikt_sjekk_live', 'lenke' => amendo_oversikt_url('butikk'), 'manuell' => true],
        // B. Sider som bør endres
        'vilkar'      => ['del' => 'B', 'tittel' => 'Kjøpsvilkår og personvern', 'sjekk' => 'amendo_oversikt_sjekk_vilkar', 'lenke' => admin_url('admin.php?page=wc-settings&tab=advanced'), 'manuell' => true],
        'kontaktside' => ['del' => 'B', 'tittel' => 'Kontaktsiden stemmer med butikkinformasjonen', 'sjekk' => 'amendo_oversikt_sjekk_kontaktside', 'lenke' => admin_url('edit.php?post_type=page'), 'manuell' => true],
        'eksempel'    => ['del' => 'B', 'tittel' => '«Eksempelside» og «Hello world» slettet eller endret', 'sjekk' => 'amendo_oversikt_sjekk_eksempel', 'lenke' => admin_url('edit.php?post_type=page'), 'manuell' => true],
        // C. Trenger behandling (alltid synlig, med antall)
        'b2b_soknader'  => ['del' => 'C', 'tittel' => 'B2B-søknader som venter', 'sjekk' => $b2b ? 'amendo_oversikt_sjekk_b2b_soknader' : null, 'lenke' => amendo_oversikt_url('b2b-soknader'), 'manuell' => false],
        'faktura_konto' => ['del' => 'C', 'tittel' => 'faktura@-kontoer som må håndteres manuelt', 'sjekk' => $b2b ? 'amendo_oversikt_sjekk_faktura_konto' : null, 'lenke' => amendo_oversikt_url('b2b-tellix-bedrifter'), 'manuell' => false],
        'tellix_ordre'  => ['del' => 'C', 'tittel' => 'Betalte ordre som ikke er sendt til Tellix', 'sjekk' => 'amendo_oversikt_sjekk_tellix_ordre', 'lenke' => amendo_oversikt_ordreliste(['amendo_tellix' => 'ikke_sendt']), 'manuell' => false],
        'produkter'     => ['del' => 'C', 'tittel' => 'Publiserte produkter uten bilde, pris eller kategori', 'sjekk' => 'amendo_oversikt_sjekk_produkter', 'lenke' => admin_url('edit.php?post_type=product'), 'manuell' => false],
        'frist'         => ['del' => 'C', 'tittel' => '«Kan bestilles inntil» som løper ut innen 14 dager', 'sjekk' => 'amendo_oversikt_sjekk_frist', 'lenke' => amendo_oversikt_url('sesong'), 'manuell' => false],
        'sesong'        => ['del' => 'C', 'tittel' => 'Sesong som starter eller slutter innen 7 dager', 'sjekk' => 'amendo_oversikt_sjekk_sesong', 'lenke' => amendo_oversikt_url('sesong'), 'manuell' => false],
        'versjon'       => ['del' => 'C', 'tittel' => 'Ny versjon av Amendo Innstillinger', 'sjekk' => 'amendo_oversikt_sjekk_versjon', 'lenke' => admin_url('plugins.php'), 'manuell' => false],
    ];
    $ut = [];
    foreach ((array) apply_filters('amendo_oversikt_sjekker', $liste) as $id => $s) {
        if (!is_array($s) || !in_array($s['del'] ?? '', ['A', 'B', 'C'], true)) continue;
        $ut[sanitize_key((string) $id)] = $s + ['tittel' => (string) $id, 'sjekk' => null, 'lenke' => '', 'manuell' => false];
    }
    return $ut;
}

function amendo_oversikt_ordreliste(array $arg) {
    return add_query_arg($arg, amendo_ordrer_hpos() ? admin_url('admin.php?page=wc-orders') : admin_url('edit.php?post_type=shop_order'));
}

/** Kjører sjekkene (cache 5 min). $tving: forbi cachen. */
function amendo_oversikt_resultater($tving = false) {
    $cache = $tving ? false : get_transient(AMENDO_OVERSIKT_CACHE);
    if (is_array($cache) && isset($cache['sjekker'], $cache['idag'])) return $cache;
    $sjekker = [];
    foreach (amendo_oversikt_sjekker() as $id => $s) {
        $r = ['status' => 'skjult'];
        if (is_callable($s['sjekk'])) {
            try { $r = (array) call_user_func($s['sjekk']); } catch (Throwable $e) { $r = ['status' => 'ukjent', 'tekst' => 'Sjekken feilet.']; }
        }
        $sjekker[$id] = $r + ['status' => 'ukjent', 'antall' => null, 'tekst' => '', 'linjer' => []];
    }
    $ut = ['sjekker' => $sjekker, 'idag' => amendo_oversikt_idag_tall(), 'tid' => time()];
    set_transient(AMENDO_OVERSIKT_CACHE, $ut, 5 * MINUTE_IN_SECONDS);
    return $ut;
}

add_action('amendo_lagre_innstillinger', function() { delete_transient(AMENDO_OVERSIKT_CACHE); }, 99);

/** Manuelle valg: [id => { valg: ferdig|ikke_aktuelt, av, tid }]. */
function amendo_oversikt_valg() {
    $v = get_option('amendo_oversikt_valg', []);
    return is_array($v) ? $v : [];
}

add_action('admin_post_amendo_oversikt_valg', function() {
    if (!current_user_can(amendo_settings_kapabilitet())) wp_die('Ingen tilgang', 403);
    check_admin_referer('amendo_oversikt_valg');
    $sjekker = amendo_oversikt_sjekker();
    $valg = amendo_oversikt_valg();
    foreach (is_array($_POST['valg'] ?? null) ? wp_unslash($_POST['valg']) : [] as $id => $verdi) {
        $id = sanitize_key((string) $id);
        if (empty($sjekker[$id]['manuell'])) continue;
        if ($verdi === 'angre') unset($valg[$id]);
        elseif (in_array($verdi, ['ferdig', 'ikke_aktuelt'], true)) $valg[$id] = ['valg' => $verdi, 'av' => get_current_user_id(), 'tid' => time()];
    }
    update_option('amendo_oversikt_valg', $valg, false);
    wp_safe_redirect(amendo_oversikt_url('oversikt', ['oversikt' => 'valg']));
    exit;
});

// ── A. Oppsett ──────────────────────────────────────────────────────────────

function amendo_oversikt_mangler(array $mangler, $ok_tekst = '') {
    return $mangler ? ['status' => 'mangler', 'tekst' => 'Mangler: ' . implode(', ', $mangler)] : ['status' => 'ok', 'tekst' => $ok_tekst];
}

function amendo_oversikt_sjekk_butikkinfo() {
    $m = [];
    if (trim((string) get_option('amendo_butikk_navn', '')) === '') $m[] = 'firmanavn';
    if (trim((string) get_option('amendo_butikk_orgnr', '')) === '') $m[] = 'org.nr.';
    if (trim((string) get_option('amendo_kontakt_telefon', '')) === '') $m[] = 'telefon';
    if (!is_email((string) get_option('amendo_kontakt_epost', ''))) $m[] = 'e-post';
    if (trim((string) get_option('woocommerce_store_address', '')) === '' || trim((string) get_option('woocommerce_store_postcode', '')) === '' || trim((string) get_option('woocommerce_store_city', '')) === '') $m[] = 'adresse (WooCommerce → Innstillinger → Generelt)';
    return amendo_oversikt_mangler($m);
}

function amendo_oversikt_sjekk_logo() {
    $m = [];
    if (trim((string) get_option('amendo_butikk_logo', '')) === '') $m[] = 'logo for mørk bakgrunn';
    if (trim((string) get_option('amendo_butikk_logo_mork', '')) === '') $m[] = 'logo for lys bakgrunn';
    return amendo_oversikt_mangler($m);
}

function amendo_oversikt_sjekk_avdeling() {
    foreach (amendo_oversikt_avdelinger() as $a) {
        if (trim((string) ($a['navn'] ?? '')) !== '' && amendo_oversikt_aapne_dager($a) > 0) return ['status' => 'ok'];
    }
    return ['status' => 'mangler', 'tekst' => 'Ingen avdeling med åpne dager'];
}

function amendo_oversikt_sjekk_hentetider() {
    $avd = amendo_oversikt_avdelinger();
    if (!$avd) return ['status' => 'mangler', 'tekst' => 'Ingen avdelinger'];
    $m = [];
    foreach ($avd as $a) {
        if (($a['henting_aktiv'] ?? '1') === '0') continue;
        $navn = trim((string) ($a['navn'] ?? '')) ?: 'Avdeling uten navn';
        $mangler = [];
        if (amendo_oversikt_aapne_dager($a) === 0) $mangler[] = 'hentetider';
        if (!isset($a['bestillingsvindu_dager']) || !is_numeric($a['bestillingsvindu_dager'])) $mangler[] = '«Kan bestilles inntil»';
        if ($mangler) $m[] = $navn . ' (' . implode(' og ', $mangler) . ')';
    }
    return amendo_oversikt_mangler($m);
}

function amendo_oversikt_sjekk_forside() {
    $f = amendo_forside_hent() ?: [];
    $m = [];
    if (trim((string) ($f['hero_bilde'] ?? '')) === '' && trim((string) ($f['hero_video'] ?? '')) === '') $m[] = 'forsidebilde';
    if (trim((string) ($f['hero_tittel'] ?? '')) === '' && trim((string) ($f['hero_undertekst'] ?? '')) === '') $m[] = 'tekst';
    return amendo_oversikt_mangler($m);
}

function amendo_oversikt_har_verdi($v) {
    if (is_array($v)) { foreach ($v as $x) if (amendo_oversikt_har_verdi($x)) return true; return false; }
    return trim((string) $v) !== '';
}

function amendo_oversikt_sjekk_om_oss() {
    return amendo_oversikt_har_verdi(amendo_om_oss_hent()) ? ['status' => 'ok'] : ['status' => 'mangler', 'tekst' => 'Ingenting fylt ut i fanen Om oss'];
}

function amendo_oversikt_sjekk_sosiale() {
    foreach (['instagram', 'facebook', 'tiktok'] as $k) if (trim((string) get_option('amendo_sosiale_' . $k, '')) !== '') return ['status' => 'ok'];
    return ['status' => 'mangler', 'tekst' => 'Ingen satt. Bruker dere ikke sosiale medier: «Ikke aktuelt».'];
}

function amendo_oversikt_sjekk_produkt() {
    global $wpdb;
    $n = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status = 'publish'");
    return $n > 0 ? ['status' => 'ok', 'antall' => $n, 'tekst' => $n . ' publisert'] : ['status' => 'mangler', 'antall' => 0];
}

function amendo_oversikt_sjekk_betaling() {
    $aktive = [];
    foreach (AMENDO_OVERSIKT_TELLIX_GATEWAYS as $id) {
        $s = get_option('woocommerce_' . $id . '_settings', []);
        if (is_array($s) && ($s['enabled'] ?? '') === 'yes') $aktive[] = $id;
    }
    return $aktive ? ['status' => 'ok', 'tekst' => implode(', ', $aktive)] : ['status' => 'mangler', 'tekst' => 'Ingen Amendo-betalingsmetode er slått på'];
}

function amendo_oversikt_sjekk_tellix() {
    // Samme som B2B-modulen (amendo_tellix_api_tilgjengelig), uten å lese
    // innloggingen eller kalle Tellix.
    return class_exists('Amendo\\TellixAPI') && method_exists('Amendo\\TellixAPI', 'call_API')
        ? ['status' => 'ok']
        : ['status' => 'mangler', 'tekst' => 'Tellix-pluginen (amendo-core) er ikke aktiv'];
}

function amendo_oversikt_sjekk_avsender() {
    $e = strtolower(trim((string) get_option('woocommerce_email_from_address', '')));
    if (!is_email($e)) return ['status' => 'mangler', 'tekst' => 'Ingen avsender'];
    if (strpos($e, 'wordpress@') === 0) return ['status' => 'mangler', 'tekst' => 'Avsenderen er WordPress sin standard (' . $e . ')'];
    return ['status' => 'ok', 'tekst' => $e];
}

/** Plass til status fra platform: filteret `amendo_oversikt_live` (true/false). */
function amendo_oversikt_sjekk_live() {
    $live = apply_filters('amendo_oversikt_live', null);
    if ($live === true) return ['status' => 'ok'];
    if ($live === false) return ['status' => 'mangler', 'tekst' => 'Platform melder at nettbutikken ikke er live'];
    return ['status' => 'ukjent', 'tekst' => 'Status fra platform kommer senere. Kryss av når nettbutikken er live.'];
}

// ── B. Sider ────────────────────────────────────────────────────────────────

/** Har siden WordPress/WooCommerce sin standardtekst? */
function amendo_oversikt_standardtekst($innhold) {
    $t = wp_strip_all_tags((string) $innhold);
    foreach (['Suggested text:', 'Foreslått tekst:', 'This is a sample page', 'Dette er en eksempelside', 'Who we are', 'Hvem vi er'] as $s) {
        if (stripos($t, $s) !== false) return true;
    }
    return trim($t) === '';
}

function amendo_oversikt_sjekk_vilkar() {
    $m = [];
    foreach (['woocommerce_terms_page_id' => 'Kjøpsvilkår', 'wp_page_for_privacy_policy' => 'Personvern'] as $opt => $navn) {
        $id = (int) get_option($opt, 0);
        $side = $id ? get_post($id) : null;
        if (!$side || $side->post_type !== 'page') $m[] = $navn . ': ikke valgt';
        elseif ($side->post_status !== 'publish') $m[] = $navn . ': ikke publisert';
        elseif (amendo_oversikt_standardtekst($side->post_content)) $m[] = $navn . ': standardtekst';
    }
    return $m ? ['status' => 'mangler', 'tekst' => implode('; ', $m)] : ['status' => 'ok'];
}

function amendo_oversikt_sjekk_kontaktside() {
    $side = function_exists('amendo_finn_side') ? amendo_finn_side('kontakt') : null;
    if (!$side) return ['status' => 'ukjent', 'tekst' => 'Fant ingen kontaktside i WordPress (nettsiden bruker kanskje Kontakt-fanen direkte).'];
    $tekst = wp_strip_all_tags((string) $side->post_content);
    $m = [];
    $tlf = substr(preg_replace('/\D/', '', (string) get_option('amendo_kontakt_telefon', '')), -8);
    if ($tlf !== '' && strpos(preg_replace('/\D/', '', $tekst), $tlf) === false) $m[] = 'telefonnummeret';
    $epost = strtolower(trim((string) get_option('amendo_kontakt_epost', '')));
    if ($epost !== '' && stripos($tekst, $epost) === false) $m[] = 'e-posten';
    return $m ? ['status' => 'mangler', 'tekst' => 'Siden har ikke ' . implode(' og ', $m) . ' fra Kontakt-fanen'] : ['status' => 'ok'];
}

function amendo_oversikt_sjekk_eksempel() {
    $m = [];
    foreach ([['sample-page', 'page'], ['eksempelside', 'page'], ['hello-world', 'post'], ['hei-verden', 'post']] as [$slug, $type]) {
        $p = get_page_by_path($slug, OBJECT, $type);
        if ($p && $p->post_status === 'publish' && $p->post_modified_gmt === $p->post_date_gmt) $m[] = '«' . $p->post_title . '»';
    }
    return $m ? ['status' => 'mangler', 'tekst' => 'Uendret og publisert: ' . implode(', ', $m)] : ['status' => 'ok'];
}

// ── C. Trenger behandling ───────────────────────────────────────────────────

function amendo_oversikt_tall($n, $tekst = '') {
    return ['status' => $n > 0 ? 'mangler' : 'ok', 'antall' => (int) $n, 'tekst' => $tekst];
}

function amendo_oversikt_sjekk_b2b_soknader() {
    global $wpdb;
    return amendo_oversikt_tall((int) $wpdb->get_var("SELECT COUNT(DISTINCT user_id) FROM {$wpdb->usermeta} WHERE meta_key = '_b2b_status' AND meta_value = 'venter'"));
}

function amendo_oversikt_sjekk_faktura_konto() {
    $m = get_option('amendo_b2b_tellix_manuell', []);
    $n = 0;
    foreach (is_array($m) ? $m : [] as $r) if (in_array($r['grunn'] ?? '', ['fakturaadresse', 'fakturarobot'], true)) $n++;
    return amendo_oversikt_tall($n);
}

function amendo_oversikt_sjekk_tellix_ordre() {
    if (!amendo_oversikt_tellix_markerer()) return ['status' => 'skjult', 'tekst' => 'Gateway-pluginen markerer ikke ordrene'];
    $t = amendo_oversikt_tellix_tall();
    $r = amendo_oversikt_tall($t['ikke_sendt'], 'Betalt, siste 14 dager, eldre enn 30 minutter');
    if ($t['aldri'] > 0) {
        $r['linjer'][] = ['antall' => $t['aldri'], 'tekst' => 'med andre betalingsmåter — sendes aldri til Tellix', 'lenke' => amendo_oversikt_ordreliste(['amendo_tellix' => 'aldri'])];
        if ($r['status'] === 'ok') $r['status'] = 'info';
    }
    return $r;
}

function amendo_oversikt_sjekk_produkter() {
    $linjer = [];
    $sum = 0;
    foreach (['bilde' => 'uten bilde', 'pris' => 'uten pris', 'kategori' => 'uten kategori'] as $hva => $tekst) {
        $n = amendo_oversikt_produkter_mangler($hva);
        $sum += $n;
        if ($n > 0) $linjer[] = ['antall' => $n, 'tekst' => $tekst, 'lenke' => admin_url('edit.php?post_type=product&amendo_mangler=' . $hva)];
    }
    return ['status' => $sum > 0 ? 'mangler' : 'ok', 'antall' => $sum, 'linjer' => $linjer];
}

/**
 * Sesonger som vises lenger enn en avdeling kan ta imot bestillinger
 * (vis_til etter i dag + avdelingens «Kan bestilles inntil»), når det skjer
 * innen 14 dager. Stengte perioder som starter innen 14 dager: info.
 */
function amendo_oversikt_sjekk_frist() {
    $idag = amendo_oversikt_idag();
    $om14 = amendo_oversikt_dato_pluss(14);
    $linjer = [];
    foreach (amendo_sesong_alle() as $s) {
        if (($s['vis_til'] ?? '') === '' || amendo_sesong_status($s, $idag) === 'utlopt' || amendo_sesong_status($s, $idag) === 'aldri') continue;
        foreach (amendo_oversikt_avdelinger() as $a) {
            $grense = amendo_oversikt_dato_pluss(amendo_bestillingsvindu($a));
            if ($s['vis_til'] > $grense && $grense <= $om14) {
                $linjer[] = ['tekst' => sprintf('«%s» vises til %s, men %s kan bare bestilles til %s', $s['overskrift'] ?? $s['id'] ?? '', $s['vis_til'], trim((string) ($a['navn'] ?? '')) ?: 'en avdeling', $grense), 'lenke' => amendo_oversikt_url('sesong')];
            }
        }
    }
    $info = [];
    foreach (amendo_stengte_perioder() as $p) {
        $fra = (string) ($p['fra'] ?? '');
        if ($fra !== '' && $fra > $idag && $fra <= $om14) {
            $info[] = ['tekst' => sprintf('Stengt %s–%s (%s)', $fra, (string) ($p['til'] ?? ''), $p['avdeling'] !== '' ? $p['avdeling'] : 'alle avdelinger'), 'lenke' => amendo_oversikt_url('levering'), 'info' => true];
        }
    }
    $status = $linjer ? 'mangler' : ($info ? 'info' : 'ok');
    return ['status' => $status, 'antall' => count($linjer), 'linjer' => array_merge($linjer, $info)];
}

function amendo_oversikt_sjekk_sesong() {
    $idag = amendo_oversikt_idag();
    $om7 = amendo_oversikt_dato_pluss(7);
    $linjer = [];
    foreach (amendo_sesong_alle() as $s) {
        $navn = (string) ($s['overskrift'] ?? '');
        if (($s['vis_fra'] ?? '') !== '' && $s['vis_fra'] >= $idag && $s['vis_fra'] <= $om7) $linjer[] = ['tekst' => sprintf('«%s» starter %s', $navn, $s['vis_fra'])];
        if (($s['vis_til'] ?? '') !== '' && $s['vis_til'] >= $idag && $s['vis_til'] <= $om7) $linjer[] = ['tekst' => sprintf('«%s» slutter %s', $navn, $s['vis_til'])];
    }
    return ['status' => $linjer ? 'info' : 'ok', 'antall' => count($linjer), 'linjer' => $linjer];
}

function amendo_oversikt_sjekk_versjon() {
    $v = get_option('amendo_versjon_siste', null);
    if (!is_array($v) || empty($v['versjon'])) return ['status' => 'ukjent', 'antall' => 0, 'tekst' => 'Ikke sjekket ennå'];
    if (version_compare($v['versjon'], AMENDO_SETTINGS_VERSION, '>')) {
        return ['status' => 'mangler', 'antall' => 1, 'tekst' => sprintf('%s er ute (denne: %s)', $v['versjon'], AMENDO_SETTINGS_VERSION), 'lenke' => (string) ($v['url'] ?? '')];
    }
    return ['status' => 'ok', 'antall' => 0, 'tekst' => 'Siste versjon (' . AMENDO_SETTINGS_VERSION . ')'];
}

// ── Visning ─────────────────────────────────────────────────────────────────

add_action('amendo_admin_faner', function() {
    echo '<button type="button" class="amendo-tab" data-tab="oversikt">🏠 Oversikt</button>';
}, 1);

const AMENDO_OVERSIKT_MELDINGER = [
    'stengt'       => '✓ Nettbutikken er stengt for bestilling i perioden. Nettsiden oppdateres i løpet av et minutt.',
    'apnet'        => '✓ Nettbutikken er åpnet igjen.',
    'ugyldig_dato' => '⚠ Ikke stengt: velg en dato fra i dag og inntil ett år fram.',
    'valg'         => '✓ Lagret.',
];

add_action('amendo_admin_paneler', function() {
    $tving = isset($_GET['oppdater']);
    $res = amendo_oversikt_resultater($tving);
    $sjekker = amendo_oversikt_sjekker();
    $valg = amendo_oversikt_valg();
    $stengt = amendo_oversikt_stengt_status();
    $melding = AMENDO_OVERSIKT_MELDINGER[sanitize_key((string) ($_GET['oversikt'] ?? ''))] ?? '';
    ?>
    <div class="amendo-panel" id="tab-oversikt">
        <?php if ($melding !== ''): ?><div class="amendo-notice amendo-oversikt-melding"><?php echo esc_html($melding); ?></div><?php endif; ?>

        <div class="amendo-card" id="oversikt-status">
            <h2>Nettbutikken</h2>
            <?php if ($stengt['stengt_alle']): $p = $stengt['stengt_alle']; ?>
                <p class="amendo-oversikt-stengt"><span class="amendo-prikk amendo-prikk-rod"></span> <strong>Stengt for bestilling</strong> til og med <?php echo esc_html((string) $p['til']); ?><?php if (($p['label'] ?? '') !== ''): ?> («<?php echo esc_html((string) $p['label']); ?>»)<?php endif; ?></p>
                <?php if (($p['label'] ?? '') === AMENDO_OVERSIKT_STENGT_LABEL): ?>
                    <button type="submit" form="amendo-oversikt-steng" name="handling" value="apne" class="amendo-btn-secondary">Åpne igjen</button>
                <?php else: ?>
                    <a class="amendo-btn-secondary" href="<?php echo esc_url(amendo_oversikt_url('levering')); ?>">Endre stengte perioder</a>
                <?php endif; ?>
            <?php else: ?>
                <p class="amendo-oversikt-apen"><span class="amendo-prikk amendo-prikk-gronn"></span> <strong>Åpen</strong>
                <?php if ($stengt['stengte_avdelinger']): ?> — stengt i dag: <?php echo esc_html(implode(', ', $stengt['stengte_avdelinger'])); ?><?php endif; ?></p>
                <div class="amendo-oversikt-steng">
                    <label for="amendo_steng_til">Steng for bestilling til og med</label>
                    <input type="date" id="amendo_steng_til" name="steng_til" form="amendo-oversikt-steng" min="<?php echo esc_attr(amendo_oversikt_idag()); ?>" required>
                    <button type="submit" form="amendo-oversikt-steng" name="handling" value="steng" class="amendo-btn-secondary">Steng for bestilling til …</button>
                </div>
                <p class="field-help">Legger inn en stengt periode for alle avdelinger fra i dag. Nettsiden vises fortsatt, og kundene kan bestille til datoer etter perioden.</p>
            <?php endif; ?>
        </div>

        <div class="amendo-card" id="oversikt-idag">
            <h2>I dag</h2>
            <?php amendo_oversikt_idag_tabell($res['idag']); ?>
        </div>

        <div class="amendo-card" id="oversikt-c">
            <h2>Trenger behandling</h2>
            <?php amendo_oversikt_liste('C', $sjekker, $res['sjekker'], $valg); ?>
            <p class="field-help">Tallene er fra <?php echo esc_html(wp_date('H:i', (int) $res['tid'])); ?> og oppdateres hvert 5. minutt. <a href="<?php echo esc_url(amendo_oversikt_url('oversikt', ['oppdater' => 1])); ?>">Oppdater nå</a></p>
        </div>

        <div class="amendo-card" id="oversikt-snarveier">
            <h2>Snarveier</h2>
            <p class="amendo-snarveier">
                <a class="amendo-btn-secondary" href="<?php echo esc_url(admin_url('edit.php?post_type=product')); ?>">Produkter</a>
                <a class="amendo-btn-secondary" href="<?php echo esc_url(amendo_oversikt_ordreliste([])); ?>">Ordre</a>
                <a class="amendo-btn-secondary" href="<?php echo esc_url(amendo_modul_aktiv('b2b') ? amendo_oversikt_url('b2b') : admin_url('users.php?role=customer')); ?>"><?php echo amendo_modul_aktiv('b2b') ? 'Bedriftskunder' : 'Kunder'; ?></a>
                <a class="amendo-btn-secondary" href="<?php echo esc_url(amendo_oversikt_url('levering')); ?>">Levering &amp; Henting</a>
            </p>
        </div>

        <div class="amendo-card" id="oversikt-bygg">
            <h2>Nettsiden</h2>
            <p class="amendo-oversikt-bygg"><?php echo amendo_bygg_status_html(); ?></p>
        </div>

        <?php
        $a = array_filter($sjekker, function($s) { return $s['del'] === 'A'; });
        $ferdig = 0;
        foreach (array_keys($a) as $id) if (amendo_oversikt_er_ferdig($res['sjekker'][$id] ?? [], $valg[$id] ?? null)) $ferdig++;
        ?>
        <details class="amendo-card amendo-oversikt-oppsett" id="oversikt-a" <?php echo $ferdig < count($a) ? 'open' : ''; ?>>
            <summary><h2>Oppsett — <?php echo esc_html($ferdig . ' av ' . count($a)); ?> ferdig</h2></summary>
            <?php amendo_oversikt_liste('A', $sjekker, $res['sjekker'], $valg); ?>
        </details>

        <div class="amendo-card" id="oversikt-b">
            <h2>Sider som bør endres</h2>
            <?php amendo_oversikt_liste('B', $sjekker, $res['sjekker'], $valg); ?>
        </div>
    </div>
    <?php
}, 1);

add_action('amendo_admin_etter_skjema', function() {
    ?>
    <form id="amendo-oversikt-steng" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('amendo_oversikt_steng'); ?>
        <input type="hidden" name="action" value="amendo_oversikt_steng">
    </form>
    <form id="amendo-oversikt-valg" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('amendo_oversikt_valg'); ?>
        <input type="hidden" name="action" value="amendo_oversikt_valg">
    </form>
    <?php
});

function amendo_oversikt_er_ferdig(array $r, $valg) {
    return in_array($r['status'] ?? '', ['ok', 'skjult'], true) || is_array($valg);
}

function amendo_oversikt_idag_tabell(array $t) {
    $rader = [];
    foreach (amendo_oversikt_avdelinger() as $a) {
        $navn = trim((string) ($a['navn'] ?? ''));
        if ($navn !== '' && !isset($rader[$navn])) $rader[$navn] = [0, 0];
    }
    foreach (['ordre' => 0, 'hentinger' => 1] as $k => $i) {
        foreach ((array) ($t[$k] ?? []) as $sted => $n) {
            $sted = $sted === '' ? 'Levering / uten avdeling' : $sted;
            if (!isset($rader[$sted])) $rader[$sted] = [0, 0];
            $rader[$sted][$i] += (int) $n;
        }
    }
    if (!$rader) { echo '<p class="amendo-desc">Ingen avdelinger og ingen ordre i dag.</p>'; return; }
    ?>
    <table class="amendo-oversikt-idag">
        <thead><tr><th>Avdeling</th><th>Ordre i dag</th><th>Hentinger og leveringer i dag</th></tr></thead>
        <tbody>
        <?php foreach ($rader as $navn => [$o, $h]): ?>
            <tr data-avdeling="<?php echo esc_attr($navn); ?>"><td><?php echo esc_html($navn); ?></td><td class="amendo-tall-ordre"><?php echo (int) $o; ?></td><td class="amendo-tall-hent"><?php echo (int) $h; ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php
}

/** Én del av sjekklisten. Statusen står i data-status, så den kan testes. */
function amendo_oversikt_liste($del, array $sjekker, array $res, array $valg) {
    $brukere = [];
    echo '<ul class="amendo-sjekkliste" data-del="' . esc_attr($del) . '">';
    foreach ($sjekker as $id => $s) {
        if ($s['del'] !== $del) continue;
        $r = $res[$id] ?? ['status' => 'ukjent', 'antall' => null, 'tekst' => '', 'linjer' => []];
        if ($r['status'] === 'skjult' && $del !== 'C') continue;
        $v = is_array($valg[$id] ?? null) ? $valg[$id] : null;
        $status = $r['status'];
        if ($v && !in_array($status, ['ok', 'skjult'], true)) $status = $v['valg'];
        $ikon = ['ok' => '✓', 'mangler' => $del === 'C' ? '●' : '✗', 'ukjent' => '?', 'info' => 'ℹ', 'skjult' => '–', 'ferdig' => '✓', 'ikke_aktuelt' => '–'][$status] ?? '?';
        $lenke = (string) ($r['lenke'] ?? '') ?: (string) $s['lenke'];
        ?>
        <li class="amendo-sjekk amendo-sjekk-<?php echo esc_attr($status); ?>" data-sjekk="<?php echo esc_attr($id); ?>" data-status="<?php echo esc_attr($status); ?>"<?php if ($r['antall'] !== null): ?> data-antall="<?php echo (int) $r['antall']; ?>"<?php endif; ?>>
            <span class="amendo-sjekk-ikon"><?php echo esc_html($ikon); ?></span>
            <?php if ($del === 'C' && $r['antall'] !== null): ?><span class="amendo-sjekk-antall"><?php echo (int) $r['antall']; ?></span><?php endif; ?>
            <span class="amendo-sjekk-tittel"><?php echo esc_html($s['tittel']); ?></span>
            <?php if ($status === 'skjult'): ?>
                <span class="amendo-sjekk-tekst"><?php echo esc_html($r['tekst'] !== '' ? $r['tekst'] : 'Ikke i bruk (modulen er av)'); ?></span>
            <?php else: ?>
                <?php if ($r['tekst'] !== ''): ?><span class="amendo-sjekk-tekst"><?php echo esc_html($r['tekst']); ?></span><?php endif; ?>
                <?php if ($v):
                    if (!isset($brukere[$v['av']])) { $u = get_userdata((int) $v['av']); $brukere[$v['av']] = $u ? $u->display_name : ''; } ?>
                    <span class="amendo-sjekk-tekst">Markert som «<?php echo esc_html($v['valg'] === 'ferdig' ? 'Ferdig' : 'Ikke aktuelt'); ?>»<?php echo $brukere[$v['av']] !== '' ? ' av ' . esc_html($brukere[$v['av']]) : ''; ?>, <?php echo esc_html(wp_date('j.n.Y', (int) $v['tid'])); ?></span>
                <?php endif; ?>
                <?php if ($lenke !== '' && !in_array($status, ['ok', 'ferdig', 'ikke_aktuelt'], true)): ?><a class="amendo-sjekk-lenke" href="<?php echo esc_url($lenke); ?>">Gå til →</a><?php endif; ?>
                <?php if (!empty($s['manuell']) && $r['status'] !== 'ok'): ?>
                    <span class="amendo-sjekk-valg">
                    <?php if ($v): ?>
                        <button type="submit" form="amendo-oversikt-valg" name="valg[<?php echo esc_attr($id); ?>]" value="angre" class="button-link">Angre</button>
                    <?php else: ?>
                        <button type="submit" form="amendo-oversikt-valg" name="valg[<?php echo esc_attr($id); ?>]" value="ferdig" class="button-link">Ferdig</button>
                        <button type="submit" form="amendo-oversikt-valg" name="valg[<?php echo esc_attr($id); ?>]" value="ikke_aktuelt" class="button-link">Ikke aktuelt</button>
                    <?php endif; ?>
                    </span>
                <?php endif; ?>
                <?php if (!empty($r['linjer'])): ?>
                    <ul class="amendo-sjekk-linjer">
                    <?php foreach ($r['linjer'] as $l): ?>
                        <li<?php echo !empty($l['info']) ? ' class="amendo-sjekk-info"' : ''; ?>>
                            <?php if (isset($l['antall'])): ?><strong><?php echo (int) $l['antall']; ?></strong> <?php endif; ?><?php echo esc_html((string) ($l['tekst'] ?? '')); ?>
                            <?php if (!empty($l['lenke'])): ?> <a href="<?php echo esc_url((string) $l['lenke']); ?>">Vis →</a><?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            <?php endif; ?>
        </li>
        <?php
    }
    echo '</ul>';
}
