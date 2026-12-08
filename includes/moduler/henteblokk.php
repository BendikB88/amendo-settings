<?php
/**
 * Modulen «Henting og levering i e-post» (1.4.52). Lastes bare når modulen er
 * på — se includes/moduler.php.
 *
 * Øverst i e-postene «Ny ordre» (til butikken), «Behandler ordre», «Fullført
 * ordre» og «Ordre på vent» (til kunden), og i PDF-fakturaen og pakkseddelen
 * fra WP Overnight PDF Invoices & Packing Slips når den pluginen er aktiv:
 *
 *     Henting: torsdag 3. desember kl. 10:00, Sentrum
 *     Levering: torsdag 3. desember kl. 10:00, Storgata 38, 2004 Lillestrøm
 *     Referanse: PO-77
 *
 * Feltene er dem frontendene faktisk skriver på ordren (frontend-koden og en
 * ekte ordre, 30.11.2026):
 *     _leveringstype   'henting' | 'levering'
 *     _hentedato       Y-m-d
 *     _hentetid        HH:MM, starten på tidsluken
 *     _hentested       avdelingen ved henting (ved Wolt-levering «… (Wolt-levering)»)
 *     adresse / postnummer / pststed   leveringsadressen, som den gamle kassen.
 *                      ⚠ `pststed` ER STAVET SLIK — det er nøkkelen.
 *     _ab_delivery_address             leveringsadressen ved Wolt («gate, 0150 Oslo»)
 *     shipping-adressen                reserve for leveringsadressen
 *     referanse        fakturareferansen (uten understrek)
 *
 * ⚠ BLOKKEN VISES BARE NÅR ORDREN HAR _leveringstype, _hentedato, _hentetid
 * ELLER _hentested. Ordrer fra den gamle kassen har `adresse`/`referanse` uten
 * dem, og butikkene har egne snutter som skriver dem ut — de ser ut som før.
 * Utover det vises bare det som finnes.
 *
 * Kundens kommentar er ikke med: WooCommerce skriver den selv som «Merknad»,
 * og PDF-malene har sin egen.
 *
 * Med modulen `henting` på i tillegg viser den ikke sin hentelinje i e-postene
 * der blokken står (amendo_henteblokk_i_epost()), så ingenting står to ganger.
 *
 * 1.4.53: YayMail (henteblokk-yaymail.php) — YayMail kjører ikke
 * woocommerce_email_before_order_table. Blokken skrives HØYST ÉN GANG per
 * e-post, uansett vei (kroken, YayMail-koden [amendo_henteblokk] eller
 * innsettingen over ordretabellen): amendo_henteblokk_skriv() holder rede.
 */

if (!defined('ABSPATH')) exit;

const AMENDO_HENTEBLOKK_UKEDAGER = [1 => 'mandag', 'tirsdag', 'onsdag', 'torsdag', 'fredag', 'lørdag', 'søndag'];
const AMENDO_HENTEBLOKK_MANEDER = [1 => 'januar', 'februar', 'mars', 'april', 'mai', 'juni', 'juli', 'august', 'september', 'oktober', 'november', 'desember'];

/** E-postene blokken står i (WC_Email::$id). Filteret `amendo_henteblokk_eposter` kan endre lista. */
function amendo_henteblokk_eposter() {
    $ider = apply_filters('amendo_henteblokk_eposter', ['new_order', 'customer_processing_order', 'customer_completed_order', 'customer_on_hold_order']);
    return is_array($ider) ? array_values(array_filter($ider, 'is_string')) : [];
}

/** Én linje tekst: uten tagger, kontrolltegn og doble mellomrom. */
function amendo_henteblokk_tekst($v) {
    if (!is_scalar($v)) return '';
    $v = wp_strip_all_tags((string) $v);
    $v = preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $v);
    return trim(preg_replace('/\s{2,}/u', ' ', (string) $v));
}

/**
 * «torsdag 3. desember», med årstallet når det ikke er samme år som ordren ble
 * laget («mandag 4. januar 2027»). null for alt som ikke er en ekte Y-m-d.
 */
