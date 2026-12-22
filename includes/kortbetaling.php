<?php
/**
 * Kortbetaling uten sesjon — Adyen «Advanced flow» (1.4.11).
 *
 *   POST /adyen-metoder   betalingsmåtene (bare kort) for land og valuta — kassen
 *                         viser kortfeltene med én gang, uten ordre og sesjon
 *   POST /adyen-betal     ordre-ID + krypterte kortdata → Adyen /payments
 *   POST /adyen-detaljer  fullfører 3D Secure → Adyen /payments/details
 *
 * ⚠⚠ BELØPET KOMMER FRA ORDREN, ALDRI FRA NETTLESEREN. /adyen-betal tar bare
 * ordre-ID-en; beløpet er `$order->get_total()` i øre, regnet her.
 *
 * ⚠⚠ ØRE, IKKE KRONER — og ikke via `API_Adyen::create_payment()`. Den gjør
 * `$amount * 100` på et flyttall (235.3 * 100 = 23529.999…), og Adyen vil ha et
 * heltall. Her kalles `/payments` direkte med `(int) round(total * 100)`.
 * (Sesjonsflyten sender fortsatt KRONER til create_session() — se
 * /api/adyen-session i frontenden. Ikke bland de to.)
 *
 * ⚠ SAMME `reference` SOM SESJONSFLYTEN: `API_Adyen::reference($ordre_id)` =
 * «<host>/<ordre-id>». Gatewayens webhook (aorder/v1/amendo-adyen,
 * AUTHORISATION) finner ordren med `order_from_adyen_ref()` på siste ledd, så
 * den oppdaterer også ordrer betalt her (verifisert mot 1.30.2). I tillegg
 * markeres ordren betalt fra Adyen sitt EGET svar på /payments og
 * /payments/details (server til server) — kassen er da ikke avhengig av at
 * webhooken er satt opp. payment_complete() to ganger er trygt (lageret
 * trekkes én gang).
 *
 * ⚠⚠ FAIL-CLOSED: uten `amendo_kasse_secret` svarer alle tre 503, med feil
 * secret 403. (De eldre betalingsrutene slipper gjennom uten secret.)
 *
 * Svarer ALLTID JSON, også ved unntak i gatewayen.
 */

if (!defined('ABSPATH')) exit;

/** Feltene Adyen sine kortkomponenter sender — alt annet kastes. */
const AMENDO_KORT_FELTER = ['type', 'encryptedCardNumber', 'encryptedExpiryMonth', 'encryptedExpiryYear', 'encryptedSecurityCode', 'holderName', 'brand', 'checkoutAttemptId'];
const AMENDO_NETTLESER_FELTER = ['acceptHeader', 'colorDepth', 'language', 'javaEnabled', 'javaScriptEnabled', 'screenHeight', 'screenWidth', 'userAgent', 'timeZoneOffset'];
const AMENDO_3DS_FELTER = ['redirectResult', 'threeDSResult', 'threeds2.challengeResult', 'threeds2.fingerprint', 'payload', 'MD', 'PaRes'];

add_action('rest_api_init', function() {
    foreach (['adyen-metoder' => 'amendo_adyen_metoder', 'adyen-betal' => 'amendo_adyen_betal', 'adyen-detaljer' => 'amendo_adyen_detaljer'] as $rute => $funksjon) {
        register_rest_route('amendo-settings/v1', '/' . $rute, [
            'methods'             => 'POST',
            'callback'            => function($request) use ($funksjon, $rute) {
                try {
                    return $funksjon($request);
                } catch (Throwable $e) {
                    return amendo_betaling_feil('Betalingen kunne ikke gjennomføres', 500,
                        "$rute: " . get_class($e) . ': ' . $e->getMessage() . ' i ' . $e->getFile() . ':' . $e->getLine());
                }
            },
            'permission_callback' => 'amendo_kortbetaling_tilgang',
        ]);
    }
});

/** Fail-closed: ingen secret satt → 503, feil secret → 403. */
function amendo_kortbetaling_tilgang($request) {
    $secret = (string) get_option('amendo_kasse_secret', '');
    if ($secret === '') {
        return new WP_Error('amendo_kasse_secret_mangler', 'Kassens secret er ikke satt i Amendo-admin.', ['status' => 503]);
    }
    if (!hash_equals($secret, (string) $request->get_header('X-Amendo-Secret'))) {
        return new WP_Error('amendo_ingen_tilgang', 'Ugyldig secret.', ['status' => 403]);
    }
    return true;
}

