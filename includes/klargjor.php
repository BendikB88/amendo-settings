<?php
/**
 * POST /amendo-settings/v1/nettbutikk/klargjor (1.4.55) — platform kobler en
 * ny frontend til butikken i ett kall.
 *
 * Bare administrator (`manage_options`) innlogget med APPLIKASJONSPASSORD
 * (rest_get_authenticated_app_password()) eller med platform-tokenet fra
 * mu-pluginen amendo-login (1.4.55, amendo_nettbutikk_platform_innlogging());
 * innlogging med kapsel + nonce fra wp-admin avvises (403), uten innlogging
 * 401. Gjelder alle /nettbutikk/*-rutene, også deploy-hook i bygg.php. Kroppen: { frontend_url }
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
 *
 * 1.4.57: valgfritt `mal` ('bakeri' | 'retail') setter «Nettsidemal»
 * (includes/nettside-mal.php); utelatt eller null = urørt, alt annet = 400
 * `amendo_klargjor_ugyldig_mal` før noe er endret. Svaret har `mal` (det som
 * står etter kallet, '' = ikke valgt). PUT nettbutikk/mal { mal } setter bare
 * malen ('' eller null = ikke valgt), med samme tilgang.
 *
 * Også her: PUT nettbutikk/frontend-url { url } (bare adressen, samme tilgang),
 * og hvem nøklene tilhører — i kortet Frontend og på Oversikt (se under).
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
    if (!amendo_nettbutikk_platform_innlogging()) {
        return new WP_Error('amendo_klargjor_applikasjonspassord', 'Bare med applikasjonspassord eller innlogging fra platform (amendo-login).', ['status' => 403]);
    }
    return true;
}

/**
 * Er DENNE forespørselen logget inn av platform — ikke med kapsel fra wp-admin?
 *  - applikasjonspassord (rest_get_authenticated_app_password()), eller
 *  - mu-pluginen amendo-login (1.4.55, kontrakt avtalt med Bendik 09.12.2026):
 *    `amendo_login_token_bruker()` gir bruker-ID-en platform-tokenet logget
 *    inn i denne forespørselen, ellers 0. Den må være den innloggede brukeren.
 * En administrator som bare har kapselen fra wp-admin, er ingen av delene.
 */
function amendo_nettbutikk_platform_innlogging() {
    $bruker = get_current_user_id();
    if ($bruker <= 0) return false;
    if (function_exists('rest_get_authenticated_app_password') && rest_get_authenticated_app_password()) return true;
    if (function_exists('amendo_login_token_bruker')) {
        $token = (int) amendo_login_token_bruker();
        if ($token > 0 && $token === $bruker) return true;
    }
    return false;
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
    $url = amendo_klargjor_url(is_array($p) ? ($p['frontend_url'] ?? null) : null);
    if ($url === '') {
        return new WP_REST_Response(['code' => 'amendo_klargjor_ugyldig_url', 'message' => 'frontend_url må være en https-adresse.'], 400);
    }
    // 1.4.57: malen sjekkes også før noe endres.
    $mal = is_array($p) && array_key_exists('mal', $p) && $p['mal'] !== null ? $p['mal'] : null;
    if ($mal !== null && !amendo_klargjor_mal_gyldig($mal)) {
        return new WP_REST_Response(['code' => 'amendo_klargjor_ugyldig_mal', 'message' => 'mal må være bakeri eller retail.'], 400);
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
    if ($mal !== null) update_option('amendo_nettside_mal', $mal);

    $gamle = get_option('amendo_klargjor_nokler', []);
    update_option('amendo_klargjor_nokler', [$prod[0], $prev[0]], false);
    delete_transient('amendo_oversikt_v1'); // eierne på Oversikt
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
        'mal'               => amendo_nettside_mal(),
    ], 200);
}

// ── PUT nettbutikk/frontend-url { url } ─────────────────────────────────────
//
// Samme tilgang og samme krav til adressen som klargjør, men endrer BARE
// amendo_frontend_url: ingen nøkler, ingen secrets. Til når frontenden får ny
// adresse (eget domene) uten at noe annet skal byttes.

