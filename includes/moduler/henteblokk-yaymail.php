<?php
/**
 * Henteblokken i e-poster fra YayMail (1.4.53). Del av modulen `henteblokk`,
 * lastes av henteblokk.php. Uten YayMail gjør ingenting her noe: alt henger
 * på YayMail sine egne kroker.
 *
 * Hvorfor: YayMail (4.4.8, målt på en butikk) bygger e-postene av egne
 * elementer og kjører ikke woocommerce_email_before_order_table — med mindre
 * malen har et Hook-element med den kroken. Blokken kom derfor ikke med.
 *
 * To veier, begge mot YayMail sitt API (kildekoden til 4.4.8):
 *
 *  1. KODEN [amendo_henteblokk], registrert for de samme e-postene som
 *     blokken (amendo_henteblokk_eposter()) med
 *     `yaymail_<e-post-id>_register_shortcodes` → $email->register_shortcodes().
 *     Butikken kan sette den i et tekstelement der den vil ha blokken. I
 *     redigeringen (eksempelordre) vises et eksempel.
 *
 *  2. AUTOMATISK over ordretabellen når malen IKKE har koden og ikke et
 *     Hook-element med woocommerce_email_before_order_table: filteret
 *     `yaymail_order_details_layout` (BaseElement::get_layout()) — blokken
 *     settes foran elementet «Order details», med elementets egen
 *     sidemarg. Det er samme sted som i WooCommerce sine egne e-poster.
 *
 * ⚠ ALDRI TO BLOKKER:
 *  - amendo_henteblokk_skriv() (henteblokk.php) merker blokken som skrevet
 *    per e-post og ordre. Kroken, koden og innsettingen bruker den alle, så
 *    bare den første som kommer til, skriver.
 *  - En midlertidig mu-plugin hos en butikk legger blokken inn via
 *    woocommerce_mail_content når e-posten ikke allerede inneholder
 *    «amendo-henteblokk». Blokken herfra har alltid den klassen
 *    (amendo_henteblokk_html()), så mu-pluginen hopper over e-posten. Den
 *    kan fjernes når denne versjonen er på plass.
 */

if (!defined('ABSPATH')) exit;

/** Teksten i YayMail sin liste over koder. */
const AMENDO_HENTEBLOKK_YAYMAIL_KODE = 'amendo_henteblokk';

foreach (amendo_henteblokk_eposter() as $amendo_epost_id) {
    add_action('yaymail_' . $amendo_epost_id . '_register_shortcodes', function($epost) {
        if (!is_object($epost) || !method_exists($epost, 'register_shortcodes')) return;
        $epost->register_shortcodes([[
            'name'        => AMENDO_HENTEBLOKK_YAYMAIL_KODE,
            'description' => 'Henting/levering og referanse (Amendo)',
            'group'       => 'order_details',
            'callback'    => 'amendo_henteblokk_yaymail_kode',
        ]]);
    });
}
unset($amendo_epost_id);

/** Ordren og WooCommerce-e-posten fra YayMail sine data, eller [null, null]. */
function amendo_henteblokk_yaymail_ordre($data) {
    $r = is_array($data) && is_array($data['render_data'] ?? null) ? $data['render_data'] : [];
    $ordre = $r['order'] ?? null;
    if (is_numeric($ordre)) $ordre = wc_get_order((int) $ordre);
    $epost = $r['email'] ?? null;
    // Forhåndsvisningen i YayMail har ordren, men ikke e-posten: malens navn er e-postens id.
    if (!is_object($epost) && is_object($data['template'] ?? null) && method_exists($data['template'], 'get_name')) {
        $epost = (object) ['id' => (string) $data['template']->get_name()];
    }
    return [$ordre instanceof WC_Order ? $ordre : null, $epost];
}

/** [amendo_henteblokk]: blokken, et eksempel i redigeringen, ellers ''. */
function amendo_henteblokk_yaymail_kode($data = [], $atts = []) {
    [$ordre, $epost] = amendo_henteblokk_yaymail_ordre($data);
    if (!$ordre) {
        $eksempel = !empty($data['is_sample']) || !empty($data['render_data']['is_sample']);
        return $eksempel ? amendo_henteblokk_html(['type' => 'henting', 'linjer' => [['Henting', 'torsdag 3. desember kl. 10:00, Sentrum']]], 'margin:0;') : '';
    }
    if (!amendo_henteblokk_i_epost($ordre, $epost) || !amendo_henteblokk_skriv($ordre, $epost)) return '';
    return amendo_henteblokk_html(amendo_henteblokk($ordre), 'margin:0;');
}

/**
 * Har malen allerede plass til blokken (koden eller et Hook-element med
 * woocommerce_email_before_order_table)? Da settes den ikke inn automatisk.
 */
function amendo_henteblokk_yaymail_har_plass($mal) {
    if (!is_object($mal) || !method_exists($mal, 'get_elements')) return false;
    static $svar = [];
    $id = method_exists($mal, 'get_id') ? (string) $mal->get_id() : spl_object_hash($mal);
    if (!isset($svar[$id])) {
        $json = (string) wp_json_encode($mal->get_elements());
        $svar[$id] = strpos($json, '[' . AMENDO_HENTEBLOKK_YAYMAIL_KODE) !== false
                  || strpos($json, 'woocommerce_email_before_order_table') !== false;
    }
    return $svar[$id];
}

add_filter('yaymail_order_details_layout', function($html, $element = [], $args = []) {
    if (!is_string($html) || !is_array($args)) return $html;
    [$ordre, $epost] = amendo_henteblokk_yaymail_ordre($args);
    if (!$ordre || !amendo_henteblokk_i_epost($ordre, $epost)) return $html;
    if (amendo_henteblokk_yaymail_har_plass($args['template'] ?? null)) return $html;
    if (!amendo_henteblokk_skriv($ordre, $epost)) return $html;

    // Elementets sidemarg, så blokken flukter med ordretabellen.
    $p = is_array($element['data']['padding'] ?? null) ? $element['data']['padding'] : [];
    $px = function($k, $std) use ($p) { return is_numeric($p[$k] ?? null) ? (int) $p[$k] : $std; };
    $stil = sprintf('margin:0;padding:%dpx %dpx 0 %dpx;', $px('top', 15), $px('right', 50), $px('left', 50));
    return amendo_henteblokk_html(amendo_henteblokk($ordre), $stil) . $html;
}, 10, 3);
