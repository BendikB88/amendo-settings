<?php
/**
 * Kundesjekk (1.4.50). Del av B2B-modulen: lastes bare når B2B er på.
 *
 * Admin skriver inn e-post eller telefon og ser på én skjerm, grønt eller
 * rødt, alt som avgjør om en bedrift får bestilt:
 *   konto · Tellix-kobling · kundegruppe · det fronten får (faktura, levering,
 *   rabatt — som rabatt/kunde og kundegruppe_config i /settings) · org.nr og
 *   _b2b_status · leveringsproduktet · telefonnummeret på flere kontoer ·
 *   siste ordre.
 *
 * ⚠⚠ SJEKKEN SKRIVER INGENTING. rabatt/kunde skriver det Tellix vet tilbake
 * på kontoen og kjører den automatiske godkjenningen. Her brukes
 * amendo_tellix_oppdater_bruker($id, false): samme oppslag og samme gruppe,
 * uten skriving, og `amendo_tellix_kunde_oppslag` kjøres ikke. Eneste unntak
 * er Tellix-kopien (amendo_tellix_finn henter den på nytt når den er gammel,
 * som rabatt/kunde gjør) — det er en kopi av Tellix, ikke kundedata.
 *
 * ── Rettingene ────────────────────────────────────────────────────────────
 * Hver rød rad som kan rettes har en knapp: Koble, Hent gruppe fra Tellix,
 * Godkjenn med org.nr fra Tellix, Gjenopprett/Publiser leveringsproduktet.
 * Knappen lagrer INGENTING: den viser hva som endres (felt, nå → etter), og
 * først «Lagre» skriver. Planen ligger per admin i en transient med en
 * nøkkel og et fingeravtrykk av kontoen, Tellix-treffet og produktet. Er
 * noe endret siden forhåndsvisningen, avvises lagringen («Vis på nytt»).
 *   koble     amendo_b2b_tellix_skriv() — som godkjenningen i 1.4.22
 *   gruppe    amendo_tellix_oppdater_bruker() — nøyaktig det rabatt/kunde skriver
 *   godkjenn  amendo_b2b_godkjenn_fra_tellix() — som «Bare koble» (1.4.48)
 *   produkt   wp_untrash_post() + publiser
 * Ingen av dem oppretter noe i Tellix, og ingen sender e-post. Telefonnummer
 * på flere kontoer har ingen knapp: hvilken konto som er riktig, må et
 * menneske avgjøre.
 *
 * ── Telefon og SMS-innlogging ─────────────────────────────────────────────
 * woocommerce-tellix-menu (classes/Users.php, send_otp) logger inn med SMS
 * slik: e-posten «+47XXXXXXXX@dummy.com» først (email_from_phone_number),
 * ellers den FØRSTE brukeren med `_amendo_otp_match` = +47XXXXXXXX
 * (WP_User_Query, sortert på brukernavn), ellers lages en ny konto.
 * Nummeret renses som clean_phone_number: sifrene, uten innledende 0, «+47»
 * og de siste åtte. amendo_ks_otp_konto() gjør det samme, så kortet kan si
 * hvilken konto SMS-koden logger inn på.
 *
 * ⚠ Ingen kundedata i loggen. Søket ligger bare i en transient for admin.
 */

if (!defined('ABSPATH')) exit;

const AMENDO_KS_MAKS_KONTOER = 10;
const AMENDO_KS_PLAN_GYLDIG  = 15 * MINUTE_IN_SECONDS;
const AMENDO_KS_FELT = [
    '_tellixCustomerId'   => 'Tellix-kunde-ID',
    '_tellixCustomerUuId' => 'Tellix-UUID',
    '_tellixGroupId'      => 'Kundegruppe (_tellixGroupId)',
    'billing_org_number'  => 'Org.nr',
    '_b2b_status'         => 'B2B-status (_b2b_status)',
    '_orgnr_soknad'       => 'Org.nr i søknaden',
    'billing_company'     => 'Firmanavn',
    '_b2b_tellix_status'  => 'Tellix-kobling (kortet)',
];

// ── Telefon ─────────────────────────────────────────────────────────────────

/** Som clean_phone_number() i woocommerce-tellix-menu: +47 og de siste åtte sifrene, eller ''. */
function amendo_ks_otp_nr($nr) {
    $nr = (string) $nr;
    if (strlen($nr) < 8) return '';
    $siffer = ltrim(preg_replace('/\D/', '', sanitize_text_field($nr)), '0');
    if (strlen($siffer) < 8) return '';
    return '+47' . substr($siffer, -8);
}

/** Kontoen SMS-innloggingen logger inn på med nummeret (send_otp), eller 0 (da lages en ny). */
function amendo_ks_otp_konto($nr) {
    // 1.4.50: samme oppslag brukes av rabatt/telefon — se b2b-tellix.php.
    return amendo_tellix_otp_konto($nr);
}

/** Numrene på kontoen: [+47… => ['billing_phone', '_amendo_otp_match', 'dummy-e-post']]. */
function amendo_ks_telefoner($id) {
    $u = get_userdata((int) $id);
    $ut = [];
    if (!$u) return $ut;
    foreach (['billing_phone', '_amendo_otp_match'] as $felt) {
        $v = (string) get_user_meta($u->ID, $felt, true);
        $nr = amendo_tellix_telefon($v) ?: amendo_ks_otp_nr($v);
        if ($nr !== '') $ut[$nr][] = $felt;
    }
    if (preg_match('/^(\+47\d{8})@dummy\.com$/i', (string) $u->user_email, $m)) $ut[$m[1]][] = 'dummy-e-post';
    return $ut;
}

