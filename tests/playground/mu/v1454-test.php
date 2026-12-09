<?php
// Kun for tests/playground (se CLAUDE.md). Lastes som mu-plugin i Playground,
// aldri i en ekte butikk.
//
// 1.4.54, suitene `nettside` (de nye feltene i /settings, deploy hooken og
// bygget) og `oversikt` (Oversikt i modulen hovedside).
if (!defined('ABSPATH')) exit;

// Alle kall til Vercel (deploy hooken) og GitHub (ny versjon) besvares her —
// også fra WP-cron midt i en suite. Ingenting går ut av Playground.
add_filter('pre_http_request', function($svar, $args, $url) {
    $vert = strtolower((string) wp_parse_url((string) $url, PHP_URL_HOST));
    if ($vert === 'api.vercel.com' || $vert === 'platform.amendo.no') {
        $kall = get_option('amendo_test_bygg_kall', []);
        $kall = is_array($kall) ? $kall : [];
        $kall[] = ['url' => (string) $url, 'metode' => (string) ($args['method'] ?? ''), 'ua' => (string) ($args['user-agent'] ?? ''), 'body' => is_string($args['body'] ?? null) ? $args['body'] : wp_json_encode($args['body'] ?? null), 'headers' => (array) ($args['headers'] ?? [])];
        update_option('amendo_test_bygg_kall', $kall, false);
        $kode = (int) get_option('amendo_test_bygg_kode', 201);
        if ($kode === 0) return new WP_Error('http_request_failed', 'cURL error 28');
        return ['headers' => [], 'body' => '{"job":{"id":"test"}}', 'response' => ['code' => $kode, 'message' => ''], 'cookies' => [], 'filename' => null];
    }
    if ($vert === 'api.github.com') {
        $kall = (int) get_option('amendo_test_github_kall', 0);
        update_option('amendo_test_github_kall', $kall + 1, false);
        update_option('amendo_test_github_ua', (string) ($args['user-agent'] ?? ''), false);
        $tag = (string) get_option('amendo_test_github_tag', '');
        if ($tag === '') return ['headers' => [], 'body' => '{"message":"Not Found"}', 'response' => ['code' => 404, 'message' => ''], 'cookies' => [], 'filename' => null];
        return ['headers' => [], 'body' => wp_json_encode(['tag_name' => $tag, 'html_url' => 'https://github.com/eksempel/amendo-settings/releases/tag/' . $tag]), 'response' => ['code' => 200, 'message' => ''], 'cookies' => [], 'filename' => null];
    }
    return $svar;
}, 5, 3);

