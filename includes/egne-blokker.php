<?php
/**
 * Egne blokker (1.4.60): HTML som butikken legger på faste plasser på
 * nettsiden, eller som en egen side, med et valgfritt tidsrom.
 *
 * KONTRAKTEN (Bendik 31.12.2026, plassene avtalt med retail-malen):
 *
 *   /settings → egne_blokker (alltid med, [] uten blokker):
 *     [{ id, plass, html, fra, til }]                              plass ≠ side
 *     [{ id, plass: "side", slug, tittel, beskrivelse, fra, til }]  INGEN html
 *   Bare blokker som ikke er utløpt (også planlagte), i rekkefølgen fra admin.
 *   Malen viser bare blokker der fra ≤ nå < til.
 *
 *   GET /egen-side/<slug> → 200 { slug, tittel, beskrivelse, html, fra, til }
 *   når siden finnes og gjelder nå, ellers 404 `amendo_egen_side_ukjent` —
 *   uten forskjell på ukjent og utenfor tidsrommet. Sideinnholdet ligger ikke
 *   i /settings (Bendik: ellers bærer hvert /settings-kall alt sideinnholdet).
 *   Ikke /side/<slug>: den svarer alltid 200 med `fields: []` for ukjente
 *   sider, og andre maler bruker den.
 *
 *   fra/til: ISO 8601 med offset i butikkens tidssone, til minuttet, eller null.
 *   Plassene: AMENDO_BLOKK_PLASSER. Ukjent plass lagres ikke.
 *   side: slug ^[a-z0-9-]{1,60}$ og unik, tittel påkrevd, beskrivelse ≤ 160.
 *   Tak: 50 blokker til sammen, 50 000 tegn HTML per blokk.
 *
 * RENSINGEN, ved lagring OG ved utlevering (så en endring rett i databasen
 * heller ikke slipper gjennom): wp_kses_post uten form/input/knapper,
 * object/embed og attributtet style (class er lov); img bare med https;
 * lenker http(s), mailto:, tel: og relative; iframe bare med https og en vert
 * i AMENDO_BLOKK_IFRAME (Google bare med stien /maps/embed), og bare
 * attributtene i AMENDO_BLOKK_IFRAME_ATTR — ingen srcdoc. Twitch sin `parent`
 * legger malen til selv.
 *
 * Revalidering: lagringen i admin varsler nettsiden som alle lagringer
 * (includes/revalidering.php). I tillegg en WP-Cron-jobb på hvert framtidige
 * fra/til, som sender ["innstillinger", "side"]. Feltet starter aldri et bygg
 * (det står ikke på lista i includes/bygg.php).
 *
 * Lagres som én option (`amendo_egne_blokker`) med markør og flagg — se
 * includes/lagring.php. Kortet står i Design og er skjult for bakeri-malen
 * til den leser feltet (includes/nettside-mal.php).
 */

if (!defined('ABSPATH')) exit;

const AMENDO_BLOKK_PLASSER = [
    'forside_over_hero'         => 'Forsiden – over toppbildet',
    'forside_under_hero'        => 'Forsiden – under toppbildet',
    'forside_under_kategorier'  => 'Forsiden – under kategoriflisene', // 1.4.61
    'forside_over_footer'       => 'Forsiden – over bunnen',
    'alle_toppstripe'           => 'Alle sider – stripe øverst',
    'alle_over_footer'          => 'Alle sider – over bunnen',
    'produkt_under_galleri'     => 'Produktsiden – under bildene',
    'produkt_over_kjopsknapp'   => 'Produktsiden – over kjøpsknappen',
    'produkt_under_beskrivelse' => 'Produktsiden – under beskrivelsen',
    'kategori_over_liste'       => 'Kategorisiden – over produktlista',
    'side'                      => 'Egen side',
];
const AMENDO_BLOKK_MAKS = 50;
const AMENDO_BLOKK_TEGN = 50000;
const AMENDO_BLOKK_BESKRIVELSE = 160;
const AMENDO_BLOKK_JOBB = 'amendo_egne_blokker_tid';
/** Vert => stien src må begynne med ('' = hvilken som helst). */
const AMENDO_BLOKK_IFRAME = [
    'www.youtube.com'          => '',
    'www.youtube-nocookie.com' => '',
    'player.twitch.tv'         => '',
    'clips.twitch.tv'          => '',
    'www.instagram.com'        => '',
    'player.vimeo.com'         => '',
    'www.google.com'           => '/maps/embed',
];
const AMENDO_BLOKK_IFRAME_ATTR = ['src', 'width', 'height', 'title', 'allow', 'allowfullscreen', 'loading', 'referrerpolicy', 'frameborder'];