/** Alle kontoer med nummeret: [id => [hvor …]]. Numrene står i mange former, så det siles på de to siste sifrene. */
function amendo_ks_kontoer_med_nr($nr) {
    global $wpdb;
    $ut = [];
    if ($nr === '') return $ut;
    $u = get_user_by('email', $nr . '@dummy.com');
    if ($u) $ut[(int) $u->ID][] = 'dummy-e-post';
    $rader = $wpdb->get_results($wpdb->prepare(
        "SELECT user_id, meta_key, meta_value FROM {$wpdb->usermeta} WHERE meta_key IN ('billing_phone', '_amendo_otp_match') AND meta_value LIKE %s LIMIT 500",
        '%' . $wpdb->esc_like(substr($nr, -2)) . '%'
    ));
    foreach ($rader ?: [] as $r) {
        if (amendo_tellix_telefon($r->meta_value) !== $nr && amendo_ks_otp_nr($r->meta_value) !== $nr) continue;
        if (!get_userdata((int) $r->user_id)) continue;
        $ut[(int) $r->user_id][] = $r->meta_key;
    }
    ksort($ut);
    return $ut;
}

// ── Søket ───────────────────────────────────────────────────────────────────

/** ['type' => 'epost'|'telefon'|'ugyldig', 'nr' => …, 'ider' => [...]] */
function amendo_ks_finn($q) {
    $q = trim((string) $q);
    $ider = [];
    if (strpos($q, '@') !== false) {
        if (!is_email($q)) return ['type' => 'ugyldig', 'nr' => '', 'ider' => []];
        $u = get_user_by('email', $q);
        if ($u) $ider[] = (int) $u->ID;
        $m = new WP_User_Query(['meta_key' => 'billing_email', 'meta_value' => $q, 'fields' => 'ID', 'number' => AMENDO_KS_MAKS_KONTOER]);
        foreach ($m->get_results() as $id) $ider[] = (int) $id;
        $ider = array_values(array_unique($ider));
        return ['type' => 'epost', 'nr' => '', 'ider' => array_slice($ider, 0, AMENDO_KS_MAKS_KONTOER)];
    }
    $nr = amendo_ks_otp_nr($q);
    if ($nr === '') return ['type' => 'ugyldig', 'nr' => '', 'ider' => []];
    $ider = array_keys(amendo_ks_kontoer_med_nr($nr));
    return ['type' => 'telefon', 'nr' => $nr, 'ider' => array_slice($ider, 0, AMENDO_KS_MAKS_KONTOER)];
}

// ── Tellix ──────────────────────────────────────────────────────────────────

/** Samme søk som amendo_tellix_oppdater_bruker(). Null uten Tellix eller uten treff. */
function amendo_ks_treff($id) {
    $u = get_userdata((int) $id);
    if (!$u || !amendo_tellix_api_tilgjengelig()) return null;
    return amendo_tellix_finn([
        'id'        => (string) get_user_meta($u->ID, '_tellixCustomerId', true),
        'uuid'      => (string) get_user_meta($u->ID, '_tellixCustomerUuId', true),
        'epost'     => $u->user_email,
        'telefoner' => array_values(array_unique(array_filter([
            amendo_tellix_telefon(get_user_meta($u->ID, 'billing_phone', true)),
            amendo_tellix_telefon(get_user_meta($u->ID, '_amendo_otp_match', true)),
        ]))),
    ]);
}

/** Gruppe-ID-ene i kundegruppe_config, som filteret i b2b-kundegrupper.php. */
function amendo_ks_config_ider() {
    if (amendo_kg_lagret() === null && !amendo_kg_gammel()) return [];
    $ider = array_merge(array_keys(amendo_tellix_grupper()), array_keys(amendo_kg_lagret() ?? []), array_keys(amendo_kg_gammel()), array_keys(amendo_helsebygget_lagret() ?? []));
    return array_values(array_unique(array_filter(array_map('intval', $ider), function($id) { return $id > 0; })));
}

/**
 * Faktura slik rabatt/kunde gir den (amendo_faktura_for_bruker), med
 * koblingen slik den er ETTER oppslaget: rabatt/kunde skriver UUID-en når
 * Tellix har kunden, og faktura regnes ut etterpå.
 */
function amendo_ks_faktura($id, $gruppe, $koblet, $tellix_orgnr) {
    if (amendo_faktura_sperret($id)) return ['faktura' => false, 'grunn' => 'sperret'];
    if ((int) $gruppe > 0 && amendo_kg_innstilling((int) $gruppe)['faktura']) return ['faktura' => true, 'grunn' => 'gruppe'];
    if (!$koblet) return ['faktura' => false, 'grunn' => 'ikke_koblet'];
    if (get_user_meta($id, '_b2b_status', true) === 'godkjent' || strlen($tellix_orgnr) === 9) return ['faktura' => true, 'grunn' => 'bedrift'];
    return ['faktura' => false, 'grunn' => 'ikke_bedrift'];
}

// ── Planene (hva en retting endrer) ─────────────────────────────────────────

function amendo_ks_snapshot($id) {
    $s = [];
    foreach (array_keys(AMENDO_KS_FELT) as $k) $s[$k] = (string) get_user_meta((int) $id, $k, true);
    return $s;
}

function amendo_ks_produkt_tilstand() {
    $pid = amendo_levering_produkt_id();
    $p = $pid && function_exists('wc_get_product') ? wc_get_product($pid) : null;
    return ['id' => (int) $pid, 'status' => $p ? (string) $p->get_status() : '', 'pris' => $p ? (string) $p->get_price() : ''];
}

/**
 * Planen for én retting: ['kan' => bool, 'grunn' => tekst, 'endringer' =>
 * [[felt, navn, før, etter]], 'kunde' => Tellix-kunden, 'avtrykk' => …].
 * Endrer ingenting.
 */
