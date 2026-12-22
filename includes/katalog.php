<?php
/**
 * Bestselgere og katalogvisning (1.4.48), fanen ⭐ Produktvisning.
 *
 * I /settings, alltid med:
 *
 *     bestselgere: { aktiv, tittel, kilde: "manuell"|"salg"|null,
 *                    produkt_ider: int[], antall: int|null,
 *                    vis_forside, vis_meny }
 *     katalog:     { sortering: "nyeste"|"popularitet"|"navn"|"pris"|"meny"|null,
 *                    grupper_etter_kategori }
 *
 * TOMT = DAGENS OPPFØRSEL. Aldri lagret: aktiv/vis_* false, tittel '', kilde
 * og antall null, produkt_ider [], sortering null, grupper_etter_kategori false.
 *
 * kilde "salg" = WooCommerce sin popularitet (`orderby=popularity`, antall
 * solgt): fronten henter dem selv med `antall`, og `produkt_ider` er da [].
 * kilde "manuell" = `produkt_ider` i rekkefølgen fra admin, bare publiserte
 * produkter som finnes i dag (et slettet eller avpublisert produkt faller ut
 * av svaret, men står i admin).
 *
 * Katalogsorteringen følger WooCommerce: nyeste = date, popularitet =
 * popularity, navn = title, pris = price, meny = menu_order.
 *
 * 1.4.49 — `meny_kategorier`: WooCommerce-kategoriene (term-ID-er, product_cat)
 * menyen skal vise, i rekkefølgen fra admin (velger + dra-og-slipp). Alltid i
 * /settings som en liste; [] = alle kategorier på toppnivå, som i dag. Bare
 * kategorier som finnes i dag er med i svaret (en slettet kategori står i
 * admin, merket). Maks 50.
 *
 * Lagres som tre options (`amendo_bestselgere`, `amendo_katalog`,
 * `amendo_meny_kategorier`, JSON) med markør og flagg — se includes/lagring.php.
 */

if (!defined('ABSPATH')) exit;

const AMENDO_KATALOG_SORTERING = ['nyeste' => 'Nyeste først', 'popularitet' => 'Mest solgt', 'navn' => 'Navn (A–Å)', 'pris' => 'Pris (lavest først)', 'meny' => 'Rekkefølgen i WooCommerce (menyrekkefølge)'];
const AMENDO_BESTSELGERE_MAKS = 24;
const AMENDO_BESTSELGERE_ANTALL = 8;
const AMENDO_MENY_KATEGORIER_MAKS = 50;

add_filter('amendo_lagring_deler', function($deler) { return $deler + ['bestselgere' => 'amendo_bestselgere', 'katalog' => 'amendo_katalog', 'meny_kategorier' => 'amendo_meny_kategorier']; });
add_filter('amendo_lagring_navn', function($navn) { return $navn + ['bestselgere' => 'Bestselgere', 'katalog' => 'Katalog', 'meny_kategorier' => 'Kategorier i menyen']; });

/** Produkt-ID-er: positive heltall, unike, i rekkefølge, maks $maks. */
function amendo_produkt_ider($inn, $maks = AMENDO_BESTSELGERE_MAKS) {
    $ut = [];
    foreach ((array) $inn as $v) {
        if (!is_scalar($v) || !preg_match('/^\d+$/', trim((string) $v))) continue;
        $id = (int) $v;
        if ($id > 0 && !in_array($id, $ut, true)) $ut[] = $id;
        if (count($ut) >= $maks) break;
    }
    return $ut;
}

/** Bare publiserte produkter (ikke varianter) som finnes, i samme rekkefølge. */
function amendo_produkt_ider_publisert(array $ider) {
    return array_values(array_filter($ider, function($id) {
        $p = function_exists('wc_get_product') ? wc_get_product($id) : null;
        return $p && !$p->is_type('variation') && $p->get_status() === 'publish';
    }));
}

