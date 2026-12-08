<?php
// Kun for tests/playground (se CLAUDE.md). Lastes som mu-plugin i Playground,
// aldri i en ekte butikk.
//
// 1.4.53, suitene `hovedside`, `enkel-meny` og `henteblokk-yaymail`.
if (!defined('ABSPATH')) exit;

// Den midlertidige mu-pluginen hos en butikk, gjenskapt slik den er beskrevet:
// legger blokken inn via woocommerce_mail_content når e-posten ikke allerede
// inneholder «amendo-henteblokk». Bare når amendo_test_yaymail_mu er satt.
add_filter('woocommerce_mail_content', function($innhold) {
    if (!get_option('amendo_test_yaymail_mu')) return $innhold;
    if (!is_string($innhold) || strpos($innhold, 'amendo-henteblokk') !== false) return $innhold;
    return '<div class="amendo-henteblokk" data-kilde="mu"><p><strong>Henting:</strong> fra mu-pluginen</p></div>' . $innhold;
});

// Suiten enkel-meny prøver filteret: slugger komma-separert i amendo_test_enkel_ekstra.
add_filter('amendo_enkel_meny_tillatt', function($liste) {
    $ekstra = (string) get_option('amendo_test_enkel_ekstra', '');
    return $ekstra === '' ? $liste : array_merge((array) $liste, array_map('trim', explode(',', $ekstra)));
});