add_action('rest_api_init', function() {
    register_rest_route('amendo-settings/v1', '/nettbutikk/frontend-url', [
        'methods'             => 'PUT',
        'permission_callback' => 'amendo_klargjor_tilgang',
        'callback'            => 'amendo_klargjor_frontend_url',
    ]);
});

/**
 * https-adressen renset som feltet i admin, eller '' når den ikke er gyldig.
 * ⚠ Strengere enn feltet: esc_url_raw() setter selv et skjema foran tekst uten
 * skjema («ikke en adresse» → «https://ikke%20en%20adresse»), så verdien må
 * SELV begynne med https://, og verten må være et vanlig vertsnavn med punktum.
 */
function amendo_klargjor_url($verdi) {
    if (!is_string($verdi) || stripos(trim($verdi), 'https://') !== 0) return '';
    $url = amendo_frontend_url_rens($verdi);
    $vert = (string) (wp_parse_url($url, PHP_URL_HOST) ?? '');
    if (strpos($url, 'https://') !== 0 || !preg_match('/^(?=.{4,253}$)([a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,63}$/i', $vert)) return '';
    return $url;
}

function amendo_klargjor_frontend_url(WP_REST_Request $req) {
    $p = $req->get_json_params();
    $url = amendo_klargjor_url(is_array($p) ? ($p['url'] ?? null) : null);
    if ($url === '') {
        return new WP_REST_Response(['code' => 'amendo_klargjor_ugyldig_url', 'message' => 'url må være en https-adresse.'], 400);
    }
    update_option('amendo_frontend_url', $url);
    return new WP_REST_Response(['frontend_url' => $url], 200);
}

// ── PUT nettbutikk/mal { mal } (1.4.57) ─────────────────────────────────────
//
// Bare «Nettsidemal» (includes/nettside-mal.php), samme tilgang som de andre
// nettbutikk-rutene. 'bakeri' | 'retail'; '' eller null = ikke valgt.

add_action('rest_api_init', function() {
    register_rest_route('amendo-settings/v1', '/nettbutikk/mal', [
        'methods'             => 'PUT',
        'permission_callback' => 'amendo_klargjor_tilgang',
        'callback'            => 'amendo_klargjor_mal',
    ]);
});

/** Nøyaktig en av malene (ingen trimming eller store bokstaver). */
function amendo_klargjor_mal_gyldig($mal) {
    return is_string($mal) && isset(AMENDO_NETTSIDE_MALER[$mal]);
}

function amendo_klargjor_mal(WP_REST_Request $req) {
    $p = $req->get_json_params();
    if (!is_array($p) || !array_key_exists('mal', $p)) {
        return new WP_REST_Response(['code' => 'amendo_klargjor_ugyldig_mal', 'message' => 'mal må være bakeri, retail eller tom.'], 400);
    }
    $mal = $p['mal'] === null ? '' : $p['mal'];
    if ($mal !== '' && !amendo_klargjor_mal_gyldig($mal)) {
        return new WP_REST_Response(['code' => 'amendo_klargjor_ugyldig_mal', 'message' => 'mal må være bakeri, retail eller tom.'], 400);
    }
    update_option('amendo_nettside_mal', $mal);
    return new WP_REST_Response(['mal' => amendo_nettside_mal()], 200);
}

// ── Hvem nøklene tilhører (admin og Oversikt) ───────────────────────────────
//
// WooCommerce-nøklene virker med rettighetene til brukeren de tilhører. Mister
// brukeren administratorrollen, eller slettes den, slutter frontenden å kunne
// skrive (og lese ordre) — uten at noe sier fra. Derfor vises eieren i kortet
// Frontend, og Oversikt varsler (C, `vercel_nokler`).

/**
 * [ { beskrivelse, key_id, nokkel (finnes), user_id, bruker (navn/login) | null,
 *     admin (bool), problem: null | 'nokkel_mangler' | 'bruker_mangler' | 'ikke_admin' } ]
 * Tom liste når klargjør aldri er kjørt.
 */
