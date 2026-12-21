<?php
// Kun for tests/playground (se CLAUDE.md). Lastes som mu-plugin i Playground,
// aldri i en ekte butikk.
//
// 1.4.55, suiten `klargjor`: POST nettbutikk/klargjor (includes/klargjor.php).
if (!defined('ABSPATH')) exit;

// Applikasjonspassord krever ellers https eller miljøet «local».
add_filter('wp_is_application_passwords_available', '__return_true');

// WooCommerce godtar consumer key/secret med Basic auth bare over https.
// Suiten sender X-Amendo-Test-Https: 1 for å prøve nøklene mot ekte wc/v3.
if (($_SERVER['HTTP_X_AMENDO_TEST_HTTPS'] ?? '') === '1') $_SERVER['HTTPS'] = 'on';

add_action('rest_api_init', function() {
    $r = function($path, $cb) {
        register_rest_route('amendo-test/v1', $path, ['methods' => 'GET,POST', 'callback' => $cb, 'permission_callback' => '__return_true']);
    };

    /** { rolle } → ny bruker (admin = den faste «admin») med et nytt applikasjonspassord. */
    $r('/v1455-app', function($req) {
        $rolle = (string) ($req->get_json_params()['rolle'] ?? 'administrator');
        if ($rolle === 'admin') {
            $u = get_user_by('login', 'admin');
        } else {
            $login = 'k' . $rolle . wp_rand(1000, 999999);
            $id = wp_insert_user(['user_login' => $login, 'user_pass' => wp_generate_password(), 'user_email' => $login . '@example.com', 'role' => $rolle]);
            if (is_wp_error($id)) return ['feil' => $id->get_error_message()];
            $u = get_user_by('id', $id);
        }
        $ny = WP_Application_Passwords::create_new_application_password($u->ID, ['name' => 'platform-test-' . wp_rand()]);
        if (is_wp_error($ny)) return ['feil' => $ny->get_error_message()];
        return ['login' => $u->user_login, 'passord' => $ny[0], 'id' => $u->ID];
    });

    /** Nøklene i WooCommerce-tabellen (uten hemmeligheter), og { lag } for en nøkkel som ikke er vår. */
    $r('/v1455-nokler', function($req) {
        global $wpdb;
        $p = $req->get_json_params() ?: [];
        $t = $wpdb->prefix . 'woocommerce_api_keys';
        if (!empty($p['lag'])) {
            $wpdb->insert($t, ['user_id' => 1, 'description' => 'Annen nøkkel', 'permissions' => 'read', 'consumer_key' => wc_api_hash('ck_annen' . wp_rand()), 'consumer_secret' => 'cs_annen', 'truncated_key' => 'annen00']);
        }
        $ut = [];
        foreach ($wpdb->get_results("SELECT key_id, user_id, description, permissions, truncated_key FROM $t ORDER BY key_id", ARRAY_A) as $rad) {
            $ut[] = ['key_id' => (int) $rad['key_id'], 'user_id' => (int) $rad['user_id'], 'description' => $rad['description'], 'permissions' => $rad['permissions'], 'truncated_key' => $rad['truncated_key']];
        }
        return ['nokler' => $ut, 'lagret' => get_option('amendo_klargjor_nokler', null)];
    });

    /** Slår opp et nøkkelpar slik WooCommerce gjør (hash av key, så secret). */
    $r('/v1455-nokkel', function($req) {
        global $wpdb;
        $p = $req->get_json_params() ?: [];
        $rad = $wpdb->get_row($wpdb->prepare("SELECT key_id, user_id, permissions, consumer_secret FROM {$wpdb->prefix}woocommerce_api_keys WHERE consumer_key = %s", wc_api_hash((string) ($p['ck'] ?? ''))), ARRAY_A);
        if (!$rad) return ['finnes' => false];
        return ['finnes' => true, 'secret_stemmer' => hash_equals($rad['consumer_secret'], (string) ($p['cs'] ?? '')), 'permissions' => $rad['permissions'], 'user_id' => (int) $rad['user_id'], 'key_id' => (int) $rad['key_id']];
    });

    /** Secretene og Frontend-URL slik de er lagret. */
    $r('/v1455-lagret', function() {
        wp_cache_flush();
        return [
            'kasse'        => get_option('amendo_kasse_secret', null),
            'revalidering' => get_option('amendo_revalidate_secret', null),
            'test'         => get_option('amendo_kasse_test_secret', null),
            'frontend_url' => get_option('amendo_frontend_url', null),
            'mal'          => get_option('amendo_nettside_mal', null), // 1.4.57
        ];
    });

    /** Klargjør som administrator innlogget med kapsel (uten applikasjonspassord), internt. */
    $r('/v1455-klargjor-kapsel', function() {
        wp_set_current_user(get_user_by('login', 'admin')->ID);
        $q = new WP_REST_Request('POST', '/amendo-settings/v1/nettbutikk/klargjor');
        $q->set_header('content-type', 'application/json');
        $q->set_body(wp_json_encode(['frontend_url' => 'https://kapsel.example.com']));
        $s = rest_do_request($q);
        return ['status' => $s->get_status(), 'data' => $s->get_data()];
    });

    /** PUT frontend-url som administrator innlogget med kapsel (uten applikasjonspassord), internt. */
    /** PUT nettbutikk/mal som administrator med kapsel (1.4.57). */
    $r('/v1457-mal-kapsel', function() {
        wp_set_current_user(get_user_by('login', 'admin')->ID);
        $q = new WP_REST_Request('PUT', '/amendo-settings/v1/nettbutikk/mal');
        $q->set_header('content-type', 'application/json');
        $q->set_body(wp_json_encode(['mal' => 'bakeri']));
        $s = rest_do_request($q);
        return ['status' => $s->get_status(), 'data' => $s->get_data()];
    });

    $r('/v1455-frontend-kapsel', function() {
        wp_set_current_user(get_user_by('login', 'admin')->ID);
        $q = new WP_REST_Request('PUT', '/amendo-settings/v1/nettbutikk/frontend-url');
        $q->set_header('content-type', 'application/json');
        $q->set_body(wp_json_encode(['url' => 'https://kapsel.example.com']));
        $s = rest_do_request($q);
        return ['status' => $s->get_status(), 'data' => $s->get_data()];
    });

    /** Linjene om nøklenes eiere i kortet Frontend (fanen Butikk), som admin. */
    $r('/v1455-eiere', function() {
        wp_set_current_user(get_user_by('login', 'admin')->ID);
        ob_start(); amendo_settings_page(); $html = ob_get_clean();
        $kort = preg_match('/<p class="amendo-bygg-status amendo-klargjor-eiere">(.*?)<\/p>/s', $html, $m) ? $m[1] : null;
        return ['html' => $kort, 'eiere' => amendo_klargjor_eiere()];
    });

    /** Oversikt-sjekken: { tving } forbi cachen. Bare med modulen hovedside på. */
    $r('/v1455-oversikt', function($req) {
        if (!function_exists('amendo_oversikt_resultater')) return ['modul' => false];
        wp_set_current_user(get_user_by('login', 'admin')->ID);
        $res = amendo_oversikt_resultater(!empty($req->get_json_params()['tving']));
        $html = '';
        if (function_exists('amendo_settings_page')) { ob_start(); amendo_settings_page(); $html = ob_get_clean(); }
        return ['modul' => true, 'sjekk' => $res['sjekker']['vercel_nokler'] ?? null, 'pa_siden' => strpos($html, 'data-sjekk="vercel_nokler"') !== false];
    });

    /** { login, rolle } setter rollen; { login, slett: true } sletter brukeren. */
    $r('/v1455-bruker', function($req) {
        $p = $req->get_json_params() ?: [];
        $u = get_user_by('login', (string) ($p['login'] ?? ''));
        if (!$u) return ['finnes' => false];
        if (!empty($p['slett'])) {
            require_once ABSPATH . 'wp-admin/includes/user.php';
            wp_delete_user($u->ID);
            return ['slettet' => true];
        }
        $u->set_role((string) $p['rolle']);
        return ['rolle' => (string) $p['rolle']];
    });

    /** Admin-siden og loggene: finnes noen av verdiene der? */
    $r('/v1455-sok', function($req) {
        $verdier = array_values(array_filter((array) ($req->get_json_params()['verdier'] ?? []), function($v) { return is_string($v) && strlen($v) >= 20; }));
        wp_set_current_user(get_user_by('login', 'admin')->ID);
        ob_start(); amendo_settings_page(); $html = ob_get_clean();
        $filer = [];
        foreach (array_merge(defined('WC_LOG_DIR') ? (glob(WC_LOG_DIR . '*') ?: []) : [], [WP_CONTENT_DIR . '/debug.log', ini_get('error_log')]) as $f) {
            if (is_string($f) && $f !== '' && is_file($f)) $filer[] = $f;
        }
        $treff = ['admin' => 0, 'logg' => 0];
        foreach ($verdier as $v) {
            if (strpos($html, $v) !== false) $treff['admin']++;
            foreach ($filer as $f) if (strpos((string) file_get_contents($f), $v) !== false) $treff['logg']++;
        }
        return ['treff' => $treff, 'filer' => count($filer), 'verdier' => count($verdier), 'satt' => substr_count($html, '<strong>Satt</strong>, 64 tegn')];
    });
});