function amendo_bestselgere_rens($inn) {
    $inn = is_array($inn) ? $inn : [];
    $kilde = in_array($inn['kilde'] ?? '', ['manuell', 'salg'], true) ? $inn['kilde'] : 'salg';
    $antall = (int) ($inn['antall'] ?? AMENDO_BESTSELGERE_ANTALL);
    return [
        'aktiv'        => !empty($inn['aktiv']),
        'tittel'       => sanitize_text_field((string) (is_scalar($inn['tittel'] ?? null) ? $inn['tittel'] : '')),
        'kilde'        => $kilde,
        'produkt_ider' => amendo_produkt_ider($inn['produkt_ider'] ?? []),
        'antall'       => max(1, min(AMENDO_BESTSELGERE_MAKS, $antall ?: AMENDO_BESTSELGERE_ANTALL)),
        'vis_forside'  => !empty($inn['vis_forside']),
        'vis_meny'     => !empty($inn['vis_meny']),
    ];
}

function amendo_katalog_rens($inn) {
    $inn = is_array($inn) ? $inn : [];
    $s = (string) (is_scalar($inn['sortering'] ?? null) ? $inn['sortering'] : '');
    return [
        'sortering'              => array_key_exists($s, AMENDO_KATALOG_SORTERING) ? $s : null,
        'grupper_etter_kategori' => !empty($inn['grupper_etter_kategori']),
    ];
}

/** Lagret, eller null når den aldri er lagret. */
function amendo_bestselgere_lagret() {
    $raa = get_option('amendo_bestselgere', null);
    if ($raa === null || $raa === false || $raa === '') return null;
    $d = json_decode((string) $raa, true);
    return is_array($d) ? amendo_bestselgere_rens($d) : null;
}

function amendo_katalog_lagret() {
    $d = json_decode((string) get_option('amendo_katalog', ''), true);
    return amendo_katalog_rens(is_array($d) ? $d : []);
}

/** Kategoriene i menyen som lagret (også slettede), i rekkefølge. */
function amendo_meny_kategorier_lagret() {
    $d = json_decode((string) get_option('amendo_meny_kategorier', ''), true);
    return amendo_produkt_ider(is_array($d) ? $d : [], AMENDO_MENY_KATEGORIER_MAKS);
}

/** `meny_kategorier` i /settings: bare product_cat-termer som finnes. */
function amendo_meny_kategorier_rest() {
    return array_values(array_filter(amendo_meny_kategorier_lagret(), function($id) {
        $t = get_term($id, 'product_cat');
        return $t && !is_wp_error($t);
    }));
}

/** `bestselgere` i /settings. */
function amendo_bestselgere_rest() {
    $b = amendo_bestselgere_lagret();
    if (!$b) return ['aktiv' => false, 'tittel' => '', 'kilde' => null, 'produkt_ider' => [], 'antall' => null, 'vis_forside' => false, 'vis_meny' => false];
    $b['produkt_ider'] = $b['kilde'] === 'manuell' ? amendo_produkt_ider_publisert($b['produkt_ider']) : [];
    return $b;
}

add_filter('amendo_settings_svar', function($svar) {
    $svar['bestselgere'] = amendo_bestselgere_rest();
    $svar['katalog'] = amendo_katalog_lagret();
    $svar['meny_kategorier'] = amendo_meny_kategorier_rest(); // 1.4.49
    return $svar;
}, 5);

// ── Lagring ─────────────────────────────────────────────────────────────────

add_action('amendo_lagre_innstillinger', function(array $post) {
    $b = $post['bestselgere'] ?? null;
    if (is_array($b) && !empty($b['finnes']) && amendo_lagring_skal_lagre($post, 'bestselgere')) {
        update_option('amendo_bestselgere', wp_json_encode(amendo_bestselgere_rens($b)));
    }
    $k = $post['katalog'] ?? null;
    if (is_array($k) && !empty($k['finnes']) && amendo_lagring_skal_lagre($post, 'katalog')) {
        update_option('amendo_katalog', wp_json_encode(amendo_katalog_rens($k)));
    }
    $m = $post['meny_kategorier'] ?? null;
    if (is_array($m) && !empty($m['finnes']) && amendo_lagring_skal_lagre($post, 'meny_kategorier')) {
        update_option('amendo_meny_kategorier', wp_json_encode(amendo_produkt_ider($m['ider'] ?? [], AMENDO_MENY_KATEGORIER_MAKS)));
    }
});

