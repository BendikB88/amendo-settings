<?php
// Kun for tests/playground (se CLAUDE.md). Lastes som mu-plugin i Playground,
// aldri i en ekte butikk.
//
// 1.4.51, suiten `b2b-lagre`: bryterne på B2B-siden etter en lagring.
if (!defined('ABSPATH')) exit;

add_action('rest_api_init', function() {
    register_rest_route('amendo-test/v1', '/v1451-brytere', [
        'methods' => 'GET,POST', 'permission_callback' => '__return_true',
        'callback' => function($req) {
            $p = $req->get_json_params() ?: [];
            // { sett: { auto, jobb, epost, passordlenker } } setter optionene direkte først.
            foreach ((array) ($p['sett'] ?? []) as $k => $v) {
                if (in_array($k, ['auto', 'jobb', 'epost', 'passordlenker'], true)) update_option('amendo_b2b_' . $k, $v ? '1' : '', $k === 'passordlenker');
            }
            if (!empty($p['sett'])) wp_clear_scheduled_hook('amendo_b2b_tellix_jobb');
            wp_cache_flush();
            $o = function($k) { return (string) get_option('amendo_b2b_' . $k, ''); };
            return [
                'auto' => $o('auto'), 'jobb' => $o('jobb'), 'epost' => $o('epost'), 'passordlenker' => $o('passordlenker'),
                'planlagt' => (bool) wp_next_scheduled('amendo_b2b_tellix_jobb'),
                'velkomst' => get_option('amendo_b2b_velkomst', null),
            ];
        },
    ]);
});
