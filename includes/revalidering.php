<?php
/**
 * Oppdater LiteSpeed og frontenden når Amendo-innstillingene lagres.
 *
 * 1. LiteSpeed: do_action('litespeed_purge', 'REST') tømmer alle REST-svar
 *    (LiteSpeed merker dem med taggen REST), ikke hele nettstedets hurtigbuffer.
 * 2. Frontenden: POST {frontend}/api/revalidate med X-Revalidate-Secret,
 *    ikke-blokkerende, så lagringen aldri blir treg.
 *
 * ⚠ LiteSpeed-tømmingen sendes som en header på SVARET på lagringen, og
 *   skjer altså først når omdirigeringen er sendt. Kallet til frontenden går
 *   før det, så frontenden kan rekke å hente de gamle REST-svarene. Derfor
 *   sendes revalideringen én gang til via WP-Cron ~30 sekunder senere, når
 *   tømmingen garantert er gjort. Flere lagringer rett etter hverandre gir
 *   bare én slik oppfølging; den sender alle taggene som har ventet
 *   (option amendo_revalider_ventende).
 *
 * Utløses av lagring i Amendo-admin (alle tagger) og av WP-sider og -innlegg
 * som publiseres, oppdateres, avpubliseres eller slettes (bare «side»).
 *
 * Innlegg (1.4.35): frontenden viser dem på egen adresse og i «Siste
 * innlegg»-blokker på sidene, og henter begge med taggen «side». Derfor samme
 * tagg og ikke en egen — en ny tagg ville frontendene ikke kjent.
 */

if (!defined('ABSPATH')) exit;

const AMENDO_REVALIDER_ETTER = 30;
const AMENDO_REVALIDER_ALLE  = ['innstillinger', 'forside', 'side'];

add_action('amendo_revalider_frontend', 'amendo_revalider_oppfolging');

/**
 * Kalles etter lagring i Amendo-admin. Returnerer true når frontenden er satt
 * opp og varslet, så admin kan vise «Nettsiden oppdateres i løpet av et minutt».
 */
function amendo_revalider_etter_lagring() {
    return amendo_revalider(AMENDO_REVALIDER_ALLE);
}

/** Tøm LiteSpeed REST, varsle frontenden nå, og planlegg én oppfølging. */
function amendo_revalider(array $tags) {
    if (defined('LSCWP_V')) {
        do_action('litespeed_purge', 'REST');
    }

    if (!amendo_revalider_frontend($tags)) return false;

    $ventende = get_option('amendo_revalider_ventende', []);
    $ventende = array_values(array_unique(array_merge(is_array($ventende) ? $ventende : [], $tags)));
    update_option('amendo_revalider_ventende', $ventende, false);
    if (!wp_next_scheduled('amendo_revalider_frontend')) {
        wp_schedule_single_event(time() + AMENDO_REVALIDER_ETTER, 'amendo_revalider_frontend');
    }
    return true;
}

/**
 * Oppfølgingen fra WP-Cron: alle taggene som har ventet siden sist.
 *
 * 1.4.59.1: de faste taggene (innstillinger, forside, side) går i ETT kall for
 * seg, og alle andre (produkt-/kategori- fra lagerendringene) i kall på høyst
 * 300. Før gikk alt i ett kall: mange ordrer innen 30 s ga over 300 tagger, og
 * en nettside som bare godtar de faste taggene (høyst 10), avviste da også
 * oppfølgingen for innstillingene.
 */
function amendo_revalider_oppfolging() {
    $ventende = get_option('amendo_revalider_ventende', []);
    delete_option('amendo_revalider_ventende');
    if (!is_array($ventende) || !$ventende) {
        amendo_revalider_frontend(AMENDO_REVALIDER_ALLE);
        return;
    }
    $ventende = array_values(array_unique(array_map('strval', $ventende)));
    $faste = array_values(array_intersect($ventende, AMENDO_REVALIDER_ALLE));
    $andre = array_values(array_diff($ventende, AMENDO_REVALIDER_ALLE));
    if ($faste) amendo_revalider_frontend($faste);
    foreach (array_chunk($andre, 300) as $bit) amendo_revalider_frontend($bit);
}

/** Sender revalideringen. False når frontend-URL eller secret mangler. */
function amendo_revalider_frontend(array $tags = AMENDO_REVALIDER_ALLE) {
    $url    = amendo_frontend_url();
    $secret = (string) get_option('amendo_revalidate_secret', '');
    if ($url === '' || $secret === '') return false;

    wp_remote_post($url . '/api/revalidate', [
        'timeout'  => 5,
        'blocking' => false,
        'headers'  => [
            'Content-Type'        => 'application/json',
            'X-Revalidate-Secret' => $secret,
        ],
        'body'     => wp_json_encode([
            'tags' => array_values(apply_filters('amendo_revalider_tags', $tags)),
        ]),
    ]);
    return true;
}

/**
 * Lagret frontend-URL uten avsluttende skråstrek, eller ''. Bare https —
 * secreten går i en header — unntatt localhost for lokal utvikling.
 */
function amendo_frontend_url() {
    return amendo_frontend_url_rens((string) get_option('amendo_frontend_url', ''));
}

