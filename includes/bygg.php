<?php
/**
 * Nytt bygg av nettsiden når et innebygd felt endres (1.4.54).
 *
 * `nettbutikk.deploy_hook` er en hemmelig URL (Vercel sin «Deploy Hook»): et
 * POST dit starter et nytt bygg av frontenden. Den er en HEMMELIGHET:
 *
 *  - Den settes BARE av platform, via `PUT /amendo-settings/v1/nettbutikk/deploy-hook`
 *    { url } (null eller '' sletter) med en administrator (`manage_options`,
 *    f.eks. et applikasjonspassord). Det finnes ikke noe felt i admin.
 *  - Den vises aldri: ikke i /settings, ikke i admin, ikke i REST-svaret
 *    (bare `satt: true/false`), ikke i loggen. Lagret med autoload av.
 *  - Bare https og bare vertene i `amendo_deploy_hook_verter` (standard
 *    api.vercel.com), så den aldri kan peke inn i butikkens eget nett.
 *
 * Feltene som bygges inn (amendo_bygg_felter(), NØYAKTIG Bendiks liste fra
 * 08.12.2026: butikk.navn, butikk.domener, butikk.bransje, butikk.logo,
 * butikk.logo_mork, design.tema, design.farger, design.font_overskrift,
 * kontakt.telefon, kontakt.epost, levering.produkt_id, levering.pris,
 * helsebygget.navn og henting.gamle_felter — andre felt starter aldri et
 * bygg; 1.4.57, Bendik 18.12.2026: ALLE designfeltene, altså også
 * design.primærfarge, design.sekundærfarge, design.font_brodtekst,
 * design.forsideflate og design.hjorneradius): når en av dem får en NY
 * verdi — uansett hvor den lagres (hovedskjemaet, en modul, WP-CLI) —
 * planlegges jobben `amendo_bygg_start` 2 minutter fram. Flere endringer i
 * løpet av de 2 minuttene blir ett bygg. Uten deploy hook skjer ingenting.
 * Jobben gjør ett POST, uten innhold, og lagrer bare tid, status, HTTP-kode og
 * hvilke felter som var endret (`amendo_bygg_sist`) — aldri adressen eller
 * svaret. Siste bygg vises på Oversikt (modulen hovedside) og i fanen Butikk.
 *
 * 1.4.55: også https://platform.amendo.no/ (platform bygger selv). Den krever
 * en HEMMELIGHET per butikk, satt i samme PUT ({ url, hemmelighet }, 32–512
 * tegn uten mellomrom), lagret i `amendo_deploy_hook_hemmelighet` (autoload
 * av) og aldri vist. Kallet dit er signert (amendo_bygg_signer()):
 *   POST, Content-Type: application/json, kropp {"felter":[...],"tid":T}
 *   X-Amendo-Tidspunkt: T (unix-sekunder)
 *   X-Amendo-Signatur: sha256=<hex HMAC-SHA256 med hemmeligheten over "T.<kroppen>">
 * Platform skal sjekke signaturen med hash_equals/timingSafeEqual og avvise et
 * tidspunkt som er mer enn 5 minutter unna. Uten hemmelighet sendes INGENTING
 * til platform (bygget «feilet», fail-closed). Vercel som før (uten innhold,
 * uten signatur); bytte til Vercel eller sletting tar hemmeligheten bort.
 *
 * Tilgang (1.4.55): som de andre /nettbutikk/*-rutene — amendo_klargjor_tilgang()
 * i klargjor.php (administrator med applikasjonspassord eller amendo-login).
 */

if (!defined('ABSPATH')) exit;

const AMENDO_BYGG_VENT = 120;
const AMENDO_BYGG_PLATFORM_VERT = 'platform.amendo.no';

/**
 * option => [navn, funksjon som gjør den LAGREDE verdien om til verdien
 * nettsiden får]. Sammenligningen er på den verdien, så en lagring som ikke
 * endrer noe for nettsiden, ikke gir noe bygg.
 */
