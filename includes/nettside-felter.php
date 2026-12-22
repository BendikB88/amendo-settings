<?php
/**
 * Felter til nettsiden i /settings (1.4.54).
 *
 * ⚠⚠ TOM ELLER FALSK STANDARD = SOM I DAG. Feltene erstatter etter hvert
 * butikkfila i malen (butikker/<id>.json) og miljøvariablene i Vercel.
 * Frontenden bruker dem bare når de har en verdi. Standardene under er
 * valgt slik at en butikk som aldri fyller dem ut, får det samme som før:
 *
 *   butikk.domener          [] lagret → [verten fra home_url()]
 *   butikk.bransje          'bakeri' | 'annet' (standard 'annet')
 *   design.farger           { bg, bgSecondary, bgTertiary, text, textSecondary,
 *                             accent, accentText, accentSecondary, border,
 *                             heroAccent, gold } — temaets 11 nøkler
 *                             (malens src/themes/index.ts), hver '' eller
 *                             #rgb/#rrggbb. '' = temaets farge.
 *   design.font_overskrift  { familie, url } — '' = temaets font. url bare
 *                           https (den havner i en CSS @import).
 *
 * 1.4.57 (Bendik, 18.12.2026 — retail-malen leser designet fra /settings):
 *   design.primærfarge,     '' eller #rgb/#rrggbb. '' når de aldri er lagret
 *   design.sekundærfarge    (før: #b45309 og #1c1917, som malen ikke kunne
 *                           skille fra et bevisst valg). Lagret verdi står.
 *   design.font_brodtekst   { familie } — '' = temaets font.
 *   design.font_overskrift  familie velges nå fra malens fontutvalg
 *                           (AMENDO_NETTSIDE_FONTER, nedtrekksliste i admin);
 *                           feltet for Google-adressen er borte fra admin, og
 *                           en lagring derfra gir url ''. `url` står fortsatt
 *                           i svaret (bakoverkompatibelt), og en lagret
 *                           familie utenfor utvalget beholdes til noen velger
 *                           en annen (malen bruker ALDRI url — se
 *                           retail-mal src/themes/fonter.ts).
 *   design.forsideflate     '' eller #rgb/#rrggbb — fargen på forsidens flate
 *                           (heroen uten bilde). '' = temaets.
 *   design.hjorneradius     null eller heltall 0–40 (px), hjørneradius på
 *                           kort og knapper. null = temaets.
 *   Alle design.* starter et nytt bygg (includes/bygg.php).
 *
 * 1.4.58 (Bendik, 22.12.2026 — fra retail-butikkenes konfig i koden):
 *   design.utseende          '' | 'moderne' | 'klassisk'. '' = malen bruker
 *                            konfigen (`utseende`; malens standard = moderne).
 *   design.kategorirad_i_meny null | true | false. null = malen bruker
 *                            konfigen (`meny.mega`). Hvilke kategorier og
 *                            rekkefølgen står i meny_kategorier/kategorirad.
 *   Kortet «Retail-malen» i Design; bakeri-malen skjuler det.
 *   drift.rydd_aktiv        false — som RYDD_AKTIV uten verdi (rydderutinen
 *                           kansellerer ingenting)
 *   drift.belopssikring     true  — som BELOPSSIKRING uten verdi (på)
 *   drift.epost_innlogging  true  — som EPOST_INNLOGGING uten verdi (på)
 *
 * drift.* er bare det frontenden leser. Pluginen selv endrer ikke oppførsel
 * etter dem — beløpssikringen i includes/belopssikring.php er på som før.
 *
 * Feltene som BYGGES INN i nettsiden (lista står i includes/bygg.php)
 * starter et nytt bygg når de endres, og er merket «🔨 Bygges inn» i admin.
 * ⚠ Navnene butikk.domener, butikk.bransje, design.farger og
 * design.font_overskrift er det malen tester mot — de endres aldri. `butikk.logo_mork`
 * (includes/mal.php) og `helsebygget.navn` (modulen helsebygget) fantes fra
 * før; de vises nå samlet i kortet «Nettsiden» i fanen Butikk.
 *
 * Lagres bare med markøren `nettside_finnes` (kortet står alltid i fanen
 * Butikk), så et skjema uten feltene aldri tømmer dem.
 */

