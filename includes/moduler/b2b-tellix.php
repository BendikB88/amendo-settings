<?php
/**
 * Kundegrupper og rabatt fra Tellix (1.4.14). Del av B2B-modulen: lastes bare
 * når B2B er på — se includes/moduler.php.
 *
 * Tellix snakkes med GJENNOM amendo-core 3.0.1 (must-use), aldri direkte.
 * Klassen er \Amendo\Customers, og metodene er public static:
 *     get_tellix_discounts()           [customerGroupId => stdClass {discountPercent,
 *                                       categories: [term_id => prosent]}], bare aktive
 *     get_tellix_customer_groups()     gruppenavnene (se under)
 * Og \Amendo\TellixAPI::call_API('v2/customer/list', …) for kundelista — se
 * «Oppslag» under. ⚠ IKKE search_customers(): den leter i en 8-timers kopi
 * av én side (1.4.16).
 *
 * ⚠⚠ get_tellix_customer_groups() LOGGER HELE TELLIX-SVARET til error_log.
 * Den kalles derfor bare når transienten med navnene er tom (høyst hver 12.
 * time), aldri per forespørsel. Navnene er pynt: uten dem er gruppe_navn null,
 * rabatten er den samme.
 *
 * ── Adapteren ─────────────────────────────────────────────────────────────
 * Alt som vet hvordan amendo-core ser ut, står i delen «Adapter» under. Resten
 * av fila ser bare den normaliserte formen:
 *     gruppe: [id => int, navn => string, prosent => float, kategorier => [term_id => float]]
 *     kunde:  [id => string, uuid => string, gruppe_id => int]
 *
 * Finnes ikke klassen eller metodene (class_exists/method_exists), gis INGEN
 * rabatt (begge satsene null), og B2B-fanen viser en advarsel. Det er den
 * trygge retningen: en kunde som ikke får rabatt ringer, en rabatt som gis feil
 * koster penger.
 *
 * ── Hvem får hva (1.4.17) ──────────────────────────────────────────────────
 * Rabatten er alltid Tellix-satsene ({prosent, kategorier}). «Hvor gjelder
 * rabatten» i B2B → Kundegrupper avgjør om den havner i `nettbutikk`, i
 * `helsebygget` eller ingen av dem — se b2b-kundegrupper.php. Har varens
 * kategori egen sats, gjelder den, ellers gruppens (som get_product_discount i
 * amendo-core). Vi sender begge; frontenden velger per vare.
 *
 * ⚠⚠ Er verken kundegruppene eller den gamle Helsebygget-lista LAGRET, svarer
 * rabattrutene 503. Ellers ville NAV-gruppene fått rabatten i hele
 * nettbutikken den dagen B2B ble slått på.
 *
 * ── Hvorfor rabatt/kunde alltid spør Tellix ───────────────────────────────
 * amendo-core setter `_tellixGroupId` én gang: set_current_user hopper over
 * kunder som alt har `_tellixCustomerId`. En kunde som senere flyttes til en
 * gruppe i Tellix (nye NAV-ansatte) blir stående med 0. Rutene slår derfor opp
 * på nytt og skriver gruppen tilbake når Tellix har kunden. Feltene tømmes
 * ALDRI når oppslaget feiler eller ikke finner noe.
 *
 * ⚠ Ingen kundedata eller Tellix-svar i loggen — bare tid.
 */

if (!defined('ABSPATH')) exit;

const AMENDO_TELLIX_KLASSE          = 'Amendo\Customers';
const AMENDO_TELLIX_NAVN_LAGRES     = 12 * HOUR_IN_SECONDS;
const AMENDO_TELLIX_TLF_GRENSE      = 10;
const AMENDO_TELLIX_TLF_VINDU       = 15 * MINUTE_IN_SECONDS;
/** Siste kjente gode rabattliste fra Tellix (1.4.45): ['tid' => …, 'grupper' => …]. */
const AMENDO_TELLIX_GRUPPER_KOPI    = 'amendo_tellix_grupper_kopi';
/** Versjonen kopien sist ble fylt for — så aktivering og oppgradering fyller den. */
const AMENDO_TELLIX_KOPI_VERSJON    = 'amendo_tellix_kopi_versjon';
/** Timesjobben som holder kopien fersk. */
const AMENDO_TELLIX_GRUPPER_JOBB    = 'amendo_tellix_grupper_jobb';

// 1.4.28: `_tellixGroupId` kan skrives og leses via wc/v3/customers (garcon-b2b
// sin settTellixGruppe() og invitasjonen). Se includes/kundefelter.php.
add_filter('amendo_rest_kundefelter', function($felt) {
    $felt[] = '_tellixGroupId';
    return $felt;
});

// ── Adapter mot amendo-core ─────────────────────────────────────────────────

/** Rabattene (Customers) og kundelista (TellixAPI) må begge finnes i amendo-core. */
function amendo_tellix_tilgjengelig() {
    return class_exists(AMENDO_TELLIX_KLASSE)
        && method_exists(AMENDO_TELLIX_KLASSE, 'get_tellix_discounts')
        && amendo_tellix_api_tilgjengelig();
}

/** Felt fra stdClass eller array, eller null. */
function amendo_tellix_felt($rad, $navn) {
    if (is_object($rad)) $rad = get_object_vars($rad);
    if (!is_array($rad) || !array_key_exists($navn, $rad)) return null;
    return $rad[$navn];
}

/** Kategorisatser som [term_id => prosent]. */
function amendo_tellix_kategorier($raa) {
    if (is_object($raa)) $raa = get_object_vars($raa);
    $ut = [];
    foreach (is_array($raa) ? $raa : [] as $term => $pst) {
        if (is_numeric($term) && (int) $term > 0 && is_numeric($pst)) $ut[(int) $term] = (float) $pst;
    }
    return $ut;
}

/**
 * Gruppenavnene [id => navn], fra transienten. get_tellix_customer_groups()
 * kalles bare når den er tom — se toppen. Feiler kallet, lagres en tom liste
 * i en time, så det ikke prøves på nytt i hver forespørsel.
 */
function amendo_tellix_gruppenavn() {
    $lagret = get_transient('amendo_tellix_gruppenavn');
    if (is_array($lagret)) return $lagret;
    $navn = [];
    if (class_exists(AMENDO_TELLIX_KLASSE) && method_exists(AMENDO_TELLIX_KLASSE, 'get_tellix_customer_groups')) {
        try {
            $raa = call_user_func([AMENDO_TELLIX_KLASSE, 'get_tellix_customer_groups']);
            foreach (is_array($raa) ? $raa : [] as $nokkel => $g) {
                if (is_scalar($g)) {
                    if (is_numeric($nokkel)) $navn[(int) $nokkel] = (string) $g;
                    continue;
                }
                $id = amendo_tellix_felt($g, 'customerGroupId') ?? amendo_tellix_felt($g, 'id') ?? (is_numeric($nokkel) ? $nokkel : null);
                $n  = amendo_tellix_felt($g, 'name') ?? amendo_tellix_felt($g, 'customerGroupName');
                if (is_numeric($id) && is_string($n)) $navn[(int) $id] = $n;
            }
        } catch (Throwable $e) {
            amendo_tellix_logg('get_tellix_customer_groups feilet (' . get_class($e) . ')');
        }
    }
    set_transient('amendo_tellix_gruppenavn', $navn, $navn ? AMENDO_TELLIX_NAVN_LAGRES : HOUR_IN_SECONDS);
    return $navn;
}

/*
 * ── RABATTLISTA FRA TELLIX, MED SISTE KJENTE GODE KOPI (1.4.45) ────────────
 *
 * Fram til 1.4.44 var dette ett live Tellix-kall per forespørsel, uten noe å
 * falle tilbake på. Feilet eller tømtes kallet, ble `$g` null i
 * `amendo_tellix_svar()`, og da forsvant BÅDE `gruppe_navn` OG satsen:
 * `rabatt/telefon` svarte 200 med `gruppe_id: 4` og `helsebygget: null`, selv
 * om gruppen har 40 % på kategoriene 187/162/262.
 *
 * ⚠⚠ DET TRAFF FRONTENDEN TO GANGER. `/settings` bygger `kundegruppe_config`
 * av NØYAKTIG samme liste, så reserven frontenden faller tilbake på var tom i
 * samme øyeblikk som ruten sviktet. Målt på garcon.no 20.11.2026: nr.
 * 93644327 kl. 09:44 ga `helsebygget: null` etter et Tellix-kall på 1870 ms;
 * neste kall svarte riktig på 4 ms. Feilen kommer og går og kan treffe hvem
 * som helst — den sier ingenting om kunden.
 *
 * ⚠⚠ FAIL-CLOSED UTEN KOPI. Finnes ingen lagret kopi, svarer vi som før: tom
 * liste, og satsen blir `null`. En butikk som aldri har fått svar fra Tellix
 * skal ikke få en oppdiktet rabatt.
 *
 * ⚠⚠ IKKE `amendo_helsebygget_grupper` SOM RESERVE. Den gamle lista sier
 * `{"4": 40}` — 40 % på ALT. Den nye modellen for gruppe 4 er 0 % i grunnsats
 * og 40 % på tre kategorier. Faller vi tilbake på den, gir vi rabatt på hele
 * sortimentet. Heller ingen rabatt enn for mye.
 *
 * ⚠ Kopien venter ikke på at en kunde gjør et oppslag: den fylles ved
 * aktivering og oppgradering, og friskes av timesjobben under.
 */