add_action('rest_api_init', function() {
    $r = function($sti, $cb) {
        register_rest_route('amendo-test/v1', $sti, ['methods' => 'GET,POST', 'permission_callback' => '__return_true', 'callback' => $cb]);
    };
    // 1.4.55: /nettbutikk/* krever applikasjonspassord (eller amendo-login).
    // «admin» er platform: innlogget med applikasjonspassord (WordPress sin
    // egen markør, som rest_get_authenticated_app_password() leser — det ekte
    // applikasjonspassordet testes i suiten klargjor). «admin_kapsel» er
    // administrator innlogget i wp-admin, uten.
    $som = function($rolle) {
        $GLOBALS['wp_rest_application_password_uuid'] = null;
        if ($rolle === 'admin') { wp_set_current_user(get_user_by('login', 'admin')->ID); $GLOBALS['wp_rest_application_password_uuid'] = 'test-1455'; }
        elseif ($rolle === 'admin_kapsel') wp_set_current_user(get_user_by('login', 'admin')->ID);
        elseif ($rolle === 'ingen') wp_set_current_user(0);
        else wp_set_current_user(wp_insert_user(['user_login' => 'u' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => $rolle]));
    };

    /** { metode, sti, body, rolle } → en ekte REST-forespørsel som den rollen. */
    $r('/v1454-rest', function($req) use ($som) {
        $p = $req->get_json_params() ?: [];
        $som((string) ($p['rolle'] ?? 'admin'));
        $q = new WP_REST_Request((string) ($p['metode'] ?? 'GET'), (string) $p['sti']);
        if (isset($p['body'])) { $q->set_header('content-type', 'application/json'); $q->set_body(wp_json_encode($p['body'])); }
        $s = rest_do_request($q);
        return ['status' => $s->get_status(), 'data' => $s->get_data()];
    });

    /** { options: { navn: verdi|null } } → update_option/delete_option (som en annen lagringsvei). */
    $r('/v1454-sett', function($req) {
        $p = $req->get_json_params() ?: [];
        foreach ((array) ($p['options'] ?? []) as $navn => $v) {
            if ($v === null) delete_option($navn);
            else update_option($navn, is_array($v) ? wp_json_encode($v) : $v);
        }
        // Som de er (arrayer, f.eks. gatewayenes innstillinger).
        foreach ((array) ($p['raa'] ?? []) as $navn => $v) {
            if ($v === null) delete_option($navn);
            else update_option($navn, $v);
        }
        delete_transient('amendo_oversikt_v1');
        return ['ok' => true];
    });

    /**
     * Bygget: { nullstill, kode, kjor } → status, kallene til Vercel, når
     * jobben er planlagt (sekunder fram) og om hooken er lagret uten autoload.
     */
    $r('/v1454-bygg', function($req) {
        global $wpdb;
        $p = $req->get_json_params() ?: [];
        if (!empty($p['nullstill'])) {
            wp_clear_scheduled_hook('amendo_bygg_start');
            delete_option('amendo_bygg_sist'); delete_option('amendo_bygg_venter'); delete_option('amendo_test_bygg_kall');
        }
        if (array_key_exists('kode', $p)) update_option('amendo_test_bygg_kode', (int) $p['kode'], false);
        if (!empty($p['kjor'])) { wp_clear_scheduled_hook('amendo_bygg_start'); do_action('amendo_bygg_start'); } // som WP-cron: hendelsen fjernes før den kjører
        $neste = wp_next_scheduled('amendo_bygg_start');
        $autoload = $wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", 'amendo_deploy_hook'));
        return [
            'status'   => amendo_bygg_status(),
            'kall'     => get_option('amendo_test_bygg_kall', []),
            'om'       => $neste ? $neste - time() : null,
            'autoload' => $autoload,
            'lagret'   => get_option('amendo_deploy_hook', null),
            'hemmelighet_lagret' => get_option('amendo_deploy_hook_hemmelighet', null),
            'hemmelighet_autoload' => $wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", 'amendo_deploy_hook_hemmelighet')),
        ];
    });

    /** Lagring via admin_post_amendo_save_settings: { post, rolle } → adressen den sender til. */
    $r('/v1454-lagre', function($req) use ($som) {
        $p = $req->get_json_params() ?: [];
        $som((string) ($p['rolle'] ?? 'admin'));
        $_POST = ($p['post'] ?? []) + ['action' => 'amendo_save_settings'];
        $_REQUEST = $_POST + ['_wpnonce' => wp_create_nonce('amendo_settings_nonce'), '_wp_http_referer' => '/'];
        $til = null;
        $kast = function($sted) use (&$til) { $til = $sted; throw new Exception('redirect'); };
        add_filter('wp_redirect', $kast);
        try { do_action('admin_post_amendo_save_settings'); } catch (Exception $e) {}
        remove_filter('wp_redirect', $kast);
        return ['til' => $til];
    });

    /** Oversiktens skjemaer: { handling: steng|valg, post, rolle, nonce } → adressen og det lagrede. */
    $r('/v1454-skjema', function($req) use ($som) {
        $p = $req->get_json_params() ?: [];
        $som((string) ($p['rolle'] ?? 'admin'));
        $handling = $p['handling'] === 'valg' ? 'amendo_oversikt_valg' : 'amendo_oversikt_steng';
        $_POST = (array) ($p['post'] ?? []) + ['action' => $handling];
        $_REQUEST = $_POST + ['_wpnonce' => ($p['nonce'] ?? true) ? wp_create_nonce($handling) : 'feil', '_wp_http_referer' => '/'];
        $til = null; $feil = null;
        $kast = function($sted) use (&$til) { $til = $sted; throw new Exception('redirect'); };
        add_filter('wp_redirect', $kast);
        $die = function() { return function($m) { throw new Exception('die:' . (is_string($m) ? $m : 'x')); }; };
        add_filter('wp_die_handler', $die);
        add_filter('wp_die_ajax_handler', $die);
        add_filter('wp_die_json_handler', $die);
        try { do_action('admin_post_' . $handling); } catch (Exception $e) { if (strpos($e->getMessage(), 'die:') === 0) $feil = $e->getMessage(); }
        remove_filter('wp_redirect', $kast);
        remove_filter('wp_die_handler', $die);
        remove_filter('wp_die_ajax_handler', $die);
        remove_filter('wp_die_json_handler', $die);
        return ['til' => $til, 'feil' => $feil, 'perioder' => json_decode((string) get_option('amendo_stengte_perioder', '[]'), true), 'valg' => get_option('amendo_oversikt_valg', null)];
    });

    /** { tving } → sjekkene og tallene, som Oversikt ser dem (modulen må være på). */
    $r('/v1454-oversikt', function($req) {
        if (!function_exists('amendo_oversikt_resultater')) return ['finnes' => false];
        $p = $req->get_json_params() ?: [];
        wp_set_current_user(get_user_by('login', 'admin')->ID);
        $for = get_transient(AMENDO_OVERSIKT_CACHE) !== false;
        $res = amendo_oversikt_resultater(!empty($p['tving']));
        return ['finnes' => true, 'res' => $res, 'stengt' => amendo_oversikt_stengt_status(), 'versjon_planlagt' => (bool) wp_next_scheduled('amendo_versjon_sjekk'),
                'cache_for' => $for, 'cache' => get_transient(AMENDO_OVERSIKT_CACHE) !== false];
    });

    /** Kjører jobben som leser siste versjon. */
    $r('/v1454-versjon', function($req) {
        $p = $req->get_json_params() ?: [];
        update_option('amendo_test_github_tag', (string) ($p['tag'] ?? ''), false);
        delete_option('amendo_test_github_kall');
        if (!empty($p['slett'])) delete_option('amendo_versjon_siste');
        do_action('amendo_versjon_sjekk');
        return ['siste' => get_option('amendo_versjon_siste', null), 'kall' => (int) get_option('amendo_test_github_kall', 0), 'ua' => get_option('amendo_test_github_ua', '')];
    });

    /**
     * Listene i wp-admin med filteret fra Oversikt: hovedspørringen som i
     * edit.php (is_admin via skjermen, wp_the_query), { type, param, verdi }.
     */
    $r('/v1454-liste', function($req) {
        $p = $req->get_json_params() ?: [];
        wp_set_current_user(get_user_by('login', 'admin')->ID);
        require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
        require_once ABSPATH . 'wp-admin/includes/screen.php';
        $type = (string) $p['type'];
        $_GET[(string) $p['param']] = (string) $p['verdi'];
        if ($type === 'shop_order' && amendo_ordrer_hpos()) {
            $GLOBALS['current_screen'] = WP_Screen::get('woocommerce_page_wc-orders');
            $_GET['page'] = 'wc-orders';
            $ider = wc_get_orders(['limit' => -1, 'return' => 'ids', 'type' => 'shop_order', 'status' => array_keys(wc_get_order_statuses())]);
            return ['ider' => array_map('intval', $ider), 'hpos' => true];
        }
        $GLOBALS['current_screen'] = WP_Screen::get('edit-' . $type);
        $q = new WP_Query();
        $GLOBALS['wp_the_query'] = $q;
        $ider = $q->query(['post_type' => $type, 'post_status' => 'any', 'fields' => 'ids', 'posts_per_page' => -1]);
        return ['ider' => array_map('intval', $ider), 'hpos' => false, 'post__in' => $q->get('post__in'), 'post_status' => $q->get('post_status')];
    });

    /**
     * { paa } → ordrelagringen: HPOS (true) eller innlegg (false). Slår på
     * synkroniseringen og synkroniserer alle ventende ordre FØR byttet (som
     * WooCommerce krever), så ordrene finnes i begge. Er modusen allerede
     * riktig, røres ingenting. Gjelder fra neste forespørsel.
     */
    $r('/v1454-hpos', function($req) {
        $p = $req->get_json_params() ?: [];
        $util = 'Automattic\WooCommerce\Utilities\OrderUtil';
        $na = $util::custom_orders_table_usage_is_enabled();
        $vil = !empty($p['paa']);
        $sync = wc_get_container()->get('Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer');
        $feil = null;
        if ($na !== $vil) {
            try {
                if (!$sync->check_orders_table_exists()) $sync->create_database_tables();
                update_option('woocommerce_custom_orders_table_data_sync_enabled', 'yes');
                for ($i = 0; $i < 100; $i++) {
                    $batch = $sync->get_next_batch_to_process(50);
                    if (!$batch) break;
                    $sync->process_batch($batch);
                }
                update_option('woocommerce_custom_orders_table_enabled', $vil ? 'yes' : 'no');
            } catch (Throwable $e) {
                $feil = $e->getMessage();
            }
        }
        return ['for' => $na, 'ventende' => (int) $sync->get_current_orders_pending_sync_count(), 'sync' => get_option('woocommerce_custom_orders_table_data_sync_enabled'), 'lagret' => get_option('woocommerce_custom_orders_table_enabled'), 'tabeller' => get_option('woocommerce_custom_orders_table_created'), 'feil' => $feil, 'wc' => defined('WC_VERSION') ? WC_VERSION : null];
    });

    /** Hvilken ordrelagring gjelder i DENNE forespørselen. */
    $r('/v1454-modus', function() {
        return ['hpos' => amendo_ordrer_hpos()];
    });

    /**
     * Testdata for Oversikt. Alt lages på nytt hver gang (gamle testdata med
     * merket _amendo_test_1454 slettes først). Svarer med ID-ene.
     */
    $r('/v1454-data', function($req) {
        global $wpdb;
        wp_set_current_user(get_user_by('login', 'admin')->ID);
        $p = $req->get_json_params() ?: [];
        $ekstra = !empty($p['ekstra']);
        // Rydd (ikke ved «ekstra»: da kommer to ordre i tillegg til de som finnes)
        if (!$ekstra) {
        foreach (get_posts(['post_type' => ['product', 'page', 'post', 'attachment'], 'post_status' => 'any', 'numberposts' => -1, 'meta_key' => '_amendo_test_1454', 'fields' => 'ids']) as $id) wp_delete_post($id, true);
        foreach (wc_get_orders(['limit' => -1, 'return' => 'ids', 'type' => 'shop_order', 'status' => array_keys(wc_get_order_statuses())]) as $id) {
            $o = wc_get_order($id);
            if ($o && $o->get_meta('_amendo_test_1454')) $o->delete(true);
        }
        foreach (get_users(['meta_key' => '_amendo_test_1454', 'fields' => 'ID']) as $id) { require_once ABSPATH . 'wp-admin/includes/user.php'; wp_delete_user($id); }
        }
        if (!empty($p['bare_rydd'])) return ['ok' => true];

        $ut = [];
        if (!$ekstra) {
        // Produkter: komplett, uten bilde, uten pris, uten kategori, kladd uten alt.
        $kat = wp_insert_term('Kaker 1454', 'product_cat');
        $kat = is_wp_error($kat) ? (int) $kat->get_error_data('term_exists') : (int) $kat['term_id'];
        $bilde = wp_insert_attachment(['post_title' => 'bilde', 'post_mime_type' => 'image/png', 'post_status' => 'inherit'], false);
        update_post_meta($bilde, '_amendo_test_1454', 1);
        $lag = function($navn, $pris, $medBilde, $medKat, $status = 'publish') use ($kat, $bilde) {
            $pr = new WC_Product_Simple();
            $pr->set_name($navn);
            $pr->set_status($status);
            if ($pris !== '') $pr->set_regular_price($pris);
            if ($medBilde) $pr->set_image_id($bilde);
            $pr->set_category_ids($medKat ? [$kat] : []);
            $pr->update_meta_data('_amendo_test_1454', 1);
            $id = $pr->save();
            // set_post_thumbnail() avviser et vedlegg uten fil; en ekte butikk har filen.
            if ($medBilde) update_post_meta($id, '_thumbnail_id', $bilde);
            return $id;
        };
        $ut['produkt_ok'] = $lag('Komplett 1454', '100', true, true);
        $ut['uten_bilde'] = $lag('Uten bilde 1454', '100', false, true);
        $ut['uten_pris'] = $lag('Uten pris 1454', '', true, true);
        $ut['uten_kategori'] = $lag('Uten kategori 1454', '100', true, false);
        $ut['kladd'] = $lag('Kladd 1454', '', false, false, 'draft');

        }
        // Ordre
        $idag = wp_date('Y-m-d');
        $imorgen = (new DateTimeImmutable($idag . ' 12:00', wp_timezone()))->modify('+1 day')->format('Y-m-d');
        $ordre = function($status, $meta, $metode = 'amendo-adyen-card', $alder = 3600) {
            $o = wc_create_order();
            $o->set_payment_method($metode);
            $o->set_date_created(time() - $alder);
            foreach ($meta as $k => $v) $o->update_meta_data($k, $v);
            $o->update_meta_data('_amendo_test_1454', 1);
            $o->set_status($status);
            $o->save();
            return $o->get_id();
        };
        if ($ekstra) {
            // Én henting i Sentrum i dag (sendt til Tellix) og én betalt ordre som ikke er sendt.
            return [
                'sentrum'    => $ordre('processing', ['_hentedato' => $idag, '_hentested' => 'Sentrum', '_tellix_sync_time' => '2026-12-08 11:00']),
                'ikke_sendt' => $ordre('completed', [], 'amendo-adyen-terminal', 2 * 3600),
                'hpos'       => amendo_ordrer_hpos(),
            ];
        }
        $ut['o_sentrum'] = $ordre('processing', ['_hentedato' => $idag, '_hentested' => 'Sentrum', '_tellix_sync_time' => '2026-12-08 10:00']);
        $ut['o_sentrum2'] = $ordre('completed', ['_hentedato' => $idag, '_hentested' => 'Sentrum', '_tellix_sent_receipt' => '1']);
        $ut['o_nord'] = $ordre('on-hold', ['_hentedato' => $imorgen, '_hentested' => 'Nord']);
        $ut['o_levering'] = $ordre('processing', ['_hentedato' => $idag, '_leveringstype' => 'levering']);
        $ut['o_ubetalt'] = $ordre('pending', ['_hentedato' => $idag, '_hentested' => 'Sentrum']);
        // Tellix: ikke sendt (i hvitelista), sendes aldri (annen metode), for ny (< 30 min), for gammel (> 14 dager), sendt.
        $ut['t_ikke_sendt'] = $ordre('processing', [], 'amendo-vipps', 2 * 3600);
        $ut['t_aldri'] = $ordre('completed', [], 'bacs', 2 * 3600);
        $ut['t_for_ny'] = $ordre('processing', [], 'amendo-invoice', 600);
        $ut['t_for_gammel'] = $ordre('processing', [], 'amendo-invoice', 20 * DAY_IN_SECONDS);
        $ut['t_tom_meta'] = $ordre('processing', ['_tellix_sync_time' => ''], 'amendo-cash', 2 * 3600);

        // B2B: to søknader som venter, én godkjent.
        foreach (['venter', 'venter', 'godkjent'] as $i => $st) {
            $u = wp_insert_user(['user_login' => 'b1454-' . $i . '-' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => 'customer']);
            update_user_meta($u, '_b2b_status', $st);
            update_user_meta($u, '_amendo_test_1454', 1);
        }
        update_option('amendo_b2b_tellix_manuell', [
            'a' => ['navn' => 'A', 'orgnr' => '', 'epost' => 'faktura@a.no', 'grunn' => 'fakturaadresse', 'tid' => time()],
            'b' => ['navn' => 'B', 'orgnr' => '', 'epost' => 'x@ebilag.com', 'grunn' => 'fakturarobot', 'tid' => time()],
            'c' => ['navn' => 'C', 'orgnr' => '', 'epost' => 'ola@c.no', 'grunn' => 'flere', 'tid' => time()],
        ], false);

        // Sider: vilkår (egen tekst), personvern (WordPress sin standardtekst), kontaktside, eksempelside og hello world.
        $side = function($tittel, $innhold, $type = 'page', $slug = '') {
            $id = wp_insert_post(['post_title' => $tittel, 'post_content' => $innhold, 'post_status' => 'publish', 'post_type' => $type, 'post_name' => $slug ?: sanitize_title($tittel)]);
            update_post_meta($id, '_amendo_test_1454', 1);
            return $id;
        };
        $ut['vilkar'] = $side('Kjøpsvilkår 1454', '<p>Våre egne vilkår for kjøp.</p>');
        $ut['personvern'] = $side('Personvern 1454', '<h2>Who we are</h2><p>Suggested text: Our website address is …</p>');
        update_option('woocommerce_terms_page_id', $ut['vilkar']);
        update_option('wp_page_for_privacy_policy', $ut['personvern']);
        $ut['kontakt'] = $side('Kontakt', '<p>Ring oss på 22 33 44 55.</p>', 'page', 'kontakt');
        $ut['eksempel'] = $side('Eksempelside', '<p>Dette er en eksempelside.</p>', 'page', 'eksempelside');
        $ut['hello'] = $side('Hei verden!', '<p>Velkommen.</p>', 'post', 'hei-verden');
        $ut['idag'] = $idag;
        delete_transient('amendo_oversikt_v1');
        return $ut;
    });
});
