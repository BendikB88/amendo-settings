<?php
// Kun for tests/playground (se CLAUDE.md). Lastes som mu-plugin i Playground,
// aldri i en ekte butikk.
//
// 1.4.48, suiten `helsesjekk`: B2B-helsesjekken (includes/moduler/b2b-helsesjekk.php).
// E-post fanges i mu/v1429-test.php (amendo_test_epost_fang).
if (!defined('ABSPATH')) exit;

// Jobben skal bare kjøre når suiten kaller den (/v1448-kjor), aldri fra WP-cron
// midt i en suite — den sender e-post, og flere suiter teller e-postene.
add_filter('schedule_event', function($e) {
    if (is_object($e) && ($e->hook ?? '') === 'amendo_b2b_helse_jobb') $e->timestamp = time() + 30 * DAY_IN_SECONDS;
    return $e;
});

add_action('rest_api_init', function() {
    $r = function($sti, $cb) {
        register_rest_route('amendo-test/v1', $sti, ['methods' => 'GET,POST', 'permission_callback' => '__return_true', 'callback' => $cb]);
    };

    /**
     * Leveringsproduktet: { status: 'publish'|'draft'|'trash', pris: '99'|'' , slett: true }.
     * Samme produkt hele suiten (ID i amendo_test_1448_produkt).
     */
    $r('/v1448-produkt', function($req) {
        $p = $req->get_json_params() ?: [];
        $id = (int) get_option('amendo_test_1448_produkt', 0);
        if (!empty($p['slett'])) {
            if ($id) wp_delete_post($id, true);
            delete_option('amendo_test_1448_produkt');
            return ['id' => $id, 'slettet' => true];
        }
        $prod = $id ? wc_get_product($id) : null;
        if (!$prod) {
            $prod = new WC_Product_Simple();
            $prod->set_name('Levering & frakt');
            $prod->set_status('publish');
            $prod->set_regular_price('99');
            $id = $prod->save();
            update_option('amendo_test_1448_produkt', $id);
        }
        if (get_post_status($id) === 'trash') wp_untrash_post($id);
        clean_post_cache($id);
        $prod = wc_get_product($id);
        if (array_key_exists('pris', $p)) $prod->set_regular_price((string) $p['pris']);
        $status = (string) ($p['status'] ?? 'publish');
        $prod->set_status($status === 'trash' ? 'publish' : $status);
        $prod->save();
        if ($status === 'trash') wp_trash_post($id);
        clean_post_cache($id);
        $lest = wc_get_product($id);
        return ['id' => $id, 'status' => get_post_status($id), 'pris' => $lest ? $lest->get_price() : null];
    });

    $r('/v1448-nullstill', function() {
        foreach (['amendo_b2b_helse', 'amendo_b2b_helse_epost', 'amendo_b2b_helse_las', 'amendo_test_epost', 'amendo_test_epost_feil'] as $o) delete_option($o);
        wp_clear_scheduled_hook('amendo_b2b_helse_jobb');
        return ['ok' => true];
    });

    $r('/v1448-kjor', function() {
        if (!function_exists('amendo_b2b_helse_kjor')) return ['finnes' => false];
        return ['finnes' => true, 'svar' => amendo_b2b_helse_kjor(), 'epost' => get_option('amendo_test_epost', [])];
    });

    $r('/v1448-tilstand', function() {
        $neste = wp_next_scheduled('amendo_b2b_helse_jobb');
        $plan = wp_get_schedule('amendo_b2b_helse_jobb');
        $alle = wp_get_schedules();
        return [
            'finnes'    => function_exists('amendo_b2b_helse_kjor'),
            'status'    => get_option('amendo_b2b_helse', null),
            'mottaker'  => get_option('amendo_b2b_helse_epost', null),
            'planlagt'  => (bool) $neste,
            'plan'      => $plan,
            'intervall' => $plan && isset($alle[$plan]) ? (int) $alle[$plan]['interval'] : null,
            'epost'     => get_option('amendo_test_epost', []),
            'admin'     => get_option('admin_email'),
            'blogname'  => get_bloginfo('name'),
            'autoload'  => $GLOBALS['wpdb']->get_var("SELECT autoload FROM {$GLOBALS['wpdb']->options} WHERE option_name = 'amendo_b2b_helse'"),
        ];
    });

    // ── Suiten `innhold`: Om oss, bestselgere, katalog, sesong med produkter ──

    /** Lagring som admin (som /v1434-lagre): { post } → de nye optionene. */
    $r('/v1448-lagre', function($req) {
        wp_set_current_user(get_user_by('login', 'admin')->ID);
        $fang = function() { return ['headers' => [], 'body' => '', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null]; };
        add_filter('pre_http_request', $fang, 10, 3);
        $_POST = (($req->get_json_params() ?: [])['post'] ?? []) + ['action' => 'amendo_save_settings'];
        $_REQUEST = $_POST + ['_wpnonce' => wp_create_nonce('amendo_settings_nonce'), '_wp_http_referer' => '/'];
        $kast = function() { throw new Exception('redirect'); };
        add_filter('wp_redirect', $kast);
        try { do_action('admin_post_amendo_save_settings'); } catch (Exception $e) {}
        remove_filter('wp_redirect', $kast);
        remove_filter('pre_http_request', $fang, 10);
        wp_clear_scheduled_hook('amendo_revalider_frontend');
        wp_set_current_user(0);
        $j = function($o) { $v = get_option($o, null); return $v === null ? null : json_decode((string) $v, true); };
        return ['om_oss' => $j('amendo_om_oss'), 'bestselgere' => $j('amendo_bestselgere'), 'katalog' => $j('amendo_katalog'), 'sesong' => $j('amendo_sesongseksjoner')];
    });

    /** Fire produkter (tre publiserte, ett utkast) og en variant. Samme hver gang. */
    $r('/v1448-produkter', function() {
        $ider = get_option('amendo_test_1448_produkter', null);
        if (is_array($ider) && wc_get_product($ider['a'])) return $ider;
        $lag = function($navn, $status) { $p = new WC_Product_Simple(); $p->set_name($navn); $p->set_status($status); $p->set_regular_price('50'); return $p->save(); };
        $v = new WC_Product_Variable(); $v->set_name('Variabel 1448'); $v->set_status('publish'); $vid = $v->save();
        $var = new WC_Product_Variation(); $var->set_parent_id($vid); $var->set_regular_price('10'); $var->set_status('publish'); $varid = $var->save();
        $ider = ['a' => $lag('Produkt A 1448', 'publish'), 'b' => $lag('Produkt B 1448', 'publish'), 'c' => $lag('Produkt C 1448', 'publish'), 'utkast' => $lag('Utkast 1448', 'draft'), 'variant' => $varid];
        update_option('amendo_test_1448_produkter', $ider);
        return $ider;
    });

    $r('/v1448-avpubliser', function($req) {
        $id = (int) $req->get_param('id');
        wp_update_post(['ID' => $id, 'post_status' => (string) ($req->get_param('status') ?: 'draft')]);
        clean_post_cache($id);
        return ['status' => get_post_status($id)];
    });

    /** WP-siden «om-oss»: { tittel, innhold, utdrag } lager/endrer den, { slett: true } fjerner den. */
    $r('/v1448-side', function($req) {
        $p = $req->get_json_params() ?: [];
        $side = get_posts(['name' => 'om-oss', 'post_type' => 'page', 'post_status' => 'any', 'numberposts' => 1]);
        if (!empty($p['slett'])) { foreach ($side as $s) wp_delete_post($s->ID, true); return ['id' => 0]; }
        $data = ['post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'om-oss', 'post_title' => (string) ($p['tittel'] ?? 'Om oss'),
            'post_content' => (string) ($p['innhold'] ?? ''), 'post_excerpt' => (string) ($p['utdrag'] ?? '')];
        if ($side) $data['ID'] = $side[0]->ID;
        $id = $side ? wp_update_post(wp_slash($data)) : wp_insert_post(wp_slash($data));
        return ['id' => (int) $id];
    });

    /** «Hent tekst fra WP-siden Om oss» som admin: forslaget og omdirigeringen. */
    $r('/v1448-om-oss-hent', function($req) {
        $rolle = (string) ($req->get_param('rolle') ?: 'admin');
        if ($rolle === 'admin') wp_set_current_user(get_user_by('login', 'admin')->ID);
        else { $u = get_user_by('login', 'k1448') ?: get_user_by('id', wp_insert_user(['user_login' => 'k1448', 'user_pass' => 'x', 'role' => 'customer', 'user_email' => 'k1448@example.com'])); wp_set_current_user($u->ID); }
        $_POST = ['action' => 'amendo_om_oss_hent'];
        $_REQUEST = $_POST + ['_wpnonce' => wp_create_nonce('amendo_om_oss_hent'), '_wp_http_referer' => '/'];
        $til = null; $stoppet = false;
        $kast = function($url) use (&$til) { $til = $url; throw new Exception('redirect'); };
        $dø = function() { return function() { throw new Exception('die'); }; };
        add_filter('wp_redirect', $kast);
        foreach (['wp_die_handler', 'wp_die_json_handler', 'wp_die_ajax_handler'] as $f) add_filter($f, $dø);
        try { do_action('admin_post_amendo_om_oss_hent'); } catch (Exception $e) { $stoppet = $e->getMessage() === 'die'; }
        remove_filter('wp_redirect', $kast);
        foreach (['wp_die_handler', 'wp_die_json_handler', 'wp_die_ajax_handler'] as $f) remove_filter($f, $dø);
        $forslag = get_transient('amendo_om_oss_forslag_' . get_current_user_id());
        wp_set_current_user(0);
        return ['til' => $til, 'stoppet' => $stoppet, 'forslag' => $forslag ?: null, 'lagret' => get_option('amendo_om_oss', null)];
    });

    $r('/v1448-forslag-slett', function() {
        delete_transient('amendo_om_oss_forslag_' . get_user_by('login', 'admin')->ID);
        return ['ok' => true];
    });

    /** Kortet: { post, rolle, nonce } → admin_post_amendo_b2b_helse. */
    $r('/v1448-handling', function($req) {
        $p = $req->get_json_params() ?: [];
        if (($p['rolle'] ?? 'admin') === 'admin') {
            wp_set_current_user(get_user_by('login', 'admin')->ID);
        } else {
            $u = get_user_by('login', 'k1448') ?: get_user_by('id', wp_insert_user(['user_login' => 'k1448', 'user_pass' => 'x', 'role' => 'customer', 'user_email' => 'k1448@example.com']));
            wp_set_current_user($u->ID);
        }
        $_POST = (array) ($p['post'] ?? []) + ['action' => 'amendo_b2b_helse'];
        $_REQUEST = $_POST + ['_wp_http_referer' => '/'];
        if ($p['nonce'] ?? true) $_REQUEST['_wpnonce'] = wp_create_nonce('amendo_b2b_helse');
        $til = null;
        $kast = function($url) use (&$til) { $til = $url; throw new Exception('redirect'); };
        $dø = function() { return function($m) { throw new Exception('die'); }; };
        $filtre = ['wp_die_handler', 'wp_die_json_handler', 'wp_die_ajax_handler'];
        add_filter('wp_redirect', $kast);
        foreach ($filtre as $f) add_filter($f, $dø);
        $stoppet = false;
        $finnes = has_action('admin_post_amendo_b2b_helse');
        try { do_action('admin_post_amendo_b2b_helse'); } catch (Exception $e) { $stoppet = $e->getMessage() === 'die'; }
        remove_filter('wp_redirect', $kast);
        foreach ($filtre as $f) remove_filter($f, $dø);
        wp_set_current_user(0);
        return ['til' => $til, 'stoppet' => $stoppet, 'finnes' => (bool) $finnes, 'mottaker' => get_option('amendo_b2b_helse_epost', null)];
    });
});