function amendo_frontend_url_rens($url) {
    $url = esc_url_raw(trim($url), ['https', 'http']);
    if ($url === '') return '';
    $deler = wp_parse_url($url);
    $vert  = $deler['host'] ?? '';
    if ($vert === '') return '';
    $lokal = in_array($vert, ['localhost', '127.0.0.1'], true);
    if (($deler['scheme'] ?? '') !== 'https' && !$lokal) return '';
    return untrailingslashit($url);
}

// ── WP-sider og -innlegg ────────────────────────────────────────────────────

const AMENDO_REVALIDER_POSTTYPER = ['page', 'post'];

/**
 * En side eller et innlegg som er, eller har vært, publisert: publisering,
 * oppdatering, avpublisering (til utkast/privat) og papirkurv. Utkast som
 * aldri har vært publisert (draft → draft), autosave og revisjoner utløser
 * ingenting. Andre posttyper (produkter, blokker, menyer …) heller ikke.
 */
add_action('transition_post_status', function($ny, $gammel, $post) {
    if (!$post instanceof WP_Post || !in_array($post->post_type, AMENDO_REVALIDER_POSTTYPER, true)) return;
    if (wp_is_post_autosave($post) || wp_is_post_revision($post)) return;
    if ($ny !== 'publish' && $gammel !== 'publish') return;
    amendo_revalider_side();
}, 10, 3);

// Permanent sletting av en publisert side (uten papirkurv) går ikke via
// transition_post_status. En side i papirkurven ble varslet da den ble flyttet dit.
add_action('before_delete_post', function($post_id, $post = null) {
    $post = $post instanceof WP_Post ? $post : get_post($post_id);
    if ($post && in_array($post->post_type, AMENDO_REVALIDER_POSTTYPER, true) && $post->post_status === 'publish') {
        amendo_revalider_side();
    }
}, 10, 2);

/** Én gang per forespørsel — én lagring kan gi flere statusoverganger. */
function amendo_revalider_side() {
    static $sendt = false;
    if ($sendt) return;
    $sendt = true;
    amendo_revalider(['side']);
}

// ── Lageret trekkes eller legges tilbake for en ordre (1.4.59) ──────────────
//
// Bendik 22.12.2026, alle butikker: når WooCommerce trekker lageret for en
// ordre (betalt, on-hold, behandler) eller legger det tilbake (avbrutt,
// refusjon med «legg tilbake på lager»), får nettsiden taggene til varene:
//   produkt-<slug>   hovedproduktets slug (også for varianter), som WordPress
//                    lagrer den (post_name)
//   kategori-<id>    varens egne product_cat-termer — IKKE overkategoriene:
//                    malen legger dem til selv fra kategoritreet (retail-
//                    malen 22.12.2026, som for WooCommerce-webhooken)
// Ingen felles tagg (katalog/produkter): den ville tømt malens indeks.
// Høyst 300 tagger per kall (malens grense); flere deles opp.
// Taggene samles i forespørselen og sendes én gang (ingen tagg to ganger),
// med oppfølgingen etter 30 s som ellers. Filteret amendo_revalider_lager_tags
// kan endre lista. Reservasjoner (includes/lager-reservasjon.php) gir ingen
// revalidering — bare når lageret faktisk endres.

add_action('woocommerce_reduce_order_stock', 'amendo_revalider_lager_ordre');
add_action('woocommerce_restore_order_stock', 'amendo_revalider_lager_ordre');
add_action('woocommerce_restock_refunded_item', function($produkt_id) {
    amendo_revalider_lager_varer([(int) $produkt_id]);
}, 10, 1);

function amendo_revalider_lager_ordre($ordre) {
    $ordre = $ordre instanceof WC_Order ? $ordre : wc_get_order($ordre);
    if (!$ordre) return;
    $ider = [];
    foreach ($ordre->get_items('line_item') as $linje) {
        $p = $linje->get_product();
        if ($p) $ider[] = (int) $p->get_id();
    }
    amendo_revalider_lager_varer($ider);
}

/** Taggene for varene: produkt-<slug> og kategori-<id> (bare varens egne kategorier). */
function amendo_revalider_lager_tags(array $ider) {
    $tags = [];
    foreach (array_unique(array_map('intval', $ider)) as $id) {
        $p = $id ? wc_get_product($id) : null;
        if ($p && $p->is_type('variation')) $p = wc_get_product($p->get_parent_id());
        if (!$p) continue;
        if ($p->get_slug() !== '') $tags[] = 'produkt-' . $p->get_slug();
        foreach ($p->get_category_ids() as $kat) $tags[] = 'kategori-' . (int) $kat;
    }
    return array_values(array_unique((array) apply_filters('amendo_revalider_lager_tags', array_values(array_unique($tags)), $ider)));
}

function amendo_revalider_lager_varer(array $ider) {
    static $sendt = [];
    $tags = array_values(array_diff(amendo_revalider_lager_tags($ider), $sendt));
    if (!$tags) return;
    $sendt = array_merge($sendt, $tags);
    foreach (array_chunk($tags, 300) as $bit) amendo_revalider($bit);
}
