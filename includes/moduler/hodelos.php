<?php
/**
 * Modulen «Hodeløs modus» (1.4.61, kontrakten med Bendik og retail-malen
 * 31.12.2026). Lastes bare når modulen er på — se includes/moduler.php.
 *
 * Før et domenebytte, når nettsiden (Frontend-URL) tar over butikkens adresse
 * og WordPress bare er bakrommet:
 *
 * 1. OMDIRIGERING (301). En vanlig sidevisning på WordPress-adressen (GET/HEAD
 *    via template_redirect) sendes til Frontend-URL med SAMME sti og
 *    spørrestreng — retail-malen leser produkt- og kategoribasen fra
 *    WooCommerce, så stiene er like (Bendik: ingen oversetting; sider malen
 *    ikke har, tar malens egen omdirigeringsliste). Admin, REST, wc-api, cron,
 *    admin-ajax og wc-ajax når aldri template_redirect. ALDRI omdirigert:
 *    - innloggede som kan redigere innhold (`edit_posts`) — forhåndsvisning
 *      og Elementor må virke;
 *    - når verten i forespørselen ER Frontend-URL sin (ingen løkker);
 *    - wp-login.php (alle handlinger), WooCommerce sine endepunkter for
 *      betaling (`order-pay`), kvittering (`order-received`) og nytt passord
 *      (`lost-password`) — kjent igjen med is_wc_endpoint_url(), så det
 *      virker uansett hva kassesiden heter (/kassen/ hos en butikk): malen
 *      sender «betal ordre» og «nytt passord» hit;
 *    - /.well-known/ (Apple Pay, sertifikater), robots.txt, favicon,
 *      forhåndsvisning (?preview=true) og sitemapene (Rank Math, WordPress);
 *    - POST og alt annet enn GET/HEAD.
 *    Filteret `amendo_hodelos_url` ($url, $sti) kan overstyre målet ('' = ikke).
 *
 * 2. NOINDEX på det som ikke omdirigeres: `X-Robots-Tag: noindex, nofollow`
 *    på sider, REST, wc-api og wp-login.php, og noindex via wp_robots.
 *    robots.txt røres ikke (en Disallow ville skjult noindex).
 *
 * 3. E-POST (woocommerce_mail_content, HTML og ren tekst): lenker til
 *    WordPress-verten får Frontend-URL som vert, UNNTATT «betal ordre»
 *    (order-pay / pay_for_order), «nytt passord» (wp-login.php,
 *    lost-password), wp-admin, wp-json, wc-api og wp-content. Bilder (src)
 *    røres ikke. Lenker til /sett-passord peker allerede til nettsiden.
 *
 * 4. PRODUKTLENKER (produktstrømmene: Google for WooCommerce og
 *    Facebook-katalogen bruker get_permalink()): post_type_link for product
 *    og term_link for product_cat/product_tag får Frontend-URL som vert —
 *    men IKKE i REST-svarene frontendene leser (wc/v1–v3, wc/store, wp/v2:
 *    `permalink` som før) og ikke i forhåndsvisningslenker.
 *
 * Gjør ingenting uten en Frontend-URL med https. home_url, siteurl, /settings
 * og REST-svarene endres ikke.
 */

if (!defined('ABSPATH')) exit;

/** Frontend-URL (bare https, uten sti) som ['opphav' => 'https://vert[:port]', 'vert' => …], eller null. */
function amendo_hodelos_mal() {
    $url = (string) get_option('amendo_frontend_url', '');
    $d = wp_parse_url(trim($url));
    if (!is_array($d) || ($d['scheme'] ?? '') !== 'https' || empty($d['host'])) return null;
    $vert = strtolower($d['host']);
    $opphav = 'https://' . $vert . (isset($d['port']) ? ':' . (int) $d['port'] : '');
    return ['opphav' => $opphav, 'vert' => $vert . (isset($d['port']) ? ':' . (int) $d['port'] : '')];
}

/** WordPress sine verter (home og siteurl), med port, små bokstaver. */
function amendo_hodelos_wp_verter() {
    $ut = [];
    foreach ([home_url('/'), site_url('/')] as $u) {
        $d = wp_parse_url($u);
        if (!empty($d['host'])) $ut[] = strtolower($d['host']) . (isset($d['port']) ? ':' . (int) $d['port'] : '');
    }
    return array_values(array_unique($ut));
}

/** Verten i forespørselen, med port. */
function amendo_hodelos_foresporsel_vert() {
    return strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
}

