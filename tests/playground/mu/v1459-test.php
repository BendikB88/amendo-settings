<?php
// Kun for tests/playground (se CLAUDE.md). Lastes som mu-plugin i Playground,
// aldri i en ekte butikk.
//
// 1.4.59, suiten `lager-reservasjon`: varer med og uten lagerstyring, en
// variabel vare med størrelser, kasseordrer (`_nextjs_kasse`), radene i
// wc_reserved_stock, låsene, et eget lagerfelt som Playlot sitt
// (`_test_sellable` via filtrene), pause/feil mens låsen holdes, og
// payment_complete som webhooken.
if (!defined('ABSPATH')) exit;

// Et eget lagerfelt, som «Faktisk lager» hos Playlot: '1' = bare enkeltfilteret,
// '2' = også filteret for mange varer.
$amendo_test_felt = get_option('amendo_test_lager_felt');
if ($amendo_test_felt === '1' || $amendo_test_felt === '2') {
    add_filter('amendo_lager_tilgjengelig', function($antall, $id) {
        $v = get_post_meta($id, '_test_sellable', true);
        return $v === '' ? $antall : (int) $v;
    }, 10, 2);
}
// '3': som en butikk med to tall — lager (get_stock_quantity) og selgbart (_test_sellable):
// filteret gir det laveste, og varen er ikke kjøpbar når selgbart er 0 eller lavere.
if ($amendo_test_felt === '3') {
    add_filter('amendo_lager_tilgjengelig', function($antall, $id) {
        $v = get_post_meta($id, '_test_sellable', true);
        if ($v === '') return $antall;
        return $antall === null ? (int) $v : min((int) $antall, (int) $v);
    }, 10, 2);
}
if (get_option('amendo_test_ikke_kjopbar') === '1' || $amendo_test_felt === '3') {
    foreach (['woocommerce_is_purchasable', 'woocommerce_variation_is_purchasable'] as $amendo_test_krok) {
        add_filter($amendo_test_krok, function($ja, $p) {
            $v = get_post_meta($p->get_id(), '_test_sellable', true);
            return ($v !== '' && (int) $v <= 0) ? false : $ja;
        }, 10, 2);
    }
}
// '4': et filter med feil — kaster for _test_sellable 'kast', gir false for 'false', '' for 'tom'.
if ($amendo_test_felt === '4') {
    $amendo_test_feil = function($v) {
        if ($v === 'kast') throw new RuntimeException('feil i snippeten');
        if ($v === 'false') return false;
        if ($v === 'tom') return '';
        return null;
    };
    add_filter('amendo_lager_tilgjengelig', function($antall, $id) use ($amendo_test_feil) {
        $v = get_post_meta($id, '_test_sellable', true);
        return $v === '' ? $antall : $amendo_test_feil($v);
    }, 10, 2);
    add_filter('amendo_lager_tilgjengelig_mange', function($kart, $ider) use ($amendo_test_feil) {
        foreach ($ider as $id) { $v = get_post_meta($id, '_test_sellable', true); if ($v !== '' && $v !== 'kast') $kart[$id] = $amendo_test_feil($v); }
        foreach ($ider as $id) if (get_post_meta($id, '_test_sellable', true) === 'kast') throw new RuntimeException('feil i snippeten');
        return $kart;
    }, 10, 2);
}
if ($amendo_test_felt === '2') {
    add_filter('amendo_lager_tilgjengelig_mange', function($kart, $ider) {
        update_option('amendo_test_mange_kalt', (int) get_option('amendo_test_mange_kalt', 0) + 1, false);
        foreach ($ider as $id) {
            $v = get_post_meta($id, '_test_sellable', true);
            if ($v !== '') $kart[$id] = (int) $v;
        }
        return $kart;
    }, 10, 2);
}

// Butikkens EGNE lagerfiltre på produktobjektet (uten Amendo-filteret), som
// en snippet kan gjøre: _test_sellable blir lagertallet.
if (get_option('amendo_test_lager_wcfilter') === '1') {
    foreach (['woocommerce_product_get_stock_quantity', 'woocommerce_product_variation_get_stock_quantity'] as $amendo_test_krok) {
        add_filter($amendo_test_krok, function($antall, $p) {
            $v = get_post_meta($p->get_id(), '_test_sellable', true);
            return $v === '' ? $antall : (int) $v;
        }, 10, 2);
    }
}

