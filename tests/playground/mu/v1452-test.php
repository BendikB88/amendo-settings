<?php
// Kun for tests/playground (se CLAUDE.md). Lastes som mu-plugin i Playground,
// aldri i en ekte butikk.
//
// 1.4.52, suiten `henteblokk`: blokken «Henting»/«Levering» i e-postene og
// pakkseddelen. Modulene settes med /v1414-klargjor.
if (!defined('ABSPATH')) exit;

// Suiten prøver at e-postlista kan endres med filteret: e-post-ID-ene står
// komma-separert i amendo_test_henteblokk_eposter (tom = urørt).
add_filter('amendo_henteblokk_eposter', function($ider) {
    $ekstra = (string) get_option('amendo_test_henteblokk_eposter', '');
    foreach (array_filter(array_map('trim', explode(',', $ekstra))) as $e) $ider[] = $e;
    return $ider;
});

add_action('rest_api_init', function() {
    $r = function($sti, $cb) {
        register_rest_route('amendo-test/v1', $sti, ['methods' => 'GET,POST', 'permission_callback' => '__return_true', 'callback' => $cb]);
    };

    /** { meta, shipping, notat, laget, eposter } → ny ordre. `eposter` setter filteret over (null = tøm). */
    $r('/v1452-ordre', function($req) {
        $p = $req->get_json_params() ?: [];
        if (array_key_exists('eposter', $p)) update_option('amendo_test_henteblokk_eposter', (string) $p['eposter'], false);
        $ids = get_option('amendo_test_ids') ?: amendo_test_setup();
        $o = wc_create_order();
        $o->add_product(wc_get_product($ids['brod']), 1);
        $o->set_billing_first_name('Test');
        $o->set_billing_email('henteblokk@example.com');
        foreach ((array) ($p['shipping'] ?? []) as $k => $v) {
            if (is_callable([$o, 'set_shipping_' . $k])) $o->{'set_shipping_' . $k}($v);
        }
        if (isset($p['notat'])) $o->set_customer_note((string) $p['notat']);
        if (!empty($p['laget'])) $o->set_date_created((string) $p['laget']);
        foreach ((array) ($p['meta'] ?? []) as $k => $v) $o->update_meta_data($k, $v);
        $o->calculate_totals();
        $o->save();
        return ['id' => $o->get_id()];
    });

    /** { id } → blokken, alle e-postene (HTML og ren tekst) og PDF-krokene. */
    $r('/v1452-vis', function($req) {
        $o = wc_get_order((int) $req->get_param('id'));
        $fang = function($cb) { ob_start(); $cb(); return ob_get_clean(); };
        $alle = WC()->mailer()->get_emails();
        $epost = [];
        foreach ($alle as $e) {
            if (!in_array($e->id, ['new_order', 'customer_processing_order', 'customer_completed_order', 'customer_on_hold_order', 'customer_invoice', 'cancelled_order', 'customer_refunded_order', 'failed_order'], true)) continue;
            $admin = !$e->is_customer_email();
            $epost[$e->id] = [
                'html'  => $fang(function() use ($o, $admin, $e) { do_action('woocommerce_email_before_order_table', $o, $admin, false, $e); }),
                'tekst' => $fang(function() use ($o, $admin, $e) { do_action('woocommerce_email_before_order_table', $o, $admin, true, $e); }),
                'linje' => $fang(function() use ($o, $admin, $e) { do_action('woocommerce_email_order_meta', $o, $admin, false, $e); }),  // modulen henting
            ];
        }
        return [
            'blokk'      => function_exists('amendo_henteblokk') ? amendo_henteblokk($o) : 'MODUL_AV',
            'epost'      => $epost,
            'uten_epost' => $fang(function() use ($o) { do_action('woocommerce_email_before_order_table', $o, false, false); }),
            'pakkseddel' => $fang(function() use ($o) { do_action('wpo_wcpdf_after_order_data', 'packing-slip', $o); }),
            'faktura'    => $fang(function() use ($o) { do_action('wpo_wcpdf_after_order_data', 'invoice', $o); }),
        ];
    });

    /**
     * { id, epost } → e-posten WooCommerce FAKTISK sender (trigger()), fanget
     * før wp_mail. Bare i denne forespørselen, så ingenting sendes.
     */
    $r('/v1452-send', function($req) {
        $p = $req->get_json_params() ?: [];
        $fanget = [];
        $f = function($svar, $a) use (&$fanget) { $fanget[] = ['til' => (array) $a['to'], 'emne' => (string) $a['subject'], 'html' => (string) $a['message']]; return true; };
        add_filter('pre_wp_mail', $f, 1, 2);
        foreach (WC()->mailer()->get_emails() as $e) {
            if ($e->id === ($p['epost'] ?? '')) $e->trigger((int) ($p['id'] ?? 0));
        }
        remove_filter('pre_wp_mail', $f, 1);
        return ['sendt' => $fanget];
    });
});
