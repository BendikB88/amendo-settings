<?php
// Kun for tests/playground (se CLAUDE.md). Lastes som mu-plugin i Playground,
// aldri i en ekte butikk.
//
// 1.4.50, suiten `kundesjekk`: B2B → Kundesjekk (includes/moduler/b2b-kundesjekk.php)
// og `$skriv` i amendo_tellix_oppdater_bruker(). E-post fanges i
// mu/v1429-test.php (amendo_test_epost_fang), leveringsproduktet i
// mu/v1448-test.php (/v1448-produkt), brukerne med /bedrift-bruker.
if (!defined('ABSPATH')) exit;

// Alle HTTP-kall mot Tellix telles (web-API-et som oppretter kunder). Kundelista
// går gjennom TellixAPI-stubben og telles der (amendo_test_tellix_api_kall).
add_filter('pre_http_request', function($svar, $args, $url) {
    if (get_option('amendo_test_1450_tell') === '1' && stripos((string) $url, 'tellix') !== false) {
        update_option('amendo_test_1450_http', (int) get_option('amendo_test_1450_http', 0) + 1, false);
    }
    return $svar;
}, 1, 3);

/**
 * amendo_tellix_oppdater_bruker() NØYAKTIG slik den var i 1.4.49 (før
 * `$skriv`), til sammenligningen i /v1450-sammenlign. Ikke endre.
 */
function amendo_test_oppdater_bruker_1449($bruker_id) {
    $u = get_userdata((int) $bruker_id);
    if (!$u) return null;
    $treff = amendo_tellix_finn([
        'id'        => (string) get_user_meta($u->ID, '_tellixCustomerId', true),
        'uuid'      => (string) get_user_meta($u->ID, '_tellixCustomerUuId', true),
        'epost'     => $u->user_email,
        'telefoner' => array_values(array_unique(array_filter([
            amendo_tellix_telefon(get_user_meta($u->ID, 'billing_phone', true)),
            amendo_tellix_telefon(get_user_meta($u->ID, '_amendo_otp_match', true)),
        ]))),
    ]);
    if ($treff && $treff['kunde']) {
        $k = $treff['kunde'];
        if ($k['id'] !== '') update_user_meta($u->ID, '_tellixCustomerId', $k['id']);
        if ($k['uuid'] !== '') update_user_meta($u->ID, '_tellixCustomerUuId', $k['uuid']);
        if ($k['gruppe_id'] !== null && ($treff['via'] === 'kobling' || $k['gruppe_id'] > 0)) {
            update_user_meta($u->ID, '_tellixGroupId', (string) $k['gruppe_id']);
            return $k['gruppe_id'];
        }
    }
    $lagret = get_user_meta($u->ID, '_tellixGroupId', true);
    return is_numeric($lagret) && (int) $lagret > 0 ? (int) $lagret : 0;
}

/** All brukermeta (uten WordPress sine egne sesjoner), med «finnes» skilt fra ''. */
function amendo_test_1450_meta($id) {
    $ut = [];
    foreach (get_user_meta((int) $id) as $k => $v) {
        if (in_array($k, ['session_tokens'], true)) continue;
        $ut[$k] = $v;
    }
    ksort($ut);
    return $ut;
}

function amendo_test_1450_gjenopprett($id, array $meta) {
    foreach (array_keys(amendo_test_1450_meta($id)) as $k) if (!array_key_exists($k, $meta)) delete_user_meta($id, $k);
    foreach ($meta as $k => $verdier) {
        delete_user_meta($id, $k);
        foreach ($verdier as $v) add_user_meta($id, $k, maybe_unserialize($v));
    }
    wp_cache_delete($id, 'user_meta');
}