/** Gatewayen er lastet, og nøkkelen og miljøet stemmer. Gir [client_key, live] eller et feilsvar. */
function amendo_kortbetaling_klar() {
    if (!class_exists('AOrder\Gateways\API\Adyen') || !class_exists('AOrder\Gateways\Adyen\Card') || !function_exists('AmendoCore')) {
        return amendo_betaling_feil('Amendo Gateway ikke aktivert', 503);
    }
    $client_key = amendo_adyen_client_key();
    $live       = (bool) \AmendoCore()->is_live();
    if ($client_key === '') {
        return amendo_betaling_feil('Mangler Adyen client key i Amendo Gateway', 500, 'kortbetaling: fant ingen client_key');
    }
    if (strpos($client_key, 'live_') === 0 && !$live) {
        return amendo_betaling_feil('Amendo Gateway står i testmodus, men nøklene er live', 500, 'kortbetaling: testmodus med live-nøkler');
    }
    if (strpos($client_key, 'test_') === 0 && $live) {
        return amendo_betaling_feil('Amendo Gateway står i live-modus, men nøklene er test', 500, 'kortbetaling: live-modus med test-nøkler');
    }
    return [$client_key, $live];
}

/** stdClass/array/WP_Error fra gatewayen → array, eller null ved feil. */
function amendo_kortbetaling_svar($svar) {
    if (is_wp_error($svar) || $svar === null || $svar === false) return null;
    $arr = json_decode(wp_json_encode($svar), true);
    return is_array($arr) ? $arr : null;
}

function amendo_kortbetaling_kallfeil($rute, $svar) {
    $hva = is_wp_error($svar) ? ($svar->get_error_code() . ' ' . $svar->get_error_message()) : wp_json_encode($svar);
    return amendo_betaling_feil('Betalingen kunne ikke gjennomføres', 502, "$rute: Adyen svarte ikke som ventet: $hva");
}

// ── /adyen-metoder ─────────────────────────────────────────────────────────

function amendo_adyen_metoder($request) {
    $klar = amendo_kortbetaling_klar();
    if ($klar instanceof WP_REST_Response) return $klar;
    [$client_key, $live] = $klar;

    $body     = $request->get_json_params();
    $body     = is_array($body) ? $body : [];
    $land     = strtoupper(preg_replace('/[^A-Za-z]/', '', (string) ($body['countryCode'] ?? 'NO'))) ?: 'NO';
    $valuta   = strtoupper(preg_replace('/[^A-Za-z]/', '', (string) ($body['currency'] ?? get_woocommerce_currency()))) ?: 'NOK';
    $belop    = isset($body['amount']) && is_numeric($body['amount']) && $body['amount'] > 0 ? (int) round($body['amount'] * 100) : null;
    if (strlen($land) !== 2 || strlen($valuta) !== 3) {
        return amendo_betaling_feil('Ugyldig land eller valuta', 400);
    }

    // Kort cache: listen er lik for alle kunder, og kassen spør når den åpnes.
    $nokkel = 'amendo_adyen_metoder_' . md5(wp_json_encode([$land, $valuta, $belop, $client_key]));
    $metoder = get_transient($nokkel);
    if (!is_array($metoder)) {
        $param = [
            'merchantAccount' => \AOrder\Gateways\Adyen\Card::merchant_account(),
            'countryCode'     => $land,
            'channel'         => 'Web',
            'shopperLocale'   => 'nb-NO',
        ];
        if ($belop !== null) $param['amount'] = ['currency' => $valuta, 'value' => $belop];
        $svar = amendo_kortbetaling_svar(\AOrder\Gateways\API\Adyen::api_call('/paymentMethods', $param));
        if (!$svar || !isset($svar['paymentMethods']) || !is_array($svar['paymentMethods'])) {
            return amendo_kortbetaling_kallfeil('adyen-metoder', $svar);
        }
        // ⚠ BARE KORT. Vipps og Klarna har egne knapper i kassen (redirect via
        // gatewayen); å vise dem her ville gitt to valg for samme metode.
        $metoder = ['paymentMethods' => array_values(array_filter($svar['paymentMethods'], function($m) {
            return is_array($m) && ($m['type'] ?? '') === 'scheme';
        }))];
        if (!$metoder['paymentMethods']) {
            return amendo_betaling_feil('Kortbetaling er ikke aktivert hos Adyen', 502, 'adyen-metoder: ingen «scheme» i svaret');
        }
        set_transient($nokkel, $metoder, 10 * MINUTE_IN_SECONDS);
    }

    return new WP_REST_Response([
        'paymentMethods' => $metoder,
        'clientKey'      => $client_key,
        'environment'    => $live ? 'live' : 'test',
    ], 200);
}

