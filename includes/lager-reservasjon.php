<?php
/**
 * Lagerreservasjon for headless-kassen (1.4.59, kontrakten med retail-malen,
 * godkjent av Bendik 22.12.2026).
 *
 * HVORFOR: kassen lager ordren med wc/v3/orders (pending, `_nextjs_kasse`), og
 * REST-ordrer reserverer ingenting. Lageret trekkes først ved payment_complete,
 * så to kunder kunne betale for det siste eksemplaret av en unik vare.
 *
 * ── POST /amendo-settings/v1/reserver { ordre_id, ordrenokkel } ────────────
 * Header X-Amendo-Kasse-Secret (som /frakt; tom secret = 503, feil = 403).
 * FASTE OG ULIKE SVAR (kontrakten, Bendik 22.12.2026) — nettsiden velger selv
 * hva som stopper kjøpet (standard: 409 og 503 stopper, andre feil slipper det
 * videre med en linje i loggen):
 *   200 { reservert_til: ISO 8601, varer: [{ product_id, variation_id, antall }] }
 *       — også når det ikke er noe å reservere: varer: []
 *   409 { code: amendo_lager_ikke_nok, message, error, avviste_varer: [{ product_id,
 *         variation_id, grunn: "ikke_paa_lager", navn, onsket, tilgjengelig }] }
 *       — 409 brukes BARE for ikke nok på lager
 *   503 { code: amendo_lager_opptatt } + Retry-After: 1 — låsen ble ikke ledig på 8 s
 *   400 { code: amendo_reserver_ukjent } — ukjent ordre / feil ordrenøkkel / ikke fra kassen
 *   400 { code: amendo_reserver_ikke_ubetalt } — ordren venter ikke på betaling
 *   403 { code: amendo_ingen_tilgang } — feil eller manglende secret
 *   503 { code: amendo_kasse_secret_mangler } — kasse-secreten er ikke satt i butikken
 *   ⚠ Aldri 404 fra ruten: 404 betyr at ruten ikke finnes (eldre versjon).
 * Kalles etter hver POST og PUT av ordren. Reservasjonen er ordren SLIK DEN ER
 * LAGRET: radene for ordren byttes ut hver gang (fjernede linjer forsvinner).
 * Varighet: «Reservasjon ved ordre» (standard 10 min); fornyes ved hvert kall.
 *
 * ── Før betaling ───────────────────────────────────────────────────────────
 * /adyen-betal, /adyen-session (Klarna, ordre-ID i `reference`) og
 * /gateway-redirect kaller amendo_lager_for_betaling(): BARE for ordrer som er
 * reservert med /reserver (`_amendo_lager_reservert`), andre som før. Samme
 * utregning, forlenget til «Reservasjon ved betaling» (standard 30 min);
 * mangler det, 409 som over og ingen betaling startes.
 *
 * ── Betalt etter at reservasjonen løp ut ───────────────────────────────────
 * payment_complete() på en reservert ordre der ledig < antall: «On hold» i
 * stedet for «Behandler», lageret IKKE trukket (som 1.4.56), `_lager_mangler`
 * = '1', notat og e-post til butikken. Kortrutene svarer `lager_mangler: true`.
 *
 * ── TALLET: tilgjengelig − reservert av andre = ledig ──────────────────────
 * tilgjengelig: amendo_lager_tilgjengelig() — WooCommerce sitt lager lest
 * GJENNOM PRODUKTOBJEKTET (lagerstyring uten restordre = get_stock_quantity(),
 * ellers ubegrenset = null, ikke is_purchasable() eller ikke is_in_stock() = 0),
 * så butikkens egne filtre
 * på lageret gjelder av seg selv, som i wc/v3 (Bendik 22.12.2026). Det som
 * ikke dekkes, overstyres med filteret `amendo_lager_tilgjengelig`
 * ($antall ?int, $id, WC_Product). `/lager/storrelser` bruker
 * amendo_lager_tilgjengelig_mange() (samme regel med forhåndslastede poster,
 * og filteret `amendo_lager_tilgjengelig_mange` til slutt). ID-en er den
 * lageret styres på (`get_stock_managed_by_id()`).
 *
 * reservert: wc_reserved_stock — WooCommerce sin egen tabell, så kassen i
 * WooCommerce og Store API ser våre reservasjoner, og vi ser deres. Bare
 * rader for ordrer som venter på betaling og ikke har løpt ut (`expires >
 * NOW()`, databasens klokke — samme som WooCommerce). ⚠ VI bruker IKKE
 * WooCommerce sin ReserveStock: den leser `_stock` rett i SQL og ville ikke
 * sett et annet lagerfelt.
 *
 * Det samme tallet brukes i /reserver, sjekken før betaling, betalt etter
 * utløp, /frakt (`ordre_id` holder ordrens egen reservasjon utenfor) og
 * /lager/storrelser.
 *
 * ── LÅSEN ──────────────────────────────────────────────────────────────────
 * Én rad per vare i options (`amendo_lager_las_<id>`), skrevet med en VANLIG
 * INSERT: unik nøkkel = bare én får den, i MySQL og i SQLite (testene).
 * Verdien er utløpstid + tilfeldig nøkkel; en lås eldre enn
 * AMENDO_LAGER_LAS_SEK løper ut og kan tas av neste. Slippes i finally og ved
 * shutdown (fatal feil). Ikke add_option(): den bruker ON DUPLICATE KEY UPDATE
 * og kan svare «ja» til to.
 *
 * Frigis: WooCommerce sletter radene ved behandler/on-hold/fullført/avbrutt og
 * payment_complete; vi i tillegg ved failed, papirkurv og sletting.
 */