function amendo_ks_plan($id, $rett) {
    $id = (int) $id;
    $plan = ['bruker' => $id, 'rett' => $rett, 'kan' => false, 'grunn' => '', 'endringer' => [], 'kunde' => null];
    if ($rett === 'produkt') {
        $p = amendo_ks_produkt_tilstand();
        $plan['avtrykk'] = md5(wp_json_encode($p));
        if ($p['status'] === '') { $plan['grunn'] = 'Leveringsproduktet finnes ikke.'; return $plan; }
        if ($p['status'] === 'publish') { $plan['grunn'] = 'Leveringsproduktet er allerede publisert.'; return $plan; }
        $plan['endringer'][] = ['produkt_status', 'Leveringsproduktets status (ID ' . $p['id'] . ')', $p['status'] === 'trash' ? 'papirkurv' : $p['status'], 'publish'];
        $plan['kan'] = true;
        return $plan;
    }
    $u = get_userdata($id);
    if (!$u) { $plan['grunn'] = 'Kontoen finnes ikke.'; $plan['avtrykk'] = ''; return $plan; }
    $na = amendo_ks_snapshot($id);
    $t = amendo_ks_treff($id);
    $k = $t['kunde'] ?? null;
    $plan['kunde'] = $k;
    $plan['avtrykk'] = md5(wp_json_encode([$na, $t]));
    $etter = $na;
    $sett = function($felt, $verdi) use (&$etter) { $etter[$felt] = $verdi === null ? '' : (string) $verdi; };

    if ($rett === 'koble') {
        if (amendo_tellix_koblet($id)) { $plan['grunn'] = 'Kontoen er allerede koblet.'; return $plan; }
        if (!$k) { $plan['grunn'] = ($t['via'] ?? '') === 'tvetydig' ? 'Flere Tellix-kunder har telefonnummeret. Koble i Tellix-kobling.' : 'Ingen Tellix-kunde med kontoens e-post eller telefon.'; return $plan; }
        // Som amendo_b2b_tellix_skriv().
        $sett('_tellixCustomerId', $k['id']);
        if (($k['uuid'] ?? '') !== '') $sett('_tellixCustomerUuId', $k['uuid']);
        if (($k['gruppe_id'] ?? null) !== null) $sett('_tellixGroupId', (int) $k['gruppe_id']);
        $sett('_b2b_tellix_status', 'koblet');
    } elseif ($rett === 'gruppe') {
        if (!$k) { $plan['grunn'] = 'Tellix har ikke kunden.'; return $plan; }
        if ((int) ($k['gruppe_id'] ?? 0) <= 0) { $plan['grunn'] = 'Kunden mangler kundegruppe i Tellix – sett gruppe i Tellix'; return $plan; }
        // Nøyaktig det amendo_tellix_oppdater_bruker() skriver.
        if ($k['id'] !== '') $sett('_tellixCustomerId', $k['id']);
        if ($k['uuid'] !== '') $sett('_tellixCustomerUuId', $k['uuid']);
        if ($k['gruppe_id'] !== null && ($t['via'] === 'kobling' || $k['gruppe_id'] > 0)) $sett('_tellixGroupId', (string) $k['gruppe_id']);
    } elseif ($rett === 'godkjenn') {
        if (!$k || strlen((string) ($k['orgnr'] ?? '')) !== 9) { $plan['grunn'] = 'Tellix-kunden har ikke org.nr.'; return $plan; }
        if ((string) get_user_meta($id, '_b2b_status', true) === 'avvist') { $plan['grunn'] = 'Søknaden er avvist. Behandle den i Søknader.'; return $plan; }
        if (function_exists('amendo_b2b_er_butikkbruker') && amendo_b2b_er_butikkbruker($id)) { $plan['grunn'] = 'Kontoen er en butikkbruker.'; return $plan; }
        // Som amendo_b2b_godkjenn_fra_tellix().
        $sett('_tellixCustomerId', $k['id']);
        if (($k['uuid'] ?? '') !== '') $sett('_tellixCustomerUuId', $k['uuid']);
        if (($k['gruppe_id'] ?? null) !== null) $sett('_tellixGroupId', (int) $k['gruppe_id']);
        $sett('billing_org_number', $k['orgnr']);
        $sett('_b2b_status', 'godkjent');
        $sett('_orgnr_soknad', null);
        if ($na['billing_company'] === '' && $k['navn'] !== '') $sett('billing_company', $k['navn']);
        $sett('_b2b_tellix_status', 'koblet');
    } else {
        $plan['grunn'] = 'Ukjent retting.';
        return $plan;
    }
    foreach ($etter as $felt => $v) {
        if ($v !== $na[$felt]) $plan['endringer'][] = [$felt, AMENDO_KS_FELT[$felt], $na[$felt], $v];
    }
    $plan['kan'] = (bool) $plan['endringer'];
    if (!$plan['kan']) $plan['grunn'] = 'Ingenting å endre.';
    return $plan;
}

/** Gjør det planen sier. Ingen e-post, ingen kall som skriver i Tellix. */
function amendo_ks_utfor(array $plan) {
    $id = (int) $plan['bruker'];
    switch ($plan['rett']) {
        case 'produkt':
            $pid = amendo_levering_produkt_id();
            if (get_post_status($pid) === 'trash') wp_untrash_post($pid);
            wp_update_post(['ID' => $pid, 'post_status' => 'publish']);
            clean_post_cache($pid);
            return;
        case 'koble':
            $k = $plan['kunde'];
            amendo_b2b_tellix_skriv($id, $k, null);
            amendo_b2b_tellix_status($id, 'koblet', 'Koblet i Kundesjekk: Tellix-kunde ' . $k['id'] . ($k['navn'] !== '' ? ' (' . $k['navn'] . ')' : '') . ', med ' . amendo_b2b_tellix_gruppenavn($k['gruppe_id'] ?? null) . '.', $k['gruppe_id'] ?? null);
            return;
        case 'gruppe':
            amendo_tellix_oppdater_bruker($id);
            return;
        case 'godkjenn':
            $k = $plan['kunde'];
            $var_godkjent = (string) get_user_meta($id, '_b2b_status', true) === 'godkjent';
            amendo_b2b_godkjenn_fra_tellix($id, $k, 'Kundesjekk');
            if (!$var_godkjent) update_user_meta($id, '_b2b_behandlet_av', get_current_user_id());
            amendo_b2b_tellix_status($id, 'koblet', 'Godkjent i Kundesjekk: Tellix-kunde ' . $k['id'] . ($k['navn'] !== '' ? ' (' . $k['navn'] . ')' : '') . ' med org.nr ' . $k['orgnr'] . '.', $k['gruppe_id'] ?? null);
            return;
    }
}

