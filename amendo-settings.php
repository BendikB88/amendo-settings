<?php
/**
 * Plugin Name: Amendo Innstillinger
 * Description: Innstillinger for butikk, design, kontakt, avdelinger og meny
 * Version: 1.4.61
 * Update URI: false
 * Author: Amendo
 */

if (!defined('ABSPATH')) exit;

define('AMENDO_SETTINGS_VERSION', '1.4.61');
define('AMENDO_SETTINGS_PATH', plugin_dir_path(__FILE__));
define('AMENDO_SETTINGS_URL', plugin_dir_url(__FILE__));

require_once AMENDO_SETTINGS_PATH . 'includes/forside.php';
require_once AMENDO_SETTINGS_PATH . 'includes/frakt.php';
require_once AMENDO_SETTINGS_PATH . 'includes/frakt-holio.php';
require_once AMENDO_SETTINGS_PATH . 'includes/cargonizer.php';
require_once AMENDO_SETTINGS_PATH . 'includes/hemmeligheter.php';
require_once AMENDO_SETTINGS_PATH . 'includes/test-secret.php';     // 1.4.55: test-secret for Vercel Preview
require_once AMENDO_SETTINGS_PATH . 'includes/klargjor.php';        // 1.4.55: POST nettbutikk/klargjor for platform
require_once AMENDO_SETTINGS_PATH . 'includes/revalidering.php';
require_once AMENDO_SETTINGS_PATH . 'includes/kategorirad.php';
require_once AMENDO_SETTINGS_PATH . 'includes/betaling.php';
require_once AMENDO_SETTINGS_PATH . 'includes/bedrift.php';
require_once AMENDO_SETTINGS_PATH . 'includes/ubetalte.php';
require_once AMENDO_SETTINGS_PATH . 'includes/kortbetaling.php';
require_once AMENDO_SETTINGS_PATH . 'includes/belopssikring.php';
require_once AMENDO_SETTINGS_PATH . 'includes/stengte.php';
require_once AMENDO_SETTINGS_PATH . 'includes/henting-stengt.php';
require_once AMENDO_SETTINGS_PATH . 'includes/henting-ukedagsregler.php';
require_once AMENDO_SETTINGS_PATH . 'includes/lagring.php';
require_once AMENDO_SETTINGS_PATH . 'includes/kategorivelger.php';
require_once AMENDO_SETTINGS_PATH . 'includes/leveringsregler.php';
require_once AMENDO_SETTINGS_PATH . 'includes/helsebygget.php';
require_once AMENDO_SETTINGS_PATH . 'includes/mal.php';
require_once AMENDO_SETTINGS_PATH . 'includes/nettside-felter.php'; // 1.4.54: domener, bransje, farger, font, drift
require_once AMENDO_SETTINGS_PATH . 'includes/nettside-mal.php';    // 1.4.57: nettsidemalen, skjulte felter, «Se på nettsiden»
require_once AMENDO_SETTINGS_PATH . 'includes/bygg.php';           // 1.4.54: nytt bygg via deploy hook
require_once AMENDO_SETTINGS_PATH . 'includes/instagram.php';
require_once AMENDO_SETTINGS_PATH . 'includes/kundefelter.php';
require_once AMENDO_SETTINGS_PATH . 'includes/nocache.php';
require_once AMENDO_SETTINGS_PATH . 'includes/ordrer.php';
require_once AMENDO_SETTINGS_PATH . 'includes/sesong.php';
require_once AMENDO_SETTINGS_PATH . 'includes/om-oss.php';  // 1.4.48
require_once AMENDO_SETTINGS_PATH . 'includes/katalog.php'; // 1.4.48: bestselgere og katalog
require_once AMENDO_SETTINGS_PATH . 'includes/lager-storrelser.php'; // 1.4.58: GET /lager/storrelser
require_once AMENDO_SETTINGS_PATH . 'includes/lager-reservasjon.php'; // 1.4.59: POST /reserver, lagerreservasjon i kassen
require_once AMENDO_SETTINGS_PATH . 'includes/egne-blokker.php';      // 1.4.60: egne blokker og GET /egen-side/<slug>
require_once AMENDO_SETTINGS_PATH . 'includes/kontakt.php';
require_once AMENDO_SETTINGS_PATH . 'includes/tilvalg.php';
// Sist: laster modulene som er på, og de kan bruke alt over.
require_once AMENDO_SETTINGS_PATH . 'includes/henteblokk-kode.php'; // 1.4.53: [amendo_henteblokk] alltid registrert i YayMail
require_once AMENDO_SETTINGS_PATH . 'includes/moduler.php';

/**
 * Kapabiliteten som gir tilgang til Amendo-admin: meny, varsler og lagring.
 *
 * `manage_woocommerce`, ikke `manage_options`, slik at rollen
 * Butikkadministrator (shop_manager) kan redigere butikkens innhold uten å få
 * tilgang til resten av WordPress-innstillingene. Administratorer har den også.
 * Filteret `amendo_settings_kapabilitet` lar en butikk stramme inn igjen.
 */
function amendo_settings_kapabilitet() {
    return apply_filters('amendo_settings_kapabilitet', 'manage_woocommerce');
}

// Admin-meny
add_action('admin_menu', function() {
    add_menu_page(
        'Amendo Innstillinger',
        'Amendo',
        amendo_settings_kapabilitet(),
        'amendo-settings',
        'amendo_settings_page',
        'dashicons-store',
        30
    );
});

// Advarsel i wp-admin når avdelinger mangler adresse/åpningstider
add_action('admin_notices', function() {
    $screen = get_current_screen();
    if (!$screen || strpos($screen->id, 'amendo') === false) return;
    if (!current_user_can(amendo_settings_kapabilitet())) return;

    $avdelinger = json_decode(get_option('amendo_avdelinger', '[]'), true) ?: [];
    $mangler = [];

    foreach ($avdelinger as $avd) {
        $navn = $avd['navn'] ?: 'Ukjent avdeling';
        $feil = [];
        if (empty($avd['adresse'])) $feil[] = 'adresse';
        if (empty($avd['telefon'])) $feil[] = 'telefon';

        // Sjekk om åpningstider er standardverdier (alle 09:00-17:00 man-fre)
        $ant_aapen = 0;
        foreach ($avd['åpningstider'] ?? [] as $dag => $t) {
            if (($t['åpen'] ?? '0') === '1') $ant_aapen++;
        }
        if ($ant_aapen === 0) $feil[] = 'åpningstider (ingen åpne dager)';

        if (!empty($feil)) {
            $mangler[] = '<strong>' . esc_html($navn) . '</strong> mangler: ' . implode(', ', $feil);
        }
    }

    if (!empty($mangler)) {
        echo '<div class="notice notice-warning"><p>';
        echo '<strong>Amendo Innstillinger:</strong> Fyll ut manglende info under <a href="' . admin_url('admin.php?page=amendo-settings#avdelinger') . '">Avdelinger</a>:<br>';
        echo implode('<br>', $mangler);
        echo '</p></div>';
    }
});

// Admin CSS/JS
add_action('admin_enqueue_scripts', function($hook) {
    if ($hook !== 'toplevel_page_amendo-settings') return;
    wp_enqueue_style('amendo-settings', AMENDO_SETTINGS_URL . 'assets/admin.css', [], AMENDO_SETTINGS_VERSION);
    // jquery-ui-sortable og jquery-touch-punch (dra i kategoriraden, også på
    // berøringsskjerm) følger med WordPress.
    wp_enqueue_script('amendo-settings', AMENDO_SETTINGS_URL . 'assets/admin.js', ['jquery', 'jquery-ui-sortable', 'jquery-touch-punch'], AMENDO_SETTINGS_VERSION, true);
    wp_enqueue_media();
});

