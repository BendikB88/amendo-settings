<?php
/**
 * Hvilken nettsidemal butikken bruker, og hva admin viser for den (1.4.57).
 *
 * Bendik, 21.12.2026: designeren fylte inn felter som retail-malen ikke
 * leser, og fikk ingen beskjed om det. Nå vet pluginen hvilken mal
 * butikken bruker (velgeren «Nettsidemal» i kortet Nettsiden i Butikk), og
 * admin skjuler fanene og feltene malen ikke støtter.
 *
 * - `amendo_nettside_mal`: '' (ikke valgt = alt vises, som før), 'bakeri'
 *   eller 'retail'. Ingenting i /settings eller /leveringsregler endres.
 *   Settes også av platform: `mal` i POST nettbutikk/klargjor og
 *   PUT nettbutikk/mal (includes/klargjor.php).
 * - Hva hver mal IKKE leser, står i AMENDO_NETTSIDE_MAL_STOTTE (lista fra
 *   malens egen økt; filteret `amendo_nettside_mal_stotte`): `skjul_faner`
 *   (fanenøkler) og `skjul_felt` — et feltnavn i skjemaet (skjuler feltets
 *   .amendo-field; «design_tema», «avdelinger[*][cutoff]» for alle
 *   avdelingene, og et navn skjuler også alle «navn[…]») eller #id (hele
 *   elementet, f.eks. et kort). Et felt eller kort der alt som kan fylles ut
 *   er skjult, skjules også (overskriften står ikke igjen alene).
 * - ⚠ Skjult er ikke slettet: feltene står i skjemaet og sendes som før, så
 *   en lagring tømmer aldri noe. «Vis alt» i stripen over fanene viser dem
 *   igjen (og en adresse som peker på en skjult fane, viser alt).
 * - «Se på nettsiden»: lenke øverst i hver fane som vises på nettsiden, til
 *   Frontend-URL + siden (`sider`, per mal, ellers standarden). Uten
 *   Frontend-URL ingen lenke.
 *
 * Skjulingen og lenkene gjøres av admin.js ut fra JSON-en i
 * #amendo-nettside-mal, så det virker likt for faner fra kjernen og fra
 * modulene, med og uten sidemenyen (hovedside).
 */

if (!defined('ABSPATH')) exit;

const AMENDO_NETTSIDE_MALER = ['bakeri' => 'Bakeri', 'retail' => 'Retail'];

/**
 * Sidene hver fane vises på, når malen ikke sier noe annet. Avdelinger står
 * bare i malenes egne lister (Bendik: ingen fast gjetning).
 */
const AMENDO_NETTSIDE_SIDER = [
    'butikk'          => '/',
    'design'          => '/',
    'kontakt'         => '/kontakt',
    'sosiale'         => '/',
    'forside'         => '/',
    'meny'            => '/',
    'om-oss'          => '/om-oss',
    'sesong'          => '/',
    'produktvisning'  => '/produkter',
    'bedriftspakker'  => '/bedriftsavtale',
    'helsebygget'     => '/helsebygget',
];

/**
 * Det malene IKKE leser. Tom mal = ingenting skjult.
 *
 * retail: fra retail-malens økt, grenen designer-retting-lillelone 653b2a0,
 * kontrollert 21.12.2026. Retail bruker WooCommerce-frakten via /frakt (så
 * «Frakt i kassen» står), ikke levering.*, henting.* eller /leveringsregler;
 * ikke sesongseksjoner, bestselgere, katalog, min_side, sporing (GTM står i
 * butikkens konfig) eller drift; av butikken ikke logo_mork, bransje eller
 * domener; ikke design.tema; av avdelingene bare navn, adresse, telefon,
 * e-post, bilde og åpningstider; forsiden viser bare knapp 1 i toppbildet.
 * Moduler skjules aldri (styrer pluginen, ikke bare nettsiden). Kategoriraden
 * står: den leses av mega-menyen, som er av eller på per butikk.
 *
 * bakeri: fra bakeri-malens økt (amendo-mal-bakeri main 69234c7, alle 270
 * feltene i admin sjekket mot malen, 21.12.2026): ikke nyhetsbrevet på
 * forsiden, Facebook-pikselen, Min side eller «Skjul betalt frakt» (bakeri
 * bruker /frakt bare til rabattkoder). ⚠ levering_leveringstider skjules
 * IKKE: feltet er bestilt for bakeri-malen, og den leser det i neste steg.
 */
const AMENDO_NETTSIDE_MAL_STOTTE = [
    'bakeri' => [
        'skjul_faner' => [],
        'skjul_felt'  => ['#forside-nyhetsbrev', 'sporing_facebook', '#mal-min-side', '#frakt-i-kassen', '#nettside-retail', '#lager-storrelser', '#lager-reservasjon', '#egne-blokker'],
        'sider' => [
            'avdelinger'     => '/kontakt',
            'levering'       => '/kasse',
            'b2b'            => '/bedrift',
            'bedriftspakker' => '/bedriftsavtale',
            'helsebygget'    => '/helsebygget',
        ],
    ],
    'retail' => [
        'skjul_faner' => ['sesong'],
        'skjul_felt'  => [
            '#levering-henting', '#levering-levering', '#kategoriregler',
            '#bestselgere', '#katalog',
            '#mal-min-side', '#mal-sporing',
            '#nettside-drift', // INNTIL VIDERE (Bendik, 21.12.2026): retail-økta er bedt om å lese drift.*; tas ut av lista når den gjør det
            'butikk_logo_mork', 'butikk_bransje', 'butikk_domener',
            'design_tema',
            'avdelinger[*][henting_aktiv]', 'avdelinger[*][prosesseringstid]', 'avdelinger[*][cutoff]',
            'avdelinger[*][tidsluke]', 'avdelinger[*][maks_per_tidsluke]', 'avdelinger[*][bestillingsvindu_dager]',
            'avdelinger[*][klargjoring_minutter]', 'avdelinger[*][inngang]',
            'forside[hero_knapp2_tekst]', 'forside[hero_knapp2_lenke]',
        ],
        'sider' => [
            'avdelinger'     => '/kontakt',
            'produktvisning' => '/',   // «Kategorier i menyen» (meny_kategorier) står i headeren
            'sesong'         => null,
            'levering'       => null,
        ],
    ],
];

