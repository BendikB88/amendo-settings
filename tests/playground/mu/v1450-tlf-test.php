<?php
// Kun for tests/playground (se CLAUDE.md). Lastes som mu-plugin i Playground,
// aldri i en ekte butikk.
//
// 1.4.50, suiten `tellix-tidsgrense`: tidsgrensen i rabatt/telefon. Tellix
// over HTTP simuleres i mu/tellix-stub.php (amendo_test_tellix_http*).
if (!defined('ABSPATH')) exit;

// Fristen kan settes fra suiten (standard: pluginens 3 s).
add_filter('amendo_tellix_tlf_tidsgrense', function($s) {
    $v = get_option('amendo_test_tlf_frist', '');
    return $v === '' ? $s : (float) $v;
});

// ⚠ Bakgrunnsjobben skal ikke kjøre av seg selv midt i suiten (WP-cron kjører
// på neste forespørsel): den skyves 30 dager fram, og suiten kjører den selv.
add_filter('schedule_event', function($e) {
    if ($e && isset($e->hook) && $e->hook === 'amendo_tellix_tlf_bakgrunn' && get_option('amendo_test_tellix_http') === '1') {
        $e->timestamp = time() + 30 * DAY_IN_SECONDS;
    }
    return $e;
});

// ⚠ Timesjobben for rabattkopien (1.4.45) kjører også via WP-cron, i en egen
// forespørsel midt i et scenario: et ekstra /discounts-kall med WordPress sine
// 5 s i HTTP-loggen og ny `tid` på kopien. Med HTTP-simuleringen på gjør den
// ingenting. Suiten kjører bakgrunnsjobben sin selv (/v1450-tlf-jobb).
add_action('init', function() {
    if (get_option('amendo_test_tellix_http') === '1') remove_all_actions('amendo_tellix_grupper_jobb');
}, 99);

add_action('rest_api_init', function() {
    $r = function($path, $cb) {
        register_rest_route('amendo-test/v1', $path, ['methods' => 'GET,POST', 'callback' => $cb, 'permission_callback' => '__return_true']);
    };

    /** { http, sov, nede, frist } → optioner (null sletter); loggen tømmes alltid. */
    $r('/v1450-tlf-oppsett', function($req) {
        $p = $req->get_json_params() ?: [];
        $map = ['http' => 'amendo_test_tellix_http', 'sov' => 'amendo_test_tellix_http_sov', 'nede' => 'amendo_test_tellix_http_nede', 'frist' => 'amendo_test_tlf_frist'];
        foreach ($map as $k => $opt) {
            if (!array_key_exists($k, $p)) continue;
            if ($p[$k] === null) delete_option($opt);
            else update_option($opt, (string) $p[$k], false);
        }
        delete_option('amendo_test_tellix_http_logg');
        delete_option('amendo_test_tellix_api_kall');
        // Grensen per nummer (10 per 15 min): suiten slår opp de samme numrene mange ganger.
        global $wpdb;
        $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '%amendo_rabatt_tlf_%'");
        wp_cache_flush();
        if (!empty($p['jobb_bort'])) wp_clear_scheduled_hook('amendo_tellix_tlf_bakgrunn');
        return ['ok' => true];
    });

    $r('/v1450-tlf-tilstand', function() {
        wp_cache_flush();
        $l = get_option('amendo_tellix_kundeliste', null);
        $kopi = json_decode((string) get_option('amendo_tellix_grupper_kopi', ''), true);
        return [
            'logg'     => get_option('amendo_test_tellix_http_logg', []),
            'api_kall' => (int) get_option('amendo_test_tellix_api_kall', 0),
            'jobb'     => (bool) wp_next_scheduled('amendo_tellix_tlf_bakgrunn'),
            'liste'    => is_array($l) ? ['antall' => count($l['kunder']), 'alder' => time() - (int) $l['hentet']] : null,
            'kopi'     => is_array($kopi) ? ['tid' => (int) $kopi['tid'], 'grupper' => array_keys($kopi['grupper'] ?? [])] : null,
        ];
    });

    /** Kjører bakgrunnsjobben slik WP-cron ville gjort, og fjerner den fra køen. */
    $r('/v1450-tlf-jobb', function() {
        wp_clear_scheduled_hook('amendo_tellix_tlf_bakgrunn');
        do_action('amendo_tellix_tlf_bakgrunn');
        return ['ok' => true];
    });
});
