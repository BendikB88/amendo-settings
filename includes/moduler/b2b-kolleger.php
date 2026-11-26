<?php
/**
 * GET /b2b/kolleger/{user_id} (1.4.50). Del av B2B-modulen: lastes bare når
 * B2B er på, så ruten finnes ikke (404) når modulen er av.
 *
 * Alle kontoer med samme `billing_org_number` som brukeren — brukeren selv
 * med — sortert på ID, høyst 200:
 *
 *     200 { orgnr: "911222333" | null,
 *           kolleger: [{ id, navn, epost, rolle, siste_ordre }],
 *           avkortet: bool }                  (true = flere enn 200)
 *
 *   navn         fornavn + etternavn, ellers fakturanavnet, ellers visningsnavnet
 *   rolle        første WordPress-rolle (`customer` …), eller null
 *   siste_ordre  opprettelsestidspunktet (ISO 8601, butikkens tidssone) for den
 *                nyeste BETALTE ordren — processing, completed, on-hold, som
 *                grensen per kunde i kupong (1.4.10) — eller null. Ventende,
 *                feilede og kansellerte ordrer, utkast og papirkurv teller ikke.
 *
 * Har brukeren ikke et gyldig org.nr (ni siffer) i `billing_org_number`, eller
 * finnes ikke brukeren, er svaret `orgnr: null, kolleger: []`. Bare
 * `billing_org_number` teller — det er godkjenningen (se b2b.php). En søknad
 * som venter (`_orgnr_soknad`) eller er avvist (`_b2b_avvist_orgnr`) gir
 * ingen kolleger og er heller ikke kollega.
 *
 * ⚠⚠ Ett oppslag rett mot usermeta på (meta_key, meta_value) — indeksert, ingen
 * skanning av brukerne — så én spørring for kontoene og metaen deres
 * (cache_users) og én for ordredatoene, uansett hvor mange det er. Org.nr kan
 * være lagret med mellomrom (flyttingen fra b2bwhs leser billing som det står),
 * så de to skrivemåtene «911222333» og «911 222 333» og brukerens egen verdi
 * slås opp, og hvert treff sjekkes etter rensing.
 *
 * ⚠⚠ FORUTSETNING: ruten gir navn og e-post på andre kunder. Den kalles BARE
 * fra frontendens server for en innlogget bedriftskunde (samme innsyn som
 * ordrene til alle med samme org.nr, se b2b.php), bak fail-closed
 * X-Amendo-Secret. Ikke kall den med et bruker-ID fra nettleseren.
 * Ingen logging. Ingen Tellix-kall.
 */

if (!defined('ABSPATH')) exit;

const AMENDO_KOLLEGER_MAKS = 200;

add_action('rest_api_init', function() {
    register_rest_route('amendo-settings/v1', '/b2b/kolleger/(?P<user_id>\d+)', [
        'methods'             => 'GET',
        'callback'            => 'amendo_b2b_kolleger_rest',
        'permission_callback' => 'amendo_bedrift_sok_tilgang',
    ]);
});

function amendo_b2b_kolleger_rest(WP_REST_Request $req) {
    return amendo_b2b_kolleger((int) $req['user_id']);
}

/** Svaret over, for bruker-ID-en. */
function amendo_b2b_kolleger($bruker_id) {
    global $wpdb;
    $tom = ['orgnr' => null, 'kolleger' => [], 'avkortet' => false];
    if ($bruker_id <= 0 || !get_userdata($bruker_id)) return $tom;
    $raa   = (string) get_user_meta($bruker_id, 'billing_org_number', true);
    $orgnr = amendo_b2b_orgnr($raa);
    if (strlen($orgnr) !== 9) return $tom;

    $former = array_values(array_unique([$orgnr, substr($orgnr, 0, 3) . ' ' . substr($orgnr, 3, 3) . ' ' . substr($orgnr, 6), $raa]));
    $plass  = implode(',', array_fill(0, count($former), '%s'));
    $ider = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
        "SELECT DISTINCT user_id FROM {$wpdb->usermeta} WHERE meta_key = 'billing_org_number' AND meta_value IN ($plass) ORDER BY user_id ASC LIMIT %d",
        array_merge($former, [AMENDO_KOLLEGER_MAKS + 1])
    )));
    $avkortet = count($ider) > AMENDO_KOLLEGER_MAKS;
    $ider = array_slice($ider, 0, AMENDO_KOLLEGER_MAKS);
    if (!$ider) return $tom;

    cache_users($ider);
    $sist = amendo_b2b_kolleger_siste_ordre($ider);
    $ut = [];
    foreach ($ider as $id) {
        $u = get_userdata($id);
        if (!$u || amendo_b2b_orgnr(get_user_meta($id, 'billing_org_number', true)) !== $orgnr) continue;
        $navn = trim($u->first_name . ' ' . $u->last_name);
        if ($navn === '') $navn = trim(get_user_meta($id, 'billing_first_name', true) . ' ' . get_user_meta($id, 'billing_last_name', true));
        if ($navn === '') $navn = (string) $u->display_name;
        $ut[] = [
            'id'          => $id,
            'navn'        => $navn,
            'epost'       => (string) $u->user_email,
            'rolle'       => $u->roles ? (string) reset($u->roles) : null,
            'siste_ordre' => isset($sist[$id]) ? get_date_from_gmt($sist[$id], 'c') : null,
        ];
    }
    return ['orgnr' => $orgnr, 'kolleger' => $ut, 'avkortet' => $avkortet];
}

/**
 * [bruker-ID => GMT-tidspunktet for den nyeste betalte ordren], i én spørring
 * mot tabellen lagringsmåten bruker (HPOS eller innlegg — se includes/ordrer.php).
 */
function amendo_b2b_kolleger_siste_ordre(array $ider) {
    global $wpdb;
    if (!$ider) return [];
    $statuser = ['wc-processing', 'wc-completed', 'wc-on-hold'];
    $pi = implode(',', array_fill(0, count($ider), '%d'));
    $ps = implode(',', array_fill(0, count($statuser), '%s'));
    $rader = amendo_ordrer_hpos()
        ? $wpdb->get_results($wpdb->prepare(
            "SELECT customer_id AS bruker, MAX(date_created_gmt) AS tid FROM {$wpdb->prefix}wc_orders
             WHERE type = 'shop_order' AND customer_id IN ($pi) AND status IN ($ps) GROUP BY customer_id",
            array_merge($ider, $statuser)))
        : $wpdb->get_results($wpdb->prepare(
            "SELECT CAST(pm.meta_value AS UNSIGNED) AS bruker, MAX(p.post_date_gmt) AS tid FROM {$wpdb->posts} p
             JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_customer_user'
             WHERE p.post_type = 'shop_order' AND pm.meta_value IN (" . implode(',', array_fill(0, count($ider), '%s')) . ") AND p.post_status IN ($ps) GROUP BY pm.meta_value",
            array_merge(array_map('strval', $ider), $statuser)));
    $ut = [];
    foreach ($rader ?: [] as $r) {
        if ($r->tid && $r->tid !== '0000-00-00 00:00:00') $ut[(int) $r->bruker] = (string) $r->tid;
    }
    return $ut;
}