if (!defined('ABSPATH')) exit;

const AMENDO_LAGER_RES_ORDRE_MIN   = 10;
const AMENDO_LAGER_RES_BETALING_MIN = 30;
const AMENDO_LAGER_LAS_SEK  = 5;   // en lås løper ut av seg selv etter så mange sekunder
const AMENDO_LAGER_LAS_VENT = 8;   // så lenge et kall venter på en lås før det gir opp (503)
const AMENDO_LAGER_UTLOPT_JOBB = 'amendo_lager_reservasjon_utlopt';

// ── Innstillinger ───────────────────────────────────────────────────────────

/** Minutter for 'ordre' eller 'betaling', 1–240. */
function amendo_lager_reservasjon_minutter($hva) {
    $opt = $hva === 'betaling' ? 'amendo_lager_res_betaling_min' : 'amendo_lager_res_ordre_min';
    $std = $hva === 'betaling' ? AMENDO_LAGER_RES_BETALING_MIN : AMENDO_LAGER_RES_ORDRE_MIN;
    $v = get_option($opt, '');
    return (is_numeric($v) && (int) $v >= 1 && (int) $v <= 240) ? (int) $v : $std;
}

function amendo_lager_reservasjon_rens_minutter($v) {
    if (!is_scalar($v) || !preg_match('/^\s*\d+\s*$/', (string) $v)) return null;
    $v = (int) $v;
    return ($v >= 1 && $v <= 240) ? $v : null;
}

add_action('amendo_lagre_innstillinger', function(array $post) {
    foreach (['lager_res_ordre_min' => 'amendo_lager_res_ordre_min', 'lager_res_betaling_min' => 'amendo_lager_res_betaling_min'] as $felt => $opt) {
        if (!array_key_exists($felt, $post)) continue; // ikke sendt = urørt
        $v = trim((string) (is_scalar($post[$felt]) ? $post[$felt] : ''));
        if ($v === '') { delete_option($opt); continue; } // tomt = standard
        $ren = amendo_lager_reservasjon_rens_minutter($v);
        if ($ren !== null) update_option($opt, $ren, false);
    }
});