function amendo_bygg_felter() {
    $json = function($v) { $d = json_decode((string) $v, true); return is_array($d) ? $d : []; };
    $tekst = function($v) { return trim((string) $v); };
    // Nøyaktig feltene Bendik listet (08.12.2026), og fra 1.4.57 alle
    // designfeltene. Andre felt starter aldri et bygg.
    return [
        'amendo_butikk_navn'            => ['butikk.navn', function($v) { return $v === false ? (string) get_bloginfo('name') : (string) $v; }],
        'amendo_butikk_domener'         => ['butikk.domener', function($v) use ($json) { return amendo_nettside_domener_rens($json($v)); }],
        'amendo_butikk_bransje'         => ['butikk.bransje', function($v) { return amendo_nettside_bransje_rens((string) $v); }],
        'amendo_butikk_logo'            => ['butikk.logo', $tekst],
        'amendo_butikk_logo_mork'       => ['butikk.logo_mork', $tekst],
        'amendo_design_tema'            => ['design.tema', $tekst],
        'amendo_design_farger'          => ['design.farger', function($v) use ($json) { return amendo_nettside_farger_rens($json($v)); }],
        'amendo_design_font_overskrift' => ['design.font_overskrift', function($v) use ($json) { return amendo_nettside_font_rens($json($v)); }],
        // 1.4.57: resten av designfeltene (Bendik, 18.12.2026).
        'amendo_design_primærfarge'     => ['design.primærfarge', function($v) { return is_string($v) ? $v : ''; }],
        'amendo_design_sekundærfarge'   => ['design.sekundærfarge', function($v) { return is_string($v) ? $v : ''; }],
        'amendo_design_font_brodtekst'  => ['design.font_brodtekst', function($v) { return amendo_nettside_font_rens(['familie' => (string) $v])['familie']; }],
        'amendo_design_forsideflate'    => ['design.forsideflate', function($v) { return amendo_nettside_farge($v); }],
        'amendo_design_hjorneradius'    => ['design.hjorneradius', function($v) { return amendo_nettside_radius($v === false ? '' : $v); }],
        // 1.4.58: designfeltene fra retail-konfigen.
        'amendo_design_utseende'        => ['design.utseende', function($v) { return amendo_nettside_utseende_rens($v); }],
        'amendo_design_kategorirad_i_meny' => ['design.kategorirad_i_meny', function($v) { return $v === false ? null : amendo_nettside_av_paa($v); }], // false = finnes ikke (ikke «Av»)
        'amendo_kontakt_telefon'        => ['kontakt.telefon', $tekst],
        'amendo_kontakt_epost'          => ['kontakt.epost', $tekst],
        'amendo_levering_produkt_id'    => ['levering.produkt_id', function($v) { return amendo_mal_tall($v === false ? '' : $v, 1, PHP_INT_MAX); }],
        'amendo_levering_pris'          => ['levering.pris', function($v) {
            $p = trim(str_replace(',', '.', (string) $v));
            return ($p === '' || !is_numeric($p) || (float) $p < 0) ? null : round((float) $p, 2);
        }],
        'amendo_helsebygget_navn'       => ['helsebygget.navn', $tekst],
        'amendo_henting_gamle_felter'   => ['henting.gamle_felter', function($v) use ($json) { return $json($v); }],
    ];
}

foreach (array_keys(amendo_bygg_felter()) as $amendo_bygg_option) {
    add_action('update_option_' . $amendo_bygg_option, function($gammel, $ny, $option) {
        amendo_bygg_endret($option, $gammel, $ny);
    }, 10, 3);
    add_action('add_option_' . $amendo_bygg_option, function($option, $ny) {
        amendo_bygg_endret($option, false, $ny);
    }, 10, 2);
}
unset($amendo_bygg_option);

/** Planlegger bygget når verdien nettsiden får, faktisk er endret. */
function amendo_bygg_endret($option, $gammel, $ny) {
    $felter = amendo_bygg_felter();
    if (!isset($felter[$option])) return;
    [$navn, $verdi] = $felter[$option];
    if ($verdi($gammel) === $verdi($ny)) return;
    if (amendo_deploy_hook() === '') return;

    $venter = get_option('amendo_bygg_venter', []);
    $venter = is_array($venter) ? $venter : [];
    if (!in_array($navn, $venter, true)) $venter[] = $navn;
    update_option('amendo_bygg_venter', $venter, false);
    if (!wp_next_scheduled('amendo_bygg_start')) wp_schedule_single_event(time() + AMENDO_BYGG_VENT, 'amendo_bygg_start');
}

// ── Deploy hook ─────────────────────────────────────────────────────────────

function amendo_deploy_hook_verter() {
    return array_values(array_filter(array_map('strtolower', (array) apply_filters('amendo_deploy_hook_verter', ['api.vercel.com', AMENDO_BYGG_PLATFORM_VERT])), 'is_string'));
}