/** Aktive grupper fra Tellix, normalisert og nøklet på ID. Én gang per forespørsel. */
function amendo_tellix_grupper() {
    static $svar = null;
    if ($svar !== null) return $svar;
    $svar = [];
    if (!amendo_tellix_tilgjengelig()) return $svar;
    $lest = amendo_tellix_grupper_les();
    // 1.4.50: begge teller som feil for fristen i rabatt/telefon.
    if (!$lest) amendo_tellix_frist_feil();
    if ($lest === null) return $svar = amendo_tellix_grupper_kopi('oppslaget feilet');
    if (!$lest)         return $svar = amendo_tellix_grupper_kopi('tomt svar');
    amendo_tellix_grupper_lagre($lest);
    return $svar = $lest;
}

/**
 * Ett ferskt kall mot Tellix. `null` = kallet feilet, `[]` = tomt svar.
 *
 * ⚠ Egen funksjon fordi `amendo_tellix_grupper()` memoiserer: timesjobben skal
 * lese FERSKT, også når noe annet i samme forespørsel alt har spurt.
 */
function amendo_tellix_grupper_les() {
    try {
        $raa = call_user_func([AMENDO_TELLIX_KLASSE, 'get_tellix_discounts']);
    } catch (Throwable $e) {
        amendo_tellix_logg('get_tellix_discounts feilet (' . get_class($e) . ')');
        amendo_tellix_frist_feil();
        return null;
    }
    if (!is_array($raa) || !$raa) return [];
    $ut   = [];
    $navn = amendo_tellix_gruppenavn();
    foreach ($raa as $id => $g) {
        if (!is_numeric($id) || (int) $id <= 0) continue;
        $ut[(int) $id] = [
            'id'         => (int) $id,
            'navn'       => (string) ($navn[(int) $id] ?? ''),
            'prosent'    => (float) (amendo_tellix_felt($g, 'discountPercent') ?? 0),
            'kategorier' => amendo_tellix_kategorier(amendo_tellix_felt($g, 'categories')),
        ];
    }
    return $ut;
}

/** Kopien slik den er lagret: ['tid' => unixtid, 'grupper' => [...]]. */
function amendo_tellix_kopi_les() {
    $raa  = get_option(AMENDO_TELLIX_GRUPPER_KOPI, '');
    $data = is_array($raa) ? $raa : json_decode((string) $raa, true);
    if (!is_array($data)) return ['tid' => 0, 'grupper' => []];
    return [
        'tid'     => (int) ($data['tid'] ?? 0),
        'grupper' => is_array($data['grupper'] ?? null) ? $data['grupper'] : [],
    ];
}

/** Når ble kopien sist bekreftet mot Tellix? 0 = aldri. Vises i admin. */
function amendo_tellix_kopi_tid() {
    return amendo_tellix_kopi_les()['tid'];
}

/** Gruppene fra kopien, normalisert som et ferskt svar. Tom liste = fail-closed. */
function amendo_tellix_grupper_kopi($grunn, $logg = true) {
    $data = amendo_tellix_kopi_les()['grupper'];
    if (!$data) {
        if ($logg) amendo_tellix_logg("gruppelista: $grunn, og ingen lagret kopi — svarer uten satser");
        return [];
    }
    $ut = [];
    foreach ($data as $id => $g) {
        if (!is_array($g) || (int) $id <= 0) continue;
        $ut[(int) $id] = [
            'id'         => (int) $id,
            'navn'       => (string) ($g['navn'] ?? ''),
            'prosent'    => (float) ($g['prosent'] ?? 0),
            'kategorier' => is_array($g['kategorier'] ?? null) ? $g['kategorier'] : [],
        ];
    }
    if ($logg) amendo_tellix_logg("gruppelista: $grunn — bruker siste kjente kopi (" . count($ut) . ' grupper)');
    return $ut;
}

/**
 * Lagrer kopien — men BARE når lista faktisk har endret seg.
 *
 * ⚠⚠ UTEN SAMMENLIGNINGEN BLIR DETTE EN SKRIVING PER FORESPØRSEL. Hver
 * sidevisning som leser rabatten ville skrevet en option, og en option-skriving
 * tømmer objektcachen for alle. Rabattlista endrer seg noen ganger i året.
 *
 * ⚠ `$bekreft` er for de DELIBERATE oppfriskningene (timesjobben, aktivering,
 * oppgradering): de skriver tiden selv om lista er uendret, for det er den
 * tiden admin viser. Forespørsler utenfra setter den aldri — ellers var vi
 * tilbake til en skriving per oppslag.
 *
 * ⚠ Nøklene sorteres før sammenligningen: Tellix kan svare i vilkårlig
 * rekkefølge, og to like lister i ulik rekkefølge ville ellers sett ut som en
 * endring hver eneste gang.
 */
function amendo_tellix_grupper_lagre(array $grupper, $bekreft = false) {
    if (!$grupper) return false;
    ksort($grupper, SORT_NUMERIC);
    foreach ($grupper as &$g) {
        if (is_array($g['kategorier'] ?? null)) ksort($g['kategorier'], SORT_NUMERIC);
    }
    unset($g);
    $lagret = amendo_tellix_kopi_les();
    $likt   = wp_json_encode($lagret['grupper']) === wp_json_encode($grupper);
    if ($likt && !$bekreft) return false;
    $ny = wp_json_encode(['tid' => time(), 'grupper' => $grupper]);
    if (!is_string($ny)) return false;
    // ⚠ autoload `false`: kopien leses bare når Tellix svikter, og av admin.
    update_option(AMENDO_TELLIX_GRUPPER_KOPI, $ny, false);
    amendo_tellix_logg('gruppelista: kopien ' . ($likt ? 'bekreftet' : 'oppdatert') . ' (' . count($grupper) . ' grupper)');
    return true;
}

/**
 * Henter lista ferskt og bekrefter kopien. Timesjobben, aktivering og
 * oppgradering bruker denne.
 *
 * ⚠ Et feilet kall rører IKKE kopien. Da står den forrige, og tiden i admin
 * blir stående — som er nettopp signalet om at noe er galt med Tellix.
 */
function amendo_tellix_grupper_frisk($grunn) {
    if (!amendo_tellix_tilgjengelig()) return false;
    $lest = amendo_tellix_grupper_les();
    if (!$lest) {
        amendo_tellix_logg("gruppelista: oppfriskning ($grunn) ga ingenting — kopien står urørt");
        return false;
    }
    amendo_tellix_grupper_lagre($lest, true);
    return true;
}

// Timesjobben, og én oppfriskning ved aktivering og oppgradering.
add_action(AMENDO_TELLIX_GRUPPER_JOBB, function() { amendo_tellix_grupper_frisk('planlagt jobb'); });

add_action('init', 'amendo_tellix_grupper_oppstart');

/**
 * ⚠ Oppfriskningen ved ny versjon gjøres som en ENGANGSJOBB, ikke her og nå:
 * `init` kjører på en hvilken som helst forespørsel, og en tilfeldig kunde
 * skal ikke vente på et Tellix-kall på 1870 ms. WP-cron plukker den opp på
 * neste sidevisning.
 */
function amendo_tellix_grupper_oppstart() {
    if (!wp_next_scheduled(AMENDO_TELLIX_GRUPPER_JOBB)) {
        wp_schedule_event(time() + 60, 'hourly', AMENDO_TELLIX_GRUPPER_JOBB);
    }
    if ((string) get_option(AMENDO_TELLIX_KOPI_VERSJON, '') === AMENDO_SETTINGS_VERSION) return;
    update_option(AMENDO_TELLIX_KOPI_VERSJON, AMENDO_SETTINGS_VERSION, false);
    wp_schedule_single_event(time(), AMENDO_TELLIX_GRUPPER_JOBB);
}

