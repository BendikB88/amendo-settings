<?php
// Kun for tests/playground (se CLAUDE.md). Lastes som mu-plugin i Playground,
// aldri i en ekte butikk.
//
// 1.4.60: egne blokker (includes/egne-blokker.php) — «nå» for tidsrommet,
// rensingen direkte, jobbene ved fra/til.
if (!defined('ABSPATH')) exit;

// «Nå» for blokkene: option amendo_test_blokk_naa (tidsstempel), ellers time().
add_filter('amendo_egne_blokker_naa', function($naa) {
    $v = get_option('amendo_test_blokk_naa', '');
    return $v !== '' && $v !== false ? (int) $v : $naa;
});

add_action('rest_api_init', function() {
    $r = function($sti, $cb) {
        register_rest_route('amendo-test/v1', $sti, ['methods' => 'GET,POST', 'permission_callback' => '__return_true', 'callback' => $cb]);
    };

    /** { navn } → verdien rett fra databasen (amendo_*, timezone_string). */
    $r('/v1460-les', function($req) {
        $navn = (string) ($req->get_json_params()['navn'] ?? '');
        if (strpos($navn, 'amendo_') !== 0 && $navn !== 'timezone_string') return ['verdi' => null];
        wp_cache_delete($navn, 'options');
        wp_cache_delete('alloptions', 'options');
        return ['verdi' => get_option($navn, null)];
    });

    /** Størrelseslista som i en butikk uten størrelser: et lagret svar med 0 produkter. */
    $r('/v1460-uten-storrelser', function() {
        $svar = ['versjon' => 'uten1460', 'generert' => wp_date('c'), 'attributter' => [], 'produkter' => (object) [], 'flere_storrelser' => (object) []];
        update_option('amendo_lager_storrelser', ['versjon' => 'uten1460', 'tid' => time(), 'antall' => 0, 'json' => wp_json_encode($svar)], false);
        wp_clear_scheduled_hook('amendo_lager_storrelser_bygg');
        return ['ok' => true, 'uten' => amendo_lager_storrelser_uten()];
    });

    /** { html } → { html, fjernet } rett fra amendo_blokk_rens_html(). */
    $r('/v1460-rens', function($req) {
        $p = $req->get_json_params() ?: [];
        $ut = amendo_blokk_rens_html($p['html'] ?? '', $fjernet);
        return ['html' => $ut, 'fjernet' => $fjernet];
    });

    /** { tid } ('Y-m-d\TH:i' i butikkens tidssone) → tidsstempelet og ISO-formen. */
    $r('/v1460-tid', function($req) {
        $p = $req->get_json_params() ?: [];
        $v = amendo_blokk_tid($p['tid'] ?? '');
        return ['lagret' => $v, 'ts' => amendo_blokk_ts($v), 'iso' => amendo_blokk_iso($v), 'tz' => wp_timezone_string()];
    });

    /** { kjor } → jobbene for blokkene (tidspunkt, argument) og byggjobben; kjor = kjør den første. */
    $r('/v1460-jobber', function($req) {
        $p = $req->get_json_params() ?: [];
        $jobber = [];
        foreach ((array) _get_cron_array() as $ts => $hooks) {
            foreach ((array) ($hooks[AMENDO_BLOKK_JOBB] ?? []) as $e) $jobber[] = ['ts' => (int) $ts, 'args' => $e['args'] ?? []];
        }
        usort($jobber, function($a, $b) { return $a['ts'] <=> $b['ts']; });
        if (!empty($p['kjor']) && $jobber) {
            wp_unschedule_event($jobber[0]['ts'], AMENDO_BLOKK_JOBB, $jobber[0]['args']);
            do_action_ref_array(AMENDO_BLOKK_JOBB, $jobber[0]['args']);
        }
        return ['jobber' => $jobber, 'naa' => time(), 'bygg' => wp_next_scheduled('amendo_bygg_start') ?: null];
    });
});