// Lagre innstillinger
add_action('admin_post_amendo_save_settings', function() {
    if (!current_user_can(amendo_settings_kapabilitet())) wp_die('Ingen tilgang', 403);
    check_admin_referer('amendo_settings_nonce');

    // WordPress legger skråstreker på $_POST («Hansen\'s»). Uten dette fikk
    // hver apostrof én skråstrek til for hver lagring.
    $_POST = wp_unslash($_POST);

    // ⚠ En fane endret i nettleseren, men endret på serveren etter at siden
    // ble lastet: avvis HELE lagringen — se includes/lagring.php.
    $konflikter = amendo_lagring_konflikter($_POST);
    if ($konflikter) {
        wp_redirect(admin_url('admin.php?page=amendo-settings&avvist=' . rawurlencode(implode(',', $konflikter)) . amendo_admin_fane_param($_POST)));
        exit;
    }

    // ⚠ 1.4.57: en åpen dag uten klokkeslett avviser HELE lagringen, før noe
    // lagres — se amendo_avdelinger_uten_tid().
    // Leveringstidene (1.4.57) på samme måte, som «Levering:dag».
    $uten_tid = array_slice(array_merge(amendo_avdelinger_uten_tid($_POST), amendo_leveringstider_uten_tid($_POST)), 0, 10);
    if ($uten_tid) {
        wp_redirect(admin_url('admin.php?page=amendo-settings&uten_tid=' . rawurlencode(implode(',', $uten_tid)) . amendo_admin_fane_param($_POST)));
        exit;
    }

    // 1.4.60: egne blokker med for mange, for lang HTML eller en side uten
    // gyldig adresse/tittel eller med en adresse som er brukt, avviser HELE
    // lagringen på samme måte — se amendo_egne_blokker_feil().
    $blokkfeil = amendo_egne_blokker_feil($_POST);
    if ($blokkfeil) {
        set_transient('amendo_egne_blokker_feil_' . get_current_user_id(), $blokkfeil, 10 * MINUTE_IN_SECONDS);
        wp_redirect(admin_url('admin.php?page=amendo-settings&blokker_feil=1' . amendo_admin_fane_param($_POST)));
        exit;
    }

    // 1.4.57: primær-/sekundærfarge kan være tomme (= ikke satt) og er bare
    // farger. Bare når feltet er sendt, som før.
    foreach (['design_primærfarge', 'design_sekundærfarge'] as $field) {
        if (array_key_exists($field, $_POST)) update_option('amendo_' . $field, amendo_nettside_farge($_POST[$field]));
    }

    $fields = ['butikk_navn', 'butikk_slagord', 'butikk_logo', 'butikk_orgnr', 'kontakt_telefon', 'kontakt_epost', 'sosiale_instagram', 'sosiale_facebook', 'sosiale_tiktok'];
    foreach ($fields as $field) {
        if (isset($_POST[$field])) {
            update_option('amendo_' . $field, sanitize_text_field($_POST[$field]));
        }
    }

    // Kasse- og revaliderings-secret — se includes/hemmeligheter.php.
    amendo_hemmeligheter_lagre($_POST);

    // Feltene til den felles malen (1.4.23) — se includes/mal.php.
    amendo_mal_lagre($_POST);
    // 1.4.54 — se includes/nettside-felter.php.
    amendo_nettside_lagre($_POST);

    // Instagram-token (1.4.25) — se includes/instagram.php.
    amendo_instagram_lagre($_POST);

    if (isset($_POST['frontend_url'])) {
        update_option('amendo_frontend_url', amendo_frontend_url_rens($_POST['frontend_url']));
    }

    // Meny
    if (isset($_POST['meny_elementer']) && amendo_lagring_skal_lagre($_POST, 'meny')) {
        $meny = [];
        foreach ($_POST['meny_elementer'] as $item) {
            if (!empty($item['label'])) {
                $meny[] = [
                    'label' => sanitize_text_field($item['label']),
                    'href'  => sanitize_text_field($item['href'] ?? '/'),
                ];
            }
        }
        update_option('amendo_meny', json_encode($meny));
    }

    // Kategoriraden — se includes/kategorirad.php.
    if (amendo_lagring_skal_lagre($_POST, 'kategorirad')) amendo_kategorirad_lagre($_POST);

    // Levering & Henting
    $levering_fields = ['henting_aktiv','henting_tidsluke','henting_maks_per_tidsluke',
        'henting_prosesseringstid','henting_cutoff','levering_aktiv','levering_metode',
        'wolt_api_key','levering_tidsluke','levering_prosesseringstid','frakt_skjul_betalt'];
    foreach ($levering_fields as $field) {
        if ($field === 'henting_aktiv' || $field === 'levering_aktiv' || $field === 'frakt_skjul_betalt') {
            update_option('amendo_' . $field, isset($_POST[$field]) ? '1' : '0');
        } elseif ($field === 'wolt_api_key') {
            if (!empty($_POST[$field])) update_option('amendo_wolt_api_key', sanitize_text_field($_POST[$field]));
        } else {
            if (isset($_POST[$field])) update_option('amendo_' . $field, sanitize_text_field($_POST[$field]));
        }
    }
    // Ikke-dager for prosesseringstid
    $ikke_dager = isset($_POST['henting_ikke_dager']) ? array_map('sanitize_text_field', $_POST['henting_ikke_dager']) : [];
    update_option('amendo_henting_ikke_dager', json_encode($ikke_dager));

    // Stengte perioder, med avdeling — se includes/stengte.php.
    if (amendo_lagring_skal_lagre($_POST, 'stengte')) amendo_stengte_lagre($_POST);

    // Helligdager og antallsregler — se includes/leveringsregler.php. Bare med
    // markøren: et skjema uten feltene skal ikke slå av bryteren eller tømme
    // reglene.
    if (isset($_POST['stengt_helligdager_finnes'])) {
        update_option('amendo_stengt_helligdager', isset($_POST['stengt_helligdager']) ? '1' : '0');
    }
    if (isset($_POST['antall_regler_finnes']) && amendo_lagring_skal_lagre($_POST, 'antallregler')) {
        amendo_antall_regler_lagre($_POST);
    }
    amendo_leveringstider_lagre($_POST); // 1.4.57 — markør og lagringsdel sjekkes der

    // Kategori-regler
    if (!amendo_lagring_skal_lagre($_POST, 'kategoriregler')) {
        // Urørt i nettleseren: står som den er.
    } elseif (isset($_POST['kategori_regler'])) {
        $regler = [];
        foreach ($_POST['kategori_regler'] as $r) {
            if (!empty($r['kategori_id'])) {
                $regler[] = [
                    'kategori_id'      => intval($r['kategori_id']),
                    'prosesseringstid' => $r['prosesseringstid'] !== '' ? intval($r['prosesseringstid']) : null,
                    'steng_fra'        => sanitize_text_field($r['steng_fra'] ?? ''),
                    'steng_til'        => sanitize_text_field($r['steng_til'] ?? ''),
                ];
            }
        }
        update_option('amendo_kategori_regler', json_encode($regler));
    } else {
        update_option('amendo_kategori_regler', '[]');
    }

    // Avdelinger
    if (isset($_POST['avdelinger']) && amendo_lagring_skal_lagre($_POST, 'avdelinger')) {
        $avdelinger = [];
        $dager = ['mandag', 'tirsdag', 'onsdag', 'torsdag', 'fredag', 'lørdag', 'søndag'];
        foreach ($_POST['avdelinger'] as $avd) {
            $åpningstider = [];
            foreach ($dager as $dag) {
                $åpningstider[$dag] = [
                    'åpen' => isset($avd['åpningstider'][$dag]['åpen']) ? '1' : '0',
                    'fra'  => sanitize_text_field($avd['åpningstider'][$dag]['fra'] ?? '09:00'),
                    'til'  => sanitize_text_field($avd['åpningstider'][$dag]['til'] ?? '17:00'),
                ];
            }
            $avdelinger[] = [
                'navn'             => sanitize_text_field($avd['navn'] ?? ''),
                'adresse'          => sanitize_text_field($avd['adresse'] ?? ''),
                'telefon'          => sanitize_text_field($avd['telefon'] ?? ''),
                'bilde'            => sanitize_url($avd['bilde'] ?? ''),
                'åpningstider'     => $åpningstider,
                'henting_aktiv'    => isset($avd['henting_aktiv']) ? '1' : '0',
                'prosesseringstid' => $avd['prosesseringstid'] !== '' ? intval($avd['prosesseringstid']) : null,
                'cutoff'           => sanitize_text_field($avd['cutoff'] ?? ''),
                'tidsluke'         => !empty($avd['tidsluke']) ? intval($avd['tidsluke']) : null,
                'maks_per_tidsluke'=> !empty($avd['maks_per_tidsluke']) ? intval($avd['maks_per_tidsluke']) : null,
                'bestillingsvindu_dager' => amendo_bestillingsvindu($avd),
                // 1.4.24 — se includes/leveringsregler.php.
                'klargjoring_minutter' => amendo_klargjoring($avd),
                // 1.4.23 — se includes/mal.php.
                'inngang'          => amendo_inngang_rens($avd['inngang'] ?? null),
            ];
        }
        update_option('amendo_avdelinger', json_encode($avdelinger));
    }

    // Forside — se includes/forside.php. Hele skjemaet sendes ved hver lagring;
    // forsiden skrives bare når Forside-fanen er endret (includes/lagring.php).
    if (isset($_POST['forside']) && amendo_lagring_skal_lagre($_POST, 'forside')) {
        amendo_forside_lagre($_POST);
    }

    // Moduler — se includes/moduler.php. Modulene som er på lagrer sitt eget.
    amendo_moduler_lagre($_POST);
    do_action('amendo_lagre_innstillinger', $_POST);

    // LiteSpeed og frontenden — se includes/revalidering.php.
    $oppdateres = amendo_revalider_etter_lagring();

    wp_redirect(admin_url('admin.php?page=amendo-settings&saved=1' . ($oppdateres ? '&oppdateres=1' : '') . amendo_admin_fane_param($_POST)));
    exit;
});