// ── Oppslag: vår egen kopi av kundelista (1.4.16) ───────────────────────────
//
// ⚠⚠ IKKE amendo-core sin search_customers(). Den leter i
// get_tellix_customers(), som henter ÉN side (limit =
// AMENDO_CUSTOMER_SYNC_SIZE) og mellomlagrer den i 8 timer. En kunde som
// registreres eller flyttes i Tellix, får da feil rabatt i opptil 8 timer, og
// kunder etter grensen finnes aldri.
//
// Tellix-API-et har ikke noe oppslag på telefon eller e-post: amendo-core
// bruker bare v2/customer/list (offset/limit) og v3/customer/view (på
// customerId), og ingenting vi har tilgang til viser at customer/list
// filtrerer. Derfor holder vi en egen kopi av HELE lista (alle sider, offset/
// limit til tom side), hentet med \Amendo\TellixAPI::call_API():
//   - aldri eldre enn 5 minutter;
//   - finnes ikke kunden, hentes den på nytt med en gang hvis kopien er eldre
//     enn 30 sekunder (en kunde som nettopp er registrert, kan handle med
//     riktig rabatt med én gang);
//   - maks én full henting per 30 sekunder for hele butikken (atomisk lås i
//     databasen), uansett hvor mange som logger inn samtidig.
// Feiler en side, beholdes den forrige kopien hel — aldri en halv liste.
//
// Kopien ligger i optionen amendo_tellix_kundeliste (ikke autoload), med bare
// feltene vi trenger. Den logges aldri; loggen får bare antall og tid.

const AMENDO_TELLIX_LISTE_MAKS_ALDER = 5 * MINUTE_IN_SECONDS;
const AMENDO_TELLIX_LISTE_PAUSE      = 30;
const AMENDO_TELLIX_SIDE             = 1000;

function amendo_tellix_api_tilgjengelig() {
    return class_exists('Amendo\\TellixAPI') && method_exists('Amendo\\TellixAPI', 'call_API');
}

/** +47XXXXXXXX, eller '' når det ikke er et norsk mobil-/fastnummer. Til nummer kunden skriver inn. */
function amendo_tellix_telefon($nr) {
    $siffer = preg_replace('/\D/', '', (string) $nr);
    if (strlen($siffer) === 12 && strpos($siffer, '0047') === 0) $siffer = substr($siffer, 4);
    if (strlen($siffer) === 10 && strpos($siffer, '47') === 0) $siffer = substr($siffer, 2);
    return strlen($siffer) === 8 ? '+47' . $siffer : '';
}

/** Telefonnummer fra Tellix renset som amendo-core gjør det: siste åtte sifre. */
function amendo_tellix_telefon_fra_tellix($nr) {
    $siffer = ltrim(preg_replace('/\D/', '', (string) $nr), '0');
    return strlen($siffer) >= 8 ? '+47' . substr($siffer, -8) : '';
}

/**
 * E-post til sammenligning: uten mellomrom (også hardt mellomrom og usynlige
 * tegn) og med små bokstaver. Tellix og WordPress skriver den ulikt — på
 * garcon.no «Kk@eidel.no» i Tellix og «kk@eidel.no» i WordPress (1.4.17).
 */
function amendo_tellix_epost($e) {
    $e = (string) $e;
    $u = preg_replace('/[\s\x{00A0}\x{200B}-\x{200D}\x{2060}\x{FEFF}]+/u', '', $e);
    // Ugyldig UTF-8: preg_replace med /u gir null.
    $e = $u === null ? preg_replace('/\s+/', '', $e) : $u;
    return function_exists('mb_strtolower') ? mb_strtolower($e, 'UTF-8') : strtolower($e);
}

function amendo_tellix_logg($melding) {
    if (function_exists('wc_get_logger')) wc_get_logger()->info($melding, ['source' => 'amendo-tellix']);
}

/**
 * Gruppen til én kunde i Tellix-svaret (1.4.19): int over 0, 0 når et
 * gruppefelt FINNES og er tomt (null, '', 0), eller null når gruppen ikke er
 * kjent (feltet mangler eller har en verdi vi ikke forstår).
 *
 * ⚠⚠ Det rå svaret fra v2/customer/list har `customerGroupId`, amendo-core sin
 * liste (get_tellix_customers/search_customers) har `groupId`. Vi leser begge.
 * På garcon.no (1.4.17) fikk en koblet kunde med gruppe 1 i Tellix
 * `_tellixGroupId` = 0: et felt som mangler ble lest som «ingen gruppe».
 * Det er ikke det samme — se amendo_tellix_oppdater_bruker().
 */
function amendo_tellix_gruppe_fra_rad($k) {
    $tomt = false;
    foreach (['customerGroupId', 'groupId'] as $felt) {
        if (is_object($k) ? !property_exists($k, $felt) : !(is_array($k) && array_key_exists($felt, $k))) continue;
        $v = amendo_tellix_felt($k, $felt);
        if (is_numeric($v) && (int) $v > 0) return (int) $v;
        if ($v === null || $v === '' || (is_numeric($v) && (int) $v === 0)) $tomt = true;
    }
    return $tomt ? 0 : null;
}

/**
 * Org.nummeret (bare sifre) til én kunde i Tellix-svaret, eller ''. Til
 * oppslaget ved B2B-godkjenning (1.4.22, b2b-tellix-kunder.php).
 *
 * ⚠ Feltnavnet i v2/customer/list er ikke bekreftet. Sync-pluginen SENDER
 * `orgNumber`, så det prøves først, så andre kjente navn, og til slutt et
 * hvilket som helst felt med «org» i navnet som har nøyaktig ni sifre. Har
 * lista ingen org.nr i det hele tatt, oppretter godkjenningen ingen kunde
 * på egen hånd — se amendo_b2b_tellix_en().
 * Kopier fra før 1.4.22 (format < 3) har ikke feltet, men godkjenningen
 * henter alltid lista på nytt.
 */
function amendo_tellix_orgnr_fra_rad($k) {
    $siffer = function($v) { return is_scalar($v) ? preg_replace('/\D/', '', (string) $v) : ''; };
    foreach (['orgNumber', 'organizationNumber', 'organisationNumber', 'orgNo', 'orgNr', 'orgnr'] as $felt) {
        $s = $siffer(amendo_tellix_felt($k, $felt));
        if ($s !== '') return $s;
    }
    foreach ((is_object($k) ? get_object_vars($k) : (is_array($k) ? $k : [])) as $navn => $v) {
        if (stripos((string) $navn, 'org') !== false && strlen($s = $siffer($v)) === 9) return $s;
    }
    return '';
}

/**
 * Kopien: ['hentet' => tid, 'kunder' => [...]], eller null.
 * Kopier fra før 1.4.19 (uten 'format') skrev 0 også når gruppefeltet
 * manglet. Der er 0 derfor «ukjent» (null), aldri «ingen gruppe».
 */
function amendo_tellix_liste_les() {
    $data = get_option('amendo_tellix_kundeliste', null);
    if (!(is_array($data) && isset($data['hentet'], $data['kunder']) && is_array($data['kunder']))) return null;
    if ((int) ($data['format'] ?? 0) < 2) {
        foreach ($data['kunder'] as &$k) {
            if (is_array($k) && (int) ($k['gruppe_id'] ?? 0) <= 0) $k['gruppe_id'] = null;
        }
        unset($k);
    }
    return $data;
}

/**
 * Tar låsen for en full henting: true bare for ÉN forespørsel per 30
 * sekunder for hele butikken. Atomisk i databasen, så to samtidige
 * innlogginger ikke henter lista hver sin gang.
 */
function amendo_tellix_liste_las() {
    global $wpdb;
    add_option('amendo_tellix_liste_las', '0', '', false);
    $naa = time();
    $tatt = $wpdb->query($wpdb->prepare(
        "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = 'amendo_tellix_liste_las' AND option_value <= %s",
        (string) $naa, (string) ($naa - AMENDO_TELLIX_LISTE_PAUSE)
    ));
    wp_cache_delete('amendo_tellix_liste_las', 'options');
    return $tatt === 1;
}

/**
 * Henter hele lista fra Tellix og lagrer kopien. Returnerer true når den ble
 * hentet. Gjør ingenting (false) når låsen er tatt, eller når Tellix svarer
 * feil på en side — da står den forrige kopien.
 */