// ── /adyen-betal ───────────────────────────────────────────────────────────

function amendo_adyen_betal($request) {
    $klar = amendo_kortbetaling_klar();
    if ($klar instanceof WP_REST_Response) return $klar;

    $body = $request->get_json_params();
    $body = is_array($body) ? $body : [];

    $ordre = amendo_kortbetaling_ordre($body['ordre_id'] ?? null);
    if ($ordre instanceof WP_REST_Response) return $ordre;

    // 1.4.59: reserverte ordrer sjekkes og forlenges før betalingen (includes/lager-reservasjon.php).
    $lager = amendo_lager_for_betaling($ordre);
    if ($lager) return $lager;

    $kort =amendo_kortbetaling_plukk($body['paymentMethod'] ?? null, AMENDO_KORT_FELTER);
    if (!$kort || ($kort['type'] ?? '') !== 'scheme' || empty($kort['encryptedCardNumber'])) {
        return amendo_betaling_feil('Ugyldige kortdata', 400);
    }
    $nettleser = amendo_kortbetaling_plukk($body['browserInfo'] ?? null, AMENDO_NETTLESER_FELTER, true) ?: null;
    $origin    = amendo_kortbetaling_url($body['origin'] ?? '');
    $retur     = amendo_kortbetaling_url($body['returnUrl'] ?? '');
    if ($origin === '' || $retur === '') {
        return amendo_betaling_feil('Mangler origin eller returnUrl', 400);
    }
    $ip = filter_var((string) ($body['shopperIP'] ?? ''), FILTER_VALIDATE_IP) ?: null;

    $ordre_id = $ordre->get_id();
    $ore      = (int) round(((float) $ordre->get_total()) * 100);
    $valuta   = $ordre->get_currency() ?: get_woocommerce_currency();
    $ref      = \AOrder\Gateways\API\Adyen::reference($ordre_id);

    // Ordren skal stå med kort som betalingsmåte (kvittering, wp-admin, refusjon).
    $gateways = WC()->payment_gateways()->payment_gateways();
    $kortgw   = $gateways['amendo-adyen-card'] ?? null;
    $ordre->set_payment_method('amendo-adyen-card');
    $ordre->set_payment_method_title($kortgw ? $kortgw->get_title() : 'Kort');
    $ordre->update_meta_data('_adyen_reference', (string) $ordre_id);
    $ordre->save();

    $param = array_filter([
        'merchantAccount'    => \AOrder\Gateways\Adyen\Card::merchant_account(),
        'reference'          => $ref,
        'amount'             => ['currency' => $valuta, 'value' => $ore],
        'countryCode'        => $ordre->get_billing_country() ?: WC()->countries->get_base_country(),
        'paymentMethod'      => $kort,
        'browserInfo'        => $nettleser,
        'channel'            => 'Web',
        'origin'             => $origin,
        'returnUrl'          => $retur,
        'shopperIP'          => $ip,
        'shopperEmail'       => $ordre->get_billing_email() ?: null,
        'shopperLocale'      => 'nb-NO',
        'shopperStatement'   => amendo_kortbetaling_kontoutskrift($kortgw),
        'authenticationData' => ['threeDSRequestData' => ['nativeThreeDS' => 'preferred']],
        'splits'             => amendo_kortbetaling_splits($ore, $ref),
        'applicationInfo'    => [
            'externalPlatform'    => ['name' => 'Amendo WooCommerce Integration', 'integrator' => 'Amendo Group AS'],
            'merchantApplication' => ['name' => 'Amendo headless-kasse', 'version' => AMENDO_SETTINGS_VERSION],
        ],
    ], function($v) { return $v !== null && $v !== ''; });

    /*
     * ⚠⚠ BELØPET VI BA ADYEN TREKKE, LAGRET FØR KALLET. Ved /adyen-detaljer er
     * ordretotalen den NÅVÆRENDE, og hele poenget med beløpssikringen er å
     * oppdage at den har endret seg underveis. Uten dette tallet har vi ingen
     * ting å sammenligne med når Adyen ikke selv sender `amount` tilbake — og
     * det gjør `/payments/details` som regel ikke. Se includes/belopssikring.php.
     */
    amendo_belopssikring_forespurt($ordre, $ore, $valuta);
    $ordre->save();

    $svar = amendo_kortbetaling_svar(\AOrder\Gateways\API\Adyen::api_call('/payments', $param));
    if (!$svar || empty($svar['resultCode'])) {
        return amendo_kortbetaling_kallfeil('adyen-betal', $svar);
    }
    return amendo_kortbetaling_resultat($ordre, $svar, $ore);
}