/**
 * 1.4.53: `&tab=<fane>` til omdirigeringen etter lagring, så man havner i fanen
 * man sto i (admin.js fyller `amendo_fane`, f.eks. «levering» eller
 * «b2b-kundesjekk»). Uten feltet, eller med noe annet enn en fanenøkkel: ''
 * — som før, til Butikk.
 */
function amendo_admin_fane_param($post) {
    $fane = is_array($post) && is_string($post['amendo_fane'] ?? null) ? $post['amendo_fane'] : '';
    return preg_match('/^[a-z0-9_-]{1,60}$/', $fane) ? '&tab=' . $fane : '';
}

// REST API
add_action('rest_api_init', function() {
    register_rest_route('amendo-settings/v1', '/leveringsregler', [
        'methods'             => 'GET',
        'callback'            => 'amendo_get_leveringsregler',
        'permission_callback' => '__return_true',
    ]);
    register_rest_route('amendo-settings/v1', '/settings', [
        'methods'             => 'GET',
        'callback'            => 'amendo_get_settings',
        'permission_callback' => '__return_true',
    ]);
    register_rest_route('amendo-settings/v1', '/side/(?P<slug>[a-zA-Z0-9-_]+)', [
        'methods'             => 'GET',
        'callback'            => 'amendo_get_side',
        'permission_callback' => '__return_true',
    ]);
    register_rest_route('amendo-settings/v1', '/adyen-session', [
        'methods'             => 'POST',
        'callback'            => 'amendo_create_adyen_session',
        'permission_callback' => function($request) {
            // Valider med KASSE_WEBHOOK_SECRET lagret i wp_options
            $secret = get_option('amendo_kasse_secret', '');
            if (empty($secret)) return true; // Ikke konfigurert — tillat midlertidig
            $header = $request->get_header('X-Amendo-Secret');
            return hash_equals($secret, (string) $header);
        },
    ]);
    register_rest_route('amendo-settings/v1', '/gateway-redirect', [
        'methods'             => 'POST',
        'callback'            => 'amendo_gateway_redirect',
        'permission_callback' => function($request) {
            $secret = get_option('amendo_kasse_secret', '');
            if (empty($secret)) return true;
            $header = $request->get_header('X-Amendo-Secret');
            return hash_equals($secret, (string) $header);
        },
    ]);
    // Helsebygget produkter
    register_rest_route('amendo-settings/v1', '/helsebygget-produkter', [
        'methods'             => 'GET',
        'callback'            => 'amendo_get_helsebygget_produkter',
        'permission_callback' => '__return_true',
    ]);
    register_rest_route('amendo-settings/v1', '/helsebygget-produkter', [
        'methods'             => 'POST',
        'callback'            => 'amendo_set_helsebygget_produkter',
        // Secret OG token fra PIN-innloggingen — se includes/helsebygget.php.
        'permission_callback' => 'amendo_hb_produkter_tilgang',
    ]);
});

function amendo_get_helsebygget_produkter() {
    $aktive_ids = json_decode(get_option('amendo_helsebygget_produkter', '[]'), true) ?: [];

    // Hent alle produkter med pris, bilde og navn
    $alle = wc_get_products(['limit' => 200, 'status' => 'publish', 'return' => 'objects']);

    $produkter = array_map(function($p) use ($aktive_ids) {
        $img = wp_get_attachment_image_url($p->get_image_id(), 'medium') ?: '';
        return [
            'id'     => $p->get_id(),
            'navn'   => $p->get_name(),
            'pris'   => $p->get_price(),
            'bilde'  => $img,
            'aktiv'  => in_array($p->get_id(), $aktive_ids),
        ];
    }, $alle);

    return new WP_REST_Response([
        'produkter'  => $produkter,
        'aktive_ids' => $aktive_ids,
        // 1.4.21 — se includes/helsebygget.php. Alltid en liste.
        'skjulte_varianter' => amendo_hb_skjulte_varianter(),
    ], 200);
}

function amendo_set_helsebygget_produkter($request) {
    $body = $request->get_json_params();
    // 1.4.21: utelatt = urørt, [] = tøm. Sjekkes før noe lagres.
    $med_skjulte = is_array($body) && array_key_exists('skjulte_varianter', $body);
    if ($med_skjulte && !amendo_hb_er_liste($body['skjulte_varianter'])) {
        return new WP_REST_Response(['code' => 'amendo_helsebygget_ugyldig', 'message' => 'skjulte_varianter må være en liste.'], 400);
    }
    $ids  = array_map('intval', $body['aktive_ids'] ?? []);
    $foer = array_map('intval', json_decode(get_option('amendo_helsebygget_produkter', '[]'), true) ?: []);
    update_option('amendo_helsebygget_produkter', json_encode($ids));
    $skjulte_foer = amendo_hb_skjulte_varianter();
    $skjulte = $med_skjulte ? amendo_hb_skjulte_rens($body['skjulte_varianter']) : $skjulte_foer;
    if ($med_skjulte) update_option('amendo_helsebygget_skjulte_varianter', wp_json_encode($skjulte));
    // Hvem, når og hva — se includes/helsebygget.php.
    $ansatt = amendo_hb_token_sjekk((string) $request->get_header('X-Helsebygget-Token'));
    if ($ansatt) amendo_hb_logg_skriv($ansatt, $foer, $ids, $med_skjulte ? [$skjulte_foer, $skjulte] : null);
    return new WP_REST_Response(['ok' => true, 'aktive' => count($ids), 'skjulte' => count($skjulte)], 200);
}