function amendo_tellix_liste_hent($tving = false) {
    // $tving (1.4.22): godkjenning i B2B må se lista slik den er NÅ, ellers
    // kan en kunde som finnes bli opprettet på nytt. Låsen tas likevel, så
    // andre forespørsler ikke henter igjen med en gang.
    if (!amendo_tellix_api_tilgjengelig()) return false;
    if (!amendo_tellix_liste_las() && !$tving) return false;
    $start  = microtime(true);
    $side   = max(1, (int) apply_filters('amendo_tellix_side', AMENDO_TELLIX_SIDE));
    $kunder = [];
    $offset = 0;
    for ($i = 0; $i < 1000; $i++) {
        try {
            $r = call_user_func(['Amendo\\TellixAPI', 'call_API'], 'v2/customer/list', ['offset' => $offset, 'limit' => $side], 'GET');
        } catch (Throwable $e) {
            amendo_tellix_logg('kundelista: Tellix feilet (' . get_class($e) . ') — beholder forrige kopi');
            amendo_tellix_frist_feil();
            return false;
        }
        if (!is_object($r) || !isset($r->customers) || !is_array($r->customers)) {
            amendo_tellix_logg('kundelista: uventet svar fra Tellix på side ' . ($i + 1) . ' — beholder forrige kopi');
            amendo_tellix_frist_feil();
            return false;
        }
        if (!$r->customers) break;
        foreach ($r->customers as $k) {
            // Som amendo-core: bare aktive, ikke slettede.
            if (empty($k->isActive) || !empty($k->isDeleted)) continue;
            $kunder[] = [
                'id'        => (string) ($k->customerId ?? ''),
                'uuid'      => (string) ($k->customerUuid ?? ''),
                'gruppe_id' => amendo_tellix_gruppe_fra_rad($k),
                'navn'      => trim((string) ($k->name ?? '')),
                'epost'     => amendo_tellix_epost($k->email ?? ''),
                'telefon'   => amendo_tellix_telefon_fra_tellix($k->phoneNumber ?? ''),
                'orgnr'     => amendo_tellix_orgnr_fra_rad($k),
            ];
        }
        $offset += count($r->customers);
    }
    update_option('amendo_tellix_kundeliste', ['hentet' => time(), 'format' => 3, 'kunder' => $kunder], false);
    amendo_tellix_logg(sprintf('kundelista hentet: %d kunder, %d sider, %.1f s', count($kunder), $i, microtime(true) - $start));
    return true;
}

/**
 * Leter i kopien. Kobling (ID/UUID) foran telefon foran e-post.
 *
 * ⚠⚠ Samme telefonnummer kan stå på flere Tellix-kunder (1.4.20). Før tok vi
 * den første, uten å se på gruppen: et Helsebygget-nummer som også stod på en
 * kunde uten gruppe, kunne gi 0 % rabatt. Nå samles alle treffene på telefon,
 * og amendo_tellix_velg() avgjør. Kan den ikke avgjøre, prøves e-posten, og
 * ellers er svaret 'via' => 'tvetydig' uten kunde: ingen gruppe, og brukeren
 * kobles ikke til en tilfeldig av dem. Oppslag på ID og UUID er som før.
 * `helsebygget_foran` i $s: se amendo_tellix_velg().
 */
function amendo_tellix_let(array $liste, array $s) {
    $id    = (string) ($s['id'] ?? '');
    $uuid  = (string) ($s['uuid'] ?? '');
    $epost = amendo_tellix_epost($s['epost'] ?? '');
    $tlf   = array_values(array_filter((array) ($s['telefoner'] ?? [])));
    $koblet = ($id !== '' && $id !== '0') || ($uuid !== '' && $uuid !== '0');
    if ($koblet) {
        foreach ($liste as $k) {
            if (($id !== '' && $id !== '0' && $k['id'] === $id) || ($uuid !== '' && $uuid !== '0' && $k['uuid'] === $uuid)) {
                return ['kunde' => $k, 'via' => 'kobling'];
            }
        }
    }
    $treff = [];
    foreach ($tlf as $t) {
        foreach ($liste as $k) if ($k['telefon'] !== '' && $k['telefon'] === $t) $treff[$k['id'] . '|' . $k['uuid']] = $k;
    }
    if ($treff) {
        $k = amendo_tellix_velg(array_values($treff), !empty($s['helsebygget_foran']));
        if ($k) return ['kunde' => $k, 'via' => 'kontakt'];
    }
    if ($epost !== '') {
        // Renset også her: kopien kan være lagret av 1.4.16, med bare trim().
        foreach ($liste as $k) if ($k['epost'] !== '' && amendo_tellix_epost($k['epost']) === $epost) return ['kunde' => $k, 'via' => 'kontakt'];
    }
    return $treff ? ['kunde' => null, 'via' => 'tvetydig'] : null;
}

/**
 * Ett av treffene på telefon, eller null når det ikke kan avgjøres:
 *   - ett treff: det, som før;
 *   - bare ett av dem har gruppe over 0 (eller alle med gruppe har samme): det;
 *   - ulike grupper: med $helsebygget_foran (rabatt/telefon, Helsebygget-
 *     innloggingen) den ene gruppen med «Hvor gjelder rabatten» = Bare
 *     Helsebygget; ellers null — ingen gruppe, som amendo_tellix_gruppe_fra_wp();
 *   - ingen av dem har gruppe: null.
 */
function amendo_tellix_velg(array $treff, $helsebygget_foran) {
    if (count($treff) === 1) return $treff[0];
    $grupper = [];
    foreach ($treff as $k) {
        $g = (int) ($k['gruppe_id'] ?? 0);
        if ($g > 0 && !isset($grupper[$g])) $grupper[$g] = $k;
    }
    if (count($grupper) === 1) return reset($grupper);
    if ($grupper && $helsebygget_foran && function_exists('amendo_kg_innstilling')) {
        $helse = [];
        foreach ($grupper as $g => $k) if (amendo_kg_innstilling($g)['gjelder'] === 'helsebygget') $helse[] = $k;
        if (count($helse) === 1) return $helse[0];
    }
    return null;
}

/**
 * Finn Tellix-kunden. $s: id, uuid, epost, telefoner (+47XXXXXXXX).
 * Returnerer ['kunde' => [...], 'via' => 'kobling'|'kontakt'], ['kunde' =>
 * null, 'via' => 'tvetydig'] (flere kunder på nummeret, se amendo_tellix_let)
 * eller null.
 */
function amendo_tellix_finn(array $s) {
    if (!amendo_tellix_api_tilgjengelig()) return null;
    $data = amendo_tellix_liste_les();
    if (!$data || time() - (int) $data['hentet'] > AMENDO_TELLIX_LISTE_MAKS_ALDER) {
        if (amendo_tellix_liste_hent()) $data = amendo_tellix_liste_les();
    }
    if (!$data) return null;
    $treff = amendo_tellix_let($data['kunder'], $s);
    if ($treff) return $treff;
    // Ikke funnet: kanskje registrert akkurat nå. Hent på nytt hvis kopien er
    // eldre enn 30 sekunder (og låsen tillater det).
    if (time() - (int) $data['hentet'] > AMENDO_TELLIX_LISTE_PAUSE && amendo_tellix_liste_hent()) {
        $data = amendo_tellix_liste_les();
        return $data ? amendo_tellix_let($data['kunder'], $s) : null;
    }
    return null;
}

/**
 * Slå opp WordPress-brukeren i Tellix og skriv det Tellix vet tilbake.
 * Returnerer gruppe-ID-en som gjelder (0 = ingen gruppe).
 *
 * ⚠⚠ Tellix er sannheten for en KOBLET kunde (1.4.16): har brukeren
 * `_tellixCustomerId` eller `_tellixCustomerUuId`, og Tellix har den kunden,
 * gjelder Tellix-gruppen — også når den er tom. Da settes 0.
 * ⚠⚠ «Tom» betyr at Tellix-svaret HAR et gruppefelt som er tomt (1.4.19).
 * Mangler feltet (gruppe_id null), skrives ingenting, og den lagrede gruppen
 * gjelder — se amendo_tellix_gruppe_fra_rad().
 * Er treffet bare på telefon eller e-post, skrives aldri en gruppe over 0 ned
 * til 0: `_tellixGroupId` kan være satt for hånd. Kunde-ID og UUID skrives
 * likevel, så kunden er koblet neste gang.
 * Finnes ikke kunden i Tellix, eller er telefonnummeret tvetydig (1.4.20),
 * gjelder `_tellixGroupId` på brukeren hvis den er over 0 (1.4.15), og
 * ingenting skrives.
 *
 * $skriv (1.4.50): false = samme oppslag og samme svar, men ingenting skrives
 * på brukeren. Bare Kundesjekk (b2b-kundesjekk.php) sender false; alle andre
 * kaller uten, og får nøyaktig det samme som før.
 */
function amendo_tellix_oppdater_bruker($bruker_id, $skriv = true) {
    $p = amendo_tellix_bruker_plan($bruker_id);
    if (!$p) return null;
    if ($skriv) amendo_tellix_bruker_skriv($bruker_id, $p);
    return $p['gruppe'];
}

/** Skriver planen fra amendo_tellix_bruker_plan() på brukeren, i samme rekkefølge som før. */
function amendo_tellix_bruker_skriv($bruker_id, array $p) {
    foreach ($p['meta'] as $nokkel => $verdi) update_user_meta((int) $bruker_id, $nokkel, $verdi);
}

/**
 * Oppslaget i amendo_tellix_oppdater_bruker(), uten å skrive (1.4.50):
 * ['gruppe' => int, 'meta' => [nøkkel => verdi som skal skrives]], eller null
 * for ukjent bruker. Delt ut så rabatt/kunde kan la være å skrive når Tellix
 * ikke svarte innen fristen — se «Tidsgrense for rabatt/telefon og rabatt/kunde».
 */
