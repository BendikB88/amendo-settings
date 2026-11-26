<?php
// Kun for tests/playground (se CLAUDE.md). Lastes som mu-plugin i Playground,
// aldri i en ekte butikk.
//
// 1.4.50, suiten `kolleger`: kontoer med org.nr og ordrer til
// GET /b2b/kolleger/{id} (includes/moduler/b2b-kolleger.php).
if (!defined('ABSPATH')) exit;

add_action('rest_api_init', function() {
    $r = function($path, $cb) {
        register_rest_route('amendo-test/v1', $path, ['methods' => 'GET,POST', 'callback' => $cb, 'permission_callback' => '__return_true']);
    };

    /**
     * { kontoer: [{ nokkel, epost, rolle?, meta?, fornavn?, etternavn?, ordrer?: [{ status, dato, slett? }] }] }
     * → { nokkel: { id, visningsnavn } }. Kontoene lages på nytt hver gang.
     */
    $r('/v1450-kolleger-oppsett', function($req) {
        require_once ABSPATH . 'wp-admin/includes/user.php';
        $p = $req->get_json_params() ?: [];
        $ut = [];
        foreach ((array) ($p['kontoer'] ?? []) as $k) {
            if ($g = get_user_by('email', $k['epost'])) wp_delete_user($g->ID);
            $id = wp_insert_user([
                'user_login' => 'k' . substr(md5($k['epost']), 0, 10),
                'user_email' => $k['epost'],
                'user_pass'  => 'x',
                'role'       => $k['rolle'] ?? 'customer',
                'first_name' => $k['fornavn'] ?? '',
                'last_name'  => $k['etternavn'] ?? '',
            ]);
            if (is_wp_error($id)) return ['feil' => $id->get_error_message()];
            foreach ((array) ($k['meta'] ?? []) as $m => $v) update_user_meta($id, $m, $v);
            foreach ((array) ($k['ordrer'] ?? []) as $o) {
                $ordre = wc_create_order(['customer_id' => $id]);
                $ordre->set_date_created($o['dato']);
                $ordre->set_status($o['status']);
                $ordre->save();
                if (!empty($o['slett'])) $ordre->delete(false); // papirkurven
            }
            $ut[$k['nokkel']] = ['id' => $id, 'visningsnavn' => get_userdata($id)->display_name];
        }
        return $ut;
    });

    /** { orgnr, antall } → så mange kontoer med org.nr-et, rett i tabellene (raskt). */
    $r('/v1450-kolleger-mange', function($req) {
        global $wpdb;
        $p = $req->get_json_params() ?: [];
        $orgnr = (string) $p['orgnr'];
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->users} WHERE user_login LIKE %s", 'mange' . $orgnr . '%'));
        $forste = 0;
        for ($i = 0; $i < (int) $p['antall']; $i++) {
            $wpdb->insert($wpdb->users, ['user_login' => "mange$orgnr$i", 'user_pass' => '', 'user_email' => "mange$i-$orgnr@example.com", 'display_name' => "Mange $i", 'user_registered' => gmdate('Y-m-d H:i:s')]);
            $id = (int) $wpdb->insert_id;
            if (!$forste) $forste = $id;
            $wpdb->insert($wpdb->usermeta, ['user_id' => $id, 'meta_key' => $wpdb->prefix . 'capabilities', 'meta_value' => serialize(['customer' => true])]);
            $wpdb->insert($wpdb->usermeta, ['user_id' => $id, 'meta_key' => 'billing_org_number', 'meta_value' => $orgnr]);
        }
        wp_cache_flush();
        return ['forste' => $forste];
    });

    /** { id } → antall databasespørringer for ett oppslag, med tom mellomlagring. */
    $r('/v1450-kolleger-tell', function($req) {
        global $wpdb;
        if (!function_exists('amendo_b2b_kolleger')) return ['finnes' => false];
        wp_cache_flush();
        $for = $wpdb->num_queries;
        $svar = amendo_b2b_kolleger((int) $req->get_param('id'));
        return ['sporringer' => $wpdb->num_queries - $for, 'antall' => count($svar['kolleger'])];
    });
});