// ── /adyen-detaljer ────────────────────────────────────────────────────────

function amendo_adyen_detaljer($request) {
    $klar = amendo_kortbetaling_klar();
    if ($klar instanceof WP_REST_Response) return $klar;

    $body  = $request->get_json_params();
    $body  = is_array($body) ? $body : [];
    $ordre = amendo_kortbetaling_ordre($body['ordre_id'] ?? null, true);
    if ($ordre instanceof WP_REST_Response) return $ordre;

    $detaljer = amendo_kortbetaling_plukk($body['details'] ?? null, AMENDO_3DS_FELTER);
    if (!$detaljer) {
        return amendo_betaling_feil('Mangler 3D Secure-detaljer', 400);
    }
    $param = ['details' => $detaljer];
    if (is_string($body['paymentData'] ?? null) && $body['paymentData'] !== '' && strlen($body['paymentData']) < 20000) {
        $param['paymentData'] = $body['paymentData'];
    }

    $svar = amendo_kortbetaling_svar(\AOrder\Gateways\API\Adyen::send_payment_details($param));
    if (!$svar || empty($svar['resultCode'])) {
        return amendo_kortbetaling_kallfeil('adyen-detaljer', $svar);
    }

    /*
     * ⚠⚠ DETALJENE MÅ HØRE TIL DENNE ORDREN. 3DS-svaret kommer fra
     * nettleseren; uten sjekken kunne detaljene fra en betaling for ordre A
     * blitt brukt til å markere ordre B som betalt. Adyen sitt svar bærer
     * `merchantReference` — den skal være referansen vi laget for ordren.
     */
    $ref = \AOrder\Gateways\API\Adyen::reference($ordre->get_id());
    if (($svar['merchantReference'] ?? null) !== $ref) {
        amendo_betaling_logg('adyen-detaljer: merchantReference ' . wp_json_encode($svar['merchantReference'] ?? null) . " stemmer ikke med $ref (ordre " . $ordre->get_id() . ')');
        return new WP_REST_Response(['resultCode' => (string) $svar['resultCode'], 'bekreftet' => false], 200);
    }
    return amendo_kortbetaling_resultat($ordre, $svar, (int) round(((float) $ordre->get_total()) * 100));
}

// ── Felles ─────────────────────────────────────────────────────────────────

/**
 * Ordren som skal betales: finnes, er laget av headless-kassen, og trenger
 * betaling. `$tillat_betalt` for /adyen-detaljer — webhooken kan ha rukket å
 * markere den betalt før nettleseren kommer tilbake fra 3D Secure.
 */
function amendo_kortbetaling_ordre($id, $tillat_betalt = false) {
    $id = is_numeric($id) ? (int) $id : 0;
    $ordre = $id > 0 ? wc_get_order($id) : null;
    // Samme svar på «finnes ikke» og «ikke fra kassen».
    if (!$ordre || $ordre->get_meta('_nextjs_kasse') !== '1') {
        return amendo_betaling_feil('Fant ikke ordren', 404);
    }
    if (!$tillat_betalt && (!$ordre->needs_payment() || $ordre->get_date_paid())) {
        return amendo_betaling_feil('Ordren kan ikke betales', 409);
    }
    if (((float) $ordre->get_total()) <= 0) {
        return amendo_betaling_feil('Ordren har ingen sum å betale', 409);
    }
    return $ordre;
}