function amendo_tellix_bruker_plan($bruker_id) {
    $u = get_userdata((int) $bruker_id);
    if (!$u) return null;
    $meta = [];
    $treff = amendo_tellix_finn([
        'id'        => (string) get_user_meta($u->ID, '_tellixCustomerId', true),
        'uuid'      => (string) get_user_meta($u->ID, '_tellixCustomerUuId', true),
        'epost'     => $u->user_email,
        'telefoner' => array_values(array_unique(array_filter([
            amendo_tellix_telefon(get_user_meta($u->ID, 'billing_phone', true)),
            amendo_tellix_telefon(get_user_meta($u->ID, '_amendo_otp_match', true)),
        ]))),
    ]);
    if ($treff && $treff['kunde']) {
        $k = $treff['kunde'];
        if ($k['id'] !== '') $meta['_tellixCustomerId'] = $k['id'];
        if ($k['uuid'] !== '') $meta['_tellixCustomerUuId'] = $k['uuid'];
        if ($k['gruppe_id'] !== null && ($treff['via'] === 'kobling' || $k['gruppe_id'] > 0)) {
            $meta['_tellixGroupId'] = (string) $k['gruppe_id'];
            return ['gruppe' => $k['gruppe_id'], 'meta' => $meta];
        }
    }
    // Her skrives aldri _tellixGroupId, så den lagrede kan leses før skrivingen.
    $lagret = get_user_meta($u->ID, '_tellixGroupId', true);
    return ['gruppe' => is_numeric($lagret) && (int) $lagret > 0 ? (int) $lagret : 0, 'meta' => $meta];
}

/**
 * Fornavn, etternavn og e-post fra Tellix-kunden, til rabatt/telefon.
 * Navnet deles på siste mellomrom: siste ord er etternavnet. E-post som er
 * tom eller slutter på @dummy.com (amendo-core sin plassholder) blir null.
 */
function amendo_tellix_kontakt(?array $k) {
    $navn = $k ? preg_replace('/\s+/', ' ', trim($k['navn'])) : '';
    $pos  = strrpos($navn, ' ');
    $epost = $k ? $k['epost'] : '';
    return [
        'fornavn'   => $navn === '' ? null : ($pos === false ? $navn : substr($navn, 0, $pos)),
        'etternavn' => $navn === '' || $pos === false ? null : substr($navn, $pos + 1),
        'epost'     => ($epost === '' || preg_match('/@dummy\.com$/i', $epost)) ? null : $epost,
    ];
}

/**
 * Reserve for rabatt/telefon når Tellix ikke kjenner nummeret: WordPress-
 * brukerne med samme nummer i `billing_phone` eller `_amendo_otp_match`. Har
 * NØYAKTIG én gruppe over 0, brukes den; flere ulike grupper eller ingen gir 0.
 * Samme nummer kan ha flere brukere (41128080: 3626 med gruppe 4 og 1732 uten
 * gruppe → 4).
 *
 * ⚠ Numrene står i mange former («41128080», «+47 411 28 080»). Spørringen
 * siler på de to siste sifrene, og sammenligningen gjøres etter rensing.
 */
function amendo_tellix_gruppe_fra_wp($telefon) {
    global $wpdb;
    $siffer = substr($telefon, -8);
    if (strlen($siffer) !== 8) return 0;
    $rader = $wpdb->get_results($wpdb->prepare(
        "SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key IN ('billing_phone', '_amendo_otp_match') AND meta_value LIKE %s",
        '%' . $wpdb->esc_like(substr($siffer, -2)) . '%'
    ));
    $grupper = [];
    foreach ($rader ?: [] as $r) {
        if (amendo_tellix_telefon($r->meta_value) !== $telefon) continue;
        $g = get_user_meta((int) $r->user_id, '_tellixGroupId', true);
        if (is_numeric($g) && (int) $g > 0) $grupper[(int) $g] = true;
    }
    return count($grupper) === 1 ? (int) array_key_first($grupper) : 0;
}

// ── Den gamle Helsebygget-lista (≤ 1.4.16) ──────────────────────────────────
//
// `amendo_helsebygget_grupper` ({gruppe_id: prosent}) brukes bare til
// migreringen i b2b-kundegrupper.php: gruppene i lista blir «Bare
// Helsebygget». Satsene brukes ikke lenger — rabatten kommer fra Tellix.

/** Lista slik den er LAGRET av en administrator, eller null. */
function amendo_helsebygget_lagret() {
    $lagret = get_option('amendo_helsebygget_grupper', null);
    if ($lagret === null || $lagret === false) return null;
    $data = is_array($lagret) ? $lagret : json_decode((string) $lagret, true);
    return amendo_helsebygget_rens(is_array($data) ? $data : []);
}

/** Bare positive gruppe-ID-er og satser 0–100. */
function amendo_helsebygget_rens(array $data) {
    $ut = [];
    foreach ($data as $id => $pst) {
        if (!is_numeric($id) || (int) $id <= 0 || !is_numeric($pst)) continue;
        $ut[(int) $id] = max(0, min(100, (float) $pst));
    }
    ksort($ut);
    return $ut;
}

/**
 * Gruppe-ID-ene som er bundet til Helsebygget i `amendo-store-groups`
 * ({gruppe_id: "helsebygget" | "0"} på garcon.no), sortert.
 */
function amendo_helsebygget_fra_store_groups() {
    $raa = get_option('amendo-store-groups', null);
    if (is_string($raa)) $raa = json_decode($raa, true);
    if (!is_array($raa)) return [];
    $ider = [];
    foreach ($raa as $id => $binding) {
        if (is_numeric($id) && (int) $id > 0 && strtolower(trim((string) $binding)) === 'helsebygget') $ider[] = (int) $id;
    }
    sort($ider);
    return $ider;
}

// ── REST ────────────────────────────────────────────────────────────────────

add_action('rest_api_init', function() {
    // Samme fail-closed secret som /bedrift-sok: tom secret avviser alt.
    register_rest_route('amendo-settings/v1', '/rabatt/kunde/(?P<user_id>\d+)', [
        'methods'             => 'GET',
        'callback'            => 'amendo_tellix_rest_kunde',
        'permission_callback' => 'amendo_bedrift_sok_tilgang',
    ]);
    register_rest_route('amendo-settings/v1', '/rabatt/telefon', [
        'methods'             => 'GET',
        'callback'            => 'amendo_tellix_rest_telefon',
        'permission_callback' => 'amendo_bedrift_sok_tilgang',
        'args'                => ['nr' => ['required' => true, 'type' => 'string']],
    ]);
});

function amendo_tellix_rest_kunde(WP_REST_Request $req) {
    $feil = amendo_kg_klar_eller_feil();
    if ($feil) return $feil;
    $id = (int) $req['user_id'];
    // 1.4.55: test-secreten (Vercel Preview) — bare det lagrede, se under.
    if (amendo_test_secret_brukt($req)) return amendo_tellix_kunde_test($id);
    if (!get_userdata($id)) return amendo_tellix_svar(0) + ['tellix_koblet' => false, 'faktura' => false];
    // 1.4.50: har kontoen en gruppe vi kan svare med, får Tellix en tidsgrense
    // — se «Tidsgrense for rabatt/telefon og rabatt/kunde» under. Ellers som før.
    $lagret = amendo_tellix_kunde_lagret($id);
    if ($lagret) amendo_tellix_frist_start(amendo_tellix_tlf_tidsgrense());
    // Oppslaget først uten skriving: kom ikke Tellix-svaret i tide, skal det
    // som ble funnet (i en gammel kopi, eller ingenting) ikke skrives.
    $plan = amendo_tellix_bruker_plan($id);
    if ($lagret && amendo_tellix_frist_brutt()) {
        amendo_tellix_frist_stopp();
        return amendo_tellix_kunde_fra_lagret($id, $lagret);
    }
    amendo_tellix_bruker_skriv($id, $plan);
    $gruppe = $plan['gruppe'];
    // 1.4.29: automatisk godkjenning fra Tellix (b2b-tellix-bedrifter.php, bare
    // når B2B er på og bryteren står på). Før faktura, som avhenger av den.
    do_action('amendo_tellix_kunde_oppslag', $id);
    // ⚠ Satsene før fristen stoppes — rabattlista kan selv spørre Tellix.
    $satser = amendo_tellix_svar($gruppe);
    if ($lagret && amendo_tellix_frist_stopp()) return amendo_tellix_kunde_fra_lagret($id, $lagret);
    // 1.4.24: etter oppslaget, så en kunde som ble koblet av det, teller.
    return $satser + [
        'tellix_koblet' => amendo_tellix_koblet($id),
        // 1.4.27 — se amendo_faktura_for_bruker().
        'faktura'       => amendo_faktura_for_bruker($id, $gruppe)['faktura'],
    ];
}