// Kallene til nettsidens /api/revalidate fanges (ingen ekte HTTP).
add_filter('pre_http_request', function($pre, $args, $url) {
    if (get_option('amendo_test_reval_fang') !== '1' || strpos((string) $url, '/api/revalidate') === false) return $pre;
    $alle = get_option('amendo_test_reval', []);
    $alle[] = json_decode((string) ($args['body'] ?? ''), true)['tags'] ?? null;
    update_option('amendo_test_reval', $alle, false);
    return ['headers' => [], 'body' => '', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
}, 10, 3);

// Ingen oppfølging etter 30 s mens kallene fanges: WP-cron ville ellers sendt
// den på en tilfeldig senere forespørsel og gitt et ekstra kall i tellingen.
add_filter('pre_schedule_event', function($pre, $event) {
    if (get_option('amendo_test_reval_fang') === '1' && is_object($event) && $event->hook === 'amendo_revalider_frontend') return true;
    return $pre;
}, 10, 2);

// Mens låsen holdes: tidspunktet (per ordre), en pause, eller en feil.
add_action('amendo_lager_las_holdt', function($ider, $ordre) {
    update_option('amendo_test_las_inn_' . $ordre->get_id(), microtime(true), false);
    $pause = (int) get_option('amendo_test_lager_pause', 0);
    if ($pause > 0) usleep($pause * 1000);
    if (get_option('amendo_test_lager_kast') === '1') throw new RuntimeException('test: feil mens låsen holdes');
}, 10, 2);

add_action('rest_api_init', function() {
    $r = function($sti, $cb) {
        register_rest_route('amendo-test/v1', $sti, ['methods' => 'GET,POST', 'permission_callback' => '__return_true', 'callback' => $cb]);
    };

    /** { navn, slug, kategorier: [navn, forelder?], lager: int|null (null = uten lagerstyring), restordre, sellable } → id, kategori-ID-er */
    $r('/v1459-produkt', function($req) {
        $p = $req->get_json_params() ?: [];
        $x = new WC_Product_Simple();
        $x->set_name((string) ($p['navn'] ?? 'Vare 1459'));
        if (!empty($p['slug'])) $x->set_slug((string) $p['slug']);
        $katider = [];
        if (!empty($p['kategorier'])) {
            $forelder = 0;
            foreach ((array) $p['kategorier'] as $navn) { // overkategori først
                $f = get_term_by('name', (string) $navn, 'product_cat');
                $tid = $f ? (int) $f->term_id : (int) wp_insert_term((string) $navn, 'product_cat', ['parent' => $forelder])['term_id'];
                $katider[] = $tid;
                $forelder = $tid;
            }
            $x->set_category_ids([end($katider)]);
        }
        $x->set_status('publish');
        $x->set_regular_price((string) ($p['pris'] ?? '100'));
        if (array_key_exists('lager', $p) && $p['lager'] !== null) {
            $x->set_manage_stock(true);
            $x->set_stock_quantity((int) $p['lager']);
            $x->set_backorders(!empty($p['restordre']) ? 'yes' : 'no');
        } else {
            $x->set_manage_stock(false);
            $x->set_stock_status('instock');
        }
        $id = $x->save();
        if (isset($p['sellable'])) update_post_meta($id, '_test_sellable', (string) $p['sellable']);
        return ['id' => $id, 'slug' => get_post_field('post_name', $id), 'kategorier' => $katider];
    });

    /** { antall } tagger gjennom amendo_revalider_lager_varer() (filteret lager lista). */
    $r('/v1459-reval-mange', function($req) {
        $n = (int) ($req->get_json_params()['antall'] ?? 0);
        $f = function() use ($n) { $t = []; for ($i = 1; $i <= $n; $i++) $t[] = 'kategori-' . (900000 + $i); return $t; };
        add_filter('amendo_revalider_lager_tags', $f);
        amendo_revalider_lager_varer([1]);
        remove_filter('amendo_revalider_lager_tags', $f);
        return ['ok' => true];
    });

    /** 1.4.59.1: { ventende } i amendo_revalider_ventende, så oppfølgingen fra WP-Cron. */
    $r('/v1459-reval-oppfolging', function($req) {
        $v = $req->get_json_params()['ventende'] ?? null;
        if (is_array($v)) update_option('amendo_revalider_ventende', $v, false);
        else delete_option('amendo_revalider_ventende');
        amendo_revalider_oppfolging();
        return ['ok' => true, 'igjen' => get_option('amendo_revalider_ventende', null)];
    });

    /** Setter én meta på en vare: { id, nokkel (bare _test_*), verdi } */
    $r('/v1459-meta', function($req) {
        $p = $req->get_json_params() ?: [];
        $n = (string) ($p['nokkel'] ?? '');
        if (strpos($n, '_test_') !== 0) return ['ok' => false];
        update_post_meta((int) ($p['id'] ?? 0), $n, (string) ($p['verdi'] ?? ''));
        wc_delete_product_transients((int) ($p['id'] ?? 0));
        return ['ok' => true];
    });

    /** Refusjon av én linje med «legg tilbake på lager»: { id } */
    $r('/v1459-refunder', function($req) {
        $o = wc_get_order((int) ($req->get_json_params()['id'] ?? 0));
        $linjer = [];
        foreach ($o->get_items() as $iid => $l) $linjer[$iid] = ['qty' => $l->get_quantity(), 'refund_total' => $l->get_total(), 'refund_tax' => []];
        $ref = wc_create_refund(['order_id' => $o->get_id(), 'amount' => $o->get_total(), 'line_items' => $linjer, 'restock_items' => true]);
        return ['ok' => !is_wp_error($ref)];
    });

    /** Variabel vare med størrelsene S og M, lager per variant (eller på forelderen). */
    $r('/v1459-variabel', function($req) {
        $p = $req->get_json_params() ?: [];
        $tax = 'pa_storrelse';
        if (!wc_attribute_taxonomy_id_by_name($tax)) wc_create_attribute(['name' => 'Størrelse', 'slug' => 'storrelse', 'type' => 'select', 'order_by' => 'menu_order']);
        if (!taxonomy_exists($tax)) register_taxonomy($tax, ['product'], ['hierarchical' => false, 'show_ui' => false, 'query_var' => true, 'rewrite' => false]);
        $termer = [];
        foreach (['S', 'M'] as $plass => $t) {
            $f = get_term_by('name', $t, $tax);
            $id = $f ? (int) $f->term_id : (int) wp_insert_term($t, $tax)['term_id'];
            update_term_meta($id, 'order', $plass);
            $termer[$t] = $id;
        }
        $a = new WC_Product_Attribute();
        $a->set_id(wc_attribute_taxonomy_id_by_name($tax));
        $a->set_name($tax);
        $a->set_options(array_values($termer));
        $a->set_visible(true);
        $a->set_variation(true);
        $prod = new WC_Product_Variable();
        $prod->set_name((string) ($p['navn'] ?? 'Variabel 1459'));
        $prod->set_status('publish');
        $prod->set_attributes([$a]);
        if (isset($p['forelder_lager'])) { $prod->set_manage_stock(true); $prod->set_stock_quantity((int) $p['forelder_lager']); }
        $id = $prod->save();
        $ut = ['id' => $id, 'slug' => get_post_field('post_name', $id)];
        foreach (['S', 'M'] as $t) {
            $v = new WC_Product_Variation();
            $v->set_parent_id($id);
            $v->set_attributes([$tax => get_term($termer[$t])->slug]);
            $v->set_regular_price('100');
            if (isset($p['lager'][$t])) { $v->set_manage_stock(true); $v->set_stock_quantity((int) $p['lager'][$t]); }
            else $v->set_stock_status('instock');
            $ut[$t] = $v->save();
            if (isset($p['sellable'][$t])) update_post_meta($ut[$t], '_test_sellable', (string) $p['sellable'][$t]);
        }
        WC_Product_Variable::sync($id);
        return $ut;
    });

    /** { varer: [{ id, antall }], kasse (standard true), status } → { id, nokkel } */
    $r('/v1459-ordre', function($req) {
        $p = $req->get_json_params() ?: [];
        $o = wc_create_order();
        foreach ((array) ($p['varer'] ?? []) as $v) $o->add_product(wc_get_product((int) $v['id']), (int) ($v['antall'] ?? 1));
        $o->set_billing_email('lager@example.com');
        $o->set_billing_country('NO');
        $o->calculate_totals();
        if (($p['kasse'] ?? true) !== false) $o->update_meta_data('_nextjs_kasse', '1');
        if (!empty($p['status'])) $o->set_status((string) $p['status']);
        $o->save();
        update_option('stub_kort_ordre', $o->get_id());
        return ['id' => $o->get_id(), 'nokkel' => $o->get_order_key()];
    });

    /** Som en PUT fra kassen: alle linjene byttes. { id, varer } */
    $r('/v1459-ordre-endre', function($req) {
        $p = $req->get_json_params() ?: [];
        $o = wc_get_order((int) $p['id']);
        foreach ($o->get_items() as $iid => $l) $o->remove_item($iid);
        foreach ((array) ($p['varer'] ?? []) as $v) $o->add_product(wc_get_product((int) $v['id']), (int) ($v['antall'] ?? 1));
        $o->calculate_totals();
        $o->save();
        return ['ok' => true];
    });

    /** { id, status } eller { id, papirkurv } eller { id, slett } */
    $r('/v1459-status', function($req) {
        $p = $req->get_json_params() ?: [];
        $o = wc_get_order((int) $p['id']);
        if (!empty($p['papirkurv'])) { $o->delete(false); return ['ok' => true]; }
        if (!empty($p['slett'])) { $o->delete(true); return ['ok' => true]; }
        $o->update_status((string) $p['status']);
        return ['ok' => true, 'status' => wc_get_order($o->get_id())->get_status()];
    });

    /** payment_complete som webhooken: { id } → status, metaen, lageret, notatene. */
    $r('/v1459-betal', function($req) {
        $p = $req->get_json_params() ?: [];
        $o = wc_get_order((int) $p['id']);
        $o->payment_complete((string) ($p['psp'] ?? 'PSP_1459'));
        return ['ok' => true];
    });

    /** Ordren slik den er nå. */
    $r('/v1459-les', function($req) {
        global $wpdb;
        $id = (int) $req->get_param('id');
        $o = wc_get_order($id);
        $rader = $wpdb->get_results($wpdb->prepare("SELECT product_id, stock_quantity, expires FROM {$wpdb->prefix}wc_reserved_stock WHERE order_id = %d ORDER BY product_id", $id), ARRAY_A);
        $naa = (string) $wpdb->get_var('SELECT NOW()');
        foreach ($rader as &$x) { $x['product_id'] = (int) $x['product_id']; $x['stock_quantity'] = (int) $x['stock_quantity']; $x['min'] = round((strtotime($x['expires'] . ' UTC') - strtotime($naa . ' UTC')) / 60, 1); }
        unset($x);
        $notater = array_map(function($n) { return $n->content; }, wc_get_order_notes(['order_id' => $id]));
        return [
            'status'        => $o ? $o->get_status() : null,
            'rader'         => $rader,
            'reservert'     => $o ? $o->get_meta('_amendo_lager_reservert') : null,
            'lager_mangler' => $o ? $o->get_meta('_lager_mangler') : null,
            'trukket'       => $o ? (bool) $o->get_data_store()->get_stock_reduced($id) : null,
            'notater'       => $notater,
        ];
    });

    /** Lagertall for varer: { ider: [...] } → { id: stock } */
    $r('/v1459-lager', function($req) {
        $p = $req->get_json_params() ?: [];
        $ut = [];
        foreach ((array) ($p['ider'] ?? []) as $id) {
            wc_delete_product_transients((int) $id);
            $x = wc_get_product((int) $id);
            $ut[(int) $id] = $x ? $x->get_stock_quantity() : null;
        }
        if (isset($p['sett'])) foreach ((array) $p['sett'] as $id => $antall) wc_update_product_stock((int) $id, (int) $antall, 'set');
        return $ut;
    });

    /** Reservasjonen har løpt ut: radene for ordren får utløp i fortiden. */
    $r('/v1459-utlop', function($req) {
        global $wpdb;
        $id = (int) ($req->get_json_params()['id'] ?? 0);
        $n = $wpdb->query($wpdb->prepare("UPDATE {$wpdb->prefix}wc_reserved_stock SET expires = %s WHERE order_id = %d", '2000-01-01 00:00:00', $id));
        return ['rader' => $n];
    });

    /** Låsene: { sett: { id: sekunder til utløp } } og alle låsene nå. */
    $r('/v1459-las', function($req) {
        global $wpdb;
        $p = $req->get_json_params() ?: [];
        foreach ((array) ($p['sett'] ?? []) as $id => $om) {
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s", 'amendo_lager_las_' . (int) $id));
            $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", 'amendo_lager_las_' . (int) $id, (time() + (int) $om) . ':test'));
        }
        if (!empty($p['fjern'])) $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'amendo\\_lager\\_las\\_%'");
        return ['naa' => microtime(true), 'laser' => $wpdb->get_col("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'amendo\\_lager\\_las\\_%' ORDER BY option_name")];
    });

    /** Når kom kallene inn i låsen? { ider: [ordre] } → { ordre: mikrosekunder } */
    $r('/v1459-inn', function($req) {
        $p = $req->get_json_params() ?: [];
        $ut = [];
        foreach ((array) ($p['ider'] ?? []) as $id) { wp_cache_delete('amendo_test_las_inn_' . (int) $id, 'options'); $ut[(int) $id] = (float) get_option('amendo_test_las_inn_' . (int) $id, 0); }
        return $ut;
    });

    /** Leser en test-option (bare amendo_test_*): { navn } → { verdi } */
    $r('/v1459-opt-les', function($req) {
        $navn = (string) ($req->get_json_params()['navn'] ?? '');
        if (strpos($navn, 'amendo_test_') !== 0) return ['verdi' => null];
        wp_cache_delete($navn, 'options');
        return ['verdi' => get_option($navn, null)];
    });

    /** Sover { ms }: viser at serveren tar imot to kall samtidig. */
    $r('/v1459-sov', function($req) {
        $p = $req->get_json_params() ?: [];
        $start = microtime(true);
        usleep(max(0, (int) ($p['ms'] ?? 0)) * 1000);
        // Start og slutt i PHP: overlapper de, kjørte kallene samtidig.
        if (!empty($p['merke'])) update_option('amendo_test_sov_' . preg_replace('/[^a-z0-9]/', '', (string) $p['merke']), [$start, microtime(true)], false);
        return ['ok' => true];
    });

    /** Fra innsiden: amendo_lager_ledig / tilgjengelig for en vare, og jobben for utløp. */
    $r('/v1459-tall', function($req) {
        $p = $req->get_json_params() ?: [];
        $x = wc_get_product((int) $p['id']);
        $utlopt = 0;
        foreach ((array) _get_cron_array() as $h) if (isset($h['amendo_lager_reservasjon_utlopt'])) $utlopt += count($h['amendo_lager_reservasjon_utlopt']);
        return [
            'wc'           => $x ? ['status' => $x->get_stock_status(), 'antall' => $x->get_stock_quantity(), 'styrer' => $x->managing_stock(), 'paa_lager' => $x->is_in_stock(), 'kjopbar' => $x->is_purchasable(), 'pris' => $x->get_price(), 'db_status' => get_post_meta($x->get_id(), '_stock_status', true), 'db_stock' => get_post_meta($x->get_id(), '_stock', true), 'selgbart' => get_post_meta($x->get_id(), '_test_sellable', true)] : null,
            'tilgjengelig' => $x ? amendo_lager_tilgjengelig($x) : null,
            'ledig'        => $x ? amendo_lager_ledig($x, (int) ($p['unntatt'] ?? 0)) : null,
            'mange'        => amendo_lager_tilgjengelig_mange([(int) $p['id']]),
            'utlopt_jobber' => $utlopt,
            'bygg_planlagt' => (bool) wp_next_scheduled('amendo_lager_storrelser_bygg'),
        ];
    });
});