function amendo_klargjor_eiere() {
    global $wpdb;
    $ider = get_option('amendo_klargjor_nokler', []);
    $ut = [];
    foreach (is_array($ider) ? $ider : [] as $i => $id) {
        $rad = $wpdb->get_row($wpdb->prepare("SELECT key_id, user_id, description FROM {$wpdb->prefix}woocommerce_api_keys WHERE key_id = %d", (int) $id), ARRAY_A);
        $navn = $rad ? (string) $rad['description'] : ($i === 0 ? 'Vercel Production' : 'Vercel Preview');
        $bruker = $rad ? get_userdata((int) $rad['user_id']) : false;
        $admin = $bruker ? user_can($bruker, 'manage_options') : false;
        $ut[] = [
            'beskrivelse' => $navn,
            'key_id'      => (int) $id,
            'nokkel'      => (bool) $rad,
            'user_id'     => $rad ? (int) $rad['user_id'] : 0,
            'bruker'      => $bruker ? ['navn' => $bruker->display_name, 'login' => $bruker->user_login] : null,
            'admin'       => $admin,
            'problem'     => !$rad ? 'nokkel_mangler' : (!$bruker ? 'bruker_mangler' : (!$admin ? 'ikke_admin' : null)),
        ];
    }
    return $ut;
}

function amendo_klargjor_problem_tekst(array $e) {
    switch ($e['problem']) {
        case 'nokkel_mangler': return 'nøkkelen finnes ikke lenger i WooCommerce';
        case 'bruker_mangler': return 'brukeren (#' . $e['user_id'] . ') finnes ikke';
        case 'ikke_admin':     return $e['bruker']['login'] . ' er ikke lenger administrator';
    }
    return '';
}

/** Linjene i kortet Frontend (fanen Butikk). HTML, escapet. */
function amendo_klargjor_eiere_html() {
    $eiere = amendo_klargjor_eiere();
    if (!$eiere) return '<strong>WooCommerce-nøkler:</strong> ikke laget fra platform';
    $ut = [];
    foreach ($eiere as $e) {
        $hvem = $e['bruker'] ? $e['bruker']['navn'] . ' (' . $e['bruker']['login'] . ')' : '—';
        $linje = '<strong>' . esc_html($e['beskrivelse']) . ':</strong> ' . esc_html($hvem);
        if ($e['problem']) $linje .= ' <span class="amendo-klargjor-problem">⚠ ' . esc_html(amendo_klargjor_problem_tekst($e)) . '</span>';
        elseif ($e['admin']) $linje .= ' — administrator';
        $ut[] = $linje;
    }
    return implode('<br>', $ut);
}

add_filter('amendo_oversikt_sjekker', function($liste) {
    $liste['vercel_nokler'] = [
        'del'     => 'C',
        'tittel'  => 'WooCommerce-nøklene til Vercel tilhører en administrator',
        'sjekk'   => 'amendo_klargjor_oversikt_sjekk',
        'lenke'   => admin_url('admin.php?page=amendo-settings&tab=butikk'),
        'manuell' => false,
    ];
    return $liste;
});

function amendo_klargjor_oversikt_sjekk() {
    $eiere = amendo_klargjor_eiere();
    if (!$eiere) return ['status' => 'skjult', 'tekst' => 'Ikke laget fra platform'];
    $linjer = [];
    foreach ($eiere as $e) {
        if ($e['problem']) $linjer[] = ['antall' => 1, 'tekst' => $e['beskrivelse'] . ': ' . amendo_klargjor_problem_tekst($e)];
    }
    if (!$linjer) return ['status' => 'ok', 'antall' => 0, 'tekst' => 'Begge tilhører en administrator'];
    return ['status' => 'mangler', 'antall' => count($linjer), 'tekst' => 'Frontenden kan miste tilgangen til WooCommerce. Kjør klargjør fra platform på nytt med en administrator.', 'linjer' => $linjer];
}

// Oversikt er mellomlagret i 5 minutter — en rolle som endres skal synes med en gang.
foreach (['set_user_role', 'add_user_role', 'remove_user_role', 'deleted_user'] as $krok) {
    add_action($krok, function() { delete_transient('amendo_oversikt_v1'); });
}