// ── Sjekken ─────────────────────────────────────────────────────────────────

function amendo_ks_rad($status, $tittel, $tekst, array $detaljer = [], $rett = null, $knapp = '') {
    return ['status' => $status, 'tittel' => $tittel, 'tekst' => $tekst, 'detaljer' => $detaljer, 'rett' => $rett, 'knapp' => $knapp];
}

/** Leveringsproduktet, felles for alle kontoene. */
function amendo_ks_levering() {
    $r = amendo_b2b_helse_levering();
    if ($r['ok'] === null) return amendo_ks_rad('av', 'Leveringsprodukt', $r['melding']);
    if ($r['ok']) return amendo_ks_rad('ok', 'Leveringsprodukt', $r['melding']);
    $p = amendo_ks_produkt_tilstand();
    $rett = in_array($r['kode'], ['papirkurv', 'ikke_publisert'], true) ? 'produkt' : null;
    $knapp = $r['kode'] === 'papirkurv' ? 'Gjenopprett leveringsproduktet' : 'Publiser leveringsproduktet';
    $hjelp = [];
    if ($r['kode'] === 'ikke_valgt') $hjelp[] = 'Velg produktet i feltet «Leveringsprodukt (ID)».';
    if ($r['kode'] === 'uten_pris') $hjelp[] = 'Sett en pris på produktet ' . $p['id'] . ' i WooCommerce.';
    return amendo_ks_rad('feil', 'Leveringsprodukt', $r['melding'], $hjelp, $rett, $rett ? $knapp : '');
}