/** '' | 'bakeri' | 'retail'. */
function amendo_nettside_mal() {
    $v = (string) get_option('amendo_nettside_mal', '');
    return isset(AMENDO_NETTSIDE_MALER[$v]) ? $v : '';
}

/** { skjul_faner, skjul_felt, sider } for malen, rensede. */
function amendo_nettside_mal_stotte($mal) {
    $alle = apply_filters('amendo_nettside_mal_stotte', AMENDO_NETTSIDE_MAL_STOTTE);
    $s = is_array($alle[$mal] ?? null) ? $alle[$mal] : [];
    $liste = function($v, $monster) {
        return array_values(array_unique(array_filter(array_map('strval', is_array($v) ? $v : []), function($x) use ($monster) { return (bool) preg_match($monster, $x); })));
    };
    $sider = AMENDO_NETTSIDE_SIDER;
    foreach (is_array($s['sider'] ?? null) ? $s['sider'] : [] as $fane => $sti) {
        if (!preg_match('/^[a-z0-9_-]{1,60}$/', (string) $fane)) continue;
        if ($sti === null || $sti === '') unset($sider[$fane]);
        elseif (is_string($sti) && preg_match('#^/[^\s"<>]*$#', $sti)) $sider[$fane] = $sti;
    }
    return [
        'skjul_faner' => $liste($s['skjul_faner'] ?? [], '/^[a-z0-9_-]{1,60}$/'),
        // Feltnavn (bokstaver, tall, _ - [ ], [*] = alle indekser, æøå) eller en #id-velger.
        'skjul_felt'  => $liste($s['skjul_felt'] ?? [], '/^(#[A-Za-z0-9_-]+|[\p{L}0-9_\-\[\]*]+)$/u'),
        'sider'       => $sider,
    ];
}

/** Lagring fra hovedskjemaet, bare med markøren. */
add_action('amendo_lagre_innstillinger', function($post) {
    if (!isset($post['nettside_mal_finnes'])) return;
    $v = (string) ($post['nettside_mal'] ?? '');
    update_option('amendo_nettside_mal', isset(AMENDO_NETTSIDE_MALER[$v]) ? $v : '');
});

/** Velgeren i kortet Nettsiden. */
function amendo_nettside_mal_felt() {
    $mal = amendo_nettside_mal();
    ?>
    <div class="amendo-field">
        <input type="hidden" name="nettside_mal_finnes" value="1">
        <label for="nettside_mal">Nettsidemal</label>
        <select id="nettside_mal" name="nettside_mal">
            <option value="" <?php selected($mal, ''); ?>>Ikke valgt (vis alle felter)</option>
            <?php foreach (AMENDO_NETTSIDE_MALER as $k => $navn): ?>
            <option value="<?php echo esc_attr($k); ?>" <?php selected($mal, $k); ?>><?php echo esc_html($navn); ?></option>
            <?php endforeach; ?>
        </select>
        <p class="field-help">Malen nettsiden er bygget på. Faner og felter malen ikke bruker, skjules her i Amendo (verdiene står). Endrer ingenting på nettsiden.</p>
    </div>
    <?php
}

/** Over fanene: oppsettet til admin.js, og stripen når noe er skjult. */
add_action('amendo_admin_for_faner', function() {
    $mal = amendo_nettside_mal();
    $s = amendo_nettside_mal_stotte($mal);
    $url = untrailingslashit((string) get_option('amendo_frontend_url', ''));
    $oppsett = [
        'mal'         => $mal,
        'navn'        => $mal !== '' ? AMENDO_NETTSIDE_MALER[$mal] : '',
        'skjul_faner' => $mal !== '' ? $s['skjul_faner'] : [],
        'skjul_felt'  => $mal !== '' ? $s['skjul_felt'] : [],
        'sider'       => (object) $s['sider'],
        'url'         => preg_match('#^https?://#i', $url) ? esc_url_raw($url) : '',
    ];
    echo '<script type="application/json" id="amendo-nettside-mal">' . wp_json_encode($oppsett, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) . '</script>';
    if ($oppsett['skjul_faner'] || $oppsett['skjul_felt']) {
        printf(
            '<div class="amendo-mal-stripe" id="amendo-mal-stripe">Viser det %s-malen bruker. Faner og felter malen ikke leser, er skjult. <button type="button" class="button-link amendo-mal-vis-alt">Vis alt</button></div>',
            esc_html(strtolower($oppsett['navn']))
        );
    }
});