/** Bare kjente nøkler, bare skalarer, ingen lange verdier. */
function amendo_kortbetaling_plukk($inn, array $tillatt, $tall_ok = false) {
    if (!is_array($inn)) return null;
    $ut = [];
    foreach ($tillatt as $k) {
        if (!array_key_exists($k, $inn)) continue;
        $v = $inn[$k];
        if (is_string($v) && strlen($v) <= 20000) $ut[$k] = $v;
        elseif ($tall_ok && (is_int($v) || is_bool($v))) $ut[$k] = $v;
    }
    return $ut;
}

/** https-adresser (og http://localhost for utvikling), ellers tom streng. */
function amendo_kortbetaling_url($url) {
    $url = esc_url_raw((string) $url, ['https', 'http']);
    if ($url === '') return '';
    $skjema = wp_parse_url($url, PHP_URL_SCHEME);
    $vert   = wp_parse_url($url, PHP_URL_HOST);
    return ($skjema === 'https' || $vert === 'localhost') ? $url : '';
}

function amendo_kortbetaling_kontoutskrift($kortgw) {
    if (!$kortgw || !method_exists($kortgw, 'get_option')) return null;
    $tekst = trim((string) $kortgw->get_option('cc_caption'));
    return $tekst !== '' ? mb_substr($tekst, 0, 22) : null;
}

/**
 * Splittene som gatewayens egen /payments (Card::get_splits) sender:
 * Amendo sin provisjon og resten til butikkens konto. Samme regel, i øre.
 * Filteret `amendo_kortbetaling_splits` kan overstyre (null = ingen).
 */
function amendo_kortbetaling_splits(int $ore, string $ref) {
    $splits = null;
    if (class_exists('AOrder\Gateways\API\Amendo') && method_exists('AOrder\Gateways\API\Amendo', 'get_split_rate')) {
        $sats = \AOrder\Gateways\API\Amendo::get_split_rate();
        $sats = is_object($sats) ? ($sats->rate ?? null) : $sats;
        if (is_numeric($sats) && $sats > 0) {
            $provisjon = (int) round($ore * ((float) $sats / 100));
            $butikk = ['amount' => ['value' => $ore - $provisjon], 'reference' => "/ECOM-mp-split/$ref"];
            $konto = \AOrder\Gateways\Adyen\Card::balance_account();
            if (!empty($konto)) {
                $butikk['type'] = 'BalanceAccount';
                $butikk['account'] = $konto;
            } else {
                $butikk['type'] = 'MarketPlace';
                $butikk['account'] = \AOrder\Gateways\Adyen\Card::sub_merchant_account();
            }
            $splits = [$butikk, ['amount' => ['value' => $provisjon], 'type' => 'Commission', 'reference' => "/ECOM-comm-split/$ref"]];
        }
    }
    return apply_filters('amendo_kortbetaling_splits', $splits, $ore, $ref);
}

/**
 * Beløpet som faktisk er i spill for denne betalingen, i øre.
 *
 * Rekkefølgen er ikke tilfeldig:
 *  1. `amount` fra Adyen sitt svar — det bekreftede beløpet. Sikrest.
 *  2. Beløpet vi ba Adyen trekke, lagret ved /adyen-betal. `/payments/details`
 *     sender som regel ikke `amount`, og uten dette står sikringen av.
 *
 * ⚠ Returnerer `null` når ingen av delene finnes. Da er det ingenting å
 * sammenligne, og det skal SIES — ikke skjules bak ordretotalen, som alltid
 * ville stemt med seg selv.
 */
