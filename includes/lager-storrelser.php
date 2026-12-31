<?php
/**
 * Størrelser på lager (1.4.58, bestilt av retail-malen, godkjent av Bendik
 * 22.12.2026): `GET /amendo-settings/v1/lager/storrelser`, åpen GET som
 * /settings — svaret har ingen kundedata, og det samme står i Store API.
 *
 *   {
 *     versjon:  "a3f9c2e1b0d4"  — endres bare når innholdet endres (= ETag)
 *     generert: ISO 8601 i butikkens tidssone
 *     attributter: [{ slug, navn, produkter }]  — størrelsesattributtene som
 *               fantes, med antall produkter
 *     produkter: { "<produkt-ID>": ["S", "M", …] }  — alle PUBLISERTE
 *               VARIABLE produkter med et størrelsesattributt; størrelsene
 *               der minst én variant er publisert, har pris og er instock
 *               eller onbackorder (restordre teller, som malen ellers).
 *               [] = ingen på lager. Verdiene er VISNINGSNAVNET (termens
 *               navn / teksten i det lokale attributtet), HTML-dekodet og
 *               trimmet, i produktets rekkefølge.
 *     flere_storrelser: { "<produkt-ID>": ["Størrelse", "Str STUDIO/GOZZIP"] }
 *               — produkter med FLERE størrelsesattributter (Bendik: si fra,
 *               ikke velg stille). `produkter` har verdiene fra ALLE,
 *               slått sammen i attributtenes rekkefølge (som indeksen i
 *               retail-malen); de står også på Oversikt og i Produktvisning.
 *   }
 *
 * HVA ER STØRRELSE — nøyaktig det samme mønsteret som retail-malen
 * (src/lib/katalog.ts), Bendik 22.12.2026: navn eller slug som BEGYNNER med
 * str, størrelse, storrelse (stoerrelse) eller size (flertall med), fulgt av
 * slutt, mellomrom eller bindestrek — «Str STUDIO/GOZZIP» og «Størrelser 1»
 * er størrelse, «Stropp» er det ikke. Testet mot slug (URL-dekodet) og navn,
 * HTML-dekodet, trimmet, små bokstaver, alle slags mellomrom = mellomrom.
 * Globale (pa_*) og lokale attributter likt. Et størrelsesattributt som ikke
 * brukes til varianter, gjelder for alle variantene (alle verdiene).
 *
 * ⚠ MELLOMLAGRET, aldri regnet ut i kallet: svaret ligger ferdig i optionen
 * `amendo_lager_storrelser` (ikke autoload). Når lagerstatus, pris, en
 * variant, et produkt eller et størrelsesattributt endres, planlegges ÉN
 * jobb (`amendo_lager_storrelser_bygg`) 1 minutt fram — endringer innen da
 * blir samme bygg, så en Tellix-synk av tusen varianter gir ett bygg. Mens
 * jobben venter, får kallene forrige svar. Bare når ingenting er bygget,
 * bygger kallet selv (med lås; en annen som bygger = 503 med Retry-After).
 * Er svaret over en time gammelt, planlegges et nytt bygg (fanger skriving
 * rett i databasen som ingen krok ser). Bygget er noen få SQL-spørringer;
 * lagertallet (1.4.59) leses gjennom produktobjektene, med postene lastet først.
 *
 * `If-None-Match` med versjonen = 304 uten innhold.
 *
 * 1.4.59 (Bendik): en variant teller også bare når LEDIG > 0 — tilgjengelig
 * (amendo_lager_tilgjengelig_mange: `_stock` med lagerstyring uten restordre,
 * ellers ubegrenset; et eget lagerfelt via filteret) minus reservasjonene på
 * ubetalte ordrer, samme tall som /reserver (includes/lager-reservasjon.php).
 * Varianter uten lagerstyring på en forelder som styrer lageret, telles på
 * forelderen. En ny, avbrutt eller utløpt reservasjon gir et nytt bygg.
 */

if (!defined('ABSPATH')) exit;