/** Gyldig hook-URL, ellers ''. */
function amendo_deploy_hook_rens($url) {
    $url = trim(is_string($url) ? $url : '');
    if ($url === '' || strlen($url) > 500 || preg_match('/[\s<>"\'\\\\]/', $url)) return '';
    $d = wp_parse_url($url);
    if (!is_array($d) || strtolower($d['scheme'] ?? '') !== 'https' || isset($d['user']) || isset($d['pass']) || isset($d['port'])) return '';
    return in_array(strtolower($d['host'] ?? ''), amendo_deploy_hook_verter(), true) ? $url : '';
}

/** Går hooken til platform (signert), ikke til Vercel? */
function amendo_deploy_hook_til_platform($url) {
    return strtolower((string) wp_parse_url((string) $url, PHP_URL_HOST)) === AMENDO_BYGG_PLATFORM_VERT;
}

/** Hemmeligheten for platform, eller ''. Aldri ut av pluginen. */
function amendo_deploy_hook_hemmelighet() {
    $h = (string) get_option('amendo_deploy_hook_hemmelighet', '');
    return amendo_deploy_hook_hemmelighet_gyldig($h) ? $h : '';
}

function amendo_deploy_hook_hemmelighet_gyldig($h) {
    return is_string($h) && strlen($h) >= 32 && strlen($h) <= 512 && !preg_match('/[\s\x00-\x1f\x7f]/', $h);
}

/** [tidspunkt, kropp, signatur] for et kall til platform. */
function amendo_bygg_signer(array $felter, $hemmelighet, $tid = null) {
    $tid = $tid === null ? time() : (int) $tid;
    $kropp = wp_json_encode(['felter' => array_values($felter), 'tid' => $tid]);
    return [$tid, $kropp, 'sha256=' . hash_hmac('sha256', $tid . '.' . $kropp, $hemmelighet)];
}

/** Den lagrede hooken, eller ''. Aldri ut av pluginen. */
function amendo_deploy_hook() {
    return amendo_deploy_hook_rens((string) get_option('amendo_deploy_hook', ''));
}

add_action('rest_api_init', function() {
    register_rest_route('amendo-settings/v1', '/nettbutikk/deploy-hook', [
        [
            'methods'             => 'GET',
            'permission_callback' => 'amendo_klargjor_tilgang',
            'callback'            => function() { return new WP_REST_Response(amendo_bygg_status(), 200); },
        ],
        [
            'methods'             => 'PUT,POST',
            'permission_callback' => 'amendo_klargjor_tilgang',
            'callback'            => 'amendo_deploy_hook_sett',
        ],
    ]);
});

function amendo_deploy_hook_sett(WP_REST_Request $req) {
    $p = $req->get_json_params();
    if (!is_array($p) || !array_key_exists('url', $p)) {
        return new WP_REST_Response(['code' => 'amendo_deploy_hook_ugyldig', 'message' => 'Mangler url.'], 400);
    }
    $raa = $p['url'];
    if ($raa === null || $raa === '') {
        delete_option('amendo_deploy_hook');
        delete_option('amendo_deploy_hook_hemmelighet');
        delete_option('amendo_bygg_venter');
        wp_clear_scheduled_hook('amendo_bygg_start');
        return new WP_REST_Response(amendo_bygg_status(), 200);
    }
    $url = amendo_deploy_hook_rens($raa);
    if ($url === '') {
        // Verdien gjentas ikke i svaret.
        return new WP_REST_Response(['code' => 'amendo_deploy_hook_ugyldig', 'message' => 'Ugyldig adresse: bare https og vertene ' . implode(', ', amendo_deploy_hook_verter()) . '.'], 400);
    }
    if (amendo_deploy_hook_til_platform($url)) {
        // Hemmeligheten settes sammen med lenken, og gjentas aldri i svaret.
        if (!amendo_deploy_hook_hemmelighet_gyldig($p['hemmelighet'] ?? null)) {
            return new WP_REST_Response(['code' => 'amendo_deploy_hook_hemmelighet', 'message' => 'platform.amendo.no krever «hemmelighet» (32–512 tegn uten mellomrom) i samme kall.'], 400);
        }
        update_option('amendo_deploy_hook_hemmelighet', $p['hemmelighet'], false);
    } else {
        delete_option('amendo_deploy_hook_hemmelighet');
    }
    update_option('amendo_deploy_hook', $url, false);
    return new WP_REST_Response(amendo_bygg_status(), 200);
}