function amendo_kortbetaling_belop(WC_Order $ordre, array $svar) {
    $verdi = $svar['amount']['value'] ?? null;
    if (is_numeric($verdi) && (int) $verdi > 0) {
        return [
            'ore'    => (int) $verdi,
            'valuta' => (string) ($svar['amount']['currency'] ?? $ordre->get_currency()),
            'kilde'  => 'adyen',
        ];
    }
    $forespurt = amendo_belopssikring_forespurt($ordre);
    if ($forespurt) {
        return [
            'ore'    => $forespurt['ore'],
            'valuta' => $forespurt['valuta'] !== '' ? $forespurt['valuta'] : $ordre->get_currency(),
            'kilde'  => 'forespurt',
        ];
    }
    return null;
}

/*
 * 1.4.55: navnet på betalingsmåten i ordrenotatene. `/adyen-detaljer` brukes
 * også når kunden kommer tilbake fra Klarna og Vipps, og da står ordren med
 * den betalingsmåten (satt av `/gateway-redirect`), ikke kort. Fram til 1.4.54
 * sto det «Adyen (kort, headless-kasse)» uansett. Tittelen er tekst fra
 * gatewayens innstillinger: uten HTML, og bare «headless-kasse» når den er tom.
 */
function amendo_kortbetaling_navn(WC_Order $ordre) {
    $tittel = trim(preg_replace('/\s+/u', ' ', wp_strip_all_tags((string) $ordre->get_payment_method_title())));
    return ($tittel !== '' ? $tittel . ', ' : '') . 'headless-kasse';
}

/*
 * 1.4.56: AUTHORISED PÅ EN ORDRE SOM ALLEREDE ER AVBRUTT.
 *
 * Kunden kan godkjenne i Klarna, Vipps eller 3D Secure etter at ordren er
 * avbrutt (av butikken, eller av WooCommerce når ventende ordrer ryddes). Fram
 * til 1.4.55 skjedde da ingenting, fordi needs_payment() er usann for en
 * avbrutt ordre: kunden var belastet, ordren sto «Avbrutt» uten notat, og
 * kassen viste «Takk».
 *
 * Nå: «On hold» (aldri «Behandler» — varene kan være solgt til andre, og
 * beløpet kan være feil), pspReference og transaksjons-ID lagres, et notat
 * sier at ordren ble betalt etter at den var avbrutt (med begge beløpene når
 * de ikke stemmer), og butikken får e-post til mottakeren av «Ny ordre» i
 * WooCommerce (ellers admin-e-posten).
 *
 * ⚠⚠ LAGERET TREKKES IKKE. WooCommerce trekker lageret når en ordre går til
 * «On hold» (`wc_maybe_reduce_stock_levels`), og avbrytingen la det tilbake.
 * Varene kan være solgt på nytt; butikken avgjør selv om ordren skal leveres
 * eller betalingen refunderes. Derfor `woocommerce_can_reduce_order_stock` =
 * false for akkurat denne ordren mens statusen settes, og merket «lager
 * trukket» settes tilbake til usann etterpå. Setter butikken ordren til
 * «Behandler», trekker WooCommerce lageret da, som for en vanlig ordre.
 *
 * Ingen kundedata i e-posten eller loggen: ordrenummer, beløp og PSP.
 */
