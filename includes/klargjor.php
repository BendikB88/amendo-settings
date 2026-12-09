<?php
/**
 * POST /amendo-settings/v1/nettbutikk/klargjor (1.4.55) — platform kobler en
 * ny frontend til butikken i ett kall.
 *
 * Bare administrator (`manage_options`) innlogget med APPLIKASJONSPASSORD
 * (rest_get_authenticated_app_password()); innlogging med kapsel + nonce fra
 * wp-admin avvises (403), uten innlogging 401. Kroppen: { frontend_url }
 * (https, renset som feltet i admin — amendo_frontend_url_rens()); ugyldig =
 * 400 før noe er endret.
 *
 * Kallet:
 *   - lager to WooCommerce-nøkkelpar på administratoren som kaller:
 *     «Vercel Production» (read_write) og «Vercel Preview» (read);
 *   - genererer kasse-secret, revaliderings-secret og test-secret (64 hex,
 *     som «Generer ny» i hemmeligheter.php);
 *   - lagrer frontend_url;
 *   - sletter nøklene et TIDLIGERE klargjør-kall laget (ID-ene i
 *     `amendo_klargjor_nokler`) — aldri andre nøkler. Kallet kan derfor
 *     gjentas for å gjenopprette: alt får nye verdier, og de gamle nøklene
 *     slutter å virke.
 *
 * ⚠⚠ Svaret er det ENESTE stedet verdiene finnes i klartekst: WooCommerce
 * lagrer bare en hash av consumer key, og ingen rute eller adminside viser
 * secretene igjen (bare «Satt, 64 tegn»). Ingenting skrives til logg, og
 * ingenting av det står i /settings. Svaret har no-store (nocache.php).
 *
 * Feiler en nøkkel, slettes de nye som ble laget, og ingenting annet er
 * endret (500). De gamle nøklene slettes først når alt det nye er lagret.
 */

if (!defined('ABSPATH')) exit;

add_action('rest_api_init', function() {
    register_rest_route('amendo-settings/v1', '/nettbutikk/klargjor', [
        'methods'             => 'POST',
        'permission_callback' => 'amendo_klargjor_tilgang',
        'callback'            => 'amendo_klargjor',
    ]);
});

function amendo_klargjor_tilgang() {
    if (!is_user_logged_in()) {
        return new WP_Error('amendo_klargjor_innlogging', 'Krever innlogging med applikasjonspassord.', ['status' => 401]);
    }
    if (!current_user_can('manage_options')) {
        return new WP_Error('amendo_klargjor_tilgang', 'Bare for administrator.', ['status' => 403]);
    }
    if (!function_exists('rest_get_authenticated_app_password') || !rest_get_authenticated_app_password()) {
        return new WP_Error('amendo_klargjor_applikasjonspassord', 'Bare med applikasjonspassord.', ['status' => 403]);
    }
    return true;
}

/** Ett nøkkelpar som WooCommerce lager dem (WC_Auth/WC_AJAX). [key_id, consumer_key, consumer_secret] eller null. */
function amendo_klargjor_lag_nokkel($bruker_id, $beskrivelse, $tilgang) {
    global $wpdb;
    $ck = 'ck_' . wc_rand_hash();
    $cs = 'cs_' . wc_rand_hash();
    $ok = $wpdb->insert($wpdb->prefix . 'woocommerce_api_keys', [
        'user_id'         => (int) $bruker_id,
        'description'     => $beskrivelse,
        'permissions'     => $tilgang,
        'consumer_key'    => wc_api_hash($ck),
        'consumer_secret' => $cs,
        'truncated_key'   => substr($ck, -7),
    ], ['%d', '%s', '%s', '%s', '%s', '%s']);
    if (!$ok) return null;
    return [(int) $wpdb->insert_id, $ck, $cs];
}

function amendo_klargjor_slett_nokler(array $ider) {
    global $wpdb;
    $n = 0;
    foreach (array_unique(array_filter(array_map('intval', $ider))) as $id) {
        $n += (int) $wpdb->delete($wpdb->prefix . 'woocommerce_api_keys', ['key_id' => $id], ['%d']);
    }
    return $n;
}

function amendo_klargjor(WP_REST_Request $req) {
    if (!function_exists('wc_rand_hash') || !function_exists('wc_api_hash')) {
        return new WP_REST_Response(['code' => 'amendo_klargjor_uten_wc', 'message' => 'WooCommerce er ikke aktivert.'], 503);
    }
    $p = $req->get_json_params();
    $inn = is_array($p) && is_string($p['frontend_url'] ?? null) ? $p['frontend_url'] : '';
    $url = $inn === '' ? '' : amendo_frontend_url_rens($inn);
    if ($url === '' || strpos($url, 'https://') !== 0) {
        return new WP_REST_Response(['code' => 'amendo_klargjor_ugyldig_url', 'message' => 'frontend_url må være en https-adresse.'], 400);
    }

    $bruker = get_current_user_id();
    $prod = amendo_klargjor_lag_nokkel($bruker, 'Vercel Production', 'read_write');
    $prev = $prod ? amendo_klargjor_lag_nokkel($bruker, 'Vercel Preview', 'read') : null;
    if (!$prod || !$prev) {
        amendo_klargjor_slett_nokler(array_filter([$prod[0] ?? 0, $prev[0] ?? 0]));
        return new WP_REST_Response(['code' => 'amendo_klargjor_nokkel_feilet', 'message' => 'Kunne ikke lage WooCommerce-nøklene. Ingenting er endret.'], 500);
    }

    $kasse = bin2hex(random_bytes(32));
    $reval = bin2hex(random_bytes(32));
    $test  = bin2hex(random_bytes(32));
    update_option('amendo_kasse_secret', $kasse);
    update_option('amendo_revalidate_secret', $reval);
    update_option('amendo_kasse_test_secret', $test);
    update_option('amendo_frontend_url', $url);

    $gamle = get_option('amendo_klargjor_nokler', []);
    update_option('amendo_klargjor_nokler', [$prod[0], $prev[0]], false);
    $slettet = amendo_klargjor_slett_nokler(is_array($gamle) ? $gamle : []);

    return new WP_REST_Response([
        'frontend_url'      => $url,
        'woocommerce'       => [
            'production' => ['beskrivelse' => 'Vercel Production', 'tilgang' => 'read_write', 'key_id' => $prod[0], 'consumer_key' => $prod[1], 'consumer_secret' => $prod[2]],
            'preview'    => ['beskrivelse' => 'Vercel Preview', 'tilgang' => 'read', 'key_id' => $prev[0], 'consumer_key' => $prev[1], 'consumer_secret' => $prev[2]],
        ],
        'kasse_secret'      => $kasse,
        'revalidate_secret' => $reval,
        'test_secret'       => $test,
        'slettede_nokler'   => $slettet,
    ], 200);
}