// ── Jobben ──────────────────────────────────────────────────────────────────

add_action('amendo_bygg_start', 'amendo_bygg_kjor');

function amendo_bygg_kjor() {
    $venter = get_option('amendo_bygg_venter', []);
    delete_option('amendo_bygg_venter');
    $hook = amendo_deploy_hook();
    if ($hook === '') return;

    $felter = is_array($venter) ? array_values(array_filter($venter, 'is_string')) : [];
    $args = [
        'timeout'     => 15,
        'redirection' => 0,
        // Uten nettstedets adresse (WordPress sin standard har den med).
        'user-agent'  => 'amendo-settings',
        'body'        => '',
    ];
    if (amendo_deploy_hook_til_platform($hook)) {
        $hemmelighet = amendo_deploy_hook_hemmelighet();
        if ($hemmelighet === '') {
            // Fail-closed: aldri et usignert kall til platform.
            update_option('amendo_bygg_sist', ['tid' => time(), 'status' => 'feilet', 'kode' => null, 'felter' => $felter], false);
            return;
        }
        [$tid, $kropp, $signatur] = amendo_bygg_signer($felter, $hemmelighet);
        $args['body'] = $kropp;
        $args['headers'] = ['Content-Type' => 'application/json', 'X-Amendo-Tidspunkt' => (string) $tid, 'X-Amendo-Signatur' => $signatur];
    }
    $svar = wp_remote_post($hook, $args);
    $kode = is_wp_error($svar) ? null : (int) wp_remote_retrieve_response_code($svar);
    update_option('amendo_bygg_sist', [
        'tid'    => time(),
        'status' => ($kode !== null && $kode >= 200 && $kode < 300) ? 'startet' : 'feilet',
        'kode'   => $kode,
        'felter' => $felter,
    ], false);
}

/** { satt, sist, neste, venter } — aldri adressen. */
function amendo_bygg_status() {
    $sist = get_option('amendo_bygg_sist', null);
    $neste = wp_next_scheduled('amendo_bygg_start');
    $venter = get_option('amendo_bygg_venter', []);
    return [
        'satt'   => amendo_deploy_hook() !== '',
        // 1.4.55: true når hooken går til platform og hemmeligheten er satt (aldri verdien).
        'signert' => amendo_deploy_hook() !== '' && amendo_deploy_hook_til_platform(amendo_deploy_hook()) && amendo_deploy_hook_hemmelighet() !== '',
        'sist'   => is_array($sist) ? [
            'tid'    => (int) ($sist['tid'] ?? 0),
            'status' => (string) ($sist['status'] ?? ''),
            'kode'   => isset($sist['kode']) ? (int) $sist['kode'] : null,
            'felter' => array_values((array) ($sist['felter'] ?? [])),
        ] : null,
        'neste'  => $neste ? (int) $neste : null,
        'venter' => is_array($venter) ? array_values($venter) : [],
    ];
}

/** Kort status til admin (Oversikt og fanen Butikk). HTML, escapet. */
function amendo_bygg_status_html() {
    $s = amendo_bygg_status();
    $ut = [];
    $ut[] = $s['satt'] ? '<strong>Deploy hook:</strong> satt (settes av platform)' : '<strong>Deploy hook:</strong> ikke satt — nettsiden bygges ikke på nytt automatisk';
    if ($s['sist']) {
        $tid = wp_date('j. M Y \k\l. H:i', $s['sist']['tid']);
        $st = $s['sist']['status'] === 'startet' ? '✓ startet' : '✗ feilet' . ($s['sist']['kode'] ? ' (HTTP ' . $s['sist']['kode'] . ')' : ' (ingen kontakt)');
        $ut[] = '<strong>Siste bygg:</strong> ' . esc_html($tid . ' — ' . $st . ($s['sist']['felter'] ? ' — ' . implode(', ', $s['sist']['felter']) : ''));
    } else {
        $ut[] = '<strong>Siste bygg:</strong> ingen ennå';
    }
    if ($s['neste']) {
        $ut[] = '<strong>Neste bygg:</strong> ' . esc_html(wp_date('H:i', $s['neste']) . ($s['venter'] ? ' — ' . implode(', ', $s['venter']) : ''));
    }
    return implode('<br>', $ut);
}
