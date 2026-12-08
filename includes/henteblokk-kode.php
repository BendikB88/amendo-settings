<?php
/**
 * Koden [amendo_henteblokk] i YayMail (1.4.53) — i kjernen, ALLTID registrert.
 *
 * Hvorfor i kjernen og ikke i modulen `henteblokk`: koden kan stå i en
 * YayMail-mal. En kode YayMail ikke kjenner, skrives ut som TEKST til kunden
 * («[amendo_henteblokk]»). Det skal aldri skje — heller ikke når modulen er
 * slått av, eller i en e-post blokken ikke gjelder for. Derfor registreres
 * koden her, for alle YayMail-e-poster (`yaymail_ALL_EMAILS_register_shortcodes`),
 * én gang, og:
 *
 *  - modulen på: modulens amendo_henteblokk_yaymail_kode() bestemmer
 *    (blokken, eksempel i redigeringen, eller '' for andre e-poster og
 *    ordrer uten hentefelt);
 *  - modulen av: '' — ingenting.
 *
 * Dette er ikke modulens funksjonalitet (den skriver ingenting), bare at
 * koden aldri blir stående. Uten YayMail kjører ingenting her: alt henger på
 * YayMail sin egen krok.
 */

if (!defined('ABSPATH')) exit;

add_action('yaymail_' . (defined('YAYMAIL_ALL_EMAILS') ? YAYMAIL_ALL_EMAILS : 'ALL_EMAILS') . '_register_shortcodes', function($epost) {
    if (!is_object($epost) || !method_exists($epost, 'register_shortcodes')) return;
    $epost->register_shortcodes([[
        'name'        => 'amendo_henteblokk',
        'description' => function_exists('amendo_henteblokk_yaymail_kode')
            ? 'Henting/levering og referanse (Amendo)'
            : 'Henting/levering og referanse (Amendo) – modulen er av, skriver ingenting',
        'group'       => 'order_details',
        'callback'    => 'amendo_henteblokk_kode_yaymail',
    ]]);
});

/** [amendo_henteblokk]: modulens blokk når den er på, ellers ingenting. */
function amendo_henteblokk_kode_yaymail($data = [], $atts = []) {
    return function_exists('amendo_henteblokk_yaymail_kode') ? (string) amendo_henteblokk_yaymail_kode($data, $atts) : '';
}