// ── Faktura (1.4.27) ────────────────────────────────────────────────────────
//
// Faktura krever ikke lenger kundegruppe. Tellix trenger bare kundens UUID og
// navn for å fakturere, og gruppen kan uansett ikke settes via API-et. Faktura
// er lov når brukeren IKKE har sperren «Ikke faktura» (_amendo_ingen_faktura
// = '1'), og
//   a) gruppen har faktura i kundegruppetabellen (som før, så Garçon virker
//      uendret), eller
//   b) brukeren er koblet til Tellix (tellix_koblet: gyldig UUID) og er
//      godkjent bedrift (_b2b_status = 'godkjent') eller Tellix-kunden har
//      org.nr (organizationNumber, ni siffer).
// Kundegruppen styrer fortsatt rabatt og levering.

/** Har brukeren sperren «Ikke faktura»? */
function amendo_faktura_sperret($bruker_id) {
    return (string) get_user_meta((int) $bruker_id, '_amendo_ingen_faktura', true) === '1';
}

/**
 * Org.nr (ni siffer) på Tellix-kunden brukeren er koblet til, fra vår kopi av
 * kundelista (amendo_tellix_orgnr_fra_rad leser organizationNumber), ellers ''.
 * Ingen nye kall: rabatt/kunde har nettopp oppdatert kopien ved behov.
 */
function amendo_faktura_tellix_orgnr($bruker_id) {
    $uuid = (string) get_user_meta((int) $bruker_id, '_tellixCustomerUuId', true);
    $kid  = (string) get_user_meta((int) $bruker_id, '_tellixCustomerId', true);
    $data = amendo_tellix_liste_les();
    if (!$data || ($uuid === '' && $kid === '')) return '';
    foreach ($data['kunder'] as $k) {
        if (!is_array($k)) continue;
        if (($uuid !== '' && $uuid !== '0' && ($k['uuid'] ?? '') === $uuid) || ($kid !== '' && $kid !== '0' && ($k['id'] ?? '') === $kid)) {
            $orgnr = (string) ($k['orgnr'] ?? '');
            return strlen($orgnr) === 9 ? $orgnr : '';
        }
    }
    return '';
}

/**
 * ['faktura' => bool, 'grunn' => 'sperret'|'gruppe'|'bedrift'|'ikke_koblet'|'ikke_bedrift'|'ukjent'].
 * $gruppe: gruppen som gjelder (fra rabatt/kunde, eller _tellixGroupId i admin).
 */
function amendo_faktura_for_bruker($bruker_id, $gruppe) {
    $bruker_id = (int) $bruker_id;
    if (!get_userdata($bruker_id)) return ['faktura' => false, 'grunn' => 'ukjent'];
    if (amendo_faktura_sperret($bruker_id)) return ['faktura' => false, 'grunn' => 'sperret'];
    if ((int) $gruppe > 0 && amendo_kg_innstilling((int) $gruppe)['faktura']) return ['faktura' => true, 'grunn' => 'gruppe'];
    if (!amendo_tellix_koblet($bruker_id)) return ['faktura' => false, 'grunn' => 'ikke_koblet'];
    $godkjent = get_user_meta($bruker_id, '_b2b_status', true) === 'godkjent';
    if ($godkjent || amendo_faktura_tellix_orgnr($bruker_id) !== '') return ['faktura' => true, 'grunn' => 'bedrift'];
    return ['faktura' => false, 'grunn' => 'ikke_bedrift'];
}

/** Kort forklaring til admin. */
function amendo_faktura_tekst(array $f) {
    return [
        'sperret'      => 'Nei – «Ikke faktura» er satt',
        'gruppe'       => 'Ja – kundegruppen har faktura',
        'bedrift'      => 'Ja – koblet til Tellix og bedrift',
        'ikke_koblet'  => 'Nei – ikke koblet til Tellix',
        'ikke_bedrift' => 'Nei – ikke godkjent bedrift og uten org.nr i Tellix',
        'ukjent'       => 'Nei',
    ][$f['grunn']] ?? ($f['faktura'] ? 'Ja' : 'Nei');
}

// Bryteren på brukerprofilen. Bare for dem som kan bruke Amendo-admin.
add_action('show_user_profile', 'amendo_faktura_profilfelt');
add_action('edit_user_profile', 'amendo_faktura_profilfelt');
function amendo_faktura_profilfelt($u) {
    if (!current_user_can(amendo_settings_kapabilitet())) return;
    $f = amendo_faktura_for_bruker($u->ID, (int) get_user_meta($u->ID, '_tellixGroupId', true));
    ?>
    <h2>Faktura i nettbutikken</h2>
    <table class="form-table" role="presentation" id="amendo-faktura-profil">
        <tr>
            <th scope="row">Ikke faktura</th>
            <td>
                <input type="hidden" name="amendo_ingen_faktura_finnes" value="1">
                <label><input type="checkbox" name="amendo_ingen_faktura" value="1" <?php checked(amendo_faktura_sperret($u->ID)); ?>> Kunden får ikke betale med faktura</label>
                <p class="description">Nå: <?php echo esc_html(amendo_faktura_tekst($f)); ?>. Uten sperren får en kunde som er koblet til Tellix og er godkjent bedrift (eller har org.nr i Tellix), faktura, også uten kundegruppe. Kundegruppen styrer bare rabatt og levering.</p>
            </td>
        </tr>
    </table>
    <?php
}

add_action('personal_options_update', 'amendo_faktura_profil_lagre');
add_action('edit_user_profile_update', 'amendo_faktura_profil_lagre');
function amendo_faktura_profil_lagre($bruker_id) {
    // WordPress har sjekket nonce-en (update-user_<id>) før disse krokene.
    if (empty($_POST['amendo_ingen_faktura_finnes'])) return;
    if (!current_user_can('edit_user', $bruker_id) || !current_user_can(amendo_settings_kapabilitet())) return;
    amendo_faktura_sett_sperre($bruker_id, !empty($_POST['amendo_ingen_faktura']));
}

function amendo_faktura_sett_sperre($bruker_id, $sperret) {
    if ($sperret) update_user_meta((int) $bruker_id, '_amendo_ingen_faktura', '1');
    else delete_user_meta((int) $bruker_id, '_amendo_ingen_faktura');
}

/**
 * 1.4.24: har brukeren `_tellixCustomerUuId` (ikke tom, ikke '0')? Garçon
 * viser og godtar faktura bare da; ellers får kunden beskjed om å kontakte
 * butikken. Bare UUID-en teller, ikke `_tellixCustomerId` (det er slik
 * feltet er bestilt). 1.4.22 skriver UUID-en ved B2B-godkjenning, og
 * amendo_tellix_oppdater_bruker() når Tellix har kunden.
 */
function amendo_tellix_koblet($bruker_id) {
    $uuid = (string) get_user_meta((int) $bruker_id, '_tellixCustomerUuId', true);
    return $uuid !== '' && $uuid !== '0';
}