// ── 1. Omdirigering ─────────────────────────────────────────────────────────

/** Er stien et sitemap eller stilarket til et (Rank Math, WordPress, Yoast)? */
function amendo_hodelos_er_sitemap($sti) {
    if (get_query_var('sitemap') !== '' || get_query_var('sitemap-stylesheet') !== '' || get_query_var('xsl') !== '') return true;
    return (bool) preg_match('~(^|/)([a-z0-9_-]*sitemap[a-z0-9_-]*\.(xml|xsl)|wp-sitemap[^/]*)$~i', $sti);
}

/** Skal denne sidevisningen omdirigeres? Målet, eller ''. */
function amendo_hodelos_mal_for_foresporsel() {
    $mal = amendo_hodelos_mal();
    if (!$mal) return '';
    $metode = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($metode !== 'GET' && $metode !== 'HEAD') return '';
    if (is_admin() || wp_doing_ajax() || wp_doing_cron() || (defined('REST_REQUEST') && REST_REQUEST)) return '';
    if (amendo_hodelos_foresporsel_vert() === $mal['vert']) return ''; // samme vert som nettsiden: aldri en løkke
    if (is_user_logged_in() && current_user_can('edit_posts')) return '';

    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
    $sti = (string) wp_parse_url($uri, PHP_URL_PATH);
    if (preg_match('~(^|/)wp-login\.php$~i', $sti) || strpos($sti, '/.well-known/') !== false) return '';
    if (function_exists('is_robots') && is_robots()) return '';
    if (function_exists('is_favicon') && is_favicon()) return '';
    if (is_preview() || isset($_GET['preview']) || isset($_GET['elementor-preview'])) return '';
    if (function_exists('is_wc_endpoint_url') && (is_wc_endpoint_url('order-pay') || is_wc_endpoint_url('order-received') || is_wc_endpoint_url('lost-password'))) return '';
    if (isset($_GET['pay_for_order']) || isset($_GET['wc-api']) || isset($_GET['wc-ajax'])) return '';
    if (amendo_hodelos_er_sitemap($sti)) return '';

    $url = $mal['opphav'] . ($uri !== '' && $uri[0] === '/' ? $uri : '/' . $uri);
    return (string) apply_filters('amendo_hodelos_url', $url, $sti);
}

add_action('template_redirect', function() {
    $url = amendo_hodelos_mal_for_foresporsel();
    if ($url === '') return;
    wp_redirect($url, 301, 'amendo-settings');
    exit;
}, 0);

// ── 2. noindex ──────────────────────────────────────────────────────────────

function amendo_hodelos_noindex_header() {
    if (amendo_hodelos_mal() && !headers_sent()) header('X-Robots-Tag: noindex, nofollow', true);
}
add_action('send_headers', 'amendo_hodelos_noindex_header');
add_action('login_init', 'amendo_hodelos_noindex_header');
add_action('woocommerce_api_request', 'amendo_hodelos_noindex_header', 0);
add_filter('rest_post_dispatch', function($svar) {
    if (amendo_hodelos_mal() && $svar instanceof WP_HTTP_Response) $svar->header('X-Robots-Tag', 'noindex, nofollow');
    return $svar;
}, 99);
add_filter('wp_robots', function($robots) {
    if (!amendo_hodelos_mal()) return $robots;
    $robots['noindex'] = true;
    $robots['nofollow'] = true;
    unset($robots['max-image-preview']);
    return $robots;
}, 99);

// ── 3 og 4. Lenker ──────────────────────────────────────────────────────────

/**
 * En lenke med WordPress-verten → samme lenke med Frontend-URL sin vert.
 * $epost = true: «betal ordre» og «nytt passord» beholder WordPress-verten.
 * Alt annet (annen vert, wp-admin, wp-json, wc-api, wp-content …) uendret.
 */