add_action('rest_api_init', function() {
    $r = function($sti, $cb) {
        register_rest_route('amendo-test/v1', $sti, ['methods' => 'GET,POST', 'permission_callback' => '__return_true', 'callback' => $cb]);
    };

    /** { post, rolle } → lagringen via admin_post_amendo_save_settings; svarer med adressen den sender til. */
    $r('/v1453-lagre', function($req) {
        $p = $req->get_json_params() ?: [];
        $rolle = (string) ($p['rolle'] ?? 'admin');
        if ($rolle === 'admin') wp_set_current_user(get_user_by('login', 'admin')->ID);
        else wp_set_current_user(wp_insert_user(['user_login' => 'sm' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => $rolle]));
        $_POST = ($p['post'] ?? []) + ['action' => 'amendo_save_settings'];
        $_REQUEST = $_POST + ['_wpnonce' => wp_create_nonce('amendo_settings_nonce'), '_wp_http_referer' => '/'];
        $til = null;
        $kast = function($sted) use (&$til) { $til = $sted; throw new Exception('redirect'); };
        add_filter('wp_redirect', $kast);
        try { do_action('admin_post_amendo_save_settings'); } catch (Exception $e) {}
        remove_filter('wp_redirect', $kast);
        return ['til' => $til, 'hovedside' => get_option('amendo_hovedside', null)];
    });

    /** { login, pass, rolle, epost } → brukeren (lages eller oppdateres), { id }. */
    $r('/v1453-bruker', function($req) {
        $p = $req->get_json_params() ?: [];
        $u = get_user_by('login', (string) $p['login']);
        $data = ['user_login' => (string) $p['login'], 'user_pass' => (string) $p['pass'], 'role' => (string) $p['rolle'],
                 'user_email' => (string) ($p['epost'] ?? $p['login'] . '@example.com'), 'display_name' => (string) $p['login']];
        if ($u) { $data['ID'] = $u->ID; $id = wp_update_user($data); }
        else $id = wp_insert_user($data);
        return ['id' => is_wp_error($id) ? null : (int) $id];
    });

    /** { innst } → amendo_hovedside (null = slett). */
    $r('/v1453-innst', function($req) {
        $p = $req->get_json_params() ?: [];
        if (($p['innst'] ?? null) === null) delete_option('amendo_hovedside');
        else update_option('amendo_hovedside', wp_json_encode($p['innst']), false);
        return ['ok' => true, 'lagret' => get_option('amendo_hovedside', null)];
    });

    /**
     * WordPress sin EKTE oppdateringssjekk (wp_update_plugins()), med svaret
     * fra api.wordpress.org stubbet. Viser hva som sendes (Update URI) og om
     * `checked` har pluginen — det migreringen fra 1.4.46 leser.
     */
    $r('/v1453-oppdatering', function() {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $fil = plugin_basename(AMENDO_SETTINGS_PATH . 'amendo-settings.php');
        delete_site_transient('update_plugins');
        wp_clean_plugins_cache(false);
        $sendt = null;
        $stubb = function($svar, $args, $url) use (&$sendt) {
            if (strpos((string) $url, 'api.wordpress.org/plugins/update-check') === false) return $svar;
            $sendt = json_decode((string) ($args['body']['plugins'] ?? ''), true);
            return ['headers' => [], 'body' => wp_json_encode(['plugins' => [], 'translations' => [], 'no_update' => []]), 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
        };
        add_filter('pre_http_request', $stubb, 1, 3);
        wp_update_plugins();
        remove_filter('pre_http_request', $stubb, 1);
        $t = get_site_transient('update_plugins');
        return [
            'fil'       => $fil,
            'header'    => get_plugin_data(AMENDO_SETTINGS_PATH . 'amendo-settings.php', false, false)['UpdateURI'] ?? null,
            'sendt_uri' => $sendt['plugins'][$fil]['UpdateURI'] ?? null,
            'sendt_med' => isset($sendt['plugins'][$fil]),
            'checked'   => is_object($t) && isset($t->checked[$fil]) ? $t->checked[$fil] : null,
            'tilbud'    => is_object($t) && isset($t->response[$fil]),
        ];
    });

    /** Logg-fila: { linjer } → wc-logs/amendo-test-….log (null = slett). */
    $r('/v1453-logg', function($req) {
        $p = $req->get_json_params() ?: [];
        if (!defined('WC_LOG_DIR')) return ['ok' => false];
        wp_mkdir_p(WC_LOG_DIR);
        $fil = trailingslashit(WC_LOG_DIR) . 'amendo-test-2026-12-08-abc.log';
        if (($p['linjer'] ?? null) === null) { @unlink($fil); return ['ok' => true]; }
        file_put_contents($fil, implode("\n", (array) $p['linjer']) . "\n");
        return ['ok' => true];
    });

    // ── YayMail ─────────────────────────────────────────────────────────────

    /**
     * { aktiv, maler: { id: 'active'|'inactive' }, kode: 'topp'|'hook'|null, mu }
     * → YayMail på/av (neste forespørsel), malene finnes og har status, koden
     * [amendo_henteblokk] eller et Hook-kall i det første tekstelementet.
     */
    $r('/v1453-yaymail', function($req) {
        $p = $req->get_json_params() ?: [];
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $fil = 'yaymail/yaymail.php';
        if (array_key_exists('mu', $p)) update_option('amendo_test_yaymail_mu', $p['mu'] ? '1' : '', false);
        if (array_key_exists('aktiv', $p)) {
            if ($p['aktiv']) { $r = activate_plugin($fil); if (is_wp_error($r)) return ['feil' => $r->get_error_message()]; }
            else deactivate_plugins($fil, true);
            return ['aktiv' => is_plugin_active($fil)];
        }
        if (!class_exists('\YayMail\YayMailTemplate')) return ['feil' => 'YayMail er ikke lastet'];
        $ut = [];
        foreach ((array) ($p['maler'] ?? []) as $id => $status) {
            $t = new \YayMail\YayMailTemplate((string) $id);
            $pid = $t->get_id();
            if (!$pid) { $ut[$id] = 'finnes ikke'; continue; }
            update_post_meta($pid, '_yaymail_status', (string) $status);
            $els = get_post_meta($pid, '_yaymail_elements', true);
            $els = is_array($els) ? $els : [];
            // Tilbake til standard først, så forrige sak ikke henger igjen.
            if (!isset($p['beholde'])) $els = yaymail_get_default_elements((string) $id);
            $kode = $p['kode'] ?? null;
            if ($kode) {
                $tekst = $kode === 'topp' ? '[amendo_henteblokk]' : '[yaymail_custom_hook hook="woocommerce_email_before_order_table"]';
                $satt = false;
                foreach ($els as &$el) {
                    if (($el['type'] ?? '') === 'text' && isset($el['data']['rich_text']) && is_string($el['data']['rich_text'])) {
                        $el['data']['rich_text'] .= '<p>' . $tekst . '</p>';
                        $satt = true;
                        break;
                    }
                }
                unset($el);
                if (!$satt) return ['feil' => 'fant ikke et tekstelement', 'typer' => array_column($els, 'type')];
            }
            update_post_meta($pid, '_yaymail_elements', $els);
            $ut[$id] = ['id' => $pid, 'typer' => array_column($els, 'type')];
        }
        return ['maler' => $ut];
    });

    /**
     * Kodene YayMail kjenner for e-posten, og vår kode i redigeringen
     * (eksempelordre) — med YayMail sin EGEN funksjon for redigeringen, som
     * sender malen med (TemplateModel::get_shortcode_executor_data()).
     */
    $r('/v1453-yaymail-koder', function($req) {
        if (!function_exists('yaymail_get_email_shortcodes') || !class_exists('\YayMail\Models\TemplateModel')) return ['feil' => 'YayMail er ikke lastet'];
        $id = (string) ($req->get_param('epost') ?: 'customer_processing_order');
        $koder = yaymail_get_email_shortcodes($id);
        $eksempel = null;
        foreach (\YayMail\Models\TemplateModel::get_shortcodes_by_template_name_and_order_id($id, 'sample_order') as $k) {
            if (($k['name'] ?? '') === 'amendo_henteblokk') $eksempel = (string) ($k['content'] ?? '');
        }
        return ['navn' => array_values(array_column($koder, 'name')), 'eksempel' => $eksempel];
    });

    /** { id, epost, ganger } → e-posten sendt `ganger` ganger i samme forespørsel, fanget før wp_mail. */
    $r('/v1453-send', function($req) {
        $p = $req->get_json_params() ?: [];
        $fanget = [];
        $f = function($svar, $a) use (&$fanget) { $fanget[] = ['til' => (array) $a['to'], 'emne' => (string) $a['subject'], 'html' => (string) $a['message']]; return true; };
        add_filter('pre_wp_mail', $f, 1, 2);
        for ($i = 0; $i < max(1, (int) ($p['ganger'] ?? 1)); $i++) {
            foreach (WC()->mailer()->get_emails() as $e) {
                if ($e->id === ($p['epost'] ?? '')) $e->trigger((int) ($p['id'] ?? 0));
            }
        }
        remove_filter('pre_wp_mail', $f, 1);
        return ['sendt' => $fanget];
    });
});