/** Kortet i Butikk (etter kasse-secretene). */
function amendo_lager_reservasjon_kort() {
    $o = get_option('amendo_lager_res_ordre_min', '');
    $b = get_option('amendo_lager_res_betaling_min', '');
    ?>
    <div class="amendo-card" id="lager-reservasjon">
        <h2>Lagerreservasjon i kassen</h2>
        <p class="amendo-desc">Når nettsiden lager en ordre, holdes varene av for kunden en kort stund, så to kunder ikke kan betale for det siste eksemplaret. Reservasjonen løper ut av seg selv, og slippes med en gang når ordren avbrytes.</p>
        <div class="amendo-grid-2">
            <div class="amendo-field">
                <label for="lager_res_ordre_min">Reservasjon ved ordre (minutter)</label>
                <input type="number" min="1" max="240" step="1" id="lager_res_ordre_min" name="lager_res_ordre_min" value="<?php echo esc_attr((string) $o); ?>" placeholder="<?php echo (int) AMENDO_LAGER_RES_ORDRE_MIN; ?>">
                <p class="field-help">Fra ordren lages til betalingen starter. Tomt = <?php echo (int) AMENDO_LAGER_RES_ORDRE_MIN; ?>.</p>
            </div>
            <div class="amendo-field">
                <label for="lager_res_betaling_min">Reservasjon ved betaling (minutter)</label>
                <input type="number" min="1" max="240" step="1" id="lager_res_betaling_min" name="lager_res_betaling_min" value="<?php echo esc_attr((string) $b); ?>" placeholder="<?php echo (int) AMENDO_LAGER_RES_BETALING_MIN; ?>">
                <p class="field-help">Forlenges til dette når kunden starter betalingen. Tomt = <?php echo (int) AMENDO_LAGER_RES_BETALING_MIN; ?>.</p>
            </div>
        </div>
    </div>
    <?php
}

// ── Tilgjengelig ────────────────────────────────────────────────────────────

/** ?int: null = ubegrenset. $produkt er varen lageret styres på, eller en variant av den. */
function amendo_lager_tilgjengelig(WC_Product $produkt) {
    $id = (int) $produkt->get_stock_managed_by_id();
    $styrt = $id === (int) $produkt->get_id() ? $produkt : (wc_get_product($id) ?: $produkt);
    // Ikke kjøpbar = 0 (Bendik 22.12.2026): en butikk kan ha lageret fra kassesystemet i
    // get_stock_quantity()/is_in_stock() og styre salget med is_purchasable().
    if (!$produkt->is_purchasable() || !$produkt->is_in_stock()) $antall = 0;
    elseif ($styrt->managing_stock() && !$styrt->backorders_allowed()) $antall = max(0, (int) $styrt->get_stock_quantity());
    else $antall = null;
    // ⚠ En feil i butikkens filter skal aldri bli 0 (= utsolgt, kjøpet stoppes): kaster
    // filteret, eller gir det noe som ikke er null eller et tall, gjelder standardtallet.
    try {
        $fra_filter = apply_filters('amendo_lager_tilgjengelig', $antall, $id, $produkt);
        if ($fra_filter === null || is_int($fra_filter) || (is_numeric($fra_filter) && !is_bool($fra_filter))) $antall = $fra_filter;
    } catch (\Throwable $e) {
        // standardtallet står
    }
    return $antall === null ? null : max(0, (int) $antall);
}

/**
 * [$id => ?int] for mange varer (ID-ene lageret styres på).
 *
 * ⚠ GJENNOM PRODUKTOBJEKTET, som amendo_lager_tilgjengelig() (Bendik
 * 22.12.2026): get_stock_quantity(), is_in_stock() og managing_stock() går
 * gjennom WooCommerce sine filtre, så butikkens egne lagerfiltre gjelder uten
 * ekstra kode — det er slik wc/v3 viser riktig lager hos en butikk med eget
 * lagerfelt. Postene, metaen og termene hentes først i noen få spørringer
 * (_prime_post_caches), så wc_get_product() per vare ikke koster spørringer.
 * `amendo_lager_tilgjengelig_mange` kan overstyre resultatet til slutt.
 */
