<?php
/**
 * 1.4.45 — siste kjente gode kopi av Tellix-rabattlista. Se
 * suiter/kundegrupper.mjs og includes/moduler/b2b-tellix.php.
 *
 * Kun for tests/playground (se CLAUDE.md), aldri i en ekte butikk.
 */
if (!defined('ABSPATH')) exit;

/*
 * Teller HVER gang koden kaller update_option() på kopien — også når
 * WordPress selv ville kortsluttet fordi verdien er den samme. Det er nettopp
 * den kortslutningen vi IKKE skal stole på: vakten skal stå i vår egen kode,
 * så vi ikke bygger en JSON-streng og kaller update_option() per forespørsel.
 * `pre_update_option_*` kjører før likhetssjekken i WordPress.
 */
add_filter('pre_update_option_amendo_tellix_grupper_kopi', function($ny) {
    update_option('amendo_test_kopi_skriv', (int) get_option('amendo_test_kopi_skriv', 0) + 1, false);
    // Hvor skrivingen kom fra (1.4.55: for å finne en ekstra skriving som kom innimellom).
    $kjede = [];
    foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $f) {
        if (isset($f['function']) && strpos($f['function'], 'amendo_') === 0) $kjede[] = $f['function'];
    }
    $logg = (array) get_option('amendo_test_kopi_skriv_logg', []);
    $logg[] = [
        'cron'  => wp_doing_cron(),
        'krok'  => current_action(),
        'rute'  => isset($GLOBALS['wp']->query_vars['rest_route']) ? (string) $GLOBALS['wp']->query_vars['rest_route'] : (string) ($_GET['rest_route'] ?? ($_SERVER['REQUEST_URI'] ?? '')),
        'kjede' => array_slice($kjede, 0, 6),
    ];
    update_option('amendo_test_kopi_skriv_logg', $logg, false);
    return $ny;
});

/*
 * ⚠ 1.4.55: timesjobben (og engangsjobben ved ny versjon) skal ikke kjøre av
 * seg selv i Playground. WP-cron kjørte den 60 s etter at B2B ble slått på —
 * `amendo_tellix_grupper_oppstart()` planlegger den til time() + 60 — og den
 * lagrer kopien med vilje (`$bekreft`, tiden admin viser). Falt det midt i
 * «kopien skrives bare når lista er endret», ble tellingen 1 og 2 i stedet
 * for 0 og 1 (kjøring 48255124189: suiten var der 75 s etter start; i de
 * grønne var den der etter 2 min, og jobben hadde alt kjørt). Den skyves 30
 * dager fram; suiten kjører den selv (`kjor_jobb`), og «oppstart planlegger
 * timesjobben» ser fortsatt at den er planlagt.
 */
add_filter('schedule_event', function($e) {
    if ($e && isset($e->hook) && $e->hook === 'amendo_tellix_grupper_jobb') $e->timestamp = time() + 30 * DAY_IN_SECONDS;
    return $e;
});

add_action('rest_api_init', function() {
    register_rest_route('amendo-test/v1', '/v1445-kopi', [
        'methods'             => 'GET,POST',
        'permission_callback' => '__return_true',
        'callback'            => function($req) {
            if ($req->get_param('slett')) {
                delete_option('amendo_tellix_grupper_kopi');
                delete_option('amendo_tellix_kopi_versjon');
            }
            if ($req->get_param('nullstill')) { update_option('amendo_test_kopi_skriv', 0, false); delete_option('amendo_test_kopi_skriv_logg'); }
            // Aktivering/oppgradering: kjør det `init` gjør, uten et oppslag.
            if ($req->get_param('oppstart')) {
                wp_clear_scheduled_hook('amendo_tellix_grupper_jobb');
                delete_option('amendo_tellix_kopi_versjon');
                amendo_tellix_grupper_oppstart();
            }
            // WP-cron som plukker opp jobben.
            if ($req->get_param('kjor_jobb')) do_action('amendo_tellix_grupper_jobb');
            // Grensen per nummer (10 per 15 min) skal ikke stoppe en suite.
            $fri = (string) $req->get_param('fri');
            if ($fri !== '' && function_exists('amendo_tellix_telefon')) {
                delete_transient('amendo_rabatt_tlf_' . md5(amendo_tellix_telefon($fri)));
            }
            $raa = json_decode((string) get_option('amendo_tellix_grupper_kopi', ''), true);
            return [
                'kopi'       => is_array($raa['grupper'] ?? null) ? $raa['grupper'] : null,
                'tid'        => (int) ($raa['tid'] ?? 0),
                'skrivinger' => (int) get_option('amendo_test_kopi_skriv', 0),
                'logg'       => (array) get_option('amendo_test_kopi_skriv_logg', []),
                'timesjobb'  => (int) wp_next_scheduled('amendo_tellix_grupper_jobb'),
                'engangs'    => (int) count(array_filter(
                    (array) (_get_cron_array() ?: []),
                    function($t) { return isset($t['amendo_tellix_grupper_jobb']); }
                )),
            ];
        },
    ]);
});