add_action('rest_api_init', function() {
    $r = function($sti, $cb) {
        register_rest_route('amendo-test/v1', $sti, ['methods' => 'GET,POST', 'permission_callback' => '__return_true', 'callback' => $cb]);
    };

    /**
     * Svaret og det som lagres, med 1.4.49-koden og med 1.4.50 (true og false),
     * fra samme utgangspunkt: { id } → { gammel, ny, uten_skriv } med svar og meta.
     * Også hele rabatt/kunde: den gamle veien bygd for hånd mot den ekte ruten.
     */
    $r('/v1450-sammenlign', function($req) {
        $id = (int) $req->get_param('id');
        $start = amendo_test_1450_meta($id);
        $kjor = function($hva) use ($id, $start) {
            amendo_test_1450_gjenopprett($id, $start);
            if ($hva === 'gammel') $svar = amendo_test_oppdater_bruker_1449($id);
            elseif ($hva === 'ny') $svar = amendo_tellix_oppdater_bruker($id);
            else $svar = amendo_tellix_oppdater_bruker($id, false);
            return ['svar' => $svar, 'meta' => amendo_test_1450_meta($id)];
        };
        $ut = ['start' => $start, 'gammel' => $kjor('gammel'), 'ny' => $kjor('ny'), 'uten_skriv' => $kjor('uten_skriv')];
        // rabatt/kunde: 1.4.49-veien (samme som amendo_tellix_rest_kunde med den gamle funksjonen) …
        amendo_test_1450_gjenopprett($id, $start);
        $g = amendo_test_oppdater_bruker_1449($id);
        do_action('amendo_tellix_kunde_oppslag', $id);
        $ut['rute_gammel'] = ['svar' => amendo_tellix_svar($g) + ['tellix_koblet' => amendo_tellix_koblet($id), 'faktura' => amendo_faktura_for_bruker($id, $g)['faktura']], 'meta' => amendo_test_1450_meta($id)];
        // … og den ekte ruten.
        amendo_test_1450_gjenopprett($id, $start);
        $rq = new WP_REST_Request('GET', '/amendo-settings/v1/rabatt/kunde/' . $id);
        $rq->set_header('X-Amendo-Secret', (string) get_option('amendo_kasse_secret'));
        $res = rest_do_request($rq);
        $ut['rute_ny'] = ['status' => $res->get_status(), 'svar' => $res->get_data(), 'meta' => amendo_test_1450_meta($id)];
        amendo_test_1450_gjenopprett($id, $start);
        return $ut;
    });

    /** Metaen Kundesjekk bryr seg om, for én bruker. */
    $r('/v1450-meta', function($req) {
        $id = (int) $req->get_param('id');
        $ut = [];
        foreach (['_tellixCustomerId', '_tellixCustomerUuId', '_tellixGroupId', 'billing_org_number', '_b2b_status', '_orgnr_soknad', 'billing_company', '_b2b_tellix_status', '_b2b_kilde', '_b2b_behandlet_av'] as $k) {
            $ut[$k] = metadata_exists('user', $id, $k) ? (string) get_user_meta($id, $k, true) : null;
        }
        return $ut;
    });

    /** Sett metafelter på en bruker: { id, meta: { felt: verdi | null } }. */
    $r('/v1450-sett', function($req) {
        $p = $req->get_json_params() ?: [];
        $id = (int) ($p['id'] ?? 0);
        foreach ((array) ($p['meta'] ?? []) as $k => $v) {
            if ($v === null) delete_user_meta($id, $k);
            else update_user_meta($id, $k, $v);
        }
        if (isset($p['epost'])) wp_update_user(['ID' => $id, 'user_email' => (string) $p['epost']]);
        return ['ok' => true];
    });

    /** En ordre på kunden. */
    $r('/v1450-ordre', function($req) {
        $o = wc_create_order(['customer_id' => (int) $req->get_param('id')]);
        $o->set_payment_method('amendo-invoice');
        $o->set_payment_method_title('Faktura');
        $o->set_total('250');
        $o->update_meta_data('_leveringstype', 'levering');
        $o->set_status('processing');
        $o->save();
        return ['id' => $o->get_id()];
    });

    /** Handlingen som admin (eller kunde), som /v1448-handling: { post, rolle, nonce }. */
    $r('/v1450-handling', function($req) {
        $p = $req->get_json_params() ?: [];
        if (($p['rolle'] ?? 'admin') === 'admin') {
            wp_set_current_user(get_user_by('login', 'admin')->ID);
        } else {
            $u = get_user_by('login', 'k1450') ?: get_user_by('id', wp_insert_user(['user_login' => 'k1450', 'user_pass' => 'x', 'role' => 'customer', 'user_email' => 'k1450@example.com']));
            wp_set_current_user($u->ID);
        }
        $_POST = (array) ($p['post'] ?? []) + ['action' => 'amendo_kundesjekk'];
        $_REQUEST = $_POST + ['_wp_http_referer' => '/'];
        if ($p['nonce'] ?? true) $_REQUEST['_wpnonce'] = wp_create_nonce('amendo_kundesjekk');
        $til = null;
        $kast = function($url) use (&$til) { $til = $url; throw new Exception('redirect'); };
        $dø = function() { return function($m) { throw new Exception('die'); }; };
        $filtre = ['wp_die_handler', 'wp_die_json_handler', 'wp_die_ajax_handler'];
        add_filter('wp_redirect', $kast);
        foreach ($filtre as $f) add_filter($f, $dø);
        $stoppet = false;
        $finnes = has_action('admin_post_amendo_kundesjekk');
        update_option('amendo_test_1450_tell', '1', false);
        try { do_action('admin_post_amendo_kundesjekk'); } catch (Exception $e) { $stoppet = $e->getMessage() === 'die'; }
        delete_option('amendo_test_1450_tell');
        remove_filter('wp_redirect', $kast);
        foreach ($filtre as $f) remove_filter($f, $dø);
        $plan = function_exists('amendo_ks_tilstand') ? amendo_ks_tilstand()['plan'] : null;
        wp_set_current_user(0);
        return ['til' => $til, 'stoppet' => $stoppet, 'finnes' => (bool) $finnes, 'plan' => $plan];
    });

    /** Kortet slik admin ser det etter en handling: { kode } → HTML. Sjekken teller Tellix-HTTP. */
    $r('/v1450-kort', function($req) {
        wp_set_current_user(get_user_by('login', 'admin')->ID);
        $_GET['kundesjekk'] = (string) ($req->get_param('kode') ?: 'sokt');
        if (!function_exists('amendo_ks_kort')) { header('Content-Type: text/html; charset=utf-8'); echo 'FINNES IKKE'; exit; }
        update_option('amendo_test_1450_tell', '1', false);
        ob_start(); amendo_ks_kort(); $html = ob_get_clean();
        delete_option('amendo_test_1450_tell');
        header('Content-Type: text/html; charset=utf-8');
        echo $html; exit;
    });

    /** Gjør admin sin forhåndsvisning N sekunder gammel. */
    $r('/v1450-eldre-plan', function($req) {
        wp_set_current_user(get_user_by('login', 'admin')->ID);
        $n = 'amendo_ks_' . get_current_user_id();
        $s = get_transient($n);
        if (is_array($s) && $s['plan']) { $s['plan']['tid'] -= (int) $req->get_param('sek'); set_transient($n, $s, HOUR_IN_SECONDS); }
        wp_set_current_user(0);
        return ['ok' => is_array($s) && (bool) $s['plan']];
    });

    $r('/v1450-tall', function() {
        $pid = (int) get_option('amendo_levering_produkt_id', 0);
        clean_post_cache($pid);
        return ['http' => (int) get_option('amendo_test_1450_http', 0), 'api' => (int) get_option('amendo_test_tellix_api_kall', 0), 'epost' => count((array) get_option('amendo_test_epost', [])), 'produkt' => $pid ? get_post_status($pid) : null];
    });
});