function amendo_lager_tilgjengelig_mange(array $ider) {
    $ider = array_values(array_unique(array_filter(array_map('intval', $ider))));
    if (!$ider) return [];
    $kart = [];
    foreach (array_chunk($ider, 500) as $bit) {
        _prime_post_caches($bit, true, true);
        $foreldre = [];
        foreach ($bit as $id) {
            $post = get_post($id);
            if ($post && $post->post_parent) $foreldre[] = (int) $post->post_parent;
        }
        if ($foreldre) _prime_post_caches(array_values(array_unique($foreldre)), true, true);
        foreach ($bit as $id) {
            $p = wc_get_product($id);
            $kart[$id] = $p ? amendo_lager_tilgjengelig($p) : null;
        }
    }
    // Som enkeltfilteret: kast eller verdier som ikke er null/tall = tallet over står.
    try {
        $fra_filter = apply_filters('amendo_lager_tilgjengelig_mange', $kart, $ider);
        if (is_array($fra_filter)) {
            foreach ($ider as $id) {
                if (!array_key_exists($id, $fra_filter)) continue;
                $v = $fra_filter[$id];
                if ($v === null || is_int($v) || (is_numeric($v) && !is_bool($v))) $kart[$id] = $v;
            }
        }
    } catch (\Throwable $e) {
        // tallene over står
    }
    foreach ($kart as $id => $v) $kart[$id] = $v === null ? null : max(0, (int) $v);
    return $kart;
}

// ── Reservert ───────────────────────────────────────────────────────────────

function amendo_lager_hpos() {
    return class_exists('Automattic\WooCommerce\Utilities\OrderUtil') && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
}

/** [$id => antall] reservert på ventende ordrer som ikke har løpt ut, uten $unntatt. */
function amendo_lager_reservert(array $ider, $unntatt = 0) {
    global $wpdb;
    $ider = array_values(array_unique(array_filter(array_map('intval', $ider))));
    if (!$ider) return [];
    $tabell = $wpdb->prefix . 'wc_reserved_stock';
    if (amendo_lager_hpos()) {
        $join = "{$wpdb->prefix}wc_orders o ON o.id = r.order_id";
        $status = "o.status IN ('wc-checkout-draft', 'wc-pending')";
    } else {
        $join = "{$wpdb->posts} o ON o.ID = r.order_id";
        $status = "o.post_status IN ('wc-checkout-draft', 'wc-pending')";
    }
    $hvor = ' AND r.product_id IN (' . implode(',', $ider) . ')';
    $rader = $wpdb->get_results($wpdb->prepare(
        "SELECT r.product_id, SUM(r.stock_quantity) AS antall FROM $tabell r INNER JOIN $join
         WHERE $status AND r.expires > NOW() AND r.order_id != %d$hvor GROUP BY r.product_id",
        (int) $unntatt
    ));
    $ut = [];
    foreach ((array) $rader as $r) $ut[(int) $r->product_id] = (int) $r->antall;
    return $ut;
}

/** Ledig for én vare (ubegrenset = null). */
function amendo_lager_ledig(WC_Product $produkt, $unntatt = 0) {
    $t = amendo_lager_tilgjengelig($produkt);
    if ($t === null) return null;
    $id = (int) $produkt->get_stock_managed_by_id();
    return $t - (int) (amendo_lager_reservert([$id], $unntatt)[$id] ?? 0);
}

// ── Låsen ───────────────────────────────────────────────────────────────────

/** Tar låsene for ID-ene (sortert, så to kall aldri venter på hverandre i kryss). [navn => verdi] eller null. */
function amendo_lager_las(array $ider) {
    global $wpdb;
    sort($ider);
    $tatt = [];
    $frist = microtime(true) + (float) apply_filters('amendo_lager_las_vent', AMENDO_LAGER_LAS_VENT);
    foreach ($ider as $id) {
        $navn = 'amendo_lager_las_' . (int) $id;
        while (true) {
            $verdi = (time() + AMENDO_LAGER_LAS_SEK) . ':' . wp_generate_password(12, false);
            $gammel = $wpdb->suppress_errors(true);
            $ok = $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $navn, $verdi));
            $wpdb->suppress_errors($gammel);
            if ($ok) { $tatt[$navn] = $verdi; break; }
            // Løpt ut? Slett akkurat den verdien (en annen kan ha tatt den i mellomtiden).
            $naa = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $navn));
            if ($naa !== null && (int) $naa < time()) {
                $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $navn, $naa));
                continue;
            }
            if (microtime(true) > $frist) { amendo_lager_las_opp($tatt); return null; }
            usleep(50000);
        }
    }
    $GLOBALS['amendo_lager_laste'] = ($GLOBALS['amendo_lager_laste'] ?? []) + $tatt;
    return $tatt;
}