// amendo_gateway_redirect() og amendo_create_adyen_session(): se includes/betaling.php.

function amendo_get_leveringsregler() {
    // Globale innstillinger
    $global_prosesseringstid  = intval(get_option('amendo_henting_prosesseringstid', 2));
    $global_cutoff            = get_option('amendo_henting_cutoff', '10:00');
    $global_tidsluke          = intval(get_option('amendo_henting_tidsluke', 60));
    $global_maks              = intval(get_option('amendo_henting_maks_per_tidsluke', 10));
    $ikke_dager               = json_decode(get_option('amendo_henting_ikke_dager', '["lørdag","søndag"]'), true) ?: ['lørdag','søndag'];
    $stengte                  = amendo_stengte_perioder();
    $kat_regler               = json_decode(get_option('amendo_kategori_regler', '[]'), true) ?: [];
    $avdelinger_raw           = json_decode(get_option('amendo_avdelinger', '[]'), true) ?: [];

    // Løs opp avdelinger med global fallback
    $avdelinger = array_map(function($avd) use ($global_prosesseringstid, $global_cutoff, $global_tidsluke, $global_maks) {
        return array_merge($avd, [
            'prosesseringstid_resolved' => $avd['prosesseringstid'] ?? $global_prosesseringstid,
            'cutoff_resolved'           => !empty($avd['cutoff']) ? $avd['cutoff'] : $global_cutoff,
            'tidsluke_resolved'         => $avd['tidsluke'] ?? $global_tidsluke,
            'maks_per_tidsluke_resolved'=> $avd['maks_per_tidsluke'] ?? $global_maks,
            // 1.4.18 — se includes/leveringsregler.php. Alltid med, standard 60.
            'bestillingsvindu_dager'    => amendo_bestillingsvindu($avd),
            // 1.4.24 — se includes/leveringsregler.php. Alltid med, standard 15.
            'klargjoring_minutter'      => amendo_klargjoring($avd),
            // 1.4.23 — se includes/mal.php. Alltid med, standard 'nettbutikk'.
            'inngang'                   => amendo_avdeling_inngang($avd),
        ]);
    }, $avdelinger_raw);

    return new WP_REST_Response([
        'global' => [
            'henting_aktiv'      => get_option('amendo_henting_aktiv', '1') === '1',
            'prosesseringstid'   => $global_prosesseringstid,
            'cutoff'             => $global_cutoff,
            'tidsluke_minutter'  => $global_tidsluke,
            'maks_per_tidsluke'  => $global_maks,
            'ikke_dager'         => $ikke_dager,
            'stengte_perioder'   => $stengte,
            // 1.4.39 — se includes/henting-stengt.php. Alltid med, tomme som standard.
            'stengte_ukedager'   => amendo_henting_stengte_ukedager(),
            'stengte_datoer'     => amendo_henting_stengte_datoer(),
            // 1.4.40 — se includes/henting-ukedagsregler.php. Alltid med, [] som standard.
            'ukedagsregler'      => amendo_henting_ukedagsregler_rest(),
            // 1.4.18 — se includes/leveringsregler.php.
            'stengt_helligdager' => amendo_stengt_helligdager(),
            'helligdager'        => amendo_helligdager_rest(),
            'antall_regler'      => amendo_antall_regler_rest(),
        ],
        'levering' => [
            'aktiv'              => get_option('amendo_levering_aktiv', '0') === '1',
            'metode'             => get_option('amendo_levering_metode', 'wolt'),
            'tidsluke_minutter'  => intval(get_option('amendo_levering_tidsluke', 60)),
            'prosesseringstid'   => intval(get_option('amendo_levering_prosesseringstid', 2)),
            'har_wolt'           => !empty(get_option('amendo_wolt_api_key', '')),
        ] + amendo_mal_levering_regler() // 1.4.23: min_timer, luke_minutter, krever_gruppe — se includes/mal.php.
          + ['leveringstider' => amendo_leveringstider()], // 1.4.57: null = som i dag — se includes/leveringsregler.php.
        'kategori_regler' => array_map(function($r) {
            // 1.4.18: navnet, til «Kaker trenger 3 virkedager». null når slettet.
            return $r + ['kategori_navn' => amendo_leveringsregler_kategorinavn($r['kategori_id'] ?? 0)];
        }, $kat_regler),
        'avdelinger'      => $avdelinger,
    ], 200);
}

function amendo_get_settings() {
    $avdelinger = json_decode(get_option('amendo_avdelinger', '[]'), true) ?: [];
    $meny       = json_decode(get_option('amendo_meny', '[]'), true) ?: [];

    // Default meny hvis ingen er satt
    if (empty($meny)) {
        $meny = [
            ['label' => 'Produkter', 'href' => '/produkter'],
            ['label' => 'Om oss',    'href' => '/om-oss'],
            ['label' => 'Bedrift',   'href' => '/bedrift'],
            ['label' => 'Kontakt',   'href' => '/kontakt'],
        ];
    }

    $svar = [
        'butikk' => [
            'navn'    => get_option('amendo_butikk_navn', get_bloginfo('name')),
            'slagord' => get_option('amendo_butikk_slagord', get_bloginfo('description')),
            'logo'    => get_option('amendo_butikk_logo', ''),
            'orgnr'   => get_option('amendo_butikk_orgnr', ''),
            // Samme verdi under navnet frontendene til Garçon og Aanerud
            // allerede leser (kontaktsiden). Tom til feltet fylles ut.
            'organisasjonsnummer' => get_option('amendo_butikk_orgnr', ''),
        ],
        'design' => [
            // 1.4.57: '' når de aldri er lagret (før #b45309/#1c1917, som
            // ikke kunne skilles fra et valg) — includes/nettside-felter.php.
            'primærfarge'   => amendo_nettside_hovedfarge('primærfarge'),
            'sekundærfarge' => amendo_nettside_hovedfarge('sekundærfarge'),
        ],
        'kontakt' => [
            'telefon' => get_option('amendo_kontakt_telefon', ''),
            'epost'   => get_option('amendo_kontakt_epost', ''),
        ],
        'sosiale' => [
            'instagram' => get_option('amendo_sosiale_instagram', ''),
            'facebook'  => get_option('amendo_sosiale_facebook', ''),
            'tiktok'    => get_option('amendo_sosiale_tiktok', ''),
        ],
        'meny'       => $meny,
        'kategorirad' => amendo_kategorirad_rest(),
        'avdelinger' => $avdelinger,
        // Nøklene til modulene som er på — se includes/moduler.php.
        'moduler'    => amendo_moduler_aktive(),
    ];

    // Den felles malen (1.4.23): moduler_kjente og de nye feltene, tomme til
    // de fylles ut — se includes/mal.php.
    $svar = amendo_mal_settings($svar);
    // 1.4.54: domener, bransje, farger, font og drift — se includes/nettside-felter.php.
    $svar = amendo_nettside_settings($svar);

    // Modulene som er på legger til sine felter her.
    return apply_filters('amendo_settings_svar', $svar);
}