const AMENDO_LAGER_STORRELSER_OPTION = 'amendo_lager_storrelser';
const AMENDO_LAGER_STORRELSER_LAS = 'amendo_lager_storrelser_las';
const AMENDO_LAGER_STORRELSER_JOBB = 'amendo_lager_storrelser_bygg';
const AMENDO_LAGER_STORRELSER_VENT = 60;
const AMENDO_LAGER_STORRELSER_MAKS_ALDER = HOUR_IN_SECONDS;
/** Det felles mønsteret (retail-malen bruker nøyaktig det samme). */
const AMENDO_STORRELSE_MONSTER = '/^(pa_)?(str|st(ø|o|oe)rrelser?|sizes?)($|[\s-])/u';

// ── Hva er størrelse ────────────────────────────────────────────────────────

/** Tekst som mønsteret testes mot: dekodet, trimmet, små bokstaver. */
function amendo_storrelse_normaliser($v, $url = false) {
    $v = is_scalar($v) ? (string) $v : '';
    if ($url) $v = rawurldecode($v);
    $v = html_entity_decode($v, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $v = preg_replace('/[\p{Z}\s]+/u', ' ', $v);
    return mb_strtolower(trim((string) $v), 'UTF-8');
}

/** Er attributtet (slug og/eller navn) en størrelse? */
function amendo_er_storrelse($slug, $navn = '') {
    foreach ([amendo_storrelse_normaliser($slug, true), amendo_storrelse_normaliser($navn)] as $t) {
        if ($t !== '' && preg_match(AMENDO_STORRELSE_MONSTER, $t)) return true;
    }
    return false;
}

/** Visningsnavnet slik malen leser det. */
function amendo_storrelse_verdi($v) {
    return trim(html_entity_decode((string) $v, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}

// ── Bygget ──────────────────────────────────────────────────────────────────

/** IN-liste med heltall (alltid minst ett element). */
function amendo_lager_in(array $ider) {
    $ider = array_map('intval', $ider);
    return $ider ? implode(',', $ider) : '0';
}

/** Regner ut hele svaret. Bare fra jobben eller første kall. */
function amendo_lager_storrelser_regn() {
    global $wpdb;

    // 1. Publiserte variable produkter og attributtene deres.
    $rader = $wpdb->get_results(
        "SELECT p.ID, pm.meta_value FROM {$wpdb->posts} p
         INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID
         INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_type'
         INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id AND t.slug = 'variable'
         LEFT JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_product_attributes'
         WHERE p.post_type = 'product' AND p.post_status = 'publish'
         ORDER BY p.ID ASC"
    );

    $produkter = [];     // id => [ { nokkel, slug, navn, global, variasjon, verdier } ] (bare størrelse)
    $taksonomier = [];
    foreach ((array) $rader as $r) {
        $attr = maybe_unserialize($r->meta_value);
        if (!is_array($attr)) continue;
        uasort($attr, function($a, $b) { return (int) ($a['position'] ?? 0) <=> (int) ($b['position'] ?? 0); });
        $treff = [];
        foreach ($attr as $nokkel => $a) {
            if (!is_array($a)) continue;
            $global = !empty($a['is_taxonomy']);
            $slug = $global ? (string) ($a['name'] ?? $nokkel) : (string) $nokkel;
            $navn = $global ? (function_exists('wc_attribute_label') ? wc_attribute_label($slug) : $slug) : (string) ($a['name'] ?? $nokkel);
            if (!amendo_er_storrelse($slug, $navn)) continue;
            $treff[] = [
                'nokkel'    => (string) $nokkel,
                'slug'      => $slug,
                'navn'      => amendo_storrelse_verdi($navn),
                'global'    => $global,
                'variasjon' => !empty($a['is_variation']),
                'verdier'   => $global ? [] : array_values(array_filter(array_map('amendo_storrelse_verdi', explode('|', (string) ($a['value'] ?? ''))), 'strlen')),
            ];
            if ($global) $taksonomier[$slug] = true;
        }
        if ($treff) $produkter[(int) $r->ID] = $treff;
    }

    // 2. Termene til de globale størrelsene: rekkefølgen fra WooCommerce
    //    (attributtets sortering) og produktenes termer i ett oppslag.
    $termer = []; // taksonomi => [ term_taxonomy_id => [ slug, navn, plass ] ]
    foreach (array_keys($taksonomier) as $tax) {
        if (!taxonomy_exists($tax)) { $termer[$tax] = []; continue; }
        $liste = get_terms(['taxonomy' => $tax, 'hide_empty' => false]);
        $termer[$tax] = [];
        if (is_wp_error($liste)) continue;
        foreach (array_values($liste) as $i => $t) {
            $termer[$tax][(int) $t->term_taxonomy_id] = ['slug' => (string) $t->slug, 'navn' => amendo_storrelse_verdi($t->name), 'plass' => $i];
        }
    }
    $produkt_termer = [];
    $alle_tt = [];
    foreach ($termer as $tt) $alle_tt = array_merge($alle_tt, array_keys($tt));
    if ($alle_tt && $produkter) {
        foreach (array_chunk(array_keys($produkter), 1000) as $bit) {
            $rel = $wpdb->get_results("SELECT object_id, term_taxonomy_id FROM {$wpdb->term_relationships}
                WHERE object_id IN (" . amendo_lager_in($bit) . ") AND term_taxonomy_id IN (" . amendo_lager_in($alle_tt) . ")");
            foreach ((array) $rel as $x) $produkt_termer[(int) $x->object_id][] = (int) $x->term_taxonomy_id;
        }
    }
    foreach ($produkter as $id => &$treff) {
        foreach ($treff as &$a) {
            if (!$a['global']) continue;
            $mine = [];
            foreach ($produkt_termer[$id] ?? [] as $tt) {
                if (isset($termer[$a['slug']][$tt])) $mine[] = $termer[$a['slug']][$tt];
            }
            usort($mine, function($x, $y) { return $x['plass'] <=> $y['plass']; });
            $a['verdier'] = $mine; // [ { slug, navn, plass } ]
        }
        unset($a);
    }
    unset($treff);

    // 3. Variantene som kan kjøpes: publisert, pris, instock/onbackorder, og
    //    (1.4.59) ledig > 0 eller ubegrenset — tilgjengelig minus reservasjoner,
    //    samme tall som /reserver (includes/lager-reservasjon.php).
    $varianter = []; // forelder => [ [ meta_key => verdi ] ]
    $kandidater = []; // [ forelder, styrt_id, meta ]
    foreach (array_chunk(array_keys($produkter), 1000) as $bit) {
        $v = $wpdb->get_results(
            "SELECT p.ID, p.post_parent, pm.meta_key, pm.meta_value FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID
             WHERE p.post_type = 'product_variation' AND p.post_status = 'publish'
               AND p.post_parent IN (" . amendo_lager_in($bit) . ")
               AND (pm.meta_key IN ('_stock_status', '_price', '_manage_stock') OR pm.meta_key LIKE 'attribute\\_%')"
        );
        $foreldre_styrer = [];
        foreach ((array) $wpdb->get_col("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_manage_stock' AND meta_value = 'yes' AND post_id IN (" . amendo_lager_in($bit) . ")") as $fid) {
            $foreldre_styrer[(int) $fid] = true;
        }
        $per = [];
        foreach ((array) $v as $x) {
            $per[(int) $x->ID]['forelder'] = (int) $x->post_parent;
            $per[(int) $x->ID]['meta'][(string) $x->meta_key] = (string) $x->meta_value;
        }
        foreach ($per as $vid => $x) {
            $m = $x['meta'] ?? [];
            if (!in_array($m['_stock_status'] ?? '', ['instock', 'onbackorder'], true)) continue;
            if (trim($m['_price'] ?? '') === '') continue;
            // Som get_stock_managed_by_id(): varianten selv, ellers forelderen når den styrer lageret.
            $styrt = (($m['_manage_stock'] ?? 'no') !== 'yes' && isset($foreldre_styrer[$x['forelder']])) ? $x['forelder'] : (int) $vid;
            $kandidater[] = [$x['forelder'], $styrt, $m];
        }
    }
    $styrte = array_values(array_unique(array_column($kandidater, 1)));
    $tilgj = function_exists('amendo_lager_tilgjengelig_mange') ? amendo_lager_tilgjengelig_mange($styrte) : [];
    $reservert = ($tilgj && function_exists('amendo_lager_reservert')) ? amendo_lager_reservert(array_keys(array_filter($tilgj, function($t) { return $t !== null; }))) : [];
    foreach ($kandidater as [$forelder, $styrt, $m]) {
        $t = $tilgj[$styrt] ?? null;
        if ($t !== null && $t - (int) ($reservert[$styrt] ?? 0) <= 0) continue;
        $varianter[$forelder][] = $m;
    }

    // 4. Svaret.
    $ut = [];
    $flere = [];
    $attributter = [];
    foreach ($produkter as $id => $treff) {
        if (count($treff) > 1) $flere[(string) $id] = array_map(function($a) { return $a['navn']; }, $treff);
        // Flere størrelsesattributter: verdiene SLÅS SAMMEN i attributtenes
        // rekkefølge, som indeksen i retail-malen (22.12.2026) — produktet
        // står i tillegg i flere_storrelser, så ingenting velges stille.
        $samlet = [];
        foreach ($treff as $a) {
            $nokkel_a = $a['slug'] . "\0" . $a['navn'];
            if (!isset($attributter[$nokkel_a])) $attributter[$nokkel_a] = ['slug' => rawurldecode($a['slug']), 'navn' => $a['navn'], 'produkter' => 0];
            $attributter[$nokkel_a]['produkter']++;

            $alle = $a['global'] ? array_column($a['verdier'], 'navn') : $a['verdier'];
            $paa = [];
            foreach ($varianter[$id] ?? [] as $m) {
                $verdi = $a['variasjon'] ? (string) ($m['attribute_' . $a['nokkel']] ?? '') : '';
                if ($verdi === '') { foreach ($alle as $n) $paa[$n] = true; continue; } // «Alle»
                if ($a['global']) {
                    foreach ($a['verdier'] as $t) if ($t['slug'] === $verdi) $paa[$t['navn']] = true;
                } else {
                    $v = amendo_storrelse_verdi($verdi);
                    foreach ($alle as $n) {
                        if ($n === $v || mb_strtolower($n, 'UTF-8') === mb_strtolower($v, 'UTF-8') || sanitize_title($n) === sanitize_title($v)) $paa[$n] = true;
                    }
                }
            }
            foreach ($alle as $n) if (isset($paa[$n])) $samlet[] = $n;
        }
        $ut[(string) $id] = array_values(array_unique($samlet));
    }

    $innhold = ['attributter' => array_values($attributter), 'produkter' => (object) $ut, 'flere_storrelser' => (object) $flere];
    $versjon = substr(md5((string) wp_json_encode($innhold)), 0, 12);
    return ['versjon' => $versjon, 'generert' => wp_date('c')] + $innhold;
}

/** Bygger og lagrer svaret, med lås. false når en annen bygger. */
function amendo_lager_storrelser_bygg() {
    if (!add_option(AMENDO_LAGER_STORRELSER_LAS, time(), '', 'no')) {
        $tid = (int) get_option(AMENDO_LAGER_STORRELSER_LAS, 0);
        if ($tid > time() - 5 * MINUTE_IN_SECONDS) return false;
        update_option(AMENDO_LAGER_STORRELSER_LAS, time(), false); // gammel lås fra et bygg som døde
    }
    try {
        $svar = amendo_lager_storrelser_regn();
        update_option(AMENDO_LAGER_STORRELSER_OPTION, [
            'versjon' => $svar['versjon'],
            'tid'     => time(),
            'antall'  => count((array) $svar['produkter']),
            'json'    => wp_json_encode($svar),
        ], false);
        if (function_exists('amendo_oversikt_tom_cache')) amendo_oversikt_tom_cache();
        else delete_transient('amendo_oversikt_v1');
        return $svar;
    } finally {
        delete_option(AMENDO_LAGER_STORRELSER_LAS);
    }
}
add_action(AMENDO_LAGER_STORRELSER_JOBB, 'amendo_lager_storrelser_bygg');

/** Det lagrede: { versjon, tid, antall, json } eller null. */
function amendo_lager_storrelser_lagret() {
    $c = get_option(AMENDO_LAGER_STORRELSER_OPTION, null);
    return (is_array($c) && !empty($c['json']) && is_string($c['json'])) ? $c : null;
}

// ── Utdatert: én jobb om 1 minutt ───────────────────────────────────────────

/**
 * 1.4.60 (Bendik): har siste bygg funnet NULL produkter med et
 * størrelsesattributt, gir lager, pris, lagerstatus, reservasjoner og vanlige
 * produktlagringer ikke noe nytt bygg — en butikk uten størrelser (en som bare
 * selger kort) fikk ellers et bygg hvert minutt mens Tellix-synken skrev.
 * Bare endringer som kan GI en størrelse bygger da: attributtene
 * (`_product_attributes`, `attribute_*`, globale attributter og pa_-termer),
 * produkttypen og publisering (amendo_lager_storrelser_struktur()).
 * Uten lagret svar (aldri bygget) bygges det som før, og første bygg avgjør.
 */
function amendo_lager_storrelser_uten() {
    $c = amendo_lager_storrelser_lagret();
    return $c !== null && (int) ($c['antall'] ?? -1) === 0;
}

/** Noe som kan endre lista: én jobb om 1 minutt (ikke når butikken ikke har størrelser). */
function amendo_lager_storrelser_utdatert() {
    if (amendo_lager_storrelser_uten()) return;
    amendo_lager_storrelser_planlegg();
}

/** Noe som kan gi en størrelse: alltid en jobb. */
function amendo_lager_storrelser_struktur() {
    amendo_lager_storrelser_planlegg();
}

function amendo_lager_storrelser_planlegg() {
    static $gjort = false;
    if ($gjort) return;
    $gjort = true;
    if (!wp_next_scheduled(AMENDO_LAGER_STORRELSER_JOBB)) {
        wp_schedule_single_event(time() + AMENDO_LAGER_STORRELSER_VENT, AMENDO_LAGER_STORRELSER_JOBB);
    }
}

foreach ([
    'woocommerce_product_set_stock_status', 'woocommerce_variation_set_stock_status',
    'woocommerce_new_product', 'woocommerce_update_product', 'woocommerce_delete_product', 'woocommerce_trash_product',
    'woocommerce_new_product_variation', 'woocommerce_update_product_variation', 'woocommerce_delete_product_variation', 'woocommerce_trash_product_variation',
] as $amendo_lager_krok) {
    add_action($amendo_lager_krok, 'amendo_lager_storrelser_utdatert');
}
foreach (['woocommerce_attribute_added', 'woocommerce_attribute_updated', 'woocommerce_attribute_deleted'] as $amendo_lager_krok) {
    add_action($amendo_lager_krok, 'amendo_lager_storrelser_struktur');
}
unset($amendo_lager_krok);

add_action('transition_post_status', function($ny, $gammel, $post) {
    if ($ny === $gammel || !in_array($post->post_type ?? '', ['product', 'product_variation'], true)) return;
    // Publisert (også fra papirkurven): kan gi en størrelse. Ellers som før.
    if ($ny === 'publish') amendo_lager_storrelser_struktur();
    else amendo_lager_storrelser_utdatert();
}, 10, 3);
add_action('deleted_post', function($id, $post = null) {
    if ($post && in_array($post->post_type ?? '', ['product', 'product_variation'], true)) amendo_lager_storrelser_utdatert();
}, 10, 2);

/** Meta skrevet rett (synk-tillegg bruker ofte update_post_meta). */
function amendo_lager_storrelser_meta($meta_id, $post_id, $meta_key) {
    $k = (string) $meta_key;
    // 1.4.59: lagertallet teller (tilgjengelig minus reservasjoner). Et eget
    // lagerfelt i en butikk legges til med filteret amendo_lager_storrelser_meta_nokler.
    static $nokler = null;
    if ($nokler === null) $nokler = (array) apply_filters('amendo_lager_storrelser_meta_nokler', ['_stock_status', '_price', '_product_attributes', '_stock', '_manage_stock', '_backorders']);
    if ($k === '_product_attributes' || strpos($k, 'attribute_') === 0) amendo_lager_storrelser_struktur();
    elseif (in_array($k, $nokler, true)) amendo_lager_storrelser_utdatert();
}
foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $amendo_lager_krok) {
    add_action($amendo_lager_krok, 'amendo_lager_storrelser_meta', 10, 3);
}
unset($amendo_lager_krok);

add_action('set_object_terms', function($id, $terms, $tt_ids, $taxonomy, $append = false, $gamle = []) {
    if ($taxonomy !== 'product_type' && strpos((string) $taxonomy, 'pa_') !== 0) return;
    // WooCommerce kan sette de samme termene på nytt ved hver lagring: bare en
    // faktisk endring kan gi en størrelse (1.4.60).
    $ny = array_map('intval', (array) $tt_ids); sort($ny);
    $for = array_map('intval', (array) $gamle); sort($for);
    if ($ny !== $for) amendo_lager_storrelser_struktur();
    else amendo_lager_storrelser_utdatert();
}, 10, 6);
foreach (['created_term', 'edited_term', 'delete_term'] as $amendo_lager_krok) {
    add_action($amendo_lager_krok, function($term_id, $tt_id = 0, $taxonomy = '') {
        if (strpos((string) $taxonomy, 'pa_') === 0) amendo_lager_storrelser_struktur();
    }, 10, 3);
}
unset($amendo_lager_krok);

// ── REST ────────────────────────────────────────────────────────────────────

add_action('rest_api_init', function() {
    register_rest_route('amendo-settings/v1', '/lager/storrelser', [
        'methods'             => 'GET',
        'callback'            => 'amendo_lager_storrelser_rest',
        'permission_callback' => '__return_true',
    ]);
});

function amendo_lager_storrelser_rest(WP_REST_Request $req) {
    $c = amendo_lager_storrelser_lagret();
    if (!$c) {
        if (!amendo_lager_storrelser_bygg()) {
            $r = new WP_REST_Response(['code' => 'amendo_lager_bygges', 'message' => 'Størrelsene bygges. Prøv igjen om litt.', 'data' => ['status' => 503]], 503);
            $r->header('Retry-After', '10');
            return $r;
        }
        $c = amendo_lager_storrelser_lagret();
        if (!$c) return new WP_Error('amendo_lager_feil', 'Kunne ikke bygge størrelsene.', ['status' => 500]);
    } elseif ((int) ($c['tid'] ?? 0) < time() - AMENDO_LAGER_STORRELSER_MAKS_ALDER) {
        amendo_lager_storrelser_utdatert();
    }

    $etag = '"' . $c['versjon'] . '"';
    $har = array_map('trim', explode(',', (string) $req->get_header('If-None-Match')));
    if (in_array($etag, $har, true) || in_array('W/' . $etag, $har, true)) {
        $r = new WP_REST_Response(null, 304);
        $r->header('ETag', $etag);
        return $r;
    }
    $r = new WP_REST_Response(json_decode($c['json']), 200);
    $r->header('ETag', $etag);
    return $r;
}

// ── Admin: status i Produktvisning og Oversikt ──────────────────────────────

/** [ [ id, navn, attributter[] ] ] for produktene med flere størrelser. */
function amendo_lager_storrelser_flere() {
    $c = amendo_lager_storrelser_lagret();
    if (!$c) return [];
    $d = json_decode($c['json'], true);
    $ut = [];
    foreach ((array) ($d['flere_storrelser'] ?? []) as $id => $navn) {
        $ut[] = ['id' => (int) $id, 'navn' => (string) get_the_title((int) $id), 'attributter' => (array) $navn];
    }
    return $ut;
}

/** Kortet i Produktvisning (kalles fra includes/katalog.php). */
function amendo_lager_storrelser_kort() {
    $c = amendo_lager_storrelser_lagret();
    $d = $c ? json_decode($c['json'], true) : null;
    $flere = amendo_lager_storrelser_flere();
    ?>
    <div class="amendo-card" id="lager-storrelser">
        <h2>Størrelser på lager</h2>
        <p class="amendo-desc">Nettsiden henter hvilke størrelser som er på lager fra <code>/lager/storrelser</code>. Lista bygges på nytt 1 minutt etter at lageret endres. Størrelse = attributter med navn som begynner med «Str», «Størrelse» eller «Size».</p>
        <?php if (!$d): ?>
            <p class="field-help">Ikke bygget ennå. Den bygges første gang nettsiden spør.</p>
        <?php else: ?>
            <p class="field-help">Sist bygget <?php echo esc_html(wp_date('j.n.Y H:i', (int) $c['tid'])); ?> · <?php echo (int) $c['antall']; ?> produkter med størrelse
            <?php if (!empty($d['attributter'])): ?> · <?php echo esc_html(implode(', ', array_map(function($a) { return $a['navn'] . ' (' . (int) $a['produkter'] . ')'; }, $d['attributter']))); ?><?php endif; ?></p>
            <?php if ($flere): ?>
            <div class="amendo-lager-flere">
                <p><strong>⚠ <?php echo count($flere); ?> produkter har flere størrelsesattributter.</strong> Nettsiden slår sammen størrelsene fra alle. Fjern det som ikke skal brukes:</p>
                <ul>
                    <?php foreach (array_slice($flere, 0, 50) as $p): ?>
                    <li><a href="<?php echo esc_url(get_edit_post_link($p['id'], 'raw') ?: ''); ?>"><?php echo esc_html($p['navn'] !== '' ? $p['navn'] : '#' . $p['id']); ?></a> — <?php echo esc_html(implode(', ', $p['attributter'])); ?></li>
                    <?php endforeach; ?>
                    <?php if (count($flere) > 50): ?><li>… og <?php echo count($flere) - 50; ?> til</li><?php endif; ?>
                </ul>
            </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
    <?php
}

add_filter('amendo_oversikt_sjekker', function($liste) {
    $liste['flere_storrelser'] = [
        'del'     => 'C',
        'tittel'  => 'Produkter med flere størrelsesattributter',
        'sjekk'   => 'amendo_lager_storrelser_oversikt_sjekk',
        'lenke'   => admin_url('admin.php?page=amendo-settings&tab=produktvisning'),
        'manuell' => false,
    ];
    return $liste;
});

function amendo_lager_storrelser_oversikt_sjekk() {
    if (!amendo_lager_storrelser_lagret()) return ['status' => 'skjult', 'tekst' => 'Ikke bygget'];
    $flere = amendo_lager_storrelser_flere();
    if (!$flere) return ['status' => 'ok', 'antall' => 0, 'tekst' => 'Ingen'];
    $linjer = [];
    foreach (array_slice($flere, 0, 20) as $p) $linjer[] = ['antall' => 1, 'tekst' => ($p['navn'] !== '' ? $p['navn'] : '#' . $p['id']) . ': ' . implode(', ', $p['attributter'])];
    return ['status' => 'mangler', 'antall' => count($flere), 'tekst' => 'Nettsiden slår sammen størrelsene fra alle størrelsesattributtene. Fjern det som ikke skal brukes.', 'linjer' => $linjer];
}