function amendo_henteblokk_dato($verdi, $ordre = null) {
    $verdi = trim((string) $verdi);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $verdi)) return null;
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $verdi, new DateTimeZone('UTC'));
    if (!$d || $d->format('Y-m-d') !== $verdi) return null;
    $tekst = AMENDO_HENTEBLOKK_UKEDAGER[(int) $d->format('N')] . ' ' . (int) $d->format('j') . '. ' . AMENDO_HENTEBLOKK_MANEDER[(int) $d->format('n')];
    $laget = ($ordre instanceof WC_Order && $ordre->get_date_created()) ? $ordre->get_date_created()->date_i18n('Y') : wp_date('Y');
    if ($d->format('Y') !== (string) $laget) $tekst .= ' ' . $d->format('Y');
    return $tekst;
}

/** Leveringsadressen: kassens felt, så Wolt-adressen, så shipping-adressen. '' når ingen finnes. */
function amendo_henteblokk_adresse(WC_Order $ordre) {
    $m = function($k) use ($ordre) { return amendo_henteblokk_tekst($ordre->get_meta($k)); };
    $gate = $m('adresse');
    if ($gate !== '') {
        $poststed = $m('pststed') !== '' ? $m('pststed') : $m('poststed');
        $post = trim($m('postnummer') . ' ' . $poststed);
        return $post !== '' ? $gate . ', ' . $post : $gate;
    }
    if ($m('_ab_delivery_address') !== '') return $m('_ab_delivery_address');
    $deler = array_filter([
        amendo_henteblokk_tekst($ordre->get_shipping_address_1()),
        amendo_henteblokk_tekst($ordre->get_shipping_address_2()),
        trim(amendo_henteblokk_tekst($ordre->get_shipping_postcode()) . ' ' . amendo_henteblokk_tekst($ordre->get_shipping_city())),
    ], 'strlen');
    return implode(', ', $deler);
}

/**
 * Blokken for én ordre, eller null når ordren ikke har noen av feltene
 * _leveringstype, _hentedato, _hentetid eller _hentested:
 *     ['type' => 'henting'|'levering'|'', 'linjer' => [[etikett, tekst], …]]
 *
 * Ved levering står adressen; finnes ingen adresse, står avdelingen
 * (_hentested) der i stedet. Det som mangler eller er ugyldig, er utelatt.
 */
function amendo_henteblokk($ordre) {
    if (is_numeric($ordre)) $ordre = wc_get_order((int) $ordre);
    if (!$ordre instanceof WC_Order) return null;
    $m = function($k) use ($ordre) { return amendo_henteblokk_tekst($ordre->get_meta($k)); };

    $type = $m('_leveringstype');
    $dato = $m('_hentedato');
    $tid  = $m('_hentetid');
    $sted = $m('_hentested');
    if ($type === '' && $dato === '' && $tid === '' && $sted === '') return null;
    $type = in_array($type, ['henting', 'levering'], true) ? $type : '';

    $naar = (string) amendo_henteblokk_dato($dato, $ordre);
    if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $tid)) $naar = trim($naar . ' kl. ' . $tid);
    $hvor = $type === 'levering' ? amendo_henteblokk_adresse($ordre) : '';
    if ($hvor === '') $hvor = $sted;

    $etikett = $type === 'levering' ? 'Levering' : ($type === 'henting' ? 'Henting' : 'Henting/levering');
    $linjer = [[$etikett, implode(', ', array_filter([$naar, $hvor], 'strlen'))]];
    if ($m('referanse') !== '') $linjer[] = ['Referanse', $m('referanse')];
    return ['type' => $type, 'linjer' => $linjer];
}

/** Står blokken i denne e-posten? Brukes også av modulen `henting`, så hentelinjen ikke dobles. */
function amendo_henteblokk_i_epost($ordre, $epost) {
    if (!is_object($epost) || !isset($epost->id) || !in_array($epost->id, amendo_henteblokk_eposter(), true)) return false;
    return amendo_henteblokk($ordre) !== null;
}

// ── E-postene ───────────────────────────────────────────────────────────────
// Øverst: rett før ordretabellen, etter innledningen («Vi har mottatt
// bestillingen din …»). Prioritet 5, før andre plugins på samme krok.

