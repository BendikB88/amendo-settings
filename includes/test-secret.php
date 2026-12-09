<?php
/**
 * Test-secret for Vercel Preview (1.4.55).
 *
 * Preview-deployene skal kunne regne ut frakt og rabatt mot en ekte butikk,
 * men aldri lage noe. Kasse-secreten kan derfor ikke ligge der, så de får sin
 * egen: `amendo_kasse_test_secret`, generert med «Generer ny» og vist én gang,
 * som kasse-secreten (kortet i fanen Butikk, includes/hemmeligheter.php).
 *
 * Den gir tilgang til akkurat dette (AMENDO_TEST_SECRET_RUTER):
 *   - POST /frakt med X-Amendo-Kasse-Secret: samme unntak fra grensen per IP
 *     og samme kupongsjekk som kasse-secreten. Ruten skriver ingenting.
 *   - GET /rabatt/kunde/{id} og /rabatt/telefon med X-Amendo-Secret (modulen
 *     B2B): svaret fra det LAGREDE, merket `kilde: "lagret"` — ingen kall mot
 *     Tellix, ingenting skrives på kontoen, ingen automatisk godkjenning og
 *     ingen bakgrunnsjobb. rabatt/telefon gir aldri navn eller e-post
 *     (fornavn/etternavn/epost er null): det er ikke rabattberegning, og en
 *     preview er ikke kassen bak en SMS-kode. Grensen per nummer gjelder.
 *
 * ⚠⚠ Alt annet under amendo-settings/v1 som ikke er en åpen GET (ordre,
 * betaling og betalingslenker, kunder og søknader, gavekort, Wolt, Tellix,
 * Helsebygget, kontaktskjemaet, kakebilder …) svarer 403
 * `amendo_test_secret_ikke_tillatt` når en av headerne er test-secreten —
 * FØR rutens egen tilgangssjekk. Det er bevisst en sperre og ikke bare «feil
 * secret»: /adyen-session og /gateway-redirect slipper alle inn når
 * kasse-secreten er tom, og flere ruter svarer 401 for feil secret.
 * En ny rute er dermed sperret for test-secreten til den står på lista.
 *
 * Åpne GET-ruter (permission_callback __return_true: /settings,
 * /leveringsregler, /side, /instagram …) er urørt — de trenger ingen secret,
 * og en preview som sender headeren overalt skal ikke miste dem.
 *
 * Tom test-secret = finnes ikke (en tom header er aldri test-secreten).
 */

if (!defined('ABSPATH')) exit;

/** Rutene (regex mot rutens mønster) test-secreten gir tilgang til. */
const AMENDO_TEST_SECRET_RUTER = [
    '/amendo-settings/v1/frakt',
    '/amendo-settings/v1/rabatt/kunde/(?P<user_id>\d+)',
    '/amendo-settings/v1/rabatt/telefon',
];

function amendo_test_secret() {
    return (string) get_option('amendo_kasse_test_secret', '');
}

/** Er $verdi test-secreten? Aldri for tom secret eller tom verdi. */
function amendo_er_test_secret($verdi) {
    $s = amendo_test_secret();
    $verdi = (string) $verdi;
    return $s !== '' && $verdi !== '' && hash_equals($s, $verdi);
}

/** Bruker forespørselen test-secreten i en av headerne? */
function amendo_test_secret_brukt(WP_REST_Request $request) {
    return amendo_er_test_secret($request->get_header('X-Amendo-Secret'))
        || amendo_er_test_secret($request->get_header('X-Amendo-Kasse-Secret'));
}

/** Test-secreten i headeren `$header` OG ruten står på lista. */
function amendo_test_secret_tillatt(WP_REST_Request $request, $header = 'X-Amendo-Secret') {
    if (!amendo_er_test_secret($request->get_header($header))) return false;
    $rute = (string) ($request->get_attributes()['amendo_rute'] ?? '');
    return in_array($rute, AMENDO_TEST_SECRET_RUTER, true);
}

// Sperren. `rest_request_before_callbacks` kjører etter at ruten er funnet og
// FØR permission_callback, så en WP_Error her stopper alt.
add_filter('rest_request_before_callbacks', function($svar, $handler, $request) {
    if (!($request instanceof WP_REST_Request) || is_wp_error($svar)) return $svar;
    $rute = (string) $request->get_route();
    if (strpos($rute, '/amendo-settings/v1/') !== 0 && $rute !== '/amendo-settings/v1') return $svar;
    if (!amendo_test_secret_brukt($request)) return $svar;
    // Ruten på lista? (rabatt/kunde/123 → rabatt/kunde/(?P<user_id>\d+).)
    // Merket på forespørselen, så rutens tilgangssjekk kan slippe den inn.
    foreach (AMENDO_TEST_SECRET_RUTER as $m) {
        if (preg_match('@^' . $m . '$@i', $rute)) {
            $request->set_attributes(['amendo_rute' => $m] + (array) $request->get_attributes());
            return $svar;
        }
    }
    $apen_get = ($handler['permission_callback'] ?? null) === '__return_true' && $request->get_method() === 'GET';
    if ($apen_get) return $svar;
    return new WP_Error('amendo_test_secret_ikke_tillatt', 'Test-secreten gir bare tilgang til frakt- og rabattberegning.', ['status' => 403]);
}, 1, 3);