function amendo_lager_las_opp(array $tatt) {
    global $wpdb;
    foreach ($tatt as $navn => $verdi) {
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $navn, $verdi));
        unset($GLOBALS['amendo_lager_laste'][$navn]);
    }
}

// Fatal feil midt i: låsene slippes likevel (og ellers etter AMENDO_LAGER_LAS_SEK).
register_shutdown_function(function() {
    if (!empty($GLOBALS['amendo_lager_laste'])) amendo_lager_las_opp($GLOBALS['amendo_lager_laste']);
});

// ── Reservere ───────────────────────────────────────────────────────────────

/** Linjene som trenger reservasjon: [styrt_id => [ antall, linjer[] ]]. */
function amendo_lager_ordre_behov(WC_Order $ordre) {
    $behov = [];
    foreach ($ordre->get_items('line_item') as $linje) {
        $antall = (int) $linje->get_quantity();
        $produkt = $antall > 0 ? $linje->get_product() : null;
        if (!$produkt instanceof WC_Product) continue;
        $id = (int) $produkt->get_stock_managed_by_id();
        $behov[$id]['antall'] = ($behov[$id]['antall'] ?? 0) + $antall;
        $behov[$id]['linjer'][] = ['linje' => $linje, 'produkt' => $produkt, 'antall' => $antall];
    }
    return $behov;
}

/**
 * Reserverer ordrens varer i $minutter. Låst per vare mens det sjekkes og skrives.
 * → ['ok' => true, 'til' => unix, 'varer' => [...]] | ['ok' => false, 'avviste' => [...]] | ['ok' => false, 'opptatt' => true]
 */
function amendo_lager_reserver_ordre(WC_Order $ordre, $minutter) {
    global $wpdb;
    $tabell = $wpdb->prefix . 'wc_reserved_stock';
    $behov = amendo_lager_ordre_behov($ordre);

    // Tilgjengelig per styrt vare; ubegrenset trenger ingen reservasjon.
    $tilgj = [];
    foreach ($behov as $id => $b) {
        $t = amendo_lager_tilgjengelig($b['linjer'][0]['produkt']);
        if ($t !== null) $tilgj[$id] = $t;
    }

    $las = amendo_lager_las(array_keys($tilgj));
    if ($las === null) return ['ok' => false, 'opptatt' => true];
    try {
        $andre = $tilgj ? amendo_lager_reservert(array_keys($tilgj), $ordre->get_id()) : [];
        do_action('amendo_lager_las_holdt', array_keys($tilgj), $ordre); // testene: samtidighet og feil mens låsen holdes
        $avviste = [];
        foreach ($tilgj as $id => $t) {
            $ledig = $t - (int) ($andre[$id] ?? 0);
            if ($ledig >= $behov[$id]['antall']) continue;
            foreach ($behov[$id]['linjer'] as $l) {
                $p = $l['produkt'];
                $avviste[] = [
                    'product_id'   => $p->is_type('variation') ? (int) $p->get_parent_id() : (int) $p->get_id(),
                    'variation_id' => $p->is_type('variation') ? (int) $p->get_id() : 0,
                    'grunn'        => 'ikke_paa_lager',
                    'navn'         => wp_strip_all_tags($l['linje']->get_name()),
                    'onsket'       => (int) $l['antall'],
                    'tilgjengelig' => max(0, $ledig),
                ];
            }
        }

        $wpdb->delete($tabell, ['order_id' => $ordre->get_id()]);
        if ($avviste) return ['ok' => false, 'avviste' => $avviste];

        $db_naa = (string) $wpdb->get_var('SELECT NOW()');
        $db_unix = strtotime($db_naa . ' UTC');
        $utloper = gmdate('Y-m-d H:i:s', $db_unix + 60 * (int) $minutter);
        $varer = [];
        foreach ($tilgj as $id => $t) {
            $wpdb->insert($tabell, ['order_id' => $ordre->get_id(), 'product_id' => $id, 'stock_quantity' => $behov[$id]['antall'], 'timestamp' => $db_naa, 'expires' => $utloper]);
            foreach ($behov[$id]['linjer'] as $l) {
                $p = $l['produkt'];
                $varer[] = [
                    'product_id'   => $p->is_type('variation') ? (int) $p->get_parent_id() : (int) $p->get_id(),
                    'variation_id' => $p->is_type('variation') ? (int) $p->get_id() : 0,
                    'antall'       => (int) $l['antall'],
                ];
            }
        }
    } finally {
        amendo_lager_las_opp($las);
    }

    $til = time() + 60 * (int) $minutter;
    $ordre->update_meta_data('_amendo_lager_reservert', '1');
    $ordre->update_meta_data('_amendo_lager_reservert_til', $til);
    $ordre->save_meta_data();
    if ($varer) {
        amendo_lager_reservasjon_endret();
        wp_schedule_single_event($til + 5, AMENDO_LAGER_UTLOPT_JOBB, [(int) $ordre->get_id(), $til]);
    }
    return ['ok' => true, 'til' => $til, 'varer' => $varer];
}

