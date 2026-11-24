<?php
// Kun for tests/playground (se CLAUDE.md). Lastes som mu-plugin i Playground,
// aldri i en ekte butikk.
//
// 1.4.49, suiten `meny-kategorier`: kategoriene til «Kategorier i menyen».
if (!defined('ABSPATH')) exit;

add_action('rest_api_init', function() {
    /** Fire kategorier (én er underkategori, én kan slettes); { slett: id } sletter. */
    register_rest_route('amendo-test/v1', '/v1449-kategorier', ['methods' => 'GET,POST', 'permission_callback' => '__return_true', 'callback' => function($req) {
        $p = $req->get_json_params() ?: [];
        if (!empty($p['slett'])) return ['ok' => (bool) wp_delete_term((int) $p['slett'], 'product_cat')];
        $lag = function($navn, $forelder = 0) {
            $t = term_exists($navn, 'product_cat', $forelder ?: null) ?: wp_insert_term($navn, 'product_cat', ['parent' => $forelder]);
            return (int) (is_array($t) ? $t['term_id'] : $t);
        };
        $kaker = $lag('Kaker 1449');
        return ['kaker' => $kaker, 'brod' => $lag('Brød 1449'), 'under' => $lag('Bløtkaker 1449', $kaker), 'borte' => $lag('Borte 1449')];
    }]);
    /** Optionen som lagret (rå JSON). */
    register_rest_route('amendo-test/v1', '/v1449-lest', ['methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => function() {
        return ['verdi' => get_option('amendo_meny_kategorier', null)];
    }]);
});