if (!defined('ABSPATH')) exit;

/** Temaets fargenøkler, i rekkefølgen frontenden har dem. */
const AMENDO_NETTSIDE_FARGER = [
    'bg'              => 'Bakgrunn',
    'bgSecondary'     => 'Bakgrunn 2',
    'bgTertiary'      => 'Bakgrunn 3',
    'text'            => 'Tekst',
    'textSecondary'   => 'Tekst, dempet',
    'accent'          => 'Aksent (knapper)',
    'accentText'      => 'Tekst på aksent',
    'accentSecondary' => 'Aksent 2',
    'border'          => 'Kantlinjer',
    'heroAccent'      => 'Aksent i toppbildet',
    'gold'            => 'Gull (detaljer)',
];

/**
 * Malens fontutvalg (retail-mal src/themes/fontutvalg.json), i rekkefølgen
 * Bendik ga 18.12.2026. Verdien som lagres og sendes er NAVNET; malen slår
 * det opp selv (selvhostet, aldri Google-adresse).
 */
const AMENDO_NETTSIDE_FONTER = ['Playfair Display', 'Lora', 'Poppins', 'Montserrat', 'Inter', 'Bricolage Grotesque', 'DM Sans', 'Georgia'];
const AMENDO_NETTSIDE_RADIUS_MAKS = 40;

/** 1.4.58: design.utseende (verdien som lagres og sendes => navnet i admin). */
const AMENDO_NETTSIDE_UTSEENDER = ['moderne' => 'Moderne', 'klassisk' => 'Klassisk'];

const AMENDO_NETTSIDE_BRANSJER = ['bakeri' => 'Bakeri', 'annet' => 'Annet'];
const AMENDO_NETTSIDE_DOMENER_MAKS = 20;

/** drift.* og standardene (= det frontenden gjør uten miljøvariabelen). */
const AMENDO_NETTSIDE_DRIFT = [
    'rydd_aktiv'       => false,
    'belopssikring'    => true,
    'epost_innlogging' => true,
];

// ── Rensing ─────────────────────────────────────────────────────────────────