function amendo_get_side($request) {
    $slug = sanitize_text_field($request['slug']);

    // Forsiden fra Amendo-admin når den har innhold; ellers ACF som før.
    // Se includes/forside.php for flettingen med ACF-felter Amendo ikke eier.
    if ($slug === 'forside') {
        $svar = amendo_forside_rest_svar();
        if ($svar !== null) return new WP_REST_Response($svar, 200);
    }

    // Uendret for alle sider (og for forsiden uten innhold i Amendo).
    $page = amendo_finn_side($slug);
    // 1.4.48: «Om oss» fra Amendo-admin der ACF er tomt — includes/om-oss.php.
    if ($slug === 'om-oss') {
        $fields = amendo_om_oss_felter($page && function_exists('get_fields') ? (get_fields($page->ID) ?: []) : []);
        if (!$page) return new WP_REST_Response(['fields' => $fields], 200);
        return new WP_REST_Response(['id' => $page->ID, 'slug' => $slug, 'tittel' => $page->post_title, 'fields' => $fields], 200);
    }
    if (!$page) return new WP_REST_Response(['fields' => []], 200);

    $fields = function_exists('get_fields') ? (get_fields($page->ID) ?: []) : [];
    return new WP_REST_Response(['id' => $page->ID, 'slug' => $slug, 'tittel' => $page->post_title, 'fields' => $fields], 200);
}

// ⚠⚠ INGEN AKTIVERINGSKROK. Her lå `amendo_opprett_sider`, som ved aktivering
// opprettet sidene Forside, Om oss, Kontakt og Bedrift OG satte
// `show_on_front`/`page_on_front` til den nye forsiden. På en butikk med egen
// WordPress-forside byttet det ut forsiden kundene så — ved en aktivering.
// Innholdet ligger nå i Amendo-admin (fanen Forside), og /side/{slug} leser
// eksisterende sider uten å kreve at pluginen har laget dem. Sider som ble
// opprettet av eldre versjoner blir stående urørt.

// Inkluder ACF-feltgrupper
add_action('plugins_loaded', function() {
    if (function_exists('acf_add_local_field_group')) {
        require_once AMENDO_SETTINGS_PATH . 'acf-fields.php';
    }
});