function amendo_hodelos_lenke($url, $epost = false) {
    $mal = amendo_hodelos_mal();
    if (!$mal || !is_string($url) || $url === '') return $url;
    $d = wp_parse_url(html_entity_decode($url, ENT_QUOTES));
    if (!is_array($d) || empty($d['host'])) return $url;
    $vert = strtolower($d['host']) . (isset($d['port']) ? ':' . (int) $d['port'] : '');
    if (!in_array($vert, amendo_hodelos_wp_verter(), true)) return $url;
    $sti = (string) ($d['path'] ?? '/');
    $sporring = (string) ($d['query'] ?? '');
    if (preg_match('~^/(wp-admin|wp-json|wp-content|wp-includes)(/|$)|(^|/)(wp-login\.php|xmlrpc\.php|wp-cron\.php)$~i', $sti)) return $url;
    if (preg_match('~(^|&)(wc-api|rest_route)=~', $sporring)) return $url;
    if ($epost) {
        $betal = trim((string) get_option('woocommerce_checkout_pay_endpoint', 'order-pay'), '/') ?: 'order-pay';
        $passord = trim((string) get_option('woocommerce_myaccount_lost_password_endpoint', 'lost-password'), '/') ?: 'lost-password';
        if (preg_match('~(^|&)pay_for_order=~', $sporring)) return $url;
        foreach ([$betal, $passord] as $ende) {
            if (preg_match('~/' . preg_quote($ende, '~') . '(/|$)~i', $sti)) return $url;
        }
    }
    // Bytt bare opphavet; resten av lenken står tegn for tegn.
    return preg_replace('~^(https?:)?//[^/?#]+~i', $mal['opphav'], $url, 1);
}

/**
 * WooCommerce-e-post: href i taggene og URL-er i teksten (ren tekst, eller
 * en adresse skrevet ut i HTML). Andre attributter (src) røres ikke.
 */
function amendo_hodelos_epost($innhold) {
    if (!is_string($innhold) || $innhold === '' || !amendo_hodelos_mal()) return $innhold;
    $biter = preg_split('~(<[^>]*>)~', $innhold, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($biter === false) return $innhold;
    foreach ($biter as $i => $bit) {
        if ($bit === '') continue;
        if ($bit[0] === '<') {
            $biter[$i] = preg_replace_callback('~(\bhref\s*=\s*)(["\'])(.*?)\2~is', function($m) {
                return $m[1] . $m[2] . amendo_hodelos_lenke($m[3], true) . $m[2];
            }, $bit);
        } else {
            $biter[$i] = preg_replace_callback('~https?://[^\s<>"\']+~i', function($m) {
                return amendo_hodelos_lenke($m[0], true);
            }, $bit);
        }
    }
    return implode('', $biter);
}
add_filter('woocommerce_mail_content', 'amendo_hodelos_epost', 99);

/** REST-svarene frontendene leser skal ha `permalink` som før. */
function amendo_hodelos_rest_som_for() {
    if (!(defined('REST_REQUEST') && REST_REQUEST)) return false;
    $rute = (string) ($GLOBALS['wp']->query_vars['rest_route'] ?? '');
    if ($rute === '' && isset($_SERVER['REQUEST_URI'])) {
        $sti = (string) wp_parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
        $prefiks = '/' . trim(rest_get_url_prefix(), '/');
        $pos = strpos($sti, $prefiks . '/');
        $rute = $pos !== false ? substr($sti, $pos + strlen($prefiks)) : '';
    }
    return (bool) preg_match('~^/(wc/v[0-9]+|wc/store|wp/v2)(/|$)~', $rute);
}

function amendo_hodelos_permalenke($url) {
    if (amendo_hodelos_rest_som_for()) return $url;
    return amendo_hodelos_lenke($url, false);
}
add_filter('post_type_link', function($url, $post) {
    return in_array($post->post_type ?? '', ['product', 'product_variation'], true) ? amendo_hodelos_permalenke($url) : $url;
}, 99, 2);
add_filter('term_link', function($url, $term, $taksonomi) {
    return in_array($taksonomi, ['product_cat', 'product_tag'], true) ? amendo_hodelos_permalenke($url) : $url;
}, 99, 3);
// Forhåndsvisning skjer i WordPress (redaktørene omdirigeres ikke).
add_filter('preview_post_link', function($url) {
    $mal = amendo_hodelos_mal();
    if (!$mal || !is_string($url)) return $url;
    $d = wp_parse_url($url);
    $vert = strtolower($d['host'] ?? '') . (isset($d['port']) ? ':' . (int) $d['port'] : '');
    if ($vert !== $mal['vert']) return $url;
    $h = wp_parse_url(home_url('/'));
    $opphav = ($h['scheme'] ?? 'https') . '://' . ($h['host'] ?? '') . (isset($h['port']) ? ':' . (int) $h['port'] : '');
    return preg_replace('~^(https?:)?//[^/?#]+~i', $opphav, $url, 1);
}, 99);