/** Alle radene for én konto. Endrer ingenting. */
function amendo_ks_sjekk($id) {
    $id = (int) $id;
    $u = get_userdata($id);
    if (!$u) return null;
    $rader = [];
    $tellix = amendo_tellix_api_tilgjengelig();
    $t = $tellix ? amendo_ks_treff($id) : null;
    $k = $t['kunde'] ?? null;
    $koblet = amendo_tellix_koblet($id);
    $lagret_g = (string) get_user_meta($id, '_tellixGroupId', true);
    $gruppe = $tellix ? (int) amendo_tellix_oppdater_bruker($id, false) : (is_numeric($lagret_g) ? max(0, (int) $lagret_g) : 0);
    $gnavn = function($g) { return amendo_b2b_tellix_gruppenavn($g) . ((int) $g > 0 ? ' (' . (int) $g . ')' : ''); };
    $kundetekst = function($k) { return 'Tellix-kunde ' . $k['id'] . ($k['navn'] !== '' ? ' (' . $k['navn'] . ')' : ''); };

    // Konto
    $roller = implode(', ', (array) $u->roles) ?: 'ingen rolle';
    $rader['konto'] = amendo_ks_rad('ok', 'Konto', sprintf('#%d %s — %s, registrert %s.', $u->ID, $u->display_name, $roller, wp_date('d.m.Y', strtotime($u->user_registered))), ['E-post: ' . $u->user_email]);

    // Tellix-kobling
    if (!$tellix) {
        $rader['tellix'] = amendo_ks_rad('av', 'Tellix-kobling', 'amendo-core er ikke tilgjengelig, så Tellix kan ikke leses.');
    } elseif ($koblet && ($t['via'] ?? '') === 'kobling') {
        $rader['tellix'] = amendo_ks_rad('ok', 'Tellix-kobling', 'Koblet til ' . $kundetekst($k) . '.');
    } elseif ($koblet) {
        $rader['tellix'] = amendo_ks_rad('feil', 'Tellix-kobling', 'Kontoen er koblet, men Tellix-kunden finnes ikke i kundelista (slettet, inaktiv eller fra et annet miljø).', ['Tellix-UUID: ' . get_user_meta($id, '_tellixCustomerUuId', true), 'Hent ferske data fra Tellix, eller koble på nytt i Tellix-kobling.']);
    } elseif ($k) {
        $plan = amendo_ks_plan($id, 'koble');
        $rader['tellix'] = amendo_ks_rad('feil', 'Tellix-kobling', 'Ikke koblet. ' . $kundetekst($k) . ' har kontoens ' . ($t['via'] === 'kobling' ? 'kunde-ID' : 'e-post eller telefon') . '.', ($k['uuid'] ?? '') === '' ? ['⚠ Tellix-kunden har ingen UUID, så kontoen telles ikke som koblet etterpå heller.'] : [], $plan['kan'] ? 'koble' : null, 'Koble');
    } elseif (($t['via'] ?? '') === 'tvetydig') {
        $rader['tellix'] = amendo_ks_rad('feil', 'Tellix-kobling', 'Ikke koblet. Flere Tellix-kunder har telefonnummeret, og ingen av dem kan velges sikkert.', ['Koble riktig kunde i B2B → Bedrifter → Tellix-kobling, eller rett nummeret i Tellix.']);
    } else {
        $rader['tellix'] = amendo_ks_rad('feil', 'Tellix-kobling', 'Ikke koblet, og ingen Tellix-kunde har kontoens e-post eller telefon.', ['Opprett eller koble kunden i B2B → Bedrifter → Tellix-kobling (massehandlingen i Brukere).']);
    }

    // Kundegruppe
    $lagret_int = is_numeric($lagret_g) ? (int) $lagret_g : 0;
    if (!$tellix) {
        $rader['gruppe'] = amendo_ks_rad($gruppe > 0 ? 'ok' : 'feil', 'Kundegruppe', 'Lagret på kontoen: ' . $gnavn($gruppe) . '. Tellix kan ikke leses.');
    } elseif ($k && ($t['via'] ?? '') === 'kobling' && (int) ($k['gruppe_id'] ?? 0) <= 0) {
        // Koblet til en Tellix-kunde uten gruppe: gruppe_id null (feltet mangler
        // i Tellix-svaret) eller 0 (feltet er tomt). Ingen knapp — gruppen settes
        // i Tellix, og vi skriver aldri dit.
        $d = [$kundetekst($k) . ($k['gruppe_id'] === null ? ' har ikke noe gruppefelt i Tellix-svaret.' : ' har tom kundegruppe i Tellix.')];
        if ($k['gruppe_id'] === null && $lagret_int > 0) $d[] = 'Kontoen beholder ' . $gnavn($lagret_int) . ' fra før, men Tellix bekrefter den ikke.';
        $d[] = 'Fronten får ' . ($gruppe > 0 ? $gnavn($gruppe) : 'ingen kundegruppe') . '.';
        $rader['gruppe'] = amendo_ks_rad('feil', 'Kundegruppe', 'Kunden mangler kundegruppe i Tellix – sett gruppe i Tellix', $d);
    } elseif ($gruppe > 0 && $lagret_int === $gruppe) {
        $rader['gruppe'] = amendo_ks_rad('ok', 'Kundegruppe', $gnavn($gruppe) . ', den samme i Tellix og på kontoen.');
    } elseif ($gruppe > 0) {
        $plan = amendo_ks_plan($id, 'gruppe');
        $rader['gruppe'] = amendo_ks_rad('feil', 'Kundegruppe', 'Tellix sier ' . $gnavn($gruppe) . ', kontoen har ' . ($lagret_g === '' ? 'ingen' : $gnavn($lagret_int)) . '.', ['Fronten får ' . $gnavn($gruppe) . ' ved neste innlogging, men amendo-core (priser) og fakturagatewayen leser det som står på kontoen.'], $plan['kan'] ? 'gruppe' : null, 'Hent gruppe fra Tellix');
    } else {
        $hjelp = [];
        if ($k && (int) ($k['gruppe_id'] ?? 0) <= 0) $hjelp[] = 'Tellix-kunden har ingen kundegruppe. Gruppen settes i Tellix backoffice — Tellix-API-et kan ikke sette den.';
        elseif (!$k) $hjelp[] = 'Uten Tellix-kunde finnes ingen gruppe å hente. Rett Tellix-koblingen først.';
        // Ingen knapp: Tellix har ingen gruppe å hente (å skrive 0 hjelper ingen).
        $rader['gruppe'] = amendo_ks_rad('feil', 'Kundegruppe', 'Ingen kundegruppe: fronten får ingen bedriftsrabatt, og levering og faktura følger ikke en gruppe.' . ($lagret_int > 0 ? ' Kontoen har ' . $gnavn($lagret_int) . ' lagret, men Tellix sier noe annet.' : ''), $hjelp);
    }

    // Det fronten får
    if (!amendo_kg_satt_opp()) {
        $rader['fronten'] = amendo_ks_rad('feil', 'Det nettsiden får', 'rabatt/kunde svarer 503: kundegruppene er ikke lagret i B2B → Kundegrupper.');
    } else {
        $koblet_etter = $koblet || ($k && ($k['uuid'] ?? '') !== '');
        $f = amendo_ks_faktura($id, $gruppe, $koblet_etter, (string) ($k['orgnr'] ?? ''));
        $i_config = $gruppe > 0 && in_array($gruppe, amendo_ks_config_ider(), true);
        $inn = $gruppe > 0 ? amendo_kg_innstilling($gruppe) : null;
        $svar = amendo_tellix_svar($gruppe);
        $rabatt = $svar['nettbutikk'] ? amendo_tellix_pst($svar['nettbutikk']['prosent']) . ' i nettbutikken' : ($svar['helsebygget'] ? amendo_tellix_pst($svar['helsebygget']['prosent']) . ' i Helsebygget' : 'ingen');
        $levering = $i_config && $inn['levering'];
        $d = [
            'Faktura: ' . amendo_faktura_tekst($f),
            'Levering: ' . ($levering ? 'ja' : 'nei') . ($gruppe > 0 ? ' (kundegruppe_config «' . $gruppe . '»' . ($i_config ? '' : ' finnes ikke') . ')' : ' (ingen gruppe)') . (amendo_modul_aktiv('levering') ? '' : ' — modulen Levering er av'),
            'Rabatt: ' . $rabatt,
        ];
        if (!$koblet && $koblet_etter) $d[] = 'Kontoen kobles ved neste innlogging (rabatt/kunde skriver UUID-en), og svaret over gjelder etter det.';
        if ($gruppe > 0 && !$i_config) {
            $rader['fronten'] = amendo_ks_rad('feil', 'Det nettsiden får', 'Gruppen ' . $gruppe . ' finnes ikke i kundegruppe_config, så nettsiden kjenner den ikke.', array_merge($d, ['Lagre B2B → Kundegrupper (gruppen må være aktiv i Tellix).']));
        } else {
            $rader['fronten'] = amendo_ks_rad('ok', 'Det nettsiden får', 'Slik rabatt/kunde og /settings svarer for kontoen nå.', $d);
        }
    }

    // Org.nr og _b2b_status
    $orgnr = amendo_b2b_orgnr(get_user_meta($id, 'billing_org_number', true));
    $status = (string) get_user_meta($id, '_b2b_status', true);
    $tellix_orgnr = (string) ($k['orgnr'] ?? '');
    $soknad = amendo_b2b_orgnr(get_user_meta($id, '_orgnr_soknad', true));
    $d = ['Org.nr på kontoen: ' . ($orgnr ?: '—'), '_b2b_status: ' . ($status ?: '—'), 'Org.nr i Tellix: ' . ($tellix_orgnr ?: '—')];
    if ($soknad !== '') $d[] = 'Org.nr i søknaden: ' . $soknad;
    $godkjenn = $k && strlen($tellix_orgnr) === 9 ? amendo_ks_plan($id, 'godkjenn') : ['kan' => false];
    $rett = $godkjenn['kan'] ? 'godkjenn' : null;
    if ($status === 'avvist') {
        $rader['orgnr'] = amendo_ks_rad('feil', 'Org.nr og B2B-status', 'Søknaden er avvist. Behandle den i Søknader.', $d);
    } elseif ($status === 'godkjent' && strlen($orgnr) === 9 && ($tellix_orgnr === '' || $tellix_orgnr === $orgnr)) {
        $rader['orgnr'] = amendo_ks_rad('ok', 'Org.nr og B2B-status', 'Godkjent bedrift med org.nr ' . $orgnr . '.', $d);
    } elseif ($status === 'godkjent' && strlen($orgnr) === 9) {
        $rader['orgnr'] = amendo_ks_rad('feil', 'Org.nr og B2B-status', 'Godkjent med org.nr ' . $orgnr . ', men Tellix-kunden har ' . $tellix_orgnr . '.', $d, $rett, 'Godkjenn med org.nr fra Tellix');
    } elseif ($tellix_orgnr !== '' || $orgnr !== '' || $soknad !== '' || $status !== '') {
        $tekst = $status === 'godkjent' ? 'Godkjent, men uten gyldig org.nr.' : ($status === 'venter' ? 'Søknaden venter.' : 'Ikke godkjent som bedrift.');
        if ($tellix_orgnr === '') $d[] = 'Tellix-kunden har ikke org.nr: godkjenn i Søknader, eller legg inn org.nr i Tellix.';
        $rader['orgnr'] = amendo_ks_rad('feil', 'Org.nr og B2B-status', $tekst, $d, $rett, 'Godkjenn med org.nr fra Tellix');
    } else {
        $rader['orgnr'] = amendo_ks_rad('info', 'Org.nr og B2B-status', 'Privatkunde: ingen org.nr på kontoen eller i Tellix.', $d);
    }

    // Telefon på flere kontoer, og SMS-innloggingen
    $numre = amendo_ks_telefoner($id);
    if (!$numre) {
        $rader['telefon'] = amendo_ks_rad('info', 'Telefon', 'Ingen telefonnummer på kontoen.');
    } else {
        $feil = false;
        $d = [];
        $hvor_tekst = function(array $h) { return implode(', ', array_map(function($x) { return $x === 'dummy-e-post' ? 'e-posten (+47…@dummy.com)' : $x; }, array_unique($h))); };
        foreach ($numre as $nr => $hvor) {
            $kontoer = amendo_ks_kontoer_med_nr($nr);
            $otp = amendo_ks_otp_konto($nr);
            $andre = array_diff(array_keys($kontoer), [$id]);
            if ($andre) $feil = true;
            $linje = $nr . ' (' . $hvor_tekst($hvor) . ')';
            if ($andre) {
                $linje .= ' står også på ' . implode('; ', array_map(function($a) use ($kontoer, $hvor_tekst) {
                    $au = get_userdata($a);
                    $g = (string) get_user_meta($a, '_tellixGroupId', true);
                    return '#' . $a . ' ' . ($au ? $au->user_email : '') . ' i ' . $hvor_tekst($kontoer[$a]) . ', gruppe ' . ($g === '' ? '—' : $g);
                }, $andre));
            }
            $linje .= '. SMS-innlogging går til ' . ($otp === $id ? 'denne kontoen' : ($otp ? 'konto #' . $otp : 'en ny konto')) . '.';
            if ($otp !== $id) $feil = true;
            $d[] = $linje;
        }
        $rader['telefon'] = $feil
            ? amendo_ks_rad('feil', 'Telefon', 'Telefonnummeret står på flere kontoer, eller SMS-innloggingen går til en annen konto. Avgjør hvilken konto som er riktig, og fjern nummeret fra de andre.', $d)
            : amendo_ks_rad('ok', 'Telefon', 'Nummeret står bare på denne kontoen, og SMS-innloggingen går hit.', $d);
    }

    // Siste ordre
    $ordrer = function_exists('wc_get_orders') ? wc_get_orders(['customer_id' => $id, 'limit' => 1, 'orderby' => 'date', 'order' => 'DESC', 'type' => 'shop_order']) : [];
    $o = $ordrer[0] ?? null;
    if ($o) {
        $dato = $o->get_date_created();
        $type = (string) $o->get_meta('_leveringstype');
        $rader['ordre'] = amendo_ks_rad('info', 'Siste ordre', sprintf('#%s %s — %s, %s, %s.', $o->get_order_number(), $dato ? wp_date('d.m.Y H:i', $dato->getTimestamp()) : '', wc_get_order_status_name($o->get_status()), $o->get_payment_method_title() ?: $o->get_payment_method() ?: 'ukjent betaling', html_entity_decode(wp_strip_all_tags(wc_price($o->get_total())), ENT_QUOTES | ENT_HTML5, 'UTF-8')) . ($type !== '' ? ' Levering/henting: ' . $type . '.' : ''));
    } else {
        $rader['ordre'] = amendo_ks_rad('info', 'Siste ordre', 'Ingen ordrer på kontoen.');
    }

    return ['id' => $id, 'epost' => $u->user_email, 'navn' => $u->display_name, 'rader' => $rader];
}