/** /lager/storrelser skal se endringen. */
function amendo_lager_reservasjon_endret() {
    if (function_exists('amendo_lager_storrelser_utdatert')) amendo_lager_storrelser_utdatert();
}
add_action(AMENDO_LAGER_UTLOPT_JOBB, 'amendo_lager_reservasjon_endret');

function amendo_lager_avvist_svar(array $avviste) {
    return new WP_REST_Response([
        'code'          => 'amendo_lager_ikke_nok',
        'message'       => 'Ikke nok på lager.',
        'error'         => 'Ikke nok på lager',
        'avviste_varer' => array_values($avviste),
    ], 409);
}

function amendo_lager_opptatt_svar() {
    $r = new WP_REST_Response(['code' => 'amendo_lager_opptatt', 'message' => 'Lageret er opptatt. Prøv igjen.', 'error' => 'Lageret er opptatt'], 503);
    $r->header('Retry-After', '1');
    return $r;
}

// ── POST /reserver ──────────────────────────────────────────────────────────

add_action('rest_api_init', function() {
    register_rest_route('amendo-settings/v1', '/reserver', [
        'methods'             => 'POST',
        'callback'            => 'amendo_lager_reserver_rest',
        'permission_callback' => 'amendo_lager_reserver_tilgang',
    ]);
});

function amendo_lager_reserver_tilgang(WP_REST_Request $request) {
    $secret = (string) get_option('amendo_kasse_secret', '');
    if ($secret === '') return new WP_Error('amendo_kasse_secret_mangler', 'Kassens secret er ikke satt i Amendo-admin.', ['status' => 503]);
    if (!hash_equals($secret, (string) $request->get_header('X-Amendo-Kasse-Secret'))) {
        return new WP_Error('amendo_ingen_tilgang', 'Ugyldig secret.', ['status' => 403]);
    }
    return true;
}