// Admin-side HTML
function amendo_settings_page() {
    $saved          = isset($_GET['saved']);
    $butikk_navn    = get_option('amendo_butikk_navn', get_bloginfo('name'));
    $butikk_slagord = get_option('amendo_butikk_slagord', '');
    $butikk_logo    = get_option('amendo_butikk_logo', '');
    $butikk_orgnr   = get_option('amendo_butikk_orgnr', '');
    $frontend_url   = get_option('amendo_frontend_url', '');
    $primærfarge    = amendo_nettside_hovedfarge('primærfarge');
    $sekundærfarge  = amendo_nettside_hovedfarge('sekundærfarge');
    $telefon        = get_option('amendo_kontakt_telefon', '');
    $epost          = get_option('amendo_kontakt_epost', '');
    $instagram      = get_option('amendo_sosiale_instagram', '');
    $facebook       = get_option('amendo_sosiale_facebook', '');
    $tiktok         = get_option('amendo_sosiale_tiktok', '');
    $avdelinger     = json_decode(get_option('amendo_avdelinger', '[]'), true) ?: [];
    $meny           = json_decode(get_option('amendo_meny', '[]'), true) ?: [
        ['label'=>'Produkter','href'=>'/produkter'],
        ['label'=>'Om oss','href'=>'/om-oss'],
        ['label'=>'Bedrift','href'=>'/bedrift'],
        ['label'=>'Kontakt','href'=>'/kontakt'],
    ];
    $dager = ['mandag','tirsdag','onsdag','torsdag','fredag','lørdag','søndag'];
    ?>
    <div class="<?php echo esc_attr(implode(' ', array_filter((array) apply_filters('amendo_admin_wrap_klasser', ['amendo-wrap']), 'is_string'))); ?>">
        <div class="amendo-header">
            <div class="amendo-logo">⚙️ Amendo Innstillinger</div>
            <?php if (!empty($_GET['blokker_feil'])): // 1.4.60
                $bf = get_transient('amendo_egne_blokker_feil_' . get_current_user_id());
                delete_transient('amendo_egne_blokker_feil_' . get_current_user_id()); ?>
            <div class="amendo-notice amendo-notice-avvist">⚠ Ikke lagret: Egne blokker (Design) har feil<?php echo is_array($bf) && $bf ? ' – ' . esc_html(implode('; ', $bf)) : ''; ?>. Rett opp og lagre på nytt.</div>
            <?php endif; ?>
            <?php if (!empty($_GET['uten_tid'])): // 1.4.57 ?>
            <div class="amendo-notice amendo-notice-avvist">⚠ Ikke lagret: en dag er merket åpen uten klokkeslett (<?php echo esc_html(implode(', ', array_map(function($x) { return str_replace(':', ' – ', $x); }, explode(',', sanitize_text_field(wp_unslash((string) $_GET['uten_tid'])))))); ?>). Fyll inn fra og til, eller fjern «Åpen», og lagre på nytt.</div>
            <?php endif; ?>
            <?php if (!empty($_GET['avvist'])):
                $deler = array_map('amendo_lagring_navn', array_filter(explode(',', sanitize_text_field(wp_unslash((string) $_GET['avvist'])))));
            ?><div class="amendo-notice amendo-notice-avvist">⚠ Ikke lagret: <?php echo esc_html(implode(', ', $deler)); ?> ble endret et annet sted etter at du åpnet siden. Last siden på nytt og gjør endringen igjen — ellers ville den andre endringen blitt overskrevet.</div><?php endif; ?>
            <?php if ($saved): ?><div class="amendo-notice">✓ Innstillinger lagret<?php if (isset($_GET['oppdateres'])): ?> <span class="amendo-notice-ekstra">Nettsiden oppdateres i løpet av et minutt</span><?php endif; ?></div><?php endif; ?>
        </div>

        <form method="post" action="<?php echo admin_url('admin-post.php'); ?>">
            <?php wp_nonce_field('amendo_settings_nonce'); ?>
            <input type="hidden" name="action" value="amendo_save_settings">
            <?php /* 1.4.53: fanen man står i (admin.js), så lagringen sender tilbake dit. */ ?>
            <input type="hidden" name="amendo_fane" value="">
            <?php do_action('amendo_admin_for_faner'); ?>

            <div class="amendo-tabs">
                <button type="button" class="amendo-tab active" data-tab="butikk">🏪 Butikk</button>
                <button type="button" class="amendo-tab" data-tab="design">🎨 Design</button>
                <button type="button" class="amendo-tab" data-tab="kontakt">📞 Kontakt</button>
                <button type="button" class="amendo-tab" data-tab="sosiale">📱 Sosiale medier</button>
                <button type="button" class="amendo-tab" data-tab="forside">🏠 Forside</button>
                <button type="button" class="amendo-tab" data-tab="meny">🔗 Meny</button>
                <button type="button" class="amendo-tab" data-tab="avdelinger">📍 Avdelinger</button>
                <button type="button" class="amendo-tab" data-tab="levering">🚚 Levering & Henting</button>
                <?php do_action('amendo_admin_faner'); ?>
                <button type="button" class="amendo-tab" data-tab="moduler">⚙️ Moduler</button>
            </div>

            <!-- BUTIKK -->
            <div class="amendo-panel active" id="tab-butikk">
                <div class="amendo-card">
                    <h2>Butikkinformasjon</h2>
                    <div class="amendo-field">
                        <label>Firmanavn <?php echo amendo_nettside_bygg_merke(); ?></label>
                        <input type="text" name="butikk_navn" value="<?php echo esc_attr($butikk_navn); ?>" placeholder="Hansen Bakeri AS">
                    </div>
                    <div class="amendo-field">
                        <label>Slagord</label>
                        <input type="text" name="butikk_slagord" value="<?php echo esc_attr($butikk_slagord); ?>" placeholder="Kort setning om butikken">
                    </div>
                    <div class="amendo-field">
                        <label for="butikk_orgnr">Org.nr.</label>
                        <input type="text" id="butikk_orgnr" name="butikk_orgnr" value="<?php echo esc_attr($butikk_orgnr); ?>" placeholder="123 456 789" inputmode="numeric">
                        <p class="field-help">Vises i footeren og på kontaktsiden. La stå tom for å skjule linjen.</p>
                    </div>
                    <div class="amendo-field">
                        <label>Logo <?php echo function_exists('amendo_nettside_bygg_merke') ? amendo_nettside_bygg_merke() : ''; ?></label>
                        <div class="amendo-logo-upload">
                            <?php if ($butikk_logo): ?>
                                <img id="logo-preview" src="<?php echo esc_url($butikk_logo); ?>" alt="Logo" style="max-height:60px;max-width:200px;border:1px solid #e5e7eb;border-radius:6px;padding:4px;">
                            <?php else: ?>
                                <div id="logo-preview" class="logo-placeholder">Ingen logo valgt</div>
                            <?php endif; ?>
                            <input type="hidden" name="butikk_logo" id="butikk_logo" value="<?php echo esc_attr($butikk_logo); ?>">
                            <button type="button" class="amendo-btn-secondary" id="upload-logo">Last opp logo</button>
                            <?php if ($butikk_logo): ?><button type="button" class="amendo-btn-danger" id="remove-logo">Fjern</button><?php endif; ?>
                        </div>
                    </div>
                    <?php amendo_mal_logo_felt(); // 1.4.23 — se includes/mal.php ?>
                </div>

                <?php amendo_nettside_kort(); // 1.4.54 — se includes/nettside-felter.php ?>

                <?php amendo_mal_butikk_kort(); ?>

                <?php amendo_instagram_kort(); // 1.4.25 ?>

                <div class="amendo-card">
                    <h2>Frontend</h2>
                    <div class="amendo-field">
                        <label for="frontend_url">Frontend-URL</label>
                        <input type="url" id="frontend_url" name="frontend_url" value="<?php echo esc_attr($frontend_url); ?>" placeholder="https://butikk-frontend.vercel.app">
                        <p class="field-help">Nettsiden som viser butikken. Må begynne med https://. Når innstillingene lagres, bes den om å hente nytt innhold.</p>
                    </div>
                    <p class="amendo-bygg-status"><?php echo amendo_bygg_status_html(); // 1.4.54 ?></p>
                    <p class="amendo-bygg-status amendo-klargjor-eiere"><?php echo amendo_klargjor_eiere_html(); // 1.4.55 ?></p>
                </div>

                <?php amendo_hemmelighet_kort('revalidering'); ?>

                <?php amendo_hemmelighet_kort('kasse'); ?>

                <?php amendo_hemmelighet_kort('kasse_test'); // 1.4.55 ?>

                <?php amendo_lager_reservasjon_kort(); // 1.4.59 ?>

                <?php amendo_nettside_drift_kort(); ?>
            </div>

            <!-- DESIGN -->
            <div class="amendo-panel" id="tab-design">
                <div class="amendo-card" id="design-hovedfarger">
                    <h2>Farger <?php echo amendo_nettside_bygg_merke(); ?></h2>
                    <p class="amendo-desc">Tomt felt = nettsidens egne farger. Format: #rrggbb, eller velg med fargevelgeren.</p>
                    <div class="amendo-grid-2">
                        <?php amendo_nettside_fargefelt('design_primaerfarge', 'design_primærfarge', 'Primærfarge', $primærfarge, 'Brukes til knapper, lenker og fremhevede elementer.'); ?>
                        <?php amendo_nettside_fargefelt('design_sekundaerfarge', 'design_sekundærfarge', 'Sekundærfarge', $sekundærfarge, 'Brukes til tekst og mørke flater.'); ?>
                    </div>
                </div>
                <?php amendo_mal_tema_felt(); ?>
                <?php amendo_nettside_design_kort(); ?>
                <?php amendo_egne_blokker_kort(); // 1.4.60 ?>
            </div>

            <!-- KONTAKT -->
            <div class="amendo-panel" id="tab-kontakt">
                <div class="amendo-card">
                    <h2>Kontaktinformasjon</h2>
                    <div class="amendo-field">
                        <label>Telefon <?php echo function_exists('amendo_nettside_bygg_merke') ? amendo_nettside_bygg_merke() : ''; ?></label>
                        <input type="tel" name="kontakt_telefon" value="<?php echo esc_attr($telefon); ?>" placeholder="+47 123 45 678">
                    </div>
                    <div class="amendo-field">
                        <label>E-post <?php echo function_exists('amendo_nettside_bygg_merke') ? amendo_nettside_bygg_merke() : ''; ?></label>
                        <input type="email" name="kontakt_epost" value="<?php echo esc_attr($epost); ?>" placeholder="post@bakeri.no">
                    </div>
                    <?php amendo_kontakt_felt(); // 1.4.34, se includes/kontakt.php ?>
                </div>
            </div>

            <!-- SOSIALE MEDIER -->
            <div class="amendo-panel" id="tab-sosiale">
                <div class="amendo-card">
                    <h2>Sosiale medier</h2>
                    <div class="amendo-field">
                        <label>Instagram (uten @)</label>
                        <input type="text" name="sosiale_instagram" value="<?php echo esc_attr($instagram); ?>" placeholder="dittbakeri">
                    </div>
                    <div class="amendo-field">
                        <label>Facebook URL</label>
                        <input type="url" name="sosiale_facebook" value="<?php echo esc_attr($facebook); ?>" placeholder="https://facebook.com/dittbakeri">
                    </div>
                    <div class="amendo-field">
                        <label>TikTok (uten @)</label>
                        <input type="text" name="sosiale_tiktok" value="<?php echo esc_attr($tiktok); ?>" placeholder="dittbakeri">
                    </div>
                </div>
            </div>

            <!-- FORSIDE — se includes/forside.php -->
            <?php amendo_forside_fane(); ?>

            <!-- MENY -->
            <div class="amendo-panel" id="tab-meny">
                <div class="amendo-card" data-amendo-del="meny">
                    <?php amendo_lagring_felt('meny'); ?>
                    <h2>Navigasjonsmeny</h2>
                    <p class="amendo-desc">Bestem hvilke sider som vises i menyen og i hvilken rekkefølge.</p>
                    <div id="meny-liste">
                        <?php foreach ($meny as $i => $item): ?>
                        <div class="meny-rad" data-index="<?php echo $i; ?>">
                            <div class="meny-drag">⠿</div>
                            <input type="text" name="meny_elementer[<?php echo $i; ?>][label]" value="<?php echo esc_attr($item['label']); ?>" placeholder="Menylenke">
                            <input type="text" name="meny_elementer[<?php echo $i; ?>][href]" value="<?php echo esc_attr($item['href']); ?>" placeholder="/side">
                            <button type="button" class="slett-meny amendo-btn-danger">Slett</button>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <button type="button" class="amendo-btn-secondary" id="legg-til-meny" style="margin-top:12px">+ Legg til menylenke</button>
                </div>

                <?php amendo_kategorirad_admin(); ?>
            </div>

            <!-- AVDELINGER -->
            <div class="amendo-panel" id="tab-avdelinger" data-amendo-del="avdelinger">
                <?php amendo_lagring_felt('avdelinger'); ?>
                <div class="amendo-card">
                    <h2>Avdelinger</h2>
                    <p class="amendo-desc">Legg til alle butikkens lokasjoner med åpningstider og bilde.</p>
                    <div id="avdelinger-liste">
                        <?php foreach ($avdelinger as $i => $avd): ?>
                        <div class="avdeling-kort" data-index="<?php echo $i; ?>">
                            <div class="avdeling-header">
                                <span class="avdeling-navn-tittel"><?php echo esc_html($avd['navn'] ?: 'Avdeling ' . ($i + 1)); ?></span>
                                <button type="button" class="slett-avdeling amendo-btn-danger">Slett</button>
                            </div>
                            <div class="avdeling-body">
                                <div class="amendo-grid-2">
                                    <div class="amendo-field">
                                        <label>Navn på avdeling</label>
                                        <input type="text" name="avdelinger[<?php echo $i; ?>][navn]" value="<?php echo esc_attr($avd['navn']); ?>" placeholder="Sentrum" class="avdeling-navn-input">
                                    </div>
                                    <div class="amendo-field">
                                        <label>Telefon</label>
                                        <input type="tel" name="avdelinger[<?php echo $i; ?>][telefon]" value="<?php echo esc_attr($avd['telefon']); ?>" placeholder="+47 123 45 678">
                                    </div>
                                </div>
                                <div class="amendo-field">
                                    <label>Adresse</label>
                                    <input type="text" name="avdelinger[<?php echo $i; ?>][adresse]" value="<?php echo esc_attr($avd['adresse']); ?>" placeholder="Storgata 1, 0123 Oslo">
                                </div>
                                <div class="amendo-field">
                                    <label>Bilde</label>
                                    <div class="amendo-logo-upload">
                                        <?php if (!empty($avd['bilde'])): ?>
                                            <img class="avd-bilde-preview" src="<?php echo esc_url($avd['bilde']); ?>" alt="" style="max-height:80px;max-width:160px;border-radius:6px;object-fit:cover;">
                                        <?php else: ?>
                                            <div class="avd-bilde-preview logo-placeholder">Ingen bilde</div>
                                        <?php endif; ?>
                                        <input type="hidden" name="avdelinger[<?php echo $i; ?>][bilde]" class="avd-bilde-input" value="<?php echo esc_attr($avd['bilde'] ?? ''); ?>">
                                        <button type="button" class="amendo-btn-secondary upload-avd-bilde">Last opp bilde</button>
                                        <?php if (!empty($avd['bilde'])): ?><button type="button" class="amendo-btn-danger fjern-avd-bilde">Fjern</button><?php endif; ?>
                                    </div>
                                </div>
                                <div class="amendo-field">
                                    <label>Åpningstider</label>
                                    <?php amendo_apningstider_editor('avdelinger[' . $i . '][åpningstider]', $avd['åpningstider'] ?? []); // 1.4.57: samme editor som Levering ?>
                                </div>

                                <div class="amendo-field" style="margin-top:20px;padding-top:20px;border-top:1px solid #e5e7eb;">
                                    <label style="font-size:13px;color:#374151;margin-bottom:12px;display:block;">⚙️ Henting-innstillinger for denne avdelingen</label>
                                    <p class="amendo-desc" style="margin-bottom:16px;">Overstyrer globale innstillinger. La felter stå tomme for å arve globale verdier.</p>
                                    <div class="amendo-grid-2">
                                        <div class="amendo-field">
                                            <label>Prosesseringstid (virkedager)</label>
                                            <input type="number" name="avdelinger[<?php echo $i; ?>][prosesseringstid]" value="<?php echo esc_attr($avd['prosesseringstid'] ?? ''); ?>" min="0" max="30" placeholder="Arv global">
                                            <p class="field-help">Tom = arv global. 0 = samme dag.</p>
                                        </div>
                                        <div class="amendo-field">
                                            <label>Cut-off tid (samme dag)</label>
                                            <input type="time" name="avdelinger[<?php echo $i; ?>][cutoff]" value="<?php echo esc_attr($avd['cutoff'] ?? '10:00'); ?>">
                                            <p class="field-help">Bestillinger etter dette tidspunktet teller fra neste dag</p>
                                        </div>
                                    </div>
                                    <div class="amendo-grid-2">
                                        <div class="amendo-field">
                                            <label>Tidsluke-lengde (minutter)</label>
                                            <select name="avdelinger[<?php echo $i; ?>][tidsluke]" style="width:100%;padding:9px 12px;border:1px solid #d1d5db;border-radius:6px;font-size:14px;">
                                                <?php foreach([15,30,60,120] as $min): ?>
                                                <option value="<?php echo $min; ?>" <?php selected($avd['tidsluke']??60,$min); ?>><?php echo $min; ?> min</option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="amendo-field">
                                            <label>Maks per tidsluke</label>
                                            <input type="number" name="avdelinger[<?php echo $i; ?>][maks_per_tidsluke]" value="<?php echo esc_attr($avd['maks_per_tidsluke'] ?? 10); ?>" min="1" max="999">
                                        </div>
                                    </div>
                                    <div class="amendo-field">
                                        <label>Kan bestilles inntil</label>
                                        <input type="number" name="avdelinger[<?php echo $i; ?>][bestillingsvindu_dager]" value="<?php echo esc_attr(amendo_bestillingsvindu($avd)); ?>" min="1" max="365" style="width:90px"> dager fram
                                        <p class="field-help">Hvor langt fram kunden kan velge dato. Standard 60.</p>
                                    </div>
                                    <div class="amendo-field">
                                        <label>Klargjøringstid (minutter)</label>
                                        <input type="number" name="avdelinger[<?php echo $i; ?>][klargjoring_minutter]" value="<?php echo esc_attr(amendo_klargjoring($avd)); ?>" min="0" max="1440" style="width:90px"> min
                                        <p class="field-help">Første hentetid samme dag er tidligst nå + klargjøringstiden. Standard 15.</p>
                                    </div>
                                    <div class="amendo-field">
                                        <label>Tillat henting her</label>
                                        <label class="toggle">
                                            <input type="checkbox" name="avdelinger[<?php echo $i; ?>][henting_aktiv]" <?php checked($avd['henting_aktiv']??'1','1'); ?>>
                                            <span class="toggle-slider"></span>
                                        </label>
                                    </div>
                                    <?php amendo_avdeling_inngang_felt($i, $avd); // 1.4.23 ?>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <template id="avdeling-inngang-mal"><?php amendo_avdeling_inngang_felt('__i__', []); ?></template>
                    <button type="button" class="amendo-btn-secondary" id="legg-til-avdeling">+ Legg til avdeling</button>
                </div>
            </div>


            <!-- LEVERING & HENTING -->
            <div class="amendo-panel" id="tab-levering">
                <div class="amendo-card" id="levering-henting">
                    <h2>Henting (Pickup)</h2>
                    <p class="amendo-desc">Kunder henter selv i butikken.</p>
                    <div class="amendo-field">
                        <label>Tillat henting</label>
                        <label class="toggle">
                            <input type="checkbox" name="henting_aktiv" <?php checked(get_option('amendo_henting_aktiv','1'),'1'); ?>>
                            <span class="toggle-slider"></span>
                        </label>
                    </div>
                    <div class="amendo-grid-2">
                        <div class="amendo-field">
                            <label>Tidsluke-lengde (minutter)</label>
                            <select name="henting_tidsluke" style="width:100%;padding:9px 12px;border:1px solid #d1d5db;border-radius:6px;font-size:14px;">
                                <?php foreach([15,30,60,120] as $min): ?>
                                <option value="<?php echo $min; ?>" <?php selected(get_option('amendo_henting_tidsluke','60'),$min); ?>><?php echo $min; ?> min</option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="amendo-field">
                            <label>Maks bestillinger per tidsluke</label>
                            <input type="number" name="henting_maks_per_tidsluke" value="<?php echo esc_attr(get_option('amendo_henting_maks_per_tidsluke','10')); ?>" min="1" max="999">
                        </div>
                    </div>
                    <div class="amendo-grid-2">
                        <div class="amendo-field">
                            <label>Prosesseringstid (virkedager)</label>
                            <input type="number" name="henting_prosesseringstid" value="<?php echo esc_attr(get_option('amendo_henting_prosesseringstid','2')); ?>" min="0" max="30">
                            <p class="field-help">0 = samme dag mulig</p>
                        </div>
                        <div class="amendo-field">
                            <label>Cut-off tid for samme dag</label>
                            <input type="time" name="henting_cutoff" value="<?php echo esc_attr(get_option('amendo_henting_cutoff','10:00')); ?>">
                            <p class="field-help">Bestillinger etter dette tidspunktet teller fra neste dag</p>
                        </div>
                    </div>
                    <div class="amendo-field">
                        <label>Dager som ikke teller i prosesseringstid</label>
                        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:4px;">
                            <?php
                            $ikke_dager = json_decode(get_option('amendo_henting_ikke_dager','["lørdag","søndag"]'), true) ?: [];
                            $alle_dager = ['mandag','tirsdag','onsdag','torsdag','fredag','lørdag','søndag'];
                            foreach ($alle_dager as $dag):
                            ?>
                            <label style="display:flex;align-items:center;gap:4px;font-size:13px;font-weight:normal;text-transform:none;letter-spacing:0;">
                                <input type="checkbox" name="henting_ikke_dager[]" value="<?php echo $dag; ?>" <?php checked(in_array($dag, $ikke_dager)); ?>>
                                <?php echo ucfirst($dag); ?>
                            </label>
                            <?php endforeach; ?>
                        </div>
                        <p class="field-help">Typisk lørdag og søndag</p>
                    </div>
                    <?php amendo_henting_stengt_felt(); // 1.4.39 — se includes/henting-stengt.php ?>
                    <?php amendo_henting_ukedagsregler_felt(); // 1.4.40 — se includes/henting-ukedagsregler.php ?>
                    <input type="hidden" name="stengt_helligdager_finnes" value="1">
                    <?php amendo_helligdager_felt(); ?>
                    <?php amendo_mal_henting_felt(); // 1.4.23 ?>
                    <div class="amendo-field" data-amendo-del="stengte">
                        <?php amendo_lagring_felt('stengte'); ?>
                        <label>Stengte perioder</label>
                        <div id="stengte-perioder-liste">
                            <?php
                            $perioder = amendo_stengte_perioder();
                            foreach ($perioder as $i => $p):
                            ?>
                            <div class="steng-rad">
                                <input type="text" name="stengte_perioder[<?php echo $i; ?>][label]" value="<?php echo esc_attr($p['label']??''); ?>" placeholder="Beskrivelse (f.eks. Sommerferie)">
                                <input type="date" name="stengte_perioder[<?php echo $i; ?>][fra]" value="<?php echo esc_attr($p['fra']??''); ?>">
                                <span>→</span>
                                <input type="date" name="stengte_perioder[<?php echo $i; ?>][til]" value="<?php echo esc_attr($p['til']??''); ?>">
                                <?php amendo_stengte_velger($i, $p['avdeling']); ?>
                                <button type="button" class="slett-periode amendo-btn-danger">Slett</button>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <template id="steng-avdeling-mal"><?php amendo_stengte_velger('__i__', ''); ?></template>
                        <button type="button" class="amendo-btn-secondary" id="legg-til-periode" style="margin-top:8px">+ Legg til periode</button>
                    </div>
                </div>

                <div class="amendo-card" id="levering-levering">
                    <h2>Levering (Delivery)</h2>
                    <p class="amendo-desc">Vi leverer til kunden.</p>
                    <div class="amendo-field">
                        <label>Tillat levering</label>
                        <label class="toggle">
                            <input type="checkbox" name="levering_aktiv" <?php checked(get_option('amendo_levering_aktiv','0'),'1'); ?>>
                            <span class="toggle-slider"></span>
                        </label>
                    </div>
                    <div class="amendo-field">
                        <label>Leveringsmetode</label>
                        <select name="levering_metode" style="width:100%;padding:9px 12px;border:1px solid #d1d5db;border-radius:6px;font-size:14px;">
                            <option value="wolt" <?php selected(get_option('amendo_levering_metode','wolt'),'wolt'); ?>>Wolt Drive</option>
                            <option value="egen" <?php selected(get_option('amendo_levering_metode'),'egen'); ?>>Egen levering</option>
                            <option value="begge" <?php selected(get_option('amendo_levering_metode'),'begge'); ?>>Begge</option>
                        </select>
                    </div>
                    <div class="amendo-field">
                        <label>Wolt Drive API-nøkkel</label>
                        <input type="password" name="wolt_api_key" value="<?php echo esc_attr(get_option('amendo_wolt_api_key','')); ?>" placeholder="wolt_...">
                    </div>
                    <div class="amendo-grid-2">
                        <div class="amendo-field">
                            <label>Tidsluke-lengde levering (minutter)</label>
                            <select name="levering_tidsluke" style="width:100%;padding:9px 12px;border:1px solid #d1d5db;border-radius:6px;font-size:14px;">
                                <?php foreach([30,60,120] as $min): ?>
                                <option value="<?php echo $min; ?>" <?php selected(get_option('amendo_levering_tidsluke','60'),$min); ?>><?php echo $min; ?> min</option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="amendo-field">
                            <label>Prosesseringstid levering (virkedager)</label>
                            <input type="number" name="levering_prosesseringstid" value="<?php echo esc_attr(get_option('amendo_levering_prosesseringstid','2')); ?>" min="0" max="30">
                        </div>
                    </div>
                    <?php amendo_mal_levering_felt(); // 1.4.23 ?>
                    <?php amendo_leveringstider_felt(); // 1.4.57 ?>
                </div>

                <div class="amendo-card" id="frakt-i-kassen">
                    <h2>Frakt i kassen</h2>
                    <p class="amendo-desc">Fraktalternativene i kassen beregnes av WooCommerce ut fra fraktsonene, med MVA og gratis-frakt-grenser.</p>
                    <div class="amendo-field">
                        <label for="frakt_skjul_betalt">Skjul betalt frakt når gratis frakt er oppnådd</label>
                        <label class="toggle">
                            <input type="checkbox" id="frakt_skjul_betalt" name="frakt_skjul_betalt" <?php checked(get_option('amendo_frakt_skjul_betalt','1'),'1'); ?>>
                            <span class="toggle-slider"></span>
                        </label>
                        <p class="field-help">Når kurven gir gratis frakt, vises bare gratis frakt og henting.</p>
                    </div>
                </div>

                <div class="amendo-card" id="kategoriregler" data-amendo-del="kategoriregler">
                    <?php amendo_lagring_felt('kategoriregler'); ?>
                    <h2>Kategori-overstyringer</h2>
                    <p class="amendo-desc">Overstyr prosesseringstid eller steng bestilling for spesifikke kategorier i perioder.</p>
                    <div id="kategori-regler-liste">
                        <?php
                        $regler = json_decode(get_option('amendo_kategori_regler','[]'), true) ?: [];
                        foreach ($regler as $i => $r) amendo_kategori_regel_rad($i, $r);
                        ?>
                    </div>
                    <template id="kategori-regel-mal"><?php amendo_kategori_regel_rad('__i__', []); ?></template>
                    <button type="button" class="amendo-btn-secondary" id="legg-til-kategori-regel">+ Legg til regel</button>
                </div>

                <?php amendo_antall_regler_kort(); ?>
            </div>

            <?php do_action('amendo_admin_paneler'); ?>

            <!-- MODULER — se includes/moduler.php -->
            <?php amendo_moduler_fane(); ?>

            <div class="amendo-footer">
                <button type="submit" class="amendo-btn-primary">Lagre innstillinger</button>
            </div>
        </form>
        <?php do_action('amendo_admin_etter_skjema'); ?>
    </div>
    <?php
}