// ── Admin ───────────────────────────────────────────────────────────────────

function amendo_ks_nokkel() {
    return 'amendo_ks_' . get_current_user_id();
}

function amendo_ks_tilstand() {
    $t = get_transient(amendo_ks_nokkel());
    return is_array($t) ? $t + ['q' => '', 'plan' => null, 'sist' => null] : ['q' => '', 'plan' => null, 'sist' => null];
}

const AMENDO_KS_MELDINGER = [
    'sokt'        => ['ok', ''],
    'ugyldig'     => ['feil', 'Skriv en e-postadresse eller et norsk telefonnummer.'],
    'vis'         => ['ok', 'Se over endringen under, og trykk Lagre.'],
    'kan_ikke'    => ['feil', 'Det er ingenting å rette her.'],
    'lagret'      => ['ok', 'Lagret. Sjekken under viser kontoen slik den er nå.'],
    'endret'      => ['feil', 'Kontoen, Tellix eller produktet er endret siden forhåndsvisningen. Ingenting er lagret — se over og prøv igjen.'],
    'utlopt'      => ['feil', 'Forhåndsvisningen er for gammel. Ingenting er lagret — trykk knappen på nytt.'],
    'avbrutt'     => ['ok', 'Avbrutt. Ingenting er lagret.'],
    'hentet'      => ['ok', 'Kundelista er hentet på nytt fra Tellix.'],
    'ikke_hentet' => ['feil', 'Fikk ikke hentet kundelista fra Tellix. Den forrige kopien står.'],
    'opptatt'     => ['feil', 'En annen lagring pågår. Prøv igjen om litt.'],
    'ukjent'      => ['feil', 'Ukjent handling.'],
];