function amendo_kortbetaling_betalt_avbrutt(WC_Order $ordre, string $psp, string $navn, $belop, int $ore) {
    $valuta = $ordre->get_currency();
    $kr = function($o, $v) { return number_format($o / 100, 2, ',', ' ') . ' ' . $v; };
    $betalt = $belop ? $kr((int) $belop['ore'], $belop['valuta'] !== '' ? $belop['valuta'] : $valuta) : null;
    $avvik  = $belop && ((int) $belop['ore'] !== $ore || ($belop['valuta'] !== '' && $belop['valuta'] !== $valuta));

    $ordre->update_meta_data('_adyen_pspReference', $psp);
    if ($psp !== '') $ordre->set_transaction_id($psp);

    $linjer = [
        'Betalt etter at ordren var avbrutt: Adyen (' . $navn . ') autoriserte ' . ($betalt ?? 'et ukjent beløp') . ($psp !== '' ? " ($psp)" : '') . '.',
    ];
    if ($avvik) {
        $linjer[] = 'Beløpet stemmer ikke med ordretotalen, som er ' . $kr($ore, $valuta) . '.';
    }
    // 1.4.59: reservert ordre der varene er solgt til andre i mellomtiden.
    $lager_mangler = $ordre->get_meta('_amendo_lager_reservert') === '1' ? amendo_lager_mangler($ordre) : [];
    if ($lager_mangler) {
        $ordre->update_meta_data('_lager_mangler', '1');
        $linjer[] = 'Ikke nok på lager: ' . amendo_lager_mangler_tekst($lager_mangler) . '.';
    }
    $linjer[] = 'Ordren er satt fra «Avbrutt» til «On hold», og lageret er IKKE trukket (det trekkes hvis ordren settes til «Behandler»). Kontroller betalingen i Adyen, og avgjør om ordren skal behandles (sjekk at varene finnes) eller betalingen refunderes.';

    $id = $ordre->get_id();
    $sperr = function($kan, $o) use ($id) {
        return ($o instanceof WC_Order && $o->get_id() === $id) ? false : $kan;
    };
    add_filter('woocommerce_can_reduce_order_stock', $sperr, 999, 2);
    try {
        $ordre->update_status('on-hold', implode(' ', $linjer));
    } finally {
        remove_filter('woocommerce_can_reduce_order_stock', $sperr, 999);
    }
    // ⚠ wc_maybe_reduce_stock_levels() merker ordren «lager trukket» selv når
    // filteret over stoppet trekket. Står merket, legger WooCommerce varene
    // TILBAKE på lageret om ordren avbrytes igjen (10 → 11), og trekker dem
    // aldri om butikken setter den til «Behandler». Merket skal si sannheten.
    $ordre->get_data_store()->set_stock_reduced($id, false);

    // E-post til butikken.
    $til = '';
    $mailer = function_exists('WC') ? WC()->mailer() : null;
    $epost  = $mailer ? ($mailer->get_emails()['WC_Email_New_Order'] ?? null) : null;
    if ($epost && method_exists($epost, 'get_recipient')) $til = (string) $epost->get_recipient();
    if (trim($til) === '') $til = (string) get_option('admin_email');
    $nr   = $ordre->get_order_number();
    $emne = 'Betaling på avbrutt ordre #' . $nr . ' – kontroller i Adyen';
    $tekst = "Ordre #$nr var avbrutt, men kunden har betalt den.\n\n"
        . 'Betalt: ' . ($betalt ?? 'ukjent beløp') . "\n"
        . 'Ordretotal: ' . $kr($ore, $valuta) . ($avvik ? ' (stemmer IKKE med beløpet som er betalt)' : '') . "\n"
        . 'Betalingsmåte: ' . $navn . "\n"
        . ($psp !== '' ? "PSP-referanse: $psp\n" : '')
        . ($lager_mangler ? 'Ikke nok på lager: ' . amendo_lager_mangler_tekst($lager_mangler) . "\n" : '')
        . "\nOrdren er satt til «On hold». Lageret er ikke trukket; det trekkes hvis ordren settes til «Behandler».\n"
        . "Kontroller betalingen i Adyen, og avgjør om ordren skal behandles (sjekk at varene finnes) eller betalingen refunderes.\n\n"
        . 'Ordren: ' . $ordre->get_edit_order_url() . "\n";
    $sendt = $til !== '' && wp_mail($til, $emne, $tekst);
    if (!$sendt) {
        $ordre->add_order_note('E-posten til butikken om betalingen på den avbrutte ordren kunne ikke sendes.');
    }
    amendo_betaling_logg("kortbetaling: ordre $id betalt etter at den var avbrutt — satt til on-hold" . ($avvik ? ', beløpet stemmer ikke' : '') . ($sendt ? '' : ', e-posten feilet'));
}

/**
 * Tolker resultCode fra /payments og /payments/details, oppdaterer ordren og
 * svarer kassen: { resultCode, amount?, action?, pspReference?, refusalReason? }.
 *
 * ⚠ `amount` er med fra 1.4.44, og det er frontendens beløpssikring som leser
 * den (`lib/belopssikring.ts` → `lesBeløp(data.amount)`). Fjernes den, står
 * sikringsnettet der av uten at noe feiler.
 */