// ── Admin ───────────────────────────────────────────────────────────────────

// WooCommerce sitt produktsøk (det samme som i kuponger), også uten
// bedriftspakker-modulen.
add_action('admin_enqueue_scripts', function($hook) {
    if ($hook !== 'toplevel_page_amendo-settings') return;
    wp_enqueue_script('wc-enhanced-select');
    wp_enqueue_style('woocommerce_admin_styles');
}, 20);

/** Flervalg med søk i produkter (ikke varianter). Valgte produkter i rekkefølge. */
function amendo_produktvelger($name, array $ider, $etikett) {
    printf('<select class="wc-product-search amendo-produktvelger" multiple="multiple" name="%s[]" data-action="woocommerce_json_search_products" data-placeholder="Søk etter produkt …" data-sortable="true" aria-label="%s" style="width:100%%">',
        esc_attr($name), esc_attr($etikett));
    foreach ($ider as $id) {
        $p = function_exists('wc_get_product') ? wc_get_product($id) : null;
        $navn = $p ? wp_strip_all_tags($p->get_formatted_name()) . ($p->get_status() !== 'publish' ? ' (ikke publisert)' : '') : 'Slettet produkt (#' . (int) $id . ')';
        printf('<option value="%d" selected="selected">%s</option>', (int) $id, esc_html($navn));
    }
    echo '</select>';
}

add_action('amendo_admin_faner', function() {
    echo '<button type="button" class="amendo-tab" data-tab="produktvisning">⭐ Produktvisning</button>';
}, 5);

/** Én rad i «Kategorier i menyen». `$id` er et tall, eller «__id__» i malen. */
function amendo_meny_kategori_rad($id, $navn) {
    ?>
    <li class="meny-rad meny-kategori-rad" data-kategori="<?php echo esc_attr($id); ?>">
        <span class="meny-drag" title="Dra for å flytte">⠿</span>
        <span class="meny-kategori-navn"><?php echo esc_html($navn); ?></span>
        <input type="hidden" name="meny_kategorier[ider][]" value="<?php echo esc_attr($id); ?>">
        <button type="button" class="amendo-btn-secondary meny-kategori-opp" aria-label="Flytt opp">↑</button>
        <button type="button" class="amendo-btn-secondary meny-kategori-ned" aria-label="Flytt ned">↓</button>
        <button type="button" class="amendo-btn-danger meny-kategori-fjern">Fjern</button>
    </li>
    <?php
}