add_action('admin_post_amendo_kundesjekk', function() {
    if (!current_user_can(amendo_settings_kapabilitet())) wp_die('Ingen tilgang', 403);
    check_admin_referer('amendo_kundesjekk');
    $p = wp_unslash($_POST);
    $h = is_scalar($p['ks'] ?? null) ? (string) $p['ks'] : '';
    $s = amendo_ks_tilstand();
    $svar = 'ukjent';
    if ($h === 'sok') {
        $q = substr(sanitize_text_field(is_scalar($p['ks_q'] ?? null) ? (string) $p['ks_q'] : ''), 0, 100);
        $s = ['q' => $q, 'plan' => null, 'sist' => null];
        $svar = amendo_ks_finn($q)['type'] === 'ugyldig' ? 'ugyldig' : 'sokt';
    } elseif ($h === 'hent') {
        $svar = amendo_tellix_api_tilgjengelig() && amendo_tellix_liste_hent(true) ? 'hentet' : 'ikke_hentet';
        $s['plan'] = null;
    } elseif (preg_match('/^vis:(\d+):(koble|gruppe|godkjenn|produkt)$/', $h, $m)) {
        $plan = amendo_ks_plan((int) $m[1], $m[2]);
        if ($plan['kan']) {
            $plan['nokkel'] = wp_generate_password(20, false);
            $plan['tid'] = time();
            $s['plan'] = $plan;
            $svar = 'vis';
        } else {
            $s['plan'] = null;
            $svar = 'kan_ikke';
        }
        $s['sist'] = null;
    } elseif ($h === 'lagre') {
        $plan = $s['plan'];
        $nokkel = is_scalar($p['ks_nokkel'] ?? null) ? (string) $p['ks_nokkel'] : '';
        if (!$plan || $nokkel === '' || !hash_equals((string) $plan['nokkel'], $nokkel)) {
            $svar = 'endret';
        } elseif (time() - (int) $plan['tid'] > AMENDO_KS_PLAN_GYLDIG) {
            $svar = 'utlopt';
        } elseif (!add_option('amendo_ks_las', (string) time(), '', false) && !(time() - (int) get_option('amendo_ks_las') > 120 && delete_option('amendo_ks_las') && add_option('amendo_ks_las', (string) time(), '', false))) {
            $svar = 'opptatt';
        } else {
            try {
                $na = amendo_ks_plan((int) $plan['bruker'], $plan['rett']);
                if (!$na['kan'] || $na['avtrykk'] !== $plan['avtrykk'] || $na['endringer'] !== $plan['endringer']) {
                    $svar = 'endret';
                } else {
                    amendo_ks_utfor($na);
                    $s['sist'] = ['bruker' => $na['bruker'], 'endringer' => $na['endringer']];
                    $svar = 'lagret';
                }
            } finally {
                delete_option('amendo_ks_las');
            }
        }
        $s['plan'] = null;
    } elseif ($h === 'avbryt') {
        $s['plan'] = null;
        $svar = 'avbrutt';
    }
    set_transient(amendo_ks_nokkel(), $s, HOUR_IN_SECONDS);
    wp_redirect(admin_url('admin.php?page=amendo-settings&kundesjekk=' . rawurlencode($svar) . '#b2b-kundesjekk'));
    exit;
});

add_action('amendo_admin_etter_skjema', function() {
    ?>
    <form id="amendo-kundesjekk" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('amendo_kundesjekk'); ?>
        <input type="hidden" name="action" value="amendo_kundesjekk">
    </form>
    <?php
});