function amendo_kortbetaling_resultat(WC_Order $ordre, array $svar, int $ore) {
    $navn = amendo_kortbetaling_navn($ordre);
    $kode = (string) $svar['resultCode'];
    $psp  = isset($svar['pspReference']) && is_string($svar['pspReference']) ? $svar['pspReference'] : '';
    $ut   = ['resultCode' => $kode];
    if ($psp !== '') $ut['pspReference'] = $psp;

    $belop = amendo_kortbetaling_belop($ordre, $svar);
    if ($belop) {
        // Til frontendens sikring, i øre — som Adyen oppgir det.
        $ut['amount'] = ['value' => $belop['ore'], 'currency' => $belop['valuta']];
        /*
         * ⚠ LAGRES BARE NÅR NOE FAKTISK ER BETALT. For `Refused` er beløpet
         * fortsatt kjent (vi ba Adyen trekke det), men ingenting er trukket —
         * og et `_amendo_betalt_ore` på en ubetalt ordre ville fortalt den som
         * ser på ordren i wp-admin det motsatte av sannheten. Samme liste som
         * frontenden bruker (`BETALT_KODER` i lib/belopssikring.ts).
         */
        if (in_array($kode, ['Authorised', 'Received', 'Pending'], true)) {
            amendo_belopssikring_lagre($ordre, $belop['ore'], $belop['valuta'], 'kort/' . $belop['kilde']);
        }
    } elseif ($kode === 'Authorised') {
        amendo_betaling_logg(
            'beløpssikring: ordre ' . $ordre->get_id() . ' autorisert uten beløp — hverken Adyen-svaret eller '
            . 'et lagret forespurt beløp hadde ett. Ingen kontroll mot ordretotalen.'
        );
    }

    switch ($kode) {
        case 'Authorised':
            // Beløpet Adyen autoriserte, når svaret har det, skal være ordrens.
            $autorisert = $belop ? $belop['ore'] : null;
            $valutaAvvik = $belop && $belop['valuta'] !== '' && $belop['valuta'] !== $ordre->get_currency();
            // 1.4.56: betalt etter at ordren var avbrutt — se funksjonen.
            if ($ordre->has_status('cancelled')) {
                amendo_kortbetaling_betalt_avbrutt($ordre, $psp, $navn, $belop, $ore);
                break;
            }
            if ($autorisert !== null && ((int) $autorisert !== $ore || $valutaAvvik)) {
                // ⚠ Beløpssikring (1.4.41): «On hold» med notat, ALDRI
                // «Behandler» — se includes/belopssikring.php. Transaksjonen
                // lagres, så butikken finner den i Adyen.
                $ordre->update_meta_data('_adyen_pspReference', $psp);
                if ($psp !== '') $ordre->set_transaction_id($psp);
                $ordre->update_status('on-hold', amendo_belopssikring_on_hold($ordre, (int) $autorisert, $ore, $navn . ' (' . $belop['kilde'] . ')'));
                break;
            }
            if ($ordre->needs_payment()) {
                $ordre->update_meta_data('_adyen_pspReference', $psp);
                $ordre->add_order_note('Adyen (' . $navn . '): autorisert ' . $psp);
                $ordre->payment_complete($psp);
            }
            break;

        case 'RedirectShopper':
        case 'ChallengeShopper':
        case 'IdentifyShopper':
            if (isset($svar['action']) && is_array($svar['action'])) $ut['action'] = $svar['action'];
            break;

        case 'Refused':
        case 'Error':
        case 'Cancelled':
            if (!empty($svar['refusalReason']) && is_string($svar['refusalReason'])) $ut['refusalReason'] = $svar['refusalReason'];
            $ordre->add_order_note('Adyen (' . $navn . '): ' . $kode . ($psp ? " $psp" : '') . (!empty($ut['refusalReason']) ? ' — ' . $ut['refusalReason'] : ''));
            $ordre->save();
            break;

        // Pending/Received: banken er ikke ferdig. Webhooken avgjør.
        default:
            $ordre->add_order_note('Adyen (' . $navn . '): ' . $kode . ($psp ? " $psp" : '') . ' — venter på Adyen.');
            $ordre->save();
    }
    // 1.4.59: betalt, men varen ble solgt mens kunden betalte (includes/lager-reservasjon.php).
    $frisk = wc_get_order($ordre->get_id());
    if ($frisk && $frisk->get_meta('_lager_mangler') === '1') $ut['lager_mangler'] = true;
    return new WP_REST_Response($ut, 200);
}