/*
 * ── Tidsgrense for rabatt/telefon og rabatt/kunde (1.4.50) ────────────────
 *
 * ⚠⚠ HELSEBYGGET-INNLOGGINGEN GIR OPP ETTER 8 SEKUNDER. På garcon.no
 * 25.11.2026 brukte rabatt/telefon over 8 s mot Tellix på morgenens første
 * kall: kopien av kundelista var eldre enn 5 minutter, og hele lista hentes
 * da på nytt (flere sider), i tillegg til rabattlista når amendo-cores
 * transient er tom. Kunden kom ikke inn.
 *
 * Nå får Tellix en samlet frist (AMENDO_TELLIX_TLF_TIDSGRENSE, 3 s) for
 * alt ruten gjør mot Tellix. amendo-core kaller Tellix med wp_remote_get/
 * wp_remote_post, så fristen settes på HTTP-kallene: `timeout` krympes til
 * tiden som er igjen, og etter fristen går ingen nye kall ut. Svarer ikke
 * Tellix innen fristen, eller feiler kallet, svarer ruten fra det vi har
 * lagret, merket `kilde: "lagret"`:
 *   - kontoen SMS-innloggingen går til (amendo_tellix_otp_konto(): dummy-
 *     e-posten først, så første `_amendo_otp_match` — som send_otp),
 *   - dens `_tellixGroupId`,
 *   - satsene fra den siste kjente gode rabattlista (amendo_tellix_grupper_kopi),
 *   - navn og e-post fra vår kopi av Tellix-lista, ellers null.
 * Og en engangsjobb henter lista og rabattene på nytt i bakgrunnen, så
 * neste kall har en fersk kopi.
 *
 * ⚠⚠ HAR VI INGENTING LAGRET, ER RUTEN SOM FØR — også uten fristen. «Lagret»
 * betyr: kontoen finnes, har gruppe over 0, og gruppen står i kopien av
 * rabattlista. Ellers har vi ingenting å svare med, og en ny kunde som
 * bare Tellix kjenner, skal heller vente på Tellix enn å få «ingen gruppe».
 *
 * ⚠ Fristen gjelder BARE i rabatt/telefon og rabatt/kunde, og bare mens
 * ruten spør Tellix. Alle andre kall (jobbene, admin, Kundesjekk) er som før.
 * Et kall som brytes, endrer aldri kopien: kundelista lagres bare når alle
 * sidene er hentet.
 *
 * ── rabatt/kunde (1.4.50) ──
 * Kalles ved hver innlogging og brukte opptil 5 s (WordPress sin `timeout`)
 * per Tellix-kall. Samme frist og samme regel: har kontoen `_tellixGroupId`
 * > 0 og står gruppen i rabattkopien, gjelder fristen, og ved tidsavbrudd
 * eller feil er svaret
 *     satsene for kontoens gruppe fra kopien + tellix_koblet + faktura
 *     (som ellers, fra kontoen og vår kopi av lista) + kilde: "lagret",
 * og bakgrunnsjobben settes i kø. Svaret har da ALLTID gruppen og satsen,
 * aldri «ingen gruppe».
 * ⚠⚠ Oppslaget gjøres først uten skriving (amendo_tellix_bruker_plan). Er
 * fristen brutt eller har Tellix feilet når det er ferdig, skrives INGENTING
 * på kontoen — det som ble funnet, kommer da fra en gammel kopi av lista (en
 * koblet kunde der kan ha gruppe 0, og da ville neste innlogging ikke hatt
 * noe lagret). Kom lista i tide, skrives den som før, og bare rabattlista kan
 * gi tidsavbrudd etterpå; da svares det med gruppen kontoen har ETTER
 * skrivingen hvis den er > 0 og i kopien, ellers den fra før.
 * Ingenting lagret = som før, uten frist: Tellix er sannheten, også 0 for en
 * koblet kunde når Tellix faktisk svarer det.
 */
const AMENDO_TELLIX_TLF_TIDSGRENSE = 3;
const AMENDO_TELLIX_TLF_JOBB       = 'amendo_tellix_tlf_bakgrunn';

/** Sekunder Tellix får i rabatt/telefon (filteret for testene), 0,5–7. */
function amendo_tellix_tlf_tidsgrense() {
    return max(0.5, min(7.0, (float) apply_filters('amendo_tellix_tlf_tidsgrense', AMENDO_TELLIX_TLF_TIDSGRENSE)));
}

/**
 * Kontoen SMS-innloggingen logger inn på med nummeret (+47XXXXXXXX), eller 0:
 * som send_otp i woocommerce-tellix-menu — «+47XXXXXXXX@dummy.com» først,
 * ellers den første med `_amendo_otp_match` = nummeret (sortert på
 * brukernavn). Brukes også av Kundesjekk.
 */
function amendo_tellix_otp_konto($nr) {
    if ($nr === '') return 0;
    $u = get_user_by('email', $nr . '@dummy.com');
    if ($u) return (int) $u->ID;
    $q = new WP_User_Query(['meta_key' => '_amendo_otp_match', 'meta_value' => $nr, 'meta_compare' => '=']);
    $r = $q->get_results();
    return $r ? (int) $r[0]->ID : 0;
}

/** ['bruker' => id, 'gruppe' => id] når vi kan svare uten Tellix, ellers null. Ingen Tellix-kall. */
function amendo_tellix_tlf_lagret($tlf) {
    $id = amendo_tellix_otp_konto($tlf);
    return $id ? amendo_tellix_kunde_lagret($id) : null;
}

/** Samme for én konto: `_tellixGroupId` > 0 og gruppen i rabattkopien. Ingen Tellix-kall. */
function amendo_tellix_kunde_lagret($id) {
    $g = get_user_meta((int) $id, '_tellixGroupId', true);
    if (!is_numeric($g) || (int) $g <= 0) return null;
    $kopi = amendo_tellix_kopi_les()['grupper'];
    if (!isset($kopi[(int) $g]) && !isset($kopi[(string) (int) $g])) return null;
    return ['bruker' => (int) $id, 'gruppe' => (int) $g];
}

/** Starter fristen: alle HTTP-kall herfra til amendo_tellix_frist_stopp() må bli ferdige innen $sek. */
function amendo_tellix_frist_start($sek) {
    $GLOBALS['amendo_tellix_frist'] = ['slutt' => microtime(true) + (float) $sek, 'feil' => false];
}

/** Et kall mot Tellix feilet mens fristen gjelder. Gjør ingenting ellers. */
function amendo_tellix_frist_feil() {
    if (!empty($GLOBALS['amendo_tellix_frist'])) $GLOBALS['amendo_tellix_frist']['feil'] = true;
}

/** Uten å stoppe: har Tellix feilet eller brukt hele fristen? false uten frist. */
function amendo_tellix_frist_brutt() {
    $f = $GLOBALS['amendo_tellix_frist'] ?? null;
    return $f ? ($f['feil'] || microtime(true) >= $f['slutt']) : false;
}

/** Stopper fristen. true = Tellix feilet eller brukte hele fristen. */
function amendo_tellix_frist_stopp() {
    $f = $GLOBALS['amendo_tellix_frist'] ?? null;
    unset($GLOBALS['amendo_tellix_frist']);
    return $f ? ($f['feil'] || microtime(true) >= $f['slutt']) : false;
}

// Fristen på HTTP-kallene. Uten aktiv frist: ingen endring.
add_filter('http_request_args', function($args) {
    $f = $GLOBALS['amendo_tellix_frist'] ?? null;
    if (!$f || !is_array($args)) return $args;
    $igjen = $f['slutt'] - microtime(true);
    $args['timeout'] = max(0.1, min((float) ($args['timeout'] ?? 5), $igjen));
    return $args;
}, PHP_INT_MAX);

add_filter('pre_http_request', function($pre) {
    $f = $GLOBALS['amendo_tellix_frist'] ?? null;
    if ($pre !== false || !$f || microtime(true) < $f['slutt']) return $pre;
    amendo_tellix_frist_feil();
    return new WP_Error('http_request_failed', 'Tidsgrensen for Tellix er nådd.');
}, 1);

add_action('http_api_debug', function($svar) {
    if (empty($GLOBALS['amendo_tellix_frist'])) return;
    if (is_wp_error($svar) || (int) wp_remote_retrieve_response_code($svar) >= 500) amendo_tellix_frist_feil();
}, 10, 1);

/**
 * Svaret fra det lagrede (se toppen av delen), og bakgrunnsjobben.
 * Navn og e-post kommer, som ellers, fra Tellix-kunden — her fra vår kopi av
 * lista, aldri fra WordPress-brukeren.
 */
function amendo_tellix_tlf_fra_lagret($tlf, array $lagret) {
    $kunde = null;
    $data = amendo_tellix_liste_les();
    if ($data) {
        $t = amendo_tellix_let($data['kunder'], ['telefoner' => [$tlf], 'helsebygget_foran' => true]);
        $kunde = $t ? $t['kunde'] : null;
    }
    amendo_tellix_bakgrunn('rabatt/telefon');
    $grupper = amendo_tellix_grupper_kopi('rabatt/telefon etter tidsavbrudd');
    return ['telefon' => $tlf] + amendo_tellix_svar($lagret['gruppe'], $grupper) + amendo_tellix_kontakt($kunde) + ['kilde' => 'lagret'];
}

/** Bakgrunnsjobben i kø (én om gangen) og én logglinje uten kundedata. */
function amendo_tellix_bakgrunn($rute) {
    if (!wp_next_scheduled(AMENDO_TELLIX_TLF_JOBB)) wp_schedule_single_event(time(), AMENDO_TELLIX_TLF_JOBB);
    amendo_tellix_logg($rute . ': Tellix svarte ikke innen ' . amendo_tellix_tlf_tidsgrense() . ' s — svarte fra det lagrede, ny henting i bakgrunnen');
}

/**
 * rabatt/kunde fra det lagrede: kontoens gruppe nå hvis den er > 0 og i
 * kopien (lista kan ha kommet i tide og blitt skrevet), ellers den fra før
 * kallet. tellix_koblet og faktura som ellers — de leser bare kontoen og vår
 * kopi av lista.
 */
function amendo_tellix_kunde_fra_lagret($id, array $lagret) {
    $naa = amendo_tellix_kunde_lagret($id);
    $gruppe = $naa ? $naa['gruppe'] : $lagret['gruppe'];
    amendo_tellix_bakgrunn('rabatt/kunde');
    $grupper = amendo_tellix_grupper_kopi('rabatt/kunde etter tidsavbrudd');
    return amendo_tellix_svar($gruppe, $grupper) + [
        'tellix_koblet' => amendo_tellix_koblet($id),
        'faktura'       => amendo_faktura_for_bruker($id, $gruppe)['faktura'],
        'kilde'         => 'lagret',
    ];
}