/** Underfanen B2B → Kundesjekk. Sjekken kjøres bare rett etter et søk eller en handling (?kundesjekk=…). */
function amendo_ks_kort() {
    $s = amendo_ks_tilstand();
    $kode = sanitize_key((string) ($_GET['kundesjekk'] ?? ''));
    $melding = AMENDO_KS_MELDINGER[$kode] ?? null;
    $aktiv = $kode !== '' && $s['q'] !== '';
    $knapp = function($verdi, $tekst, $klasse = 'amendo-btn-secondary') {
        return '<button type="submit" form="amendo-kundesjekk" name="ks" value="' . esc_attr($verdi) . '" class="' . esc_attr($klasse) . '">' . esc_html($tekst) . '</button>';
    };
    $tegn = ['ok' => '✓', 'feil' => '✗', 'info' => 'i', 'av' => '–'];
    $vis_rad = function($navn, array $r, $bruker) use ($tegn, $knapp) {
        echo '<li class="ks-rad ks-' . esc_attr($r['status']) . '" data-rad="' . esc_attr($navn) . '"><span class="ks-tegn">' . esc_html($tegn[$r['status']]) . '</span> <strong>' . esc_html($r['tittel']) . ':</strong> ' . esc_html($r['tekst']);
        if ($r['detaljer']) {
            echo '<ul class="ks-detaljer">';
            foreach ($r['detaljer'] as $d) echo '<li>' . esc_html($d) . '</li>';
            echo '</ul>';
        }
        if ($r['rett']) echo '<p class="ks-rett">' . $knapp('vis:' . (int) $bruker . ':' . $r['rett'], $r['knapp']) . '</p>';
        echo '</li>';
    };
    ?>
    <div class="amendo-card" id="b2b-kundesjekk">
        <h2>Kundesjekk</h2>
        <p class="field-help">Skriv inn kundens e-post eller telefonnummer. Sjekken viser alt som avgjør om kunden får bestilt, og endrer ingenting. Røde rader som kan rettes har en knapp som først viser hva som endres. Ingen e-post sendes herfra.</p>
        <?php if ($melding && $melding[1] !== ''): ?>
            <div class="amendo-b2b-melding amendo-b2b-melding-<?php echo esc_attr($melding[0]); ?>" id="ks-melding"><?php echo esc_html($melding[1]); ?></div>
        <?php endif; ?>
        <p class="ks-sok">
            <input type="text" form="amendo-kundesjekk" name="ks_q" id="ks_q" class="regular-text" value="<?php echo esc_attr($s['q']); ?>" placeholder="navn@firma.no eller 912 34 567" autocomplete="off">
            <?php echo $knapp('sok', 'Sjekk', 'button button-primary'); ?>
        </p>
        <?php if (!$aktiv) { echo '</div>'; return; } ?>

        <?php
        $funn = amendo_ks_finn($s['q']);
        $liste = amendo_tellix_liste_les();
        ?>
        <p class="field-help ks-tellix-kopi">
            <?php if (!amendo_tellix_api_tilgjengelig()): ?>
                Tellix (amendo-core) er ikke tilgjengelig.
            <?php else: ?>
                Tellix-kundelista: <?php echo $liste ? esc_html(sprintf('%d kunder, hentet %s', count($liste['kunder']), wp_date('d.m.Y H:i', (int) $liste['hentet']))) : 'ikke hentet ennå'; ?>.
                <?php echo $knapp('hent', 'Hent ferske data fra Tellix'); ?>
            <?php endif; ?>
        </p>

        <?php if ($s['plan']): $plan = $s['plan']; ?>
        <div class="ks-plan" id="ks-plan">
            <h3>Dette endres<?php echo $plan['rett'] === 'produkt' ? '' : esc_html(' på konto #' . (int) $plan['bruker']); ?></h3>
            <table class="widefat striped ks-endringer">
                <thead><tr><th>Felt</th><th>Nå</th><th>Etter</th></tr></thead>
                <tbody>
                <?php foreach ($plan['endringer'] as $e): ?>
                    <tr data-felt="<?php echo esc_attr($e[0]); ?>"><td><?php echo esc_html($e[1]); ?></td><td><?php echo esc_html($e[2] === '' ? '—' : $e[2]); ?></td><td><?php echo esc_html($e[3] === '' ? '(fjernes)' : $e[3]); ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <input type="hidden" form="amendo-kundesjekk" name="ks_nokkel" value="<?php echo esc_attr($plan['nokkel']); ?>">
            <p class="b2b-knapper"><?php echo $knapp('lagre', 'Lagre', 'button button-primary'); ?> <?php echo $knapp('avbryt', 'Avbryt'); ?></p>
        </div>
        <?php endif; ?>

        <?php if ($s['sist']): ?>
        <div class="ks-sist" id="ks-sist">
            <p><strong>Lagret<?php echo (int) $s['sist']['bruker'] ? esc_html(' på konto #' . (int) $s['sist']['bruker']) : ''; ?>:</strong>
            <?php echo esc_html(implode(' · ', array_map(function($e) { return $e[1] . ': ' . ($e[2] === '' ? '—' : $e[2]) . ' → ' . ($e[3] === '' ? '(fjernet)' : $e[3]); }, $s['sist']['endringer']))); ?></p>
        </div>
        <?php endif; ?>

        <ul class="ks-rader ks-felles"><?php $vis_rad('levering', amendo_ks_levering(), 0); ?></ul>

        <?php if ($funn['type'] === 'ugyldig'): ?>
            <p class="ks-ingen">Skriv en e-postadresse eller et norsk telefonnummer.</p>
        <?php elseif (!$funn['ider']): ?>
            <p class="ks-ingen">Ingen konto med <?php echo esc_html($funn['type'] === 'telefon' ? 'telefonnummeret ' . $funn['nr'] : 'e-posten'); ?>.<?php if ($funn['type'] === 'telefon'): ?> SMS-innlogging med nummeret lager en ny konto.<?php endif; ?></p>
        <?php else: ?>
            <?php if (count($funn['ider']) > 1): ?>
                <p class="ks-flere amendo-advarsel">⚠ <?php echo esc_html(count($funn['ider']) . ' kontoer passer' . (count($funn['ider']) >= AMENDO_KS_MAKS_KONTOER ? ' (viser de ' . AMENDO_KS_MAKS_KONTOER . ' første)' : '') . '.'); ?></p>
            <?php endif; ?>
            <?php foreach ($funn['ider'] as $id): $r = amendo_ks_sjekk($id); if (!$r) continue; ?>
            <div class="ks-konto" data-bruker="<?php echo (int) $id; ?>">
                <h3><a href="<?php echo esc_url(get_edit_user_link($id)); ?>">#<?php echo (int) $id; ?> <?php echo esc_html($r['epost']); ?></a></h3>
                <ul class="ks-rader">
                    <?php foreach ($r['rader'] as $navn => $rad) $vis_rad($navn, $rad, $id); ?>
                </ul>
            </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
    <?php
}
