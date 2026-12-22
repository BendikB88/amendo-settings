<?php
// Kun for tests/playground (se CLAUDE.md). Lastes som mu-plugin i Playground,
// aldri i en ekte butikk.
//
// 1.4.58, suiten `lager-storrelser`: produktene og attributtene,
// mellomlageret, jobben og endringene som skal planlegge et nytt bygg.
if (!defined('ABSPATH')) exit;

add_action('rest_api_init', function() {
    $r = function($sti, $cb) {
        register_rest_route('amendo-test/v1', $sti, ['methods' => 'GET,POST', 'permission_callback' => '__return_true', 'callback' => $cb]);
    };

    /** Globalt attributt (opprettes og registreres i samme kall), termer med rekkefølge. */
    $attributt = function($navn, $slug, array $termer) {
        $tax = 'pa_' . $slug;
        if (!wc_attribute_taxonomy_id_by_name($tax)) {
            wc_create_attribute(['name' => $navn, 'slug' => $slug, 'type' => 'select', 'order_by' => 'menu_order']);
        }
        if (!taxonomy_exists($tax)) register_taxonomy($tax, ['product'], ['hierarchical' => false, 'show_ui' => false, 'query_var' => true, 'rewrite' => false]);
        $ider = [];
        foreach ($termer as $plass => $t) {
            $finnes = get_term_by('name', $t, $tax);
            if ($finnes) $id = (int) $finnes->term_id;
            else {
                $ny = wp_insert_term($t, $tax);
                $id = is_wp_error($ny) ? (int) $ny->get_error_data('term_exists') : (int) $ny['term_id'];
            }
            update_term_meta($id, 'order', $plass);
            $ider[$t] = $id;
        }
        return ['tax' => $tax, 'id' => wc_attribute_taxonomy_id_by_name($tax), 'termer' => $ider];
    };

    $wc_attr = function($a, array $navn, $variasjon = true, $plass = 0) {
        $x = new WC_Product_Attribute();
        if (is_array($a)) {
            $x->set_id($a['id']);
            $x->set_name($a['tax']);
            $x->set_options(array_map(function($n) use ($a) { return $a['termer'][$n]; }, $navn));
        } else {
            $x->set_id(0);
            $x->set_name($a);
            $x->set_options($navn);
        }
        $x->set_visible(true);
        $x->set_variation($variasjon);
        $x->set_position($plass);
        return $x;
    };

    /** { navn, status, attributter[], varianter: [ { attr: {nøkkel: verdi}, lager, pris, status } ] } */
    $variabel = function($navn, array $attributter, array $varianter, $status = 'publish') {
        $p = new WC_Product_Variable();
        $p->set_name($navn);
        $p->set_status($status);
        $p->set_attributes($attributter);
        $id = $p->save();
        $vider = [];
        foreach ($varianter as $v) {
            $x = new WC_Product_Variation();
            $x->set_parent_id($id);
            $x->set_attributes($v['attr']);
            if (($v['pris'] ?? '100') !== '') $x->set_regular_price($v['pris'] ?? '100');
            $x->set_stock_status($v['lager'] ?? 'instock');
            $x->set_status($v['status'] ?? 'publish');
            $vider[] = $x->save();
        }
        return ['id' => $id, 'varianter' => $vider];
    };

    $r('/v1458-data', function() use ($attributt, $wc_attr, $variabel) {
        $st = $attributt('Størrelse', 'storrelse', ['XS', 'S', 'M', 'L', 'S & M']);
        $studio = $attributt('Str STUDIO/GOZZIP', 'str-studio-gozzip', ['1(38/40)', '2(42/44)']);
        $s1 = $attributt('Størrelser 1', 'storrelser-1', ['36', '38']);
        $farge = $attributt('Farge', 'farge', ['Rød', 'Blå']);
        $slug = function($a, $n) { return get_term($a['termer'][$n])->slug; };
        $ut = [];

        $ut['enkel'] = $variabel('Test 1458 enkel', [$wc_attr($st, ['L', 'XS', 'M', 'S']), $wc_attr($farge, ['Rød', 'Blå'], true, 1)], [
            ['attr' => ['pa_storrelse' => $slug($st, 'XS'), 'pa_farge' => $slug($farge, 'Rød')]],
            ['attr' => ['pa_storrelse' => $slug($st, 'S'), 'pa_farge' => $slug($farge, 'Rød')], 'lager' => 'outofstock'],
            ['attr' => ['pa_storrelse' => $slug($st, 'M'), 'pa_farge' => $slug($farge, 'Blå')], 'lager' => 'onbackorder'],
            ['attr' => ['pa_storrelse' => $slug($st, 'M'), 'pa_farge' => $slug($farge, 'Rød')]],
            ['attr' => ['pa_storrelse' => $slug($st, 'L'), 'pa_farge' => $slug($farge, 'Rød')], 'status' => 'private'],
            ['attr' => ['pa_storrelse' => $slug($st, 'S'), 'pa_farge' => $slug($farge, 'Blå')], 'pris' => ''],
        ]);
        $ut['alle'] = $variabel('Test 1458 alle', [$wc_attr($st, ['S', 'M', 'L'])], [['attr' => ['pa_storrelse' => '']]]);
        $ut['utsolgt'] = $variabel('Test 1458 utsolgt', [$wc_attr($st, ['S', 'M'])], [
            ['attr' => ['pa_storrelse' => $slug($st, 'S')], 'lager' => 'outofstock'],
            ['attr' => ['pa_storrelse' => $slug($st, 'M')], 'lager' => 'outofstock'],
        ]);
        $ut['studio'] = $variabel('Test 1458 studio', [$wc_attr($studio, ['2(42/44)', '1(38/40)'])], [
            ['attr' => ['pa_str-studio-gozzip' => $slug($studio, '2(42/44)')]],
            ['attr' => ['pa_str-studio-gozzip' => $slug($studio, '1(38/40)')], 'lager' => 'outofstock'],
        ]);
        $ut['storrelser1'] = $variabel('Test 1458 storrelser-1', [$wc_attr($s1, ['36', '38'])], [
            ['attr' => ['pa_storrelser-1' => $slug($s1, '38')]],
        ]);
        $ut['entitet'] = $variabel('Test 1458 entitet', [$wc_attr($st, ['S & M', 'L'])], [
            ['attr' => ['pa_storrelse' => $slug($st, 'S & M')]],
        ]);
        $ut['lokal'] = $variabel('Test 1458 lokal', [$wc_attr('Size', ['S', 'M', 'L'])], [
            ['attr' => ['size' => 'M']],
            ['attr' => ['size' => 'l']],      // eldre variant med små bokstaver
            ['attr' => ['size' => 'S'], 'lager' => 'outofstock'],
        ]);
        $ut['lokal_str'] = $variabel('Test 1458 lokal STR EU', [$wc_attr('STR EU', ['40', '42'])], [
            ['attr' => ['str-eu' => '42']],
        ]);
        $ut['stropp'] = $variabel('Test 1458 stropp', [$wc_attr('Stropp', ['Kort', 'Lang'])], [['attr' => ['stropp' => 'Kort']]]);
        $ut['farge'] = $variabel('Test 1458 farge', [$wc_attr($farge, ['Rød'])], [['attr' => ['pa_farge' => $slug($farge, 'Rød')]]]);
        $ut['to'] = $variabel('Test 1458 to størrelser', [$wc_attr($st, ['S', 'M']), $wc_attr($studio, ['1(38/40)'], true, 1)], [
            ['attr' => ['pa_storrelse' => $slug($st, 'M'), 'pa_str-studio-gozzip' => $slug($studio, '1(38/40)')]],
        ]);
        $ut['kladd'] = $variabel('Test 1458 kladd', [$wc_attr($st, ['S'])], [['attr' => ['pa_storrelse' => $slug($st, 'S')]]], 'draft');
        $ut['ikke_variasjon'] = $variabel('Test 1458 ikke variasjon', [$wc_attr($farge, ['Rød']), $wc_attr($st, ['S', 'M'], false, 1)], [
            ['attr' => ['pa_farge' => $slug($farge, 'Rød')]],
        ]);
        $enkel = new WC_Product_Simple();
        $enkel->set_name('Test 1458 enkelt produkt');
        $enkel->set_status('publish');
        $enkel->set_regular_price('100');
        $enkel->set_attributes([$wc_attr($st, ['S'], false)]);
        $ut['enkeltprodukt'] = ['id' => $enkel->save(), 'varianter' => []];
        $ut['slugs'] = ['XS' => $slug($st, 'XS'), 'S' => $slug($st, 'S'), 'M' => $slug($st, 'M'), 'L' => $slug($st, 'L')];
        return $ut;
    });

    /** Flere produkter med samme attributter (for å telle spørringer). */
    $r('/v1458-flere', function($req) use ($attributt, $wc_attr, $variabel) {
        $st = $attributt('Størrelse', 'storrelse', ['XS', 'S', 'M', 'L', 'S & M']);
        $n = (int) $req->get_param('antall');
        for ($i = 0; $i < $n; $i++) {
            $variabel('Test 1458 ekstra ' . $i, [$wc_attr($st, ['S', 'M'])], [
                ['attr' => ['pa_storrelse' => get_term($st['termer']['S'])->slug]],
                ['attr' => ['pa_storrelse' => get_term($st['termer']['M'])->slug], 'lager' => 'outofstock'],
            ]);
        }
        return ['ok' => true];
    });

    /**
     * Mellomlageret: { nullstill, kjor, las, alder } → det lagrede, autoload,
     * jobben (sekunder fram og antall hendelser) og spørringene bygget brukte.
     */
    $r('/v1458-bygg', function($req) {
        global $wpdb;
        $p = $req->get_json_params() ?: [];
        if (!empty($p['nullstill'])) {
            wp_clear_scheduled_hook('amendo_lager_storrelser_bygg');
            delete_option('amendo_lager_storrelser');
            delete_option('amendo_lager_storrelser_las');
        }
        if (array_key_exists('las', $p)) {
            if ($p['las'] === null) delete_option('amendo_lager_storrelser_las');
            else { delete_option('amendo_lager_storrelser_las'); add_option('amendo_lager_storrelser_las', time() - (int) $p['las'], '', 'no'); }
        }
        if (array_key_exists('alder', $p)) {
            $c = get_option('amendo_lager_storrelser');
            if (is_array($c)) { $c['tid'] = time() - (int) $p['alder']; update_option('amendo_lager_storrelser', $c, false); }
        }
        $sporringer = null;
        if (!empty($p['kjor'])) {
            wp_clear_scheduled_hook('amendo_lager_storrelser_bygg'); // som WP-cron
            $for = $wpdb->num_queries;
            do_action('amendo_lager_storrelser_bygg');
            $sporringer = $wpdb->num_queries - $for;
        }
        $c = get_option('amendo_lager_storrelser', null);
        $neste = wp_next_scheduled('amendo_lager_storrelser_bygg');
        $antall = 0;
        foreach ((array) _get_cron_array() as $hendelser) if (isset($hendelser['amendo_lager_storrelser_bygg'])) $antall += count($hendelser['amendo_lager_storrelser_bygg']);
        return [
            'lagret'     => is_array($c) ? ['versjon' => $c['versjon'] ?? null, 'tid' => $c['tid'] ?? null, 'antall' => $c['antall'] ?? null, 'svar' => json_decode($c['json'] ?? 'null', true)] : null,
            'autoload'   => $wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", 'amendo_lager_storrelser')),
            'om'         => $neste ? $neste - time() : null,
            'hendelser'  => $antall,
            'las'        => get_option('amendo_lager_storrelser_las', null),
            'sporringer' => $sporringer,
        ];
    });

    /**
     * En endring og jobben i SAMME kall (WP-cron kan ellers rekke å kjøre den):
     * { type, id, verdi } → sekunder til jobben og antall hendelser.
     */
    $r('/v1458-endre', function($req) {
        $p = $req->get_json_params() ?: [];
        wp_clear_scheduled_hook('amendo_lager_storrelser_bygg');
        $id = (int) ($p['id'] ?? 0);
        $v = $p['verdi'] ?? null;
        switch ((string) ($p['type'] ?? '')) {
            case 'lager':   $x = wc_get_product($id); $x->set_stock_status((string) $v); $x->save(); break;
            case 'lager_to': foreach ((array) $v as $i => $s) { $x = wc_get_product((int) $p['ider'][$i]); $x->set_stock_status($s); $x->save(); } break;
            case 'meta':    update_post_meta($id, (string) $p['nokkel'], $v); break;
            case 'pris':    $x = wc_get_product($id); $x->set_regular_price((string) $v); $x->save(); break;
            case 'papirkurv': wp_trash_post($id); break;
            case 'gjenopprett': wp_untrash_post($id); wp_publish_post($id); break;
            case 'term':    $t = get_term_by('name', (string) $p['fra'], (string) $p['tax']); wp_update_term($t->term_id, (string) $p['tax'], ['name' => (string) $v]); break;
            case 'ingenting': break;
        }
        $neste = wp_next_scheduled('amendo_lager_storrelser_bygg');
        $antall = 0;
        foreach ((array) _get_cron_array() as $hendelser) if (isset($hendelser['amendo_lager_storrelser_bygg'])) $antall += count($hendelser['amendo_lager_storrelser_bygg']);
        return ['om' => $neste ? $neste - time() : null, 'hendelser' => $antall];
    });

    /**
     * Mønsteret DIREKTE, uten noe fra forespørselen (Bendik 22.12.2026: i
     * 51035477349 og 51039072468 kom kroppen til /v1458-monster aldri fram,
     * og alle 28 ble røde): sakene står her, [slug, navn, forventet].
     */
    $r('/v1458-monster-fast', function() {
        $nbsp = "\u{00A0}";
        $saker = [
            ['', 'Størrelse', true], ['pa_storrelse', '', true], ['', 'Størrelser 1', true], ['', 'Str STUDIO/GOZZIP', true], ['', 'Stropp', false],
            ['pa_st%c3%b8rrelse', '', true], ['pa_stoerrelse', '', true], ['', 'Size', true], ['', 'sizes', true], ['pa_size', '', true],
            ['', 'STR', true], ['pa_str', '', true], ['pa_str-studio-gozzip', '', true], ['pa_storrelser-1', '', true],
            ['', 'størrelse' . $nbsp . 'EU', true], ['', '  &nbsp;Størrelse ', true], ['', 'Str-EU', true], ['', 'STØRRELSE', true],
            ['', 'Strikk', false], ['', 'Sizeguide', false], ['', 'Str.', false], ['', 'Storrelse_x', false],
            ['pa_farge', 'Farge', false], ['', 'Konfeksjonsstørrelse', false], ['', 'Strl', false], ['', '', false],
            ['pa_farge', 'Størrelse', true], ['pa_storrelse', 'Farge', true],
        ];
        $ut = [];
        foreach ($saker as [$slug, $navn, $forventet]) $ut[] = ['slug' => $slug, 'navn' => $navn, 'forventet' => $forventet, 'svar' => amendo_er_storrelse($slug, $navn)];
        return $ut;
    });

    /** Diagnose: hva PHP fikk av forespørselen (logges av suiten, ingen sjekk). */
    $r('/v1458-monster', function($req) {
        $kropp = (string) $req->get_body();
        json_decode($kropp, true);
        return [
            'metode'   => $req->get_method(),
            'type'     => $req->get_content_type(),
            'lengde'   => strlen($kropp),
            'json'     => json_last_error_msg(),
            'params'   => array_keys((array) ($req->get_json_params() ?: [])),
            'alle'     => array_keys((array) $req->get_params()),
            'tekster'  => is_array($req->get_param('tekster')) ? count($req->get_param('tekster')) : gettype($req->get_param('tekster')),
        ];
    });

    /** Oversikt-sjekken direkte (modulen hovedside trengs ikke). */
    $r('/v1458-oversikt', function() {
        return ['sjekk' => amendo_lager_storrelser_oversikt_sjekk(), 'registrert' => isset(apply_filters('amendo_oversikt_sjekker', [])['flere_storrelser'])];
    });
});