/** Én vert: små bokstaver, uten skjema, sti og port. '' når ugyldig. */
function amendo_nettside_vert($v) {
    $v = strtolower(trim((string) $v));
    if ($v === '') return '';
    if (strpos($v, '://') !== false) $v = (string) wp_parse_url($v, PHP_URL_HOST);
    $v = preg_replace('#[/?\#].*$#', '', $v);
    $v = preg_replace('/:\d+$/', '', $v);
    $v = rtrim($v, '.');
    if (strlen($v) > 253) return '';
    if ($v === 'localhost' || filter_var($v, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return $v; // utviklingsmiljø
    return preg_match('/^([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/', $v) ? $v : '';
}

/** Liste eller tekst (én per linje / komma) → unike, gyldige verter. */
function amendo_nettside_domener_rens($inn) {
    $liste = is_array($inn) ? $inn : preg_split('/[\s,]+/', (string) $inn);
    $ut = [];
    foreach ($liste as $d) {
        $d = amendo_nettside_vert(is_scalar($d) ? $d : '');
        if ($d !== '' && !in_array($d, $ut, true) && count($ut) < AMENDO_NETTSIDE_DOMENER_MAKS) $ut[] = $d;
    }
    return $ut;
}

function amendo_nettside_bransje_rens($v) {
    return is_string($v) && isset(AMENDO_NETTSIDE_BRANSJER[$v]) ? $v : 'annet';
}

/** #rgb eller #rrggbb, små bokstaver. Alt annet er ''. */
function amendo_nettside_farge($v) {
    $v = strtolower(trim(is_scalar($v) ? (string) $v : ''));
    return preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/', $v) ? $v : '';
}

/** Alltid alle 11 nøklene, i rekkefølge. */
function amendo_nettside_farger_rens($inn) {
    $inn = is_array($inn) ? $inn : [];
    $ut = [];
    foreach (array_keys(AMENDO_NETTSIDE_FARGER) as $k) $ut[$k] = amendo_nettside_farge($inn[$k] ?? '');
    return $ut;
}

/**
 * { familie, url }. familie havner i CSS (`--font-heading: …`), så bare
 * bokstaver, tall, mellomrom, komma, bindestrek og anførselstegn. url havner
 * i `@import url('…')`: bare https, uten tegn som kan avslutte uttrykket.
 */
function amendo_nettside_font_rens($inn) {
    $inn = is_array($inn) ? $inn : [];
    $familie = trim(preg_replace('/\s+/u', ' ', (string) ($inn['familie'] ?? '')));
    if (!preg_match('/^[\p{L}\p{N} ,\'"\-]{1,100}$/u', $familie)) $familie = '';
    $url = trim((string) ($inn['url'] ?? ''));
    if (!preg_match('#^https://[^\s\'"()<>\\\\]+$#i', $url) || strlen($url) > 500 || !wp_parse_url($url, PHP_URL_HOST)) $url = '';
    return ['familie' => $familie, 'url' => $url];
}

/** `'Playfair Display', serif` → `playfair display` (som fontnøkkel() i malen). */
function amendo_nettside_fontnokkel($v) {
    $v = trim(explode(',', is_scalar($v) ? (string) $v : '')[0]);
    $v = preg_replace('/^[\'"]|[\'"]$/', '', $v);
    return strtolower(preg_replace('/\s+/u', ' ', trim($v)));
}

/** Navnet i utvalget, skrevet som i utvalget, ellers ''. */
function amendo_nettside_font_i_utvalg($v) {
    $n = amendo_nettside_fontnokkel($v);
    if ($n === '') return '';
    foreach (AMENDO_NETTSIDE_FONTER as $f) if (strtolower($f) === $n) return $f;
    return '';
}

/**
 * Familien fra nedtrekkslisten: et navn i utvalget, '' (temaets), eller den
 * som allerede er lagret (så en eldre verdi utenfor utvalget ikke forsvinner
 * bare fordi noen lagrer en annen fane). Alt annet = ''.
 */
function amendo_nettside_font_valg($v, $lagret) {
    $v = is_scalar($v) ? trim((string) $v) : '';
    if ($v === '') return '';
    $i = amendo_nettside_font_i_utvalg($v);
    if ($i !== '') return $i;
    return ($v === (string) $lagret) ? (string) $lagret : '';
}

/** null eller heltall 0–40. */
function amendo_nettside_radius($v) {
    if (is_int($v)) $t = (string) $v;
    else $t = trim(is_scalar($v) ? (string) $v : '');
    if (!preg_match('/^\d{1,3}$/', $t)) return null;
    $n = (int) $t;
    return $n <= AMENDO_NETTSIDE_RADIUS_MAKS ? $n : null;
}

/** '' | moderne | klassisk. */
function amendo_nettside_utseende_rens($v) {
    return is_string($v) && isset(AMENDO_NETTSIDE_UTSEENDER[$v]) ? $v : '';
}

/** null | true | false fra '' / '1' / '0' (også true/false og 1/0). */
function amendo_nettside_av_paa($v) {
    if ($v === true || $v === 1 || $v === '1') return true;
    if ($v === false || $v === 0 || $v === '0') return false;
    return null;
}

// ── Lesing ──────────────────────────────────────────────────────────────────

function amendo_nettside_json($option) {
    $v = json_decode((string) get_option($option, ''), true);
    return is_array($v) ? $v : [];
}

/** Lagret liste, eller [verten fra home_url()] når den er tom. */
function amendo_nettside_domener() {
    $lagret = amendo_nettside_domener_rens(amendo_nettside_json('amendo_butikk_domener'));
    if ($lagret) return $lagret;
    $vert = amendo_nettside_vert((string) wp_parse_url(home_url(), PHP_URL_HOST));
    return $vert !== '' ? [$vert] : [];
}

function amendo_nettside_bransje() {
    return amendo_nettside_bransje_rens((string) get_option('amendo_butikk_bransje', ''));
}

function amendo_nettside_farger() {
    return amendo_nettside_farger_rens(amendo_nettside_json('amendo_design_farger'));
}

function amendo_nettside_font() {
    return amendo_nettside_font_rens(amendo_nettside_json('amendo_design_font_overskrift'));
}

/** { familie } — samme rensing som overskriftsfonten. */
function amendo_nettside_font_brodtekst() {
    return ['familie' => amendo_nettside_font_rens(['familie' => (string) get_option('amendo_design_font_brodtekst', '')])['familie']];
}

/** Primær-/sekundærfarge: '' når aldri lagret (1.4.57). */
function amendo_nettside_hovedfarge($hvilken) {
    $v = get_option('amendo_design_' . $hvilken, '');
    // En lagret verdi som ikke er en farge (sanitize_text_field før 1.4.57)
    // sendes som før — den er butikkens egen, og fronten har sin sjekk.
    return is_string($v) ? $v : '';
}

function amendo_nettside_forsideflate() {
    return amendo_nettside_farge(get_option('amendo_design_forsideflate', ''));
}

function amendo_nettside_hjorneradius() {
    return amendo_nettside_radius(get_option('amendo_design_hjorneradius', ''));
}

function amendo_nettside_utseende() {
    return amendo_nettside_utseende_rens(get_option('amendo_design_utseende', ''));
}

function amendo_nettside_kategorirad_i_meny() {
    return amendo_nettside_av_paa(get_option('amendo_design_kategorirad_i_meny', ''));
}

/** drift.* som true/false; ikke lagret = standarden. */
function amendo_nettside_drift() {
    $lagret = amendo_nettside_json('amendo_drift');
    $ut = [];
    foreach (AMENDO_NETTSIDE_DRIFT as $k => $standard) {
        $ut[$k] = array_key_exists($k, $lagret) && is_bool($lagret[$k]) ? $lagret[$k] : $standard;
    }
    return $ut;
}

/** Feltene i /settings. Kalles fra amendo_get_settings() (kjernen, alltid med). */
function amendo_nettside_settings(array $svar) {
    $svar['butikk']['domener'] = amendo_nettside_domener();
    $svar['butikk']['bransje'] = amendo_nettside_bransje();
    $svar['design']['farger'] = amendo_nettside_farger();
    $svar['design']['font_overskrift'] = amendo_nettside_font();
    $svar['design']['font_brodtekst'] = amendo_nettside_font_brodtekst();
    $svar['design']['forsideflate'] = amendo_nettside_forsideflate();
    $svar['design']['hjorneradius'] = amendo_nettside_hjorneradius();
    $svar['design']['utseende'] = amendo_nettside_utseende();                     // 1.4.58
    $svar['design']['kategorirad_i_meny'] = amendo_nettside_kategorirad_i_meny(); // 1.4.58
    $svar['drift'] = amendo_nettside_drift();
    return $svar;
}

// ── Lagring ─────────────────────────────────────────────────────────────────

/** Fra $_POST (allerede wp_unslash-et). Bare med markøren `nettside_finnes`. */
function amendo_nettside_lagre(array $post) {
    // 1.4.57: forsideflate og hjørneradius lagres når feltet er sendt, som
    // primær-/sekundærfargen i samme fane — de trenger ikke markøren.
    if (array_key_exists('design_forsideflate', $post)) {
        update_option('amendo_design_forsideflate', amendo_nettside_farge($post['design_forsideflate']));
    }
    if (array_key_exists('design_hjorneradius', $post)) {
        $r = amendo_nettside_radius($post['design_hjorneradius']);
        update_option('amendo_design_hjorneradius', $r === null ? '' : (string) $r);
    }
    // 1.4.58: samme regel — lagres når feltet er sendt.
    if (array_key_exists('design_utseende', $post)) {
        update_option('amendo_design_utseende', amendo_nettside_utseende_rens($post['design_utseende']));
    }
    if (array_key_exists('design_kategorirad_i_meny', $post)) {
        $k = amendo_nettside_av_paa($post['design_kategorirad_i_meny']);
        update_option('amendo_design_kategorirad_i_meny', $k === null ? '' : ($k ? '1' : '0'));
    }

    if (!isset($post['nettside_finnes'])) return;
    // Hvert felt lagres bare når det er sendt: et skjema (eller en annen
    // lagringsvei) uten feltet skal aldri tømme det — og aldri starte et bygg.

    // Lagret liste lik standarden (bare verten fra home_url) = tom, så en
    // flytting av WordPress følger med av seg selv.
    if (array_key_exists('butikk_domener', $post)) {
        $domener = amendo_nettside_domener_rens($post['butikk_domener']);
        $standard = amendo_nettside_vert((string) wp_parse_url(home_url(), PHP_URL_HOST));
        if ($domener === [$standard]) $domener = [];
        update_option('amendo_butikk_domener', $domener ? wp_json_encode($domener) : '');
    }

    if (array_key_exists('butikk_bransje', $post)) {
        update_option('amendo_butikk_bransje', amendo_nettside_bransje_rens($post['butikk_bransje']));
    }

    if (is_array($post['design_farger'] ?? null)) {
        $farger = amendo_nettside_farger_rens($post['design_farger']);
        update_option('amendo_design_farger', array_filter($farger) ? wp_json_encode($farger) : '');
    }

    // 1.4.57: familien fra nedtrekkslisten (utvalget, '' eller den lagrede).
    // url bare når den er SENDT (admin sender den ikke lenger) — ellers ''.
    if (is_array($post['design_font'] ?? null)) {
        $lagret = amendo_nettside_font();
        $font = [
            'familie' => amendo_nettside_font_rens(['familie' => amendo_nettside_font_valg($post['design_font']['familie'] ?? '', $lagret['familie'])])['familie'],
            'url'     => array_key_exists('url', $post['design_font']) ? amendo_nettside_font_rens(['url' => $post['design_font']['url']])['url'] : '',
        ];
        update_option('amendo_design_font_overskrift', ($font['familie'] !== '' || $font['url'] !== '') ? wp_json_encode($font) : '');
    }
    if (array_key_exists('design_font_brodtekst', $post)) {
        $lagret = amendo_nettside_font_brodtekst()['familie'];
        $v = amendo_nettside_font_valg($post['design_font_brodtekst'], $lagret);
        update_option('amendo_design_font_brodtekst', amendo_nettside_font_rens(['familie' => $v])['familie']);
    }

    // Bare når bryterne er sendt (kortet har et skjult felt per bryter), så
    // et skjema uten dem aldri slår av beløpssikringen.
    if (is_array($post['drift'] ?? null)) {
        $drift = amendo_nettside_drift();
        foreach (array_keys(AMENDO_NETTSIDE_DRIFT) as $k) {
            if (array_key_exists($k, $post['drift'])) $drift[$k] = $post['drift'][$k] === '1';
        }
        update_option('amendo_drift', wp_json_encode($drift));
    }
}

// ── Admin ───────────────────────────────────────────────────────────────────

/** Merket ved et felt som bygges inn i nettsiden. */
function amendo_nettside_bygg_merke() {
    return '<span class="amendo-bygg-merke" title="Bygges inn i nettsiden. Når feltet endres, startes et nytt bygg etter 2 minutter.">🔨 Bygges inn</span>';
}

/** Kortet «Nettsiden» i fanen Butikk (inne i hovedskjemaet). */
function amendo_nettside_kort() {
    $lagret = amendo_nettside_domener_rens(amendo_nettside_json('amendo_butikk_domener'));
    $standard = amendo_nettside_vert((string) wp_parse_url(home_url(), PHP_URL_HOST));
    $bransje = amendo_nettside_bransje();
    $mork = (string) get_option('amendo_butikk_logo_mork', '');
    $hb = (string) get_option('amendo_helsebygget_navn', '');
    $hb_paa = function_exists('amendo_modul_aktiv') && amendo_modul_aktiv('helsebygget');
    $produkt = function_exists('amendo_levering_produkt_id') ? amendo_levering_produkt_id() : null;
    ?>
    <div class="amendo-card" id="nettside-felter">
        <input type="hidden" name="nettside_finnes" value="1">
        <h2>Nettsiden</h2>
        <p class="amendo-desc">Felter som bygges inn i nettsiden. Når et felt merket <?php echo amendo_nettside_bygg_merke(); ?> endres og lagres, starter nettsiden et nytt bygg etter 2 minutter (flere endringer samles i ett bygg). Status står på Oversikt. Tomme felter = som før.</p>
        <div class="amendo-field">
            <label for="butikk_domener">Domener <?php echo amendo_nettside_bygg_merke(); ?></label>
            <textarea id="butikk_domener" name="butikk_domener" rows="3" placeholder="<?php echo esc_attr($standard); ?>"><?php echo esc_textarea(implode("\n", $lagret)); ?></textarea>
            <p class="field-help">Ett domene per linje, uten https:// (f.eks. butikk.no og www.butikk.no). Tomt = <?php echo esc_html($standard !== '' ? $standard : 'WordPress-adressen'); ?>.</p>
        </div>
        <div class="amendo-field">
            <label for="butikk_bransje">Bransje <?php echo amendo_nettside_bygg_merke(); ?></label>
            <select id="butikk_bransje" name="butikk_bransje">
                <?php foreach (AMENDO_NETTSIDE_BRANSJER as $k => $navn): ?>
                <option value="<?php echo esc_attr($k); ?>" <?php selected($bransje, $k); ?>><?php echo esc_html($navn); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php if (function_exists('amendo_nettside_mal_felt')) amendo_nettside_mal_felt(); // 1.4.57 ?>
        <div class="amendo-field">
            <label>Andre felter som bygges inn</label>
            <ul class="amendo-bygg-liste">
                <li><strong>Firmanavn:</strong> <?php echo esc_html((string) get_option('amendo_butikk_navn', get_bloginfo('name'))); ?> <span class="field-help">— i Butikkinformasjon over</span></li>
                <li><strong>Logo for lys bakgrunn:</strong>
                    <?php if ($mork !== ''): ?><img src="<?php echo esc_url($mork); ?>" alt="" class="amendo-bygg-logo"><?php else: ?><em>ikke satt</em><?php endif; ?>
                    <span class="field-help">— i Butikkinformasjon over</span></li>
                <li><strong>Logo:</strong> <span class="field-help">— i Butikkinformasjon over</span></li>
                <li><strong>Tema, farger, fonter, forsideflate og hjørneradius:</strong> <a href="<?php echo esc_url(admin_url('admin.php?page=amendo-settings&tab=design')); ?>">Design</a></li>
                <li><strong>Telefon og e-post:</strong> <a href="<?php echo esc_url(admin_url('admin.php?page=amendo-settings&tab=kontakt')); ?>">Kontakt</a></li>
                <li><strong>Leveringspris og felt fra den gamle kassen:</strong> <a href="<?php echo esc_url(admin_url('admin.php?page=amendo-settings&tab=levering')); ?>">Levering &amp; Henting</a></li>
                <li><strong>Leveringsprodukt:</strong> <?php echo $produkt ? esc_html('#' . $produkt) : '<em>ikke satt</em>'; ?> <span class="field-help">— <a href="<?php echo esc_url(admin_url('admin.php?page=amendo-settings&tab=levering')); ?>">Levering &amp; Henting</a></span></li>
                <li><strong>Helsebygget-navn:</strong> <?php echo $hb !== '' ? esc_html($hb) : '<em>ikke satt</em>'; ?>
                    <span class="field-help">— <?php echo $hb_paa ? 'Helsebygget-fanen (under Bedrift)' : 'modulen Helsebygget er av'; ?></span></li>
            </ul>
        </div>
    </div>
    <?php
}

/** Kortet «Drift av nettsiden» i fanen Butikk. */
function amendo_nettside_drift_kort() {
    $d = amendo_nettside_drift();
    $rader = [
        'rydd_aktiv'       => ['Rydd ubetalte ordrer', 'Nettsiden kansellerer gamle ubetalte ordrer. Av = bare tørrkjøring (som RYDD_AKTIV uten verdi).'],
        'belopssikring'    => ['Beløpssikring i kassen', 'Nettsiden sjekker at betalt beløp er lik ordresummen. Bør alltid være på (som BELOPSSIKRING uten verdi).'],
        'epost_innlogging' => ['Innlogging med e-post', 'Kundene kan logge inn med e-post og passord (som EPOST_INNLOGGING uten verdi).'],
    ];
    ?>
    <div class="amendo-card" id="nettside-drift">
        <h2>Drift av nettsiden</h2>
        <p class="amendo-desc">Brytere nettsiden leser. De endrer ingenting i WordPress.</p>
        <?php foreach ($rader as $k => [$tittel, $hjelp]): ?>
        <div class="amendo-field">
            <label class="amendo-toggle-label">
                <input type="hidden" name="drift[<?php echo esc_attr($k); ?>]" value="0">
                <input type="checkbox" name="drift[<?php echo esc_attr($k); ?>]" value="1" <?php checked($d[$k]); ?>>
                <?php echo esc_html($tittel); ?>
            </label>
            <p class="field-help"><?php echo esc_html($hjelp); ?></p>
        </div>
        <?php endforeach; ?>
    </div>
    <?php
}

/** Kortene i fanen Design: temaets farger og overskriftsfonten. */
function amendo_nettside_design_kort() {
    $f = amendo_nettside_farger();
    $font = amendo_nettside_font();
    ?>
    <div class="amendo-card" id="nettside-farger">
        <h2>Farger i temaet <?php echo amendo_nettside_bygg_merke(); ?></h2>
        <p class="amendo-desc">Overstyrer temaets farger på nettsiden. Tomt felt = temaets farge. Format: #rrggbb.</p>
        <div class="amendo-grid-2">
            <?php foreach (AMENDO_NETTSIDE_FARGER as $k => $navn): ?>
            <div class="amendo-field amendo-temafarge">
                <label for="design_farger_<?php echo esc_attr($k); ?>"><?php echo esc_html($navn); ?> <code><?php echo esc_html($k); ?></code></label>
                <span class="amendo-fargeprove" style="background:<?php echo esc_attr($f[$k] !== '' ? $f[$k] : 'transparent'); ?>"></span>
                <input type="text" id="design_farger_<?php echo esc_attr($k); ?>" name="design_farger[<?php echo esc_attr($k); ?>]" value="<?php echo esc_attr($f[$k]); ?>" placeholder="Temaets" maxlength="7" pattern="#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})">
            </div>
            <?php endforeach; ?>
        </div>
    </div>
    <div class="amendo-card" id="nettside-font">
        <h2>Fonter <?php echo amendo_nettside_bygg_merke(); ?></h2>
        <p class="amendo-desc">Velg fra nettsidens fontutvalg. Fontene ligger på nettsiden selv, så ingen adresse trengs.</p>
        <div class="amendo-grid-2">
            <div class="amendo-field">
                <label for="design_font_familie">Overskrifter</label>
                <?php amendo_nettside_font_velger('design_font_familie', 'design_font[familie]', $font['familie']); ?>
            </div>
            <div class="amendo-field">
                <label for="design_font_brodtekst">Brødtekst</label>
                <?php amendo_nettside_font_velger('design_font_brodtekst', 'design_font_brodtekst', amendo_nettside_font_brodtekst()['familie']); ?>
            </div>
        </div>
    </div>
    <div class="amendo-card" id="nettside-form">
        <h2>Forsiden og hjørner <?php echo amendo_nettside_bygg_merke(); ?></h2>
        <div class="amendo-grid-2">
            <?php amendo_nettside_fargefelt('design_forsideflate', 'design_forsideflate', 'Farge på forsideflaten', amendo_nettside_forsideflate(), 'Flaten øverst på forsiden når den ikke har bilde. Tomt = temaets.'); ?>
            <div class="amendo-field">
                <label for="design_hjorneradius">Hjørneradius</label>
                <?php $r = amendo_nettside_hjorneradius(); ?>
                <input type="number" id="design_hjorneradius" name="design_hjorneradius" value="<?php echo esc_attr($r === null ? '' : (string) $r); ?>" min="0" max="<?php echo (int) AMENDO_NETTSIDE_RADIUS_MAKS; ?>" step="1" placeholder="Temaets" style="width:110px"> px
                <p class="field-help">Hvor runde hjørnene på kort og knapper er. 0 = skarpe hjørner. Tomt = temaets.</p>
            </div>
        </div>
    </div>
    <?php $u = amendo_nettside_utseende(); $kr = amendo_nettside_kategorirad_i_meny(); // 1.4.58 ?>
    <div class="amendo-card" id="nettside-retail">
        <h2>Utseende og meny <?php echo amendo_nettside_bygg_merke(); ?></h2>
        <p class="amendo-desc">Gjelder nettsidemalen Retail. «Som i dag» = nettsiden bruker det den har i dag.</p>
        <div class="amendo-grid-2">
            <div class="amendo-field">
                <label for="design_utseende">Utseende</label>
                <select id="design_utseende" name="design_utseende">
                    <option value="" <?php selected($u, ''); ?>>— Som i dag —</option>
                    <?php foreach (AMENDO_NETTSIDE_UTSEENDER as $k => $navn): ?>
                    <option value="<?php echo esc_attr($k); ?>" <?php selected($u, $k); ?>><?php echo esc_html($navn); ?></option>
                    <?php endforeach; ?>
                </select>
                <p class="field-help">Moderne eller klassisk stil på hele nettsiden.</p>
            </div>
            <div class="amendo-field">
                <label for="design_kategorirad_i_meny">Kategorirad i menyen</label>
                <select id="design_kategorirad_i_meny" name="design_kategorirad_i_meny">
                    <option value="" <?php echo $kr === null ? 'selected' : ''; ?>>— Som i dag —</option>
                    <option value="1" <?php echo $kr === true ? 'selected' : ''; ?>>På</option>
                    <option value="0" <?php echo $kr === false ? 'selected' : ''; ?>>Av</option>
                </select>
                <p class="field-help">Raden med kategorier og nedtrekk under hovedmenyen. Hvilke kategorier som vises, velger du under Produktvisning.</p>
            </div>
        </div>
    </div>
    <?php
}

/** Nedtrekkslisten med malens fontutvalg (+ en lagret verdi utenfor utvalget). */
function amendo_nettside_font_velger($id, $navn, $lagret) {
    $valgt = amendo_nettside_font_i_utvalg($lagret);
    $utenfor = ($lagret !== '' && $valgt === '') ? $lagret : '';
    ?>
    <select id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($navn); ?>">
        <option value="" <?php selected($lagret, ''); ?>>Temaets font</option>
        <?php foreach (AMENDO_NETTSIDE_FONTER as $f): ?>
        <option value="<?php echo esc_attr($f); ?>" <?php selected($valgt, $f); ?>><?php echo esc_html($f); ?></option>
        <?php endforeach; ?>
        <?php if ($utenfor !== ''): ?>
        <option value="<?php echo esc_attr($utenfor); ?>" selected><?php echo esc_html($utenfor . ' (lagret, ikke i utvalget)'); ?></option>
        <?php endif; ?>
    </select>
    <?php
}

/** Fargefelt med prøve og fargevelger. Tomt = ikke satt. */
function amendo_nettside_fargefelt($id, $navn, $etikett, $verdi, $hjelp) {
    $gyldig = amendo_nettside_farge($verdi);
    ?>
    <div class="amendo-field amendo-temafarge amendo-hovedfarge">
        <label for="<?php echo esc_attr($id); ?>"><?php echo esc_html($etikett); ?></label>
        <span class="amendo-fargeprove" style="background:<?php echo esc_attr($gyldig !== '' ? $gyldig : 'transparent'); ?>"></span>
        <input type="text" id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($navn); ?>" value="<?php echo esc_attr($verdi); ?>" placeholder="Ikke satt" maxlength="7" pattern="#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})">
        <input type="color" class="amendo-fargevelger" value="<?php echo esc_attr(strlen($gyldig) === 7 ? $gyldig : '#000000'); ?>" aria-label="<?php echo esc_attr('Velg ' . strtolower($etikett)); ?>" tabindex="-1">
        <p class="field-help"><?php echo esc_html($hjelp); ?></p>
    </div>
    <?php
}
