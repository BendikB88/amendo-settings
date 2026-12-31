<?php
// Kun for tests/playground (se CLAUDE.md). Lastes som mu-plugin i Playground,
// aldri i en ekte butikk.
//
// 1.4.61: hodeløs modus (includes/moduler/hodelos.php) — oppsettet (pene
// permalenker med /produkt/ og /produktkategori/, kassen som /kassen/),
// brukerkaker for innloggede, lenkene og e-postene. E-post fanges av
// v1429-test.php (amendo_test_epost_fang).
if (!defined('ABSPATH')) exit;

add_action('rest_api_init', function() {
    $r = function($sti, $cb) {
        register_rest_route('amendo-test/v1', $sti, ['methods' => 'GET,POST', 'permission_callback' => '__return_true', 'callback' => $cb]);
    };

    /** { moduler?, frontend? } → options satt (gjelder fra neste forespørsel). */
    $r('/v1461-sett', function($req) {
        $p = $req->get_json_params() ?: [];
        // Skriving kan forsvinne i Playground (CLAUDE.md): skriv og les tilbake fra databasen.
        $skriv = function($opt, $verdi) {
            global $wpdb;
            for ($i = 0; $i < 5; $i++) {
                if ($verdi === null) delete_option($opt); else update_option($opt, $verdi);
                $i_db = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $opt));
                if ($verdi === null ? $i_db === null : $i_db === (string) $verdi) return true;
                wp_cache_delete($opt, 'options'); wp_cache_delete('alloptions', 'options'); wp_cache_delete('notoptions', 'options');
                usleep(300000);
            }
            return false;
        };
        if (array_key_exists('moduler', $p)) $skriv('amendo_moduler', wp_json_encode(array_values((array) $p['moduler'])));
        if (array_key_exists('frontend', $p)) $skriv('amendo_frontend_url', $p['frontend'] === null ? null : (string) $p['frontend']);
        foreach ((array) ($p['options'] ?? []) as $k => $v) {
            if (strpos($k, 'amendo_') !== 0 && strpos($k, 'woocommerce_') !== 0) continue;
            if ($v === null) delete_option($k); else update_option($k, $v);
        }
        if (!empty($p['flush'])) flush_rewrite_rules(false); // med basene WooCommerce registrerte i DENNE forespørselen
        global $wpdb;
        $les = function($o) use ($wpdb) { return $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $o)); };
        return ['ok' => true, 'moduler' => $les('amendo_moduler'), 'frontend' => $les('amendo_frontend_url')];
    });

    /** Det modulen ser i DENNE forespørselen. */
    $r('/v1461-status', function() {
        return ['lastet' => function_exists('amendo_hodelos_mal'), 'mal' => function_exists('amendo_hodelos_mal') ? amendo_hodelos_mal() : null, 'wp' => function_exists('amendo_hodelos_wp_verter') ? amendo_hodelos_wp_verter() : null, 'frontend' => get_option('amendo_frontend_url', null), 'moduler' => get_option('amendo_moduler', null)];
    });

    /** Butikken som hos Playlot: /produkt/, /produktkategori/, /kassen/, et produkt, en kategori, en side og en ordre. */
    $r('/v1461-data', function() {
        update_option('permalink_structure', '/%postname%/');
        update_option('woocommerce_permalinks', ['product_base' => '/produkt', 'category_base' => 'produktkategori', 'tag_base' => 'produktetikett', 'attribute_base' => '', 'use_verbose_page_rules' => false]);
        $kasse = (int) wc_get_page_id('checkout');
        if ($kasse > 0) wp_update_post(['ID' => $kasse, 'post_name' => 'kassen']);
        $konto = (int) wc_get_page_id('myaccount');
        if ($konto > 0) wp_update_post(['ID' => $konto, 'post_name' => 'min-konto']);

        $kat = term_exists('kat-1461', 'product_cat') ?: wp_insert_term('Kategori 1461', 'product_cat', ['slug' => 'kat-1461']);
        $kat_id = (int) (is_array($kat) ? $kat['term_id'] : $kat);
        $ider = get_posts(['post_type' => 'product', 'name' => 'test-1461', 'post_status' => 'any', 'fields' => 'ids', 'numberposts' => 1]);
        if ($ider) { $p = wc_get_product($ider[0]); }
        else {
            $p = new WC_Product_Simple();
            $p->set_name('Test 1461'); $p->set_slug('test-1461'); $p->set_regular_price('100'); $p->set_status('publish');
            $p->set_category_ids([$kat_id]);
            $p->save();
        }
        $side = get_page_by_path('om-oss-1461');
        $side_id = $side ? $side->ID : wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Om oss 1461', 'post_name' => 'om-oss-1461']);

        $o = wc_create_order();
        $o->add_product($p, 1);
        $o->set_billing_email('kunde1461@example.test');
        $o->calculate_totals();
        $o->set_status('pending');
        $o->save();

        flush_rewrite_rules(false);
        return [
            'produkt_id' => $p->get_id(), 'kat_id' => $kat_id, 'side_id' => $side_id, 'ordre_id' => $o->get_id(),
            'betal' => $o->get_checkout_payment_url(), 'kvittering' => $o->get_checkout_order_received_url(),
            'passord' => wc_lostpassword_url(),
            'hjem' => home_url('/'),
        ];
    });

    /**
     * Lenkene slik produktstrømmene henter dem: Google for WooCommerce og
     * Facebook-katalogen bruker get_permalink() på produktet (og
     * WC_Product::get_permalink()), og term-lenken for kategorien. Dette
     * kallet er REST, men ikke wc/ eller wp/v2 — som deres egne ruter og jobber.
     */
    $r('/v1461-lenker', function($req) {
        $p = $req->get_json_params() ?: [];
        $id = (int) ($p['produkt_id'] ?? 0);
        $prod = wc_get_product($id);
        $ut = [
            'permalink'    => get_permalink($id),
            'wc_permalink' => $prod ? $prod->get_permalink() : null,
            'kategori'     => get_term_link((int) ($p['kat_id'] ?? 0), 'product_cat'),
            'side'         => get_permalink((int) ($p['side_id'] ?? 0)),
            'forhandsvis'  => get_preview_post_link($id),
            'hjem'         => home_url('/'),
        ];
        // Som en jobb (Action Scheduler / WP-cron).
        add_filter('wp_doing_cron', '__return_true');
        $ut['cron_permalink'] = get_permalink($id);
        remove_filter('wp_doing_cron', '__return_true');
        return $ut;
    });

    /** { rolle } → kaken for en innlogget bruker med den rollen. */
    $r('/v1461-kake', function($req) {
        $rolle = (string) ($req->get_json_params()['rolle'] ?? 'editor');
        $login = 'hodelos_' . preg_replace('~[^a-z_]~', '', $rolle);
        $u = get_user_by('login', $login);
        $id = $u ? $u->ID : wp_insert_user(['user_login' => $login, 'user_pass' => wp_generate_password(20), 'user_email' => $login . '@example.test', 'role' => $rolle]);
        if (is_wp_error($id)) return ['feil' => $id->get_error_message()];
        $utlop = time() + 2 * HOUR_IN_SECONDS;
        return ['navn' => LOGGED_IN_COOKIE, 'verdi' => wp_generate_auth_cookie($id, $utlop, 'logged_in'), 'kan_redigere' => user_can($id, 'edit_posts')];
    });

    /**
     * { type, ordre_id, plain? } → e-posten slik WooCommerce sender den
     * (WC_Email::send kjører woocommerce_mail_content). Bunnteksten har en
     * lenke til forsiden og en til en side, så det finnes «andre lenker».
     */
    $r('/v1461-epost', function($req) {
        $p = $req->get_json_params() ?: [];
        update_option('amendo_test_epost_fang', '1');
        update_option('amendo_test_epost', [], false);
        update_option('woocommerce_email_footer_text', '<a href="' . home_url('/') . '">Til butikken</a> <a href="' . home_url('/om-oss-1461/') . '">Om oss</a> ' . home_url('/om-oss-1461/'));
        $type = (string) ($p['type'] ?? 'customer_invoice');
        $innstilling = 'woocommerce_' . $type . '_settings';
        $inn = get_option($innstilling, []);
        $inn = is_array($inn) ? $inn : [];
        $inn['enabled'] = 'yes';
        $inn['email_type'] = !empty($p['plain']) ? 'plain' : 'html';
        if ($type === 'new_order') $inn['recipient'] = 'butikk1461@example.test';
        update_option($innstilling, $inn);

        $epost = null;
        foreach (WC()->mailer()->get_emails() as $e) if ($e->id === $type) $epost = $e;
        if (!$epost) return ['feil' => 'ukjent type'];
        $epost->init_settings();
        $epost->enabled = 'yes';
        $epost->email_type = $inn['email_type'];
        if ($type === 'customer_reset_password') {
            $u = get_user_by('login', 'hodelos_customer') ?: get_user_by('id', wp_insert_user(['user_login' => 'hodelos_customer', 'user_pass' => wp_generate_password(20), 'user_email' => 'hodelos_customer@example.test', 'role' => 'customer']));
            $epost->trigger($u->user_login, 'nokkel1461');
        } else {
            $epost->trigger((int) $p['ordre_id']);
        }
        $fanget = get_option('amendo_test_epost', []);
        update_option('amendo_test_epost_fang', '0');
        return ['epost' => $fanget ? end($fanget)['html'] : null, 'antall' => count($fanget)];
    });
});