function amendo_lager_reserver_rest(WP_REST_Request $request) {
    $p = $request->get_json_params();
    $p = is_array($p) ? $p : [];
    $id = is_numeric($p['ordre_id'] ?? null) ? (int) $p['ordre_id'] : 0;
    $nokkel = is_string($p['ordrenokkel'] ?? null) ? $p['ordrenokkel'] : '';
    $ordre = $id > 0 ? wc_get_order($id) : null;
    // Samme svar for ukjent ordre, feil nøkkel og ordre som ikke er fra kassen.
    if (!$ordre instanceof WC_Order || $ordre instanceof WC_Order_Refund || $nokkel === ''
        || !hash_equals((string) $ordre->get_order_key(), $nokkel) || $ordre->get_meta('_nextjs_kasse') !== '1') {
        return new WP_REST_Response(['code' => 'amendo_reserver_ukjent', 'message' => 'Fant ikke ordren.'], 400);
    }
    if (!$ordre->has_status('pending') || $ordre->get_date_paid()) {
        return new WP_REST_Response(['code' => 'amendo_reserver_ikke_ubetalt', 'message' => 'Ordren venter ikke på betaling.'], 400);
    }
    $r = amendo_lager_reserver_ordre($ordre, amendo_lager_reservasjon_minutter('ordre'));
    if (!empty($r['opptatt'])) return amendo_lager_opptatt_svar();
    if (!$r['ok']) return amendo_lager_avvist_svar($r['avviste']);
    return new WP_REST_Response(['reservert_til' => wp_date('c', $r['til']), 'varer' => $r['varer']], 200);
}

// ── Før betaling ────────────────────────────────────────────────────────────

/** null = gå videre, ellers et svar (409/503) som skal sendes i stedet for betalingen. */
function amendo_lager_for_betaling($ordre) {
    if (!$ordre instanceof WC_Order || $ordre->get_meta('_amendo_lager_reservert') !== '1') return null;
    if (!$ordre->has_status('pending')) return null; // betalt eller avbrutt: rutens egen sjekk avgjør
    $r = amendo_lager_reserver_ordre($ordre, amendo_lager_reservasjon_minutter('betaling'));
    if (!empty($r['opptatt'])) return amendo_lager_opptatt_svar();
    if (!$r['ok']) {
        $ordre->add_order_note('Betalingen ble ikke startet: ikke nok på lager (' . implode(', ', array_map(function($a) {
            return $a['navn'] . ' × ' . $a['onsket'] . ', ' . $a['tilgjengelig'] . ' ledig';
        }, $r['avviste'])) . ').');
        return amendo_lager_avvist_svar($r['avviste']);
    }
    return null;
}

// ── Betalt etter at reservasjonen løp ut ────────────────────────────────────

/** Linjene der ledig (uten ordrens egen reservasjon) er mindre enn antallet. */
function amendo_lager_mangler(WC_Order $ordre) {
    $mangler = [];
    foreach (amendo_lager_ordre_behov($ordre) as $id => $b) {
        $ledig = amendo_lager_ledig($b['linjer'][0]['produkt'], $ordre->get_id());
        if ($ledig === null || $ledig >= $b['antall']) continue;
        foreach ($b['linjer'] as $l) $mangler[] = ['navn' => wp_strip_all_tags($l['linje']->get_name()), 'antall' => (int) $l['antall'], 'ledig' => max(0, $ledig)];
    }
    return $mangler;
}

function amendo_lager_mangler_tekst(array $mangler) {
    return implode('; ', array_map(function($m) { return $m['navn'] . ' × ' . $m['antall'] . ' (' . $m['ledig'] . ' ledig)'; }, $mangler));
}

/** Ordre-ID-er der lageret IKKE skal trekkes i denne forespørselen. */
function amendo_lager_ikke_trekk($id = null) {
    static $ider = [];
    if ($id !== null) $ider[(int) $id] = true;
    return $ider;
}

add_filter('woocommerce_can_reduce_order_stock', function($kan, $ordre) {
    return ($ordre instanceof WC_Order && isset(amendo_lager_ikke_trekk()[(int) $ordre->get_id()])) ? false : $kan;
}, 999, 2);

// Etter WooCommerce sitt trekk (prioritet 10): merket «lager trukket» skal si sannheten (se 1.4.56).
add_action('woocommerce_payment_complete', function($id) {
    if (isset(amendo_lager_ikke_trekk()[(int) $id])) {
        $o = wc_get_order($id);
        if ($o) $o->get_data_store()->set_stock_reduced((int) $id, false);
    }
}, 20);