add_filter('amendo_lagring_deler', function($deler) { return $deler + ['egne_blokker' => 'amendo_egne_blokker']; });
add_filter('amendo_lagring_navn', function($navn) { return $navn + ['egne_blokker' => 'Egne blokker']; });

// ── Rensing ─────────────────────────────────────────────────────────────────

/** Elementene og attributtene som er lov (wp_kses_post uten skjema, object/embed og style). */
function amendo_blokk_tillatt() {
    static $tillatt = null;
    if ($tillatt !== null) return $tillatt;
    $tillatt = wp_kses_allowed_html('post');
    foreach (['form', 'input', 'button', 'select', 'option', 'optgroup', 'textarea', 'fieldset', 'legend', 'label', 'object', 'embed', 'param', 'applet', 'script', 'style', 'link', 'meta', 'base', 'iframe', 'frame', 'frameset', 'svg', 'math'] as $t) unset($tillatt[$t]);
    foreach ($tillatt as $t => $attr) {
        if (!is_array($attr)) { $tillatt[$t] = []; continue; }
        unset($tillatt[$t]['style'], $tillatt[$t]['srcset'], $tillatt[$t]['sizes'], $tillatt[$t]['formaction'], $tillatt[$t]['action']);
        foreach (array_keys($tillatt[$t]) as $a) if (stripos((string) $a, 'on') === 0) unset($tillatt[$t][$a]);
    }
    $tillatt['iframe'] = array_fill_keys(AMENDO_BLOKK_IFRAME_ATTR, true);
    return $tillatt;
}

/** Vertene for iframe (filteret amendo_egne_blokker_iframe_verter kan legge til). */
function amendo_blokk_iframe_verter() {
    $v = apply_filters('amendo_egne_blokker_iframe_verter', AMENDO_BLOKK_IFRAME);
    return is_array($v) ? $v : AMENDO_BLOKK_IFRAME;
}