// Bakgrunnsjobben: hele kundelista (uten å vente på låsen — det var dette
// kallet som nettopp ble brutt, og låsen står da i 30 s) og rabattlista.
add_action(AMENDO_TELLIX_TLF_JOBB, function() {
    amendo_tellix_liste_hent(true);
    amendo_tellix_grupper_frisk('etter tidsavbrudd i rabatt/telefon eller rabatt/kunde');
});

function amendo_tellix_rest_telefon(WP_REST_Request $req) {
    $tlf = amendo_tellix_telefon($req->get_param('nr'));
    if ($tlf === '') {
        return new WP_REST_Response(['code' => 'amendo_rabatt_ugyldig_telefon', 'message' => 'nr må være et norsk telefonnummer.'], 400);
    }
    // Per nummer: engangskoden/Vipps-flyten skal ikke kunne brukes til å
    // gå gjennom Tellix-kundelisten nummer for nummer.
    $nokkel = 'amendo_rabatt_tlf_' . md5($tlf);
    $naa = time();
    $t = get_transient($nokkel);
    if (!is_array($t) || ($naa - (int) $t['start']) >= AMENDO_TELLIX_TLF_VINDU) $t = ['start' => $naa, 'antall' => 0];
    if ($t['antall'] >= AMENDO_TELLIX_TLF_GRENSE) {
        $svar = new WP_REST_Response(['code' => 'amendo_rabatt_rate_limit', 'message' => 'For mange oppslag på dette nummeret. Prøv igjen senere.'], 429);
        $svar->header('Retry-After', (string) max(1, AMENDO_TELLIX_TLF_VINDU - ($naa - $t['start'])));
        return $svar;
    }
    $t['antall']++;
    set_transient($nokkel, $t, AMENDO_TELLIX_TLF_VINDU);

    $feil = amendo_kg_klar_eller_feil();
    if ($feil) return $feil;
    if (amendo_test_secret_brukt($req)) return amendo_tellix_tlf_test($tlf); // 1.4.55
    // 1.4.50: har vi noe lagret å svare med, får Tellix en tidsgrense — se
    // «Tidsgrense for rabatt/telefon» over. Uten noe lagret: som før.
    $lagret = amendo_tellix_tlf_lagret($tlf);
    if ($lagret) amendo_tellix_frist_start(amendo_tellix_tlf_tidsgrense());
    // Tellix først. Finner ikke Tellix nummeret, eller har kunden ingen
    // gruppe: WordPress-brukerne med samme nummer (se amendo_tellix_gruppe_fra_wp).
    // Flere Tellix-kunder med nummeret og ulike grupper (1.4.20): Helsebygget-
    // gruppen foran, ellers ingen gruppe — og da heller ikke WordPress-reserven.
    $treff = amendo_tellix_finn(['telefoner' => [$tlf], 'helsebygget_foran' => true]);
    $kunde = $treff ? $treff['kunde'] : null;
    if ($treff && $treff['via'] === 'tvetydig') $gruppe = 0;
    else $gruppe = $kunde && $kunde['gruppe_id'] > 0 ? $kunde['gruppe_id'] : amendo_tellix_gruppe_fra_wp($tlf);
    // ⚠ Satsene hentes FØR fristen stoppes: amendo_tellix_svar() kan selv
    // spørre Tellix (rabattlista), og det kallet skal også ha grensen.
    $svar = amendo_tellix_svar($gruppe);
    if ($lagret && amendo_tellix_frist_stopp()) return amendo_tellix_tlf_fra_lagret($tlf, $lagret);
    // ⚠⚠ FORUTSETNING for fornavn, etternavn og epost (1.4.16): ruten kalles
    // BARE fra frontendens server, etter at kunden har bekreftet nummeret med
    // en SMS-kode (Helsebygget-innloggingen). Da er det kundens egne
    // opplysninger. Ruten er bak X-Amendo-Secret og grensen per nummer, men
    // den vet ikke selv om koden er bekreftet — kalles den fra et annet sted,
    // er den et oppslag av navn og e-post på telefonnummer. Ikke gjør det.
    // Verdiene kommer fra Tellix-kunden, aldri fra WordPress-brukeren; null
    // når Tellix ikke har kunden. Svaret fra det lagrede: fra vår kopi av
    // Tellix-lista, se amendo_tellix_tlf_fra_lagret().
    return ['telefon' => $tlf] + $svar + amendo_tellix_kontakt($kunde);
}

/*
 * ── Test-secreten (1.4.55, includes/test-secret.php) ──────────────────────
 *
 * Vercel Preview får regne ut rabatten, men skal aldri gjøre noe mot Tellix
 * eller endre en konto. Svaret kommer derfor bare fra det lagrede, med samme
 * felter som ellers og `kilde: "lagret"`:
 *   - gruppen: kontoens `_tellixGroupId` > 0 når gruppen står i rabattkopien
 *     (amendo_tellix_kunde_lagret / amendo_tellix_tlf_lagret, som 1.4.50),
 *     ellers ingen gruppe;
 *   - satsene fra kopien av rabattlista, tellix_koblet og faktura fra kontoen
 *     og vår kopi av kundelista.
 * Ingen HTTP, ingen skriving, ingen amendo_tellix_kunde_oppslag (automatisk
 * godkjenning), ingen bakgrunnsjobb og ingen logglinje per kall.
 * rabatt/telefon: aldri navn eller e-post.
 */
function amendo_tellix_kunde_test($id) {
    if (!get_userdata($id)) return amendo_tellix_svar(0) + ['tellix_koblet' => false, 'faktura' => false, 'kilde' => 'lagret'];
    $lagret = amendo_tellix_kunde_lagret($id);
    $gruppe = $lagret ? $lagret['gruppe'] : 0;
    return amendo_tellix_svar($gruppe, amendo_tellix_grupper_kopi('test-secret', false)) + [
        'tellix_koblet' => amendo_tellix_koblet($id),
        'faktura'       => amendo_faktura_for_bruker($id, $gruppe)['faktura'],
        'kilde'         => 'lagret',
    ];
}

function amendo_tellix_tlf_test($tlf) {
    $lagret = amendo_tellix_tlf_lagret($tlf);
    return ['telefon' => $tlf]
        + amendo_tellix_svar($lagret ? $lagret['gruppe'] : 0, amendo_tellix_grupper_kopi('test-secret', false))
        + amendo_tellix_kontakt(null)
        + ['kilde' => 'lagret'];
}

// ── Til tabellen i B2B → Kundegrupper (b2b-kundegrupper.php) ───────────────────────────────────────────────

/** «12,5 %», «40 %». */
function amendo_tellix_pst($pst) {
    return rtrim(rtrim(number_format((float) $pst, 2, ',', ''), '0'), ',') . ' %';
}

/**
 * Er kundelista fra amendo-core trolig avkortet? amendo-core henter ÉN side
 * med v2/customer/list, med limit = AMENDO_CUSTOMER_SYNC_SIZE (500 uten
 * konstanten), og mellomlagrer den i en transient: `tellix_345customers` i
 * amendo-core 3.0.1 på garcon.no, `tellix_customers3` i eldre utgaver. Begge
 * leses. Rabattrutene her bruker vår egen, komplette kopi; advarselen gjelder
 * amendo-core sin egen bruk av lista (set_current_user og prisene).
 * Kunder etter grensen finnes aldri (garcon.no: 2500 av 2922, 20.10.2026).
 *
 * ⚠ Lista telles ETTER at amendo-core har tatt ut inaktive og slettede
 * kunder, så en avkortet liste er sjelden nøyaktig lik grensen. Advarselen
 * gis derfor når antallet er innenfor 5 % av grensen. Bare transienten leses
 * — dette gjør aldri et kall til Tellix.
 *
 * @return array{antall:int, grense:int}|null  null når lista ikke er lastet
 */
function amendo_tellix_listeinfo() {
    $kunder = null;
    foreach (['tellix_345customers', 'tellix_customers3'] as $navn) {
        $k = get_transient($navn);
        if (is_array($k) && ($kunder === null || count($k) > count($kunder))) $kunder = $k;
    }
    if ($kunder === null) return null;
    $grense = (int) (defined('AMENDO_CUSTOMER_SYNC_SIZE') ? AMENDO_CUSTOMER_SYNC_SIZE : 500);
    return ['antall' => count($kunder), 'grense' => $grense];
}

function amendo_tellix_liste_avkortet() {
    $info = amendo_tellix_listeinfo();
    return $info !== null && $info['grense'] > 0 && $info['antall'] >= (int) floor($info['grense'] * 0.95);
}