add_filter('woocommerce_payment_complete_order_status', function($status, $ordre_id, $ordre = null) {
    $ordre = $ordre instanceof WC_Order ? $ordre : wc_get_order($ordre_id);
    if (!$ordre || $ordre->get_meta('_amendo_lager_reservert') !== '1') return $status;
    $mangler = amendo_lager_mangler($ordre);
    if (!$mangler) return $status;
    amendo_lager_ikke_trekk($ordre->get_id());
    $ordre->update_meta_data('_lager_mangler', '1');
    $ordre->add_order_note('Lager: betalt etter at reservasjonen løp ut, og det er ikke nok igjen: ' . amendo_lager_mangler_tekst($mangler)
        . '. Ordren er satt til «On hold», ikke «Behandler», og lageret er IKKE trukket (det trekkes hvis ordren settes til «Behandler»). Avgjør om ordren kan leveres, eller refunder betalingen.');
    amendo_lager_mangler_epost($ordre, $mangler);
    return 'on-hold';
}, 100, 3);

/** E-post til mottakeren av «Ny ordre» (ellers admin). Ingen kundedata. */
function amendo_lager_mangler_epost(WC_Order $ordre, array $mangler) {
    $til = '';
    $mailer = function_exists('WC') ? WC()->mailer() : null;
    $epost = $mailer ? ($mailer->get_emails()['WC_Email_New_Order'] ?? null) : null;
    if ($epost && method_exists($epost, 'get_recipient')) $til = (string) $epost->get_recipient();
    if (trim($til) === '') $til = (string) get_option('admin_email');
    $nr = $ordre->get_order_number();
    $tekst = "Ordre #$nr er betalt, men det er ikke nok på lager:\n\n"
        . implode("\n", array_map(function($m) { return '- ' . $m['navn'] . ' × ' . $m['antall'] . ' (' . $m['ledig'] . ' ledig)'; }, $mangler)) . "\n\n"
        . "Reservasjonen hadde løpt ut, og varen er solgt til en annen. Ordren er satt til «On hold», og lageret er ikke trukket.\n"
        . "Avgjør om ordren kan leveres, eller refunder betalingen.\n\n"
        . 'Ordren: ' . $ordre->get_edit_order_url() . "\n";
    if (!($til !== '' && wp_mail($til, 'Utsolgt under betaling: ordre #' . $nr, $tekst))) {
        $ordre->add_order_note('E-posten til butikken om varene som mangler, kunne ikke sendes.');
    }
}

// ── Frigis ──────────────────────────────────────────────────────────────────

/** Sletter ordrens rader (WooCommerce gjør det selv ved de andre statusene). */
function amendo_lager_frigi($ordre_id) {
    global $wpdb;
    $id = $ordre_id instanceof WC_Order ? $ordre_id->get_id() : (int) $ordre_id;
    if ($id <= 0) return;
    if ($wpdb->delete($wpdb->prefix . 'wc_reserved_stock', ['order_id' => $id])) amendo_lager_reservasjon_endret();
}
foreach (['woocommerce_order_status_failed', 'woocommerce_order_status_cancelled', 'woocommerce_trash_order', 'woocommerce_before_delete_order'] as $amendo_lager_krok) {
    add_action($amendo_lager_krok, 'amendo_lager_frigi', 12);
}
unset($amendo_lager_krok);
add_action('wp_trash_post', function($id) { if (in_array(get_post_type($id), ['shop_order', 'shop_order_placehold'], true)) amendo_lager_frigi($id); });
add_action('before_delete_post', function($id) { if (in_array(get_post_type($id), ['shop_order', 'shop_order_placehold'], true)) amendo_lager_frigi($id); });
// Statusen er endret fra «venter»: storrelser teller den ikke lenger.
add_action('woocommerce_order_status_changed', function($id, $fra) {
    if ($fra === 'pending') {
        $o = wc_get_order($id);
        if ($o && $o->get_meta('_amendo_lager_reservert') === '1') amendo_lager_reservasjon_endret();
    }
}, 10, 2);