add_action('amendo_admin_paneler', function() {
    $b = amendo_bestselgere_lagret() ?? amendo_bestselgere_rens(['kilde' => 'salg']);
    $k = amendo_katalog_lagret();
    ?>
    <div class="amendo-panel" id="tab-produktvisning">
        <div class="amendo-card" id="bestselgere" data-amendo-del="bestselgere">
            <?php amendo_lagring_felt('bestselgere'); ?>
            <input type="hidden" name="bestselgere[finnes]" value="1">
            <h2>Bestselgere</h2>
            <p class="amendo-desc">En rad med utvalgte produkter. Av = nettsiden viser det den viser i dag. Endringer vises på nettsiden innen 5 minutter.</p>
            <p><label><input type="checkbox" name="bestselgere[aktiv]" value="1" <?php checked($b['aktiv']); ?>> Vis bestselgere</label></p>
            <div class="amendo-field"><label for="bestselgere-tittel">Overskrift</label><input type="text" id="bestselgere-tittel" name="bestselgere[tittel]" value="<?php echo esc_attr($b['tittel']); ?>" placeholder="Bestselgere"></div>
            <div class="amendo-grid-2">
                <div class="amendo-field"><label for="bestselgere-kilde">Produkter</label>
                    <select id="bestselgere-kilde" name="bestselgere[kilde]" class="bestselgere-kilde">
                        <option value="salg" <?php selected($b['kilde'], 'salg'); ?>>Mest solgt (WooCommerce)</option>
                        <option value="manuell" <?php selected($b['kilde'], 'manuell'); ?>>Velg selv</option>
                    </select></div>
                <div class="amendo-field"><label for="bestselgere-antall">Antall</label><input type="number" id="bestselgere-antall" name="bestselgere[antall]" value="<?php echo (int) $b['antall']; ?>" min="1" max="<?php echo AMENDO_BESTSELGERE_MAKS; ?>" style="width:90px"></div>
            </div>
            <div class="amendo-field bestselgere-bare-manuell" <?php echo $b['kilde'] === 'manuell' ? '' : 'hidden'; ?>><label>Produktene, i rekkefølge</label><?php amendo_produktvelger('bestselgere[produkt_ider]', $b['produkt_ider'], 'Bestselgere'); ?></div>
            <p><label><input type="checkbox" name="bestselgere[vis_forside]" value="1" <?php checked($b['vis_forside']); ?>> På forsiden</label><br>
               <label><input type="checkbox" name="bestselgere[vis_meny]" value="1" <?php checked($b['vis_meny']); ?>> I menyen</label></p>
        </div>

        <div class="amendo-card" id="katalog" data-amendo-del="katalog">
            <?php amendo_lagring_felt('katalog'); ?>
            <input type="hidden" name="katalog[finnes]" value="1">
            <h2>Produktkatalogen</h2>
            <p class="amendo-desc">Hvordan produktene sorteres på produktsiden. Tomt = som i dag. Endringer vises på nettsiden innen 5 minutter.</p>
            <div class="amendo-field"><label for="katalog-sortering">Sortering</label>
                <select id="katalog-sortering" name="katalog[sortering]">
                    <option value="" <?php selected($k['sortering'], null); ?>>— Som i dag —</option>
                    <?php foreach (AMENDO_KATALOG_SORTERING as $v => $navn): ?>
                        <option value="<?php echo esc_attr($v); ?>" <?php selected($k['sortering'], $v); ?>><?php echo esc_html($navn); ?></option>
                    <?php endforeach; ?>
                </select></div>
            <p><label><input type="checkbox" name="katalog[grupper_etter_kategori]" value="1" <?php checked($k['grupper_etter_kategori']); ?>> Grupper produktene etter kategori</label></p>
        </div>

        <?php // 1.4.49
        $mk = amendo_meny_kategorier_lagret();
        $alle = function_exists('amendo_kategorier_til_velger') ? amendo_kategorier_til_velger() : [];
        ?>
        <div class="amendo-card" id="meny-kategorier" data-amendo-del="meny_kategorier">
            <?php amendo_lagring_felt('meny_kategorier'); ?>
            <input type="hidden" name="meny_kategorier[finnes]" value="1">
            <h2>Kategorier i menyen</h2>
            <p class="amendo-desc">Kategoriene menyen viser, i denne rekkefølgen. Dra eller bruk pilene for å flytte. Tom liste = alle kategorier på toppnivå, som i dag. Endringer vises på nettsiden innen 5 minutter.</p>
            <ul class="meny-kategorier-liste">
                <?php foreach ($mk as $id) amendo_meny_kategori_rad($id, isset($alle[$id]) ? $alle[$id]['navn'] : 'Slettet kategori (#' . (int) $id . ')'); ?>
            </ul>
            <p class="field-help meny-kategorier-tom" <?php echo $mk ? 'hidden' : ''; ?>>Ingen valgt: menyen viser alle kategorier på toppnivå.</p>
            <div class="amendo-field meny-kategori-legg-til-rad">
                <label for="meny-kategori-velg">Legg til kategori</label>
                <?php amendo_kategori_velger('', 0, '— Velg kategori —', 'id="meny-kategori-velg"'); ?>
                <button type="button" class="amendo-btn-secondary" id="meny-kategori-legg-til">+ Legg til</button>
            </div>
            <template id="meny-kategori-mal"><?php amendo_meny_kategori_rad('__id__', ''); ?></template>
        </div>
        <?php if (function_exists('amendo_lager_storrelser_kort')) amendo_lager_storrelser_kort(); // 1.4.58 ?>
    </div>
    <?php
}, 5);
