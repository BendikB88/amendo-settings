<?php
// Kun for tests/playground (se CLAUDE.md). Lastes som mu-plugin i Playground,
// aldri i en ekte butikk.
//
// 1.4.55, suiten `test-secret`: test-secreten for Vercel Preview
// (includes/test-secret.php). Tellix-stubben og HTTP-simuleringen er
// mu/tellix-stub.php og mu/v1450-tlf-test.php.
if (!defined('ABSPATH')) exit;

// Teller automatisk godkjenning / andre lyttere på rabatt/kunde-oppslaget.
add_action('amendo_tellix_kunde_oppslag', function() {
    update_option('amendo_test_1455_oppslag', (int) get_option('amendo_test_1455_oppslag', 0) + 1, false);
});

// Teller e-post (kontaktskjemaet o.l.) uten å sende noe.
add_filter('pre_wp_mail', function($pre) {
    if (get_option('amendo_test_1455_fang') !== '1') return $pre;
    update_option('amendo_test_1455_epost', (int) get_option('amendo_test_1455_epost', 0) + 1, false);
    return true;
});

add_action('rest_api_init', function() {
    $r = function($path, $cb) {
        register_rest_route('amendo-test/v1', $path, ['methods' => 'GET,POST', 'callback' => $cb, 'permission_callback' => '__return_true']);
    };

    /** Alt som kan ha skjedd mot Tellix eller i databasen. { nullstill: true } nullstiller først. */
    $r('/v1455-tilstand', function($req) {
        $p = $req->get_json_params() ?: [];
        $n = ['amendo_test_tellix_kall', 'amendo_test_tellix_navnkall', 'amendo_test_tellix_api_kall', 'amendo_test_tellix_http_logg', 'amendo_test_1455_oppslag', 'amendo_test_1455_epost'];
        if (!empty($p['nullstill'])) {
            foreach ($n as $o) delete_option($o);
            wp_clear_scheduled_hook('amendo_tellix_tlf_bakgrunn');
            global $wpdb;
            $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '%amendo_rabatt_tlf_%' OR option_name LIKE '%amendo_frakt_rl_%'");
        }
        wp_cache_flush();
        global $wpdb;
        return [
            'sok'      => (int) get_option('amendo_test_tellix_kall', 0),
            'navn'     => (int) get_option('amendo_test_tellix_navnkall', 0),
            'api'      => (int) get_option('amendo_test_tellix_api_kall', 0),
            'http'     => count((array) get_option('amendo_test_tellix_http_logg', [])),
            'oppslag'  => (int) get_option('amendo_test_1455_oppslag', 0),
            'epost'    => (int) get_option('amendo_test_1455_epost', 0),
            'jobb'     => (bool) wp_next_scheduled('amendo_tellix_tlf_bakgrunn'),
            'ordre'    => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type IN ('shop_order','shop_order_placehold')"),
            'brukere'  => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->users}"),
            'kopi_tid' => (int) (json_decode((string) get_option('amendo_tellix_grupper_kopi', ''), true)['tid'] ?? 0),
        ];
    });

    /** Usermeta for en e-post (alle nøklene rabatt/kunde og godkjenningen kan skrive). */
    $r('/v1455-meta', function($req) {
        $u = get_user_by('email', (string) $req->get_param('epost'));
        if (!$u) return ['finnes' => false];
        $m = [];
        foreach (['_tellixGroupId', '_tellixCustomerId', '_tellixCustomerUuId', '_b2b_status', '_orgnr_soknad', 'billing_org_number'] as $k) $m[$k] = get_user_meta($u->ID, $k, true);
        return ['finnes' => true, 'id' => $u->ID, 'meta' => $m];
    });

    /**
     * «Generer ny» i admin, som `/secret` i amendo-test.php for kasse-secreten.
     * Returnerer sjekkene, og test-secreten (bare i Playground) så suiten kan bruke den.
     */
    $r('/v1455-admin', function() {
        $admin = get_user_by('login', 'admin')->ID;
        wp_set_current_user($admin);
        $lagre = function($post) {
            $_POST = $post + ['action' => 'amendo_save_settings'];
            $_REQUEST = $_POST + ['_wpnonce' => wp_create_nonce('amendo_settings_nonce'), '_wp_http_referer' => '/'];
            $kast = function() { throw new Exception('redirect'); };
            add_filter('wp_redirect', $kast);
            try { do_action('admin_post_amendo_save_settings'); } catch (Exception $e) {}
            remove_filter('wp_redirect', $kast);
            wp_cache_flush();
            return (string) get_option('amendo_kasse_test_secret', '');
        };
        $side = function() { ob_start(); amendo_settings_page(); return ob_get_clean(); };
        $kort = function($html) {
            return preg_match('/<div class="amendo-card amendo-hemmelighet" data-hemmelighet="kasse_test">.*?<p class="field-help">Lagrer også resten av skjemaet\.<\/p>/s', $html, $m) ? $m[0] : '';
        };
        $kasse = (string) get_option('amendo_kasse_secret', '');
        $ut = [];

        delete_option('amendo_kasse_test_secret');
        $html = $side();
        $k = $kort($html);
        $ut['kortet finnes med tittel'] = $k !== '' && strpos($k, 'Test-secret (Vercel Preview)') !== false;
        $ut['ikke satt vises'] = strpos($k, '<strong>Ikke satt</strong>') !== false;
        $ut['skjult felt amendo_ny_kasse_test_secret = 0'] = (bool) preg_match('/name="amendo_ny_kasse_test_secret"[^>]*value="0"/', $k);
        $ut['Generer ny er en knapp, ikke submit'] = (bool) preg_match('/<button type="button"[^>]*amendo-generer-secret/', $k);
        $ut['advarsel: bare Preview, aldri Production'] = strpos($k, 'Preview') !== false && strpos($k, 'Production') !== false;
        $ut['kasse-secretens kort står fortsatt'] = strpos($html, 'data-hemmelighet="kasse"') !== false;

        $ut['lagring fra en annen fane: forblir tom'] = $lagre(['butikk_navn' => 'X']) === '';
        $en = $lagre(['butikk_navn' => 'X', 'amendo_ny_kasse_test_secret' => '1']);
        $ut['generert: 64 hex'] = (bool) preg_match('/^[0-9a-f]{64}$/', $en);
        $ut['kasse-secreten urørt'] = (string) get_option('amendo_kasse_secret', '') === $kasse;
        $ut['ulik kasse-secreten'] = $en !== $kasse;

        $h1 = $side();
        $k1 = $kort($h1);
        $ut['vist én gang i sitt eget kort'] = substr_count($h1, $en) === 1 && strpos($k1, 'id="amendo_ny_kasse_test_secret_verdi"') !== false && strpos($k1, $en) !== false;
        $ut['status: Satt, 64 tegn'] = (bool) preg_match('/<strong>Satt<\/strong>, 64 tegn/', $k1);
        $h2 = $side();
        $ut['ikke vist andre gang'] = strpos($h2, $en) === false && strpos($h2, 'id="amendo_ny_kasse_test_secret_verdi"') === false;

        $ut['annen fane: urørt'] = $lagre(['butikk_navn' => 'Y']) === $en;
        $ut['skjult felt 0: urørt'] = $lagre(['amendo_ny_kasse_test_secret' => '0']) === $en;
        $ut['som vanlig felt: urørt'] = $lagre(['amendo_kasse_test_secret' => 'hack']) === $en;
        $ut['«Generer ny» for kasse-secreten rører ikke test-secreten'] = $lagre(['amendo_ny_kasse_secret' => '1']) === $en;
        update_option('amendo_kasse_secret', $kasse);
        $to = $lagre(['amendo_ny_kasse_test_secret' => '1']);
        $ut['ny generering bytter'] = $to !== $en && strlen($to) === 64;

        $kunde = wp_insert_user(['user_login' => 'k' . wp_rand(), 'user_pass' => 'x', 'role' => 'customer']);
        wp_set_current_user($kunde);
        $_POST = ['amendo_ny_kasse_test_secret' => '1', 'action' => 'amendo_save_settings'];
        $_REQUEST = $_POST + ['_wpnonce' => wp_create_nonce('amendo_settings_nonce'), '_wp_http_referer' => '/'];
        $stopp = function() { return function() { throw new Exception('die'); }; };
        add_filter('wp_die_handler', $stopp);
        add_filter('wp_die_json_handler', $stopp);
        try { do_action('admin_post_amendo_save_settings'); } catch (Exception $e) {}
        remove_filter('wp_die_handler', $stopp);
        remove_filter('wp_die_json_handler', $stopp);
        wp_cache_flush();
        $ut['kunde kan ikke generere'] = get_option('amendo_kasse_test_secret') === $to;
        require_once ABSPATH . 'wp-admin/includes/user.php';
        wp_delete_user($kunde);

        // autoload som kasse-secreten (update_option uten flagg): ikke et krav, bare registrert.
        $settings = rest_do_request(new WP_REST_Request('GET', '/amendo-settings/v1/settings'));
        $ut['aldri i /settings'] = strpos(wp_json_encode($settings->get_data()), $to) === false;
        return ['sjekker' => $ut, 'secret' => $to];
    });
});