/**
 * Blokken som HTML. ⚠ Klassen `amendo-henteblokk` er det andre (også en
 * midlertidig mu-plugin hos en butikk) ser etter for å ikke legge den inn
 * en gang til — den skal alltid stå der.
 */
function amendo_henteblokk_html(array $b, $stil = 'margin:0 0 24px;') {
    $ut = '<div class="amendo-henteblokk" style="' . esc_attr($stil) . '">';
    foreach ($b['linjer'] as [$etikett, $tekst]) {
        $ut .= '<p style="margin:0 0 6px;"><strong>' . esc_html($etikett) . ($tekst !== '' ? ':' : '') . '</strong>'
             . ($tekst !== '' ? ' ' . esc_html($tekst) : '') . '</p>';
    }
    return $ut . '</div>';
}

/**
 * Skal blokken skrives nå? Første gang for denne e-posten (objektet) og
 * ordren: true, og merket som skrevet. Nullstilles når e-postmalen begynner
 * på nytt (wc_get_template under), så samme e-post sendt to ganger i én
 * forespørsel får blokken begge gangene.
 */
function amendo_henteblokk_skriv($ordre, $epost, $nullstill = false) {
    static $skrevet = [];
    if (!is_object($epost)) return true;
    $prefiks = spl_object_id($epost) . ':';
    if ($nullstill) {
        foreach (array_keys($skrevet) as $k) if (strpos($k, $prefiks) === 0) unset($skrevet[$k]);
        return true;
    }
    $nokkel = $prefiks . ($ordre instanceof WC_Order ? $ordre->get_id() : '');
    if (isset($skrevet[$nokkel])) return false;
    $skrevet[$nokkel] = true;
    return true;
}

// Selve e-postmalen (ikke delmalene) begynner: nullstill for denne e-posten.
add_filter('wc_get_template', function($fil, $navn = '', $args = []) {
    $epost = is_array($args) ? ($args['email'] ?? null) : null;
    if ($epost instanceof WC_Email && in_array($navn, [$epost->template_html, $epost->template_plain], true)) {
        amendo_henteblokk_skriv(null, $epost, true);
    }
    return $fil;
}, 1, 3);

add_action('woocommerce_email_before_order_table', function($ordre, $til_admin = false, $ren_tekst = false, $epost = null) {
    if (!amendo_henteblokk_i_epost($ordre, $epost)) return;
    $b = amendo_henteblokk($ordre);

    if ($ren_tekst) {
        foreach ($b['linjer'] as [$etikett, $tekst]) echo $tekst !== '' ? $etikett . ': ' . $tekst . "\n" : $etikett . "\n";
        echo "\n";
        return;
    }
    if (!amendo_henteblokk_skriv($ordre, $epost)) return;
    echo amendo_henteblokk_html($b);
}, 5, 4);

require_once __DIR__ . '/henteblokk-yaymail.php';

// ── PDF-fakturaen og pakkseddelen (WP Overnight PDF Invoices & Packing Slips) ──
// `wpo_wcpdf_after_order_data` kjøres INNE I tabellen med ordredata
// (ordrenummer, dato, fraktmåte) i malene deres: derfor rader. Dokument-
// typene i `amendo_henteblokk_pdf_typer` (standard: faktura og pakkseddel).
// Uten pluginen kjøres kroken aldri.

add_action('wpo_wcpdf_after_order_data', function($dokumenttype = '', $ordre = null) {
    $typer = apply_filters('amendo_henteblokk_pdf_typer', ['invoice', 'packing-slip']);
    if (!is_array($typer) || !in_array($dokumenttype, $typer, true)) return;
    $b = amendo_henteblokk($ordre);
    if ($b === null) return;
    foreach ($b['linjer'] as [$etikett, $tekst]) {
        // Uten dato og sted: «Leveringstype: Henting», ikke en tom celle.
        if ($tekst === '') { $tekst = $etikett; $etikett = 'Leveringstype'; }
        echo '<tr class="amendo-henteblokk"><th>' . esc_html($etikett) . ':</th><td>' . esc_html($tekst) . '</td></tr>';
    }
}, 10, 2);