/** Er adressen en godkjent iframe-kilde? https, kjent vert (små bokstaver), riktig sti. */
function amendo_blokk_iframe_ok($src) {
    $src = html_entity_decode(trim((string) $src), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if (!preg_match('~^https://~', $src) || preg_match('~[\s\\\\]~', $src)) return false;
    $d = wp_parse_url($src);
    if (!is_array($d) || ($d['scheme'] ?? '') !== 'https' || isset($d['user']) || isset($d['pass']) || isset($d['port'])) return false;
    $vert = strtolower((string) ($d['host'] ?? ''));
    $verter = amendo_blokk_iframe_verter();
    if (!array_key_exists($vert, $verter)) return false;
    $sti = (string) $verter[$vert];
    if ($sti === '') return true;
    $har = (string) ($d['path'] ?? '');
    return $har === $sti || strpos($har, rtrim($sti, '/') . '/') === 0 || strpos($har, $sti . '?') === 0;
}

/** Attributtene i en tagg (etter kses), som [navn => verdi]. */
function amendo_blokk_attr($tagg) {
    $ut = [];
    foreach (wp_kses_hair($tagg, ['https', 'http', 'mailto', 'tel']) as $navn => $a) $ut[strtolower($navn)] = (string) ($a['value'] ?? '');
    return $ut;
}

/**
 * Renset HTML. `$fjernet` får det som ble tatt bort (elementnavn, «iframe fra
 * <vert>», «bilde uten https»), så admin kan si det.
 */
function amendo_blokk_rens_html($html, &$fjernet = null) {
    $fjernet = [];
    $html = is_scalar($html) ? (string) $html : '';
    if ($html === '') return '';
    $html = wp_check_invalid_utf8($html, true);

    // Elementer som forsvinner helt, med innholdet (kses ville latt teksten i script stå).
    // svg også (1.4.60, som retail-malen): ellers ble teksten i <text> o.l. stående.
    $html = preg_replace_callback('~<(script|style|svg|noscript|template|textarea|title|xmp|noembed|noframes)\b[^>]*>.*?</\1\s*>~is', function($m) use (&$fjernet) {
        $fjernet[] = strtolower($m[1]);
        return '';
    }, $html);

    $for = [];
    if (preg_match_all('~<([a-zA-Z][a-zA-Z0-9-]*)\b~', $html, $m)) $for = array_count_values(array_map('strtolower', $m[1]));

    $html = wp_kses($html, amendo_blokk_tillatt(), ['http', 'https', 'mailto', 'tel']);

    // iframe: bare godkjente kilder; ellers bort, med det som står mellom taggene.
    $html = preg_replace_callback('~<iframe\b([^>]*)>(.*?)</iframe\s*>|<iframe\b([^>]*)/?>~is', function($m) use (&$fjernet) {
        $attr = amendo_blokk_attr($m[1] !== '' ? $m[1] : ($m[3] ?? ''));
        if (!amendo_blokk_iframe_ok($attr['src'] ?? '')) {
            $vert = wp_parse_url(html_entity_decode((string) ($attr['src'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'), PHP_URL_HOST);
            $fjernet[] = 'iframe' . ($vert ? ' fra ' . sanitize_text_field((string) $vert) : ' uten godkjent adresse');
            return '';
        }
        $ut = '<iframe';
        foreach (AMENDO_BLOKK_IFRAME_ATTR as $a) {
            if (!array_key_exists($a, $attr)) continue;
            $ut .= ' ' . $a . ($attr[$a] === '' && in_array($a, ['allowfullscreen'], true) ? '' : '="' . esc_attr($attr[$a]) . '"');
        }
        return $ut . '></iframe>';
    }, $html);

    // img: bare https.
    $html = preg_replace_callback('~<img\b([^>]*)/?>~i', function($m) use (&$fjernet) {
        $src = html_entity_decode((string) (amendo_blokk_attr($m[1])['src'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (preg_match('~^https://[^\s/]~i', trim($src))) return $m[0];
        $fjernet[] = 'bilde uten https';
        return '';
    }, $html);

    $etter = [];
    if (preg_match_all('~<([a-zA-Z][a-zA-Z0-9-]*)\b~', $html, $m)) $etter = array_count_values(array_map('strtolower', $m[1]));
    foreach ($for as $t => $n) {
        if ($t === 'iframe' || $t === 'img') continue; // sagt over, med grunnen
        if (($etter[$t] ?? 0) < $n) $fjernet[] = $t;
    }
    $fjernet = array_values(array_unique($fjernet));
    return trim($html);
}

// ── Tid ─────────────────────────────────────────────────────────────────────

/** 'Y-m-d\TH:i' (som datetime-local) i butikkens tidssone, ellers ''. */
function amendo_blokk_tid($v) {
    $v = is_scalar($v) ? trim(str_replace(' ', 'T', (string) $v)) : '';
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(:\d{2})?$/', $v, $m)) return '';
    if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || (int) $m[4] > 23 || (int) $m[5] > 59) return '';
    $d = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', substr($v, 0, 16), wp_timezone());
    return $d ? $d->format('Y-m-d\TH:i') : '';
}

/** Tidsstempel for en lagret tid, eller null. */
function amendo_blokk_ts($v) {
    if ($v === '' || $v === null) return null;
    $d = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', (string) $v, wp_timezone());
    return $d ? $d->getTimestamp() : null;
}

/** ISO 8601 med offset (som nettsiden får), eller null. */
function amendo_blokk_iso($v) {
    $ts = amendo_blokk_ts($v);
    return $ts === null ? null : wp_date('c', $ts);
}

/** «Nå» — filteret er for testene. */
function amendo_blokk_naa() {
    return (int) apply_filters('amendo_egne_blokker_naa', time());
}

/** 'aktiv', 'kommer', 'utlopt' eller 'aldri' (til er ikke etter fra). */
function amendo_blokk_status(array $b, $naa = null) {
    $naa = $naa ?? amendo_blokk_naa();
    $fra = amendo_blokk_ts($b['fra'] ?? '');
    $til = amendo_blokk_ts($b['til'] ?? '');
    if ($fra !== null && $til !== null && $til <= $fra) return 'aldri';
    if ($fra !== null && $naa < $fra) return 'kommer';
    if ($til !== null && $naa >= $til) return 'utlopt';
    return 'aktiv';
}

// ── Lista ───────────────────────────────────────────────────────────────────

/** Slug som kontrakten krever, ellers ''. */
function amendo_blokk_slug($v) {
    $v = is_scalar($v) ? strtolower(trim((string) $v)) : '';
    return preg_match('/^[a-z0-9-]{1,60}$/', $v) ? $v : '';
}

/**
 * Renset liste. ID-ene som finnes, står; nye får «blokk-N». Ukjent plass,
 * side uten gyldig slug/tittel, en slug som er brukt og alt over taket faller
 * ut (amendo_egne_blokker_feil() avviser lagringen før det skjer fra admin).
 * `$fjernet` får [indeks => det rensingen tok bort].
 */
function amendo_blokk_rens_liste(array $liste, &$fjernet = null, $rens_html = null) {
    $fjernet = [];
    $brukt = [];
    foreach ($liste as $b) {
        $id = is_array($b) && is_scalar($b['id'] ?? null) ? (string) $b['id'] : '';
        if (preg_match('/^blokk-\d{1,6}$/', $id)) $brukt[$id] = false;
    }
    $ut = [];
    $slugs = [];
    $neste = 1;
    foreach (array_values($liste) as $i => $b) {
        if (!is_array($b) || count($ut) >= AMENDO_BLOKK_MAKS) continue;
        $plass = is_scalar($b['plass'] ?? null) ? (string) $b['plass'] : '';
        if (!array_key_exists($plass, AMENDO_BLOKK_PLASSER)) continue;
        $raa = is_scalar($b['html'] ?? null) ? (string) $b['html'] : '';
        if (mb_strlen($raa) > AMENDO_BLOKK_TEGN) continue;
        // $rens_html (callable($plass, $slug)): bare de blokkene får HTML-en renset
        // og med; de andre får '' (så /settings ikke renser alt sideinnholdet).
        $slug_raa = amendo_blokk_slug($b['slug'] ?? '');
        $tatt = [];
        $renses = $rens_html === null || $rens_html($plass, $slug_raa);
        $html = $renses ? amendo_blokk_rens_html($raa, $tatt) : '';
        $rad = ['id' => '', 'plass' => $plass, 'html' => $html];
        if ($plass === 'side') {
            $slug = amendo_blokk_slug($b['slug'] ?? '');
            $tittel = sanitize_text_field((string) (is_scalar($b['tittel'] ?? null) ? $b['tittel'] : ''));
            if ($slug === '' || $tittel === '' || isset($slugs[$slug])) continue;
            $slugs[$slug] = true;
            $rad['slug'] = $slug;
            $rad['tittel'] = $tittel;
            $rad['beskrivelse'] = mb_substr(sanitize_text_field((string) (is_scalar($b['beskrivelse'] ?? null) ? $b['beskrivelse'] : '')), 0, AMENDO_BLOKK_BESKRIVELSE);
        } elseif ($renses && $html === '') {
            continue; // en blokk som ble tom av rensingen
        }
        $id = is_scalar($b['id'] ?? null) ? (string) $b['id'] : '';
        if (!array_key_exists($id, $brukt) || $brukt[$id]) {
            while (array_key_exists('blokk-' . $neste, $brukt)) $neste++;
            $id = 'blokk-' . $neste;
        }
        $brukt[$id] = true;
        $rad['id'] = $id;
        $rad['navn'] = sanitize_text_field((string) (is_scalar($b['navn'] ?? null) ? $b['navn'] : ''));
        $rad['fra'] = amendo_blokk_tid($b['fra'] ?? '');
        $rad['til'] = amendo_blokk_tid($b['til'] ?? '');
        if ($tatt) $fjernet[$i] = $tatt;
        $ut[] = $rad;
    }
    return $ut;
}

/** Alle blokkene, renset (også HTML-en, på nytt), i rekkefølgen fra admin. */
function amendo_egne_blokker_alle($rens_html = null) {
    $raa = json_decode((string) get_option('amendo_egne_blokker', '[]'), true);
    return amendo_blokk_rens_liste(is_array($raa) ? $raa : [], $fjernet, $rens_html);
}

/** Det /settings gir: ikke utløpte, sider uten html. */
function amendo_egne_blokker_rest() {
    $ut = [];
    foreach (amendo_egne_blokker_alle(function($plass) { return $plass !== 'side'; }) as $b) {
        $status = amendo_blokk_status($b);
        if ($status === 'utlopt' || $status === 'aldri') continue;
        $rad = ['id' => $b['id'], 'plass' => $b['plass']];
        if ($b['plass'] === 'side') {
            $rad += ['slug' => $b['slug'], 'tittel' => $b['tittel'], 'beskrivelse' => $b['beskrivelse']];
        } else {
            $rad['html'] = $b['html'];
        }
        $rad['fra'] = amendo_blokk_iso($b['fra']);
        $rad['til'] = amendo_blokk_iso($b['til']);
        $ut[] = $rad;
    }
    return $ut;
}

add_filter('amendo_settings_svar', function($svar) {
    $svar['egne_blokker'] = amendo_egne_blokker_rest();
    return $svar;
}, 5);

// ── GET /egen-side/<slug> ───────────────────────────────────────────────────

add_action('rest_api_init', function() {
    register_rest_route('amendo-settings/v1', '/egen-side/(?P<slug>[a-z0-9-]{1,60})', [
        'methods'             => 'GET',
        'callback'            => 'amendo_egen_side_rest',
        'permission_callback' => '__return_true',
    ]);
});

function amendo_egen_side_rest($request) {
    $slug = amendo_blokk_slug($request['slug'] ?? '');
    $bare = function($plass, $s) use ($slug) { return $plass === 'side' && $s === $slug; };
    foreach (amendo_egne_blokker_alle($bare) as $b) {
        if ($b['plass'] !== 'side' || $b['slug'] !== $slug || $slug === '') continue;
        if (amendo_blokk_status($b) !== 'aktiv') break;
        return new WP_REST_Response([
            'slug'        => $b['slug'],
            'tittel'      => $b['tittel'],
            'beskrivelse' => $b['beskrivelse'],
            'html'        => $b['html'],
            'fra'         => amendo_blokk_iso($b['fra']),
            'til'         => amendo_blokk_iso($b['til']),
        ], 200);
    }
    return new WP_Error('amendo_egen_side_ukjent', 'Siden finnes ikke.', ['status' => 404]);
}

// ── Lagring ─────────────────────────────────────────────────────────────────

/** Blokkene fra skjemaet, eller null når delen ikke skal lagres. */
function amendo_egne_blokker_fra_post(array $post) {
    $inn = $post['egne_blokker'] ?? null;
    if (!is_array($inn) || empty($inn['finnes']) || !amendo_lagring_skal_lagre($post, 'egne_blokker')) return null;
    return array_values(is_array($inn['blokker'] ?? null) ? $inn['blokker'] : []);
}

/**
 * Det som avviser HELE lagringen (som en åpen dag uten klokkeslett): for
 * mange blokker, for lang HTML, en side uten gyldig adresse eller tittel, og
 * to sider med samme adresse. Tekster til beskjeden i admin, høyst 10.
 */
function amendo_egne_blokker_feil(array $post) {
    $liste = amendo_egne_blokker_fra_post($post);
    if ($liste === null) return [];
    $feil = [];
    $antall = 0;
    $slugs = [];
    foreach ($liste as $i => $b) {
        if (!is_array($b)) continue;
        $plass = is_scalar($b['plass'] ?? null) ? (string) $b['plass'] : '';
        $raa = is_scalar($b['html'] ?? null) ? (string) $b['html'] : '';
        if ($plass === '' && trim($raa) === '' && trim((string) (is_scalar($b['slug'] ?? null) ? $b['slug'] : '')) === '') continue; // tom rad
        $antall++;
        $navn = 'blokk ' . ($i + 1);
        if (mb_strlen($raa) > AMENDO_BLOKK_TEGN) $feil[] = $navn . ': over ' . number_format(AMENDO_BLOKK_TEGN, 0, ',', ' ') . ' tegn';
        if ($plass !== 'side') continue;
        $slug = amendo_blokk_slug($b['slug'] ?? '');
        if ($slug === '') { $feil[] = $navn . ': adressen kan bare ha a–z, 0–9 og bindestrek (høyst 60)'; continue; }
        if (sanitize_text_field((string) (is_scalar($b['tittel'] ?? null) ? $b['tittel'] : '')) === '') $feil[] = $navn . ': siden mangler tittel';
        if (isset($slugs[$slug])) $feil[] = $navn . ': adressen /' . $slug . ' er brukt av blokk ' . ($slugs[$slug] + 1);
        else $slugs[$slug] = $i;
    }
    if ($antall > AMENDO_BLOKK_MAKS) array_unshift($feil, 'over ' . AMENDO_BLOKK_MAKS . ' blokker (' . $antall . ')');
    return array_slice($feil, 0, 10);
}

add_action('amendo_lagre_innstillinger', function(array $post) {
    $liste = amendo_egne_blokker_fra_post($post);
    if ($liste === null) return;
    $ut = amendo_blokk_rens_liste($liste, $fjernet);
    update_option('amendo_egne_blokker', wp_json_encode($ut, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), false);
    amendo_egne_blokker_planlegg($ut);
    // Det rensingen tok bort, til beskjeden etter omdirigeringen (bare for denne brukeren).
    $tekst = [];
    foreach ($fjernet as $i => $tatt) $tekst[] = 'blokk ' . ($i + 1) . ': ' . implode(', ', $tatt);
    if ($tekst) set_transient('amendo_egne_blokker_renset_' . get_current_user_id(), array_slice($tekst, 0, 20), 10 * MINUTE_IN_SECONDS);
});

/** Én jobb per framtidig fra/til (sekundet etter), så nettsiden oppdateres når en blokk starter eller slutter. */
function amendo_egne_blokker_planlegg(array $blokker) {
    // Alle, uansett argument (wp_clear_scheduled_hook() tar bare dem uten argumenter).
    wp_unschedule_hook(AMENDO_BLOKK_JOBB);
    $naa = time();
    $tider = [];
    foreach ($blokker as $b) {
        foreach (['fra', 'til'] as $f) {
            $ts = amendo_blokk_ts($b[$f] ?? '');
            if ($ts !== null && $ts > $naa) $tider[$ts] = true;
        }
    }
    $tider = array_keys($tider);
    sort($tider);
    foreach (array_slice($tider, 0, 2 * AMENDO_BLOKK_MAKS) as $ts) wp_schedule_single_event($ts + 1, AMENDO_BLOKK_JOBB, [$ts]);
}

add_action(AMENDO_BLOKK_JOBB, function() {
    if (function_exists('amendo_revalider')) amendo_revalider(['innstillinger', 'side']);
});

// ── Admin ───────────────────────────────────────────────────────────────────

/** Én blokk. `$i` er et tall, eller «__i__» i malen. */
function amendo_egne_blokker_rad($i, array $b) {
    $n = 'egne_blokker[blokker][' . $i . ']';
    $plass = $b['plass'] ?? '';
    $status = $b ? amendo_blokk_status($b) : '';
    $tekster = [
        'aktiv'  => 'Vises nå',
        'kommer' => 'Vises fra ' . (($b['fra'] ?? '') !== '' ? wp_date('j.n.Y H:i', (int) amendo_blokk_ts($b['fra'])) : ''),
        'utlopt' => 'Utløpt',
        'aldri'  => '⚠ «Vis til» er ikke etter «Vis fra» – vises aldri',
    ];
    $tittel = ($b['navn'] ?? '') !== '' ? $b['navn'] : ($plass === 'side' && !empty($b['slug']) ? '/' . $b['slug'] : (AMENDO_BLOKK_PLASSER[$plass] ?? 'Ny blokk'));
    ?>
    <div class="avdeling-kort blokk-rad">
        <div class="avdeling-header">
            <span class="blokk-tittel"><?php echo esc_html($tittel); ?></span>
            <?php if ($status): ?><span class="sesong-status sesong-status-<?php echo esc_attr($status); ?>"><?php echo esc_html($tekster[$status]); ?></span><?php endif; ?>
            <button type="button" class="amendo-btn-secondary blokk-opp" title="Flytt opp">↑</button>
            <button type="button" class="amendo-btn-secondary blokk-ned" title="Flytt ned">↓</button>
            <button type="button" class="amendo-btn-danger blokk-slett">Slett</button>
        </div>
        <div class="avdeling-body">
            <input type="hidden" name="<?php echo esc_attr($n); ?>[id]" value="<?php echo esc_attr($b['id'] ?? ''); ?>">
            <div class="amendo-grid-2">
                <div class="amendo-field"><label>Plass på nettsiden</label>
                    <select name="<?php echo esc_attr($n); ?>[plass]" class="blokk-plass">
                        <option value="">— Velg plass —</option>
                        <?php foreach (AMENDO_BLOKK_PLASSER as $k => $tekst): ?>
                            <option value="<?php echo esc_attr($k); ?>" <?php selected($plass, $k); ?>><?php echo esc_html($tekst); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="amendo-field"><label>Navn i admin (valgfritt)</label><input type="text" name="<?php echo esc_attr($n); ?>[navn]" value="<?php echo esc_attr($b['navn'] ?? ''); ?>" placeholder="Julestrømming"></div>
            </div>
            <div class="blokk-bare-side" <?php echo $plass === 'side' ? '' : 'hidden'; ?>>
                <div class="amendo-grid-2">
                    <div class="amendo-field"><label>Adresse</label><input type="text" name="<?php echo esc_attr($n); ?>[slug]" value="<?php echo esc_attr($b['slug'] ?? ''); ?>" placeholder="kart" pattern="[a-z0-9\-]{1,60}" maxlength="60"><p class="field-help">Siden blir /adressen. Bare a–z, 0–9 og bindestrek.</p></div>
                    <div class="amendo-field"><label>Tittel</label><input type="text" name="<?php echo esc_attr($n); ?>[tittel]" value="<?php echo esc_attr($b['tittel'] ?? ''); ?>"></div>
                </div>
                <div class="amendo-field"><label>Beskrivelse for søkemotorer (valgfritt)</label><input type="text" name="<?php echo esc_attr($n); ?>[beskrivelse]" value="<?php echo esc_attr($b['beskrivelse'] ?? ''); ?>" maxlength="<?php echo (int) AMENDO_BLOKK_BESKRIVELSE; ?>"></div>
            </div>
            <div class="amendo-field"><label>HTML</label><textarea name="<?php echo esc_attr($n); ?>[html]" rows="6" class="blokk-html" maxlength="<?php echo (int) AMENDO_BLOKK_TEGN; ?>" spellcheck="false"><?php echo esc_textarea($b['html'] ?? ''); ?></textarea>
                <p class="field-help">Script, style-attributter og skjemaer fjernes. Video og kart bare fra YouTube, Twitch, Instagram, Vimeo og Google Maps (innbyggingsadressen).</p></div>
            <div class="amendo-grid-2">
                <div class="amendo-field"><label>Vis fra</label><input type="datetime-local" name="<?php echo esc_attr($n); ?>[fra]" value="<?php echo esc_attr($b['fra'] ?? ''); ?>"><p class="field-help">Tomt = fra nå.</p></div>
                <div class="amendo-field"><label>Vis til</label><input type="datetime-local" name="<?php echo esc_attr($n); ?>[til]" value="<?php echo esc_attr($b['til'] ?? ''); ?>"><p class="field-help">Tomt = til den slettes.</p></div>
            </div>
        </div>
    </div>
    <?php
}

/** Kortet i Design (amendo-settings.php). */
function amendo_egne_blokker_kort() {
    $blokker = amendo_egne_blokker_alle();
    $renset = get_transient('amendo_egne_blokker_renset_' . get_current_user_id());
    if ($renset) delete_transient('amendo_egne_blokker_renset_' . get_current_user_id());
    ?>
    <div class="amendo-card" id="egne-blokker" data-amendo-del="egne_blokker">
        <?php amendo_lagring_felt('egne_blokker'); ?>
        <input type="hidden" name="egne_blokker[finnes]" value="1">
        <h2>Egne blokker</h2>
        <p class="amendo-desc">Egen HTML på faste plasser på nettsiden, eller som en egen side, med et valgfritt tidsrom (butikkens tidssone, til minuttet). Endringer vises på nettsiden innen få minutter, også når en blokk starter eller slutter. Aldri i kassen. Høyst <?php echo (int) AMENDO_BLOKK_MAKS; ?> blokker.</p>
        <?php if (is_array($renset) && $renset): ?>
            <div class="amendo-notice amendo-notice-avvist">Noe ble fjernet fra HTML-en da den ble lagret: <?php echo esc_html(implode('; ', $renset)); ?>.</div>
        <?php endif; ?>
        <div id="blokk-liste" class="amendo-repeter-liste">
            <?php foreach ($blokker as $i => $b) amendo_egne_blokker_rad($i, $b); ?>
        </div>
        <button type="button" class="amendo-btn-secondary" id="blokk-legg-til">+ Legg til blokk</button>
        <template id="blokk-mal"><?php amendo_egne_blokker_rad('__i__', []); ?></template>
    </div>
    <?php
}
