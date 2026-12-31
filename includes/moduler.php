<?php
/**
 * Moduler: funksjonalitet bare noen av butikkene skal ha, slått av og på under
 * Amendo → ⚙️ Moduler.
 *
 * ── ⚠⚠ EN AVSLÅTT MODUL FINNES IKKE ───────────────────────────────────────
 * Fila til en modul (`includes/moduler/<nøkkel>.php`) lastes BARE når modulen
 * er på. Det er hele mekanismen: ingen `if (modul_aktiv())` spredt rundt i
 * koden, og dermed ingen sjekk som kan glemmes. Er modulen av, er ingen av
 * krokene, fanene, feltene eller REST-rutene dens registrert i det hele tatt.
 * Lagrede data blir liggende, så en modul som slås på igjen er som før.
 *
 * I /amendo-settings/v1/settings som `moduler`: lista med nøklene som er på,
 * f.eks. `["b2b"]`, og `[]` når ingen er det. Feltet er alltid med, slik at
 * frontenden kan skille «ingen moduler på» fra en eldre plugin uten moduler.
 *
 * ── ⚠⚠ ALT ER AV TIL NOEN SLÅR DET PÅ ─────────────────────────────────────
 * Ingen modul slås på av seg selv. Pluginen oppdateres hos alle butikkene
 * (emmk, Garçon, Aanerud, Dorothea …), og en oppdatering skal aldri gi en
 * butikk en fane eller et REST-felt den ikke har bedt om.
 *
 * Under utviklingen av 1.4.12 fantes en auto-aktivering (B2B på når en kunde
 * hadde `billing_org_number`). Den ble fjernet før release: feltet kan
 * skrives av andre plugins (kasser med org.nr-felt, B2B-plugins), så den kunne
 * slått på B2B hos en butikk som aldri skulle ha det. Ikke legg den tilbake.
 *
 * ⚠ Ett unntak, og det gir ingen butikk noe nytt: 1.4.23 delte B2B i flere
 * nøkler (helsebygget, levering, faktura), som garcon-frontend (malen for alle
 * butikkene) leser hver for seg. En butikk som hadde B2B på, hadde alt dette
 * fra før, så engangsmigreringen amendo_moduler_migrer_1423() slår dem på
 * ÉN gang, bare der B2B var på. Butikker uten B2B får ingenting. Se under.
 *
 * `moduler_kjente` i /settings (1.4.23): alle nøklene denne versjonen
 * kjenner, på eller av. Frontenden skiller «av» fra «finnes ikke i denne
 * versjonen» med den.
 *
 * En modul uten PHP-kode (`fil` = null) er bare en bryter: den finnes i
 * `moduler` når den er på, og det er frontenden som gjør noe med den.
 *
 * ── Krokene en modul kan bruke (alle i amendo-settings.php) ────────────────
 *     amendo_admin_faner            fanen i admin (<button class="amendo-tab">)
 *     amendo_admin_paneler          panelet, INNE i hovedskjemaet
 *     amendo_admin_etter_skjema     egne <form>-er, UTENFOR hovedskjemaet
 *                                   (HTML tillater ikke nøstede skjemaer)
 *     amendo_lagre_innstillinger    ($post) ved lagring, allerede wp_unslash-et
 *     amendo_settings_svar          (filter) svaret fra /settings
 */

if (!defined('ABSPATH')) exit;

/**
 * Alle modulene som finnes, på eller av.
 *
 *     nøkkel => [navn, ikon, beskrivelse, fil (relativ til pluginen, eller null)]
 *
 * Nøkkelen er det frontenden ser i `moduler`. Den kan aldri endres når en
 * butikk har tatt modulen i bruk. Rekkefølgen er også rekkefølgen i
 * `moduler_kjente`, og modulene lastes i den (helsebygget etter b2b).
 */
function amendo_moduler_alle() {
    return [
        'b2b' => [
            'navn'        => 'B2B',
            'ikon'        => '🏢',
            'beskrivelse' => 'Bedriftskunder: søknader til godkjenning, oversikt over aktive bedriftskunder, og faktura og andre rettigheter per kundegruppe.',
            'fil'         => 'includes/moduler/b2b.php',
        ],
        'helsebygget' => [
            'navn'        => 'Helsebygget',
            'ikon'        => '🏥',
            'beskrivelse' => 'Helsebygget-inngangen på nettsiden: eget sortiment, innlogging med engangskode, Helsebygget-admin med PIN for de ansatte og egen rabattsats per kundegruppe. Avdelinger kan settes til inngangen «Helsebygget».',
            'fil'         => 'includes/moduler/helsebygget.php',
        ],
        'henting' => [
            'navn'        => 'Hentedato på ordrer',
            'ikon'        => '🧺',
            'beskrivelse' => 'Én hentelinje («Henting: Stasjonen, onsdag 21.10 kl. 11:15») på ordresiden, i ordrelisten, i e-postene og i WP Overnight Order List; filter på hentedato og hentested; og hentedatoen til Tellix. Gjelder bare ordrer med _hentedato fra den nye kassen.',
            'fil'         => 'includes/moduler/henting.php',
        ],
        'levering' => [
            'navn'        => 'Levering (fast pris)',
            'ikon'        => '🚚',
            'beskrivelse' => 'Levering med fast pris i kassen, som en vare (leveringsproduktet under Levering & Henting). Bare en bryter for nettsiden.',
            'fil'         => null,
        ],
        'faktura' => [
            'navn'        => 'Faktura',
            'ikon'        => '🧾',
            'beskrivelse' => 'Faktura i kassen via Amendo Invoice til Tellix, for kundegruppene som har faktura. Bare en bryter for nettsiden.',
            'fil'         => null,
        ],
        'wolt' => [
            'navn'        => 'Wolt-levering',
            'ikon'        => '🛵',
            'beskrivelse' => 'Levering med Wolt Drive: pris og tid fra Wolt i kassen, og bestilling hos Wolt når ordren er betalt. Krever Wolt-oppsettet i «Bursdagsabonnement – Wolt».',
            'fil'         => 'includes/moduler/wolt.php',
        ],
        'gavekort' => [
            'navn'        => 'Gavekort',
            'ikon'        => '🎁',
            'beskrivelse' => 'Kjøp og innløsning av gavekort fra WooCommerce Gift Cards i kassen på nettsiden.',
            'fil'         => 'includes/moduler/gavekort.php',
        ],
        'sporing' => [
            'navn'        => 'Sporing',
            'ikon'        => '📈',
            'beskrivelse' => 'Google Tag Manager, Klaviyo og Facebook-piksel på nettsiden, med samtykke. ID-ene står under Butikk. Bare en bryter for nettsiden.',
            'fil'         => null,
        ],
        'bedriftspakker' => [
            'navn'        => 'Bedriftspakker',
            'ikon'        => '📦',
            'beskrivelse' => 'Pakker til landingssiden for bedrifter (kakeabonnement, faste leveranser og møtemat) med pris fra dagens priser. Med B2B på kan søknaden ha valgt pakke og selgerkode.',
            'fil'         => 'includes/moduler/bedriftspakker.php',
        ],
        'henteblokk' => [
            'navn'        => 'Henting og levering i e-post',
            'ikon'        => '📅',
            'beskrivelse' => '«Henting: torsdag 3. desember kl. 10:00, Sentrum» (eller «Levering: …» med adressen) og referansen øverst i e-postene Ny ordre, Behandler ordre, Fullført og På vent, og i PDF-fakturaen og pakkseddelen fra WP Overnight PDF Invoices & Packing Slips. Bare for ordrer fra den nye kassen (med _leveringstype, _hentedato, _hentetid eller _hentested).',
            'fil'         => 'includes/moduler/henteblokk.php',
        ],
        'hovedside' => [
            'navn'        => 'Amendo som hovedside',
            'ikon'        => '🧭',
            'beskrivelse' => 'Sidemeny med grupper og søk i stedet for fanene på rad, butikkbrukerne til Amendo etter innlogging, og (valgfritt, under) en enkel WordPress-meny og toppfelt for butikkrollene: Amendo, Produkter, Ordre og Kunder. Administratorer ser alt som før. Ingen innstillinger flyttes eller endres.',
            'fil'         => 'includes/moduler/hovedside.php',
        ],
        'hodelos' => [
            'navn'        => 'Hodeløs modus',
            'ikon'        => '🔀',
            'beskrivelse' => 'Besøk på WordPress-adressen sendes til Frontend-URL (301) med samme sti, utenom admin, REST, wc-api, innlogging, betaling og nytt passord. Innloggede redaktører ser WordPress som før. Resten merkes noindex, og lenkene i WooCommerce-e-post og produktstrømmene får Frontend-URL som vert («betal ordre» og «nytt passord» beholder WordPress-adressen). Gjør ingenting uten en Frontend-URL med https.',
            'advarsel'    => 'Alle besøkende på denne adressen sendes til Frontend-URL. Slå bare på etter at domenet peker til nettsiden.',
            'fil'         => 'includes/moduler/hodelos.php',
        ],
    ];
}

/** Alle nøklene pluginen kjenner, på eller av. `moduler_kjente` i /settings. */
function amendo_moduler_kjente() {
    return array_keys(amendo_moduler_alle());
}

/** Nøklene som er på, i samme rekkefølge som i amendo_moduler_alle(). */
function amendo_moduler_aktive() {
    $liste = json_decode((string) get_option('amendo_moduler', '[]'), true);
    if (!is_array($liste)) return [];
    return array_values(array_intersect(array_keys(amendo_moduler_alle()), $liste));
}

function amendo_modul_aktiv($nokkel) {
    return in_array($nokkel, amendo_moduler_aktive(), true);
}

/**
 * 1.4.23, én gang per butikk (flagget `amendo_migrert_1423`):
 *
 * 1. Var B2B på, slås helsebygget, levering og faktura på. Før 1.4.23 hørte
 *    alt det til B2B, så garcon.no skal ikke miste noe. wolt, gavekort og
 *    sporing starter av. Var B2B av, endres ingenting.
 * 2. Avdelingene får `inngang`: 'helsebygget' på avdelingen med
 *    «helsebygget» i navnet (samme treff som frontenden gjorde før,
 *    `navn.includes('helsebygget')`), 'nettbutikk' på de andre.
 *
 * Kjøres før modulene lastes, så de nye modulene finnes alt i samme
 * forespørsel.
 *
 * ⚠ Flagget settes bare når skrivingen gikk gjennom. Feiler en skriving (en
 * låst database), prøves migreringen på nytt i neste forespørsel. Den gjør
 * ingenting to ganger: modulene er en mengde, og `inngang` røres ikke der den
 * finnes.
 */
function amendo_moduler_migrer_1423() {
    if (get_option('amendo_migrert_1423')) return;
    $ok = true;
    $skriv = function ($option, $verdi) use (&$ok) {
        $ny = wp_json_encode($verdi);
        if ($ny !== get_option($option) && !update_option($option, $ny)) $ok = false;
    };
    $lagret = json_decode((string) get_option('amendo_moduler', '[]'), true);
    if (is_array($lagret) && in_array('b2b', $lagret, true)) {
        $ny = array_values(array_unique(array_merge($lagret, ['helsebygget', 'levering', 'faktura'])));
        $skriv('amendo_moduler', array_values(array_intersect(array_keys(amendo_moduler_alle()), $ny)));
    }
    $avdelinger = json_decode((string) get_option('amendo_avdelinger', ''), true);
    if (is_array($avdelinger) && $avdelinger) {
        foreach ($avdelinger as &$avd) {
            if (is_array($avd) && !isset($avd['inngang'])) {
                $avd['inngang'] = stripos((string) ($avd['navn'] ?? ''), 'helsebygget') !== false ? 'helsebygget' : 'nettbutikk';
            }
        }
        unset($avd);
        $skriv('amendo_avdelinger', $avdelinger);
    }
    if ($ok) update_option('amendo_migrert_1423', '1');
}
amendo_moduler_migrer_1423();

/**
 * 1.4.46, én gang per butikk: bryteren «Send passordlenker til fronten»
 * (`amendo_b2b_passordlenker`, se includes/moduler/b2b-tellix-bedrifter.php).
 *
 * Fra 1.4.29 til 1.4.45 gikk «Glemt passord» og velkomst-e-posten ALLTID til
 * <Frontend-URL>/sett-passord når B2B var på og Frontend-URL satt. En butikk
 * med en front uten den siden fikk 404 i e-posten. Bryteren settes derfor slik
 * butikken hadde det før oppdateringen, så det er riktig fra første forespørsel:
 *   - fra 1.4.29 eller nyere: på (ingen endring),
 *   - fra en eldre versjon eller ny installasjon: av (WordPress sin egen lenke
 *     og ett døgn, som før).
 *
 * ⚠ Pluginen har aldri lagret hvilken versjon den kom fra (fra nå:
 * `amendo_settings_versjon`). Derfor:
 *   1. WordPress sin oppdateringssjekk (`update_plugins`, `checked`) har
 *      versjonen fra før, når den ikke er tømt (en opplasting i wp-admin
 *      tømmer den).
 *   2. Spor som bare 1.4.29 og nyere lager (amendo_moduler_spor_1429()).
 * På når én av dem sier 1.4.29 eller nyere, ellers av. En butikk på 1.4.22
 * kan ikke ha noen av sporene, så den blir alltid av.
 *
 * Kjøres før modulene lastes. ⚠ add_option(): finnes verdien (fra admin eller
 * en samtidig forespørsel), røres den aldri. Den må kjøres før `init`, der
 * 1.4.45-koden skriver `amendo_tellix_kopi_versjon`.
 */
function amendo_moduler_migrer_1446() {
    if (get_option('amendo_b2b_passordlenker', null) !== null) return;
    $fra = '';
    $oppdatering = get_site_transient('update_plugins');
    $fil = plugin_basename(AMENDO_SETTINGS_PATH . 'amendo-settings.php');
    if (is_object($oppdatering) && isset($oppdatering->checked[$fil]) && is_string($oppdatering->checked[$fil])) {
        $fra = $oppdatering->checked[$fil];
    }
    $ny_nok = ($fra !== '' && version_compare($fra, '1.4.29', '>=') && version_compare($fra, AMENDO_SETTINGS_VERSION, '<'))
        || amendo_moduler_spor_1429();
    add_option('amendo_b2b_passordlenker', $ny_nok ? '1' : '', '', true);
}

/** Finnes det noe bare 1.4.29 eller nyere lager? Se amendo_moduler_migrer_1446(). */
function amendo_moduler_spor_1429() {
    global $wpdb;
    // Options fra 1.4.29 (Bedriftskunder fra Tellix), 1.4.31 (bedriftspakker),
    // 1.4.34 (sesong, kontaktskjema), 1.4.39 og 1.4.40 (henting).
    foreach (['amendo_b2b_auto', 'amendo_b2b_jobb', 'amendo_b2b_epost', 'amendo_b2b_velkomst', 'amendo_b2b_invitasjon',
              'amendo_b2b_tellix_kjente', 'amendo_b2b_tellix_manuell', 'amendo_b2b_tellix_jobb_sist', 'amendo_bedriftspakker',
              'amendo_sesongseksjoner', 'amendo_kontaktskjema_epost', 'amendo_henting_stengte_ukedager',
              'amendo_henting_stengte_datoer', 'amendo_henting_ukedagsregler'] as $o) {
        if (get_option($o, null) !== null) return true;
    }
    // 1.4.45 skriver sin versjon her ved init. Denne versjonens egen skriving teller ikke.
    $kopi = (string) get_option('amendo_tellix_kopi_versjon', '');
    if ($kopi !== '' && $kopi !== AMENDO_SETTINGS_VERSION && version_compare($kopi, '1.4.29', '>=')) return true;
    // 1.4.38: en PIN lagret på nytt med wp_hash_password() (før: 64 hex-tegn).
    $ansatte = json_decode((string) get_option('amendo_helsebygget_ansatte', '[]'), true);
    foreach (is_array($ansatte) ? $ansatte : [] as $a) {
        if (is_array($a) && !empty($a['pin']) && !preg_match('/^[0-9a-f]{64}$/', (string) $a['pin'])) return true;
    }
    // Brukere fra 1.4.29 (konto fra Tellix), 1.4.31/1.4.37/1.4.42 (bedriftspakker).
    $nokler = ['_amendo_fra_tellix', '_amendo_bp_onske', '_amendo_bp_ref', '_amendo_bp_oppfolging', '_amendo_bp_egen'];
    $sql = "SELECT 1 FROM {$wpdb->usermeta} WHERE meta_key IN (" . implode(',', array_fill(0, count($nokler), '%s')) . ') LIMIT 1';
    return (bool) $wpdb->get_var($wpdb->prepare($sql, $nokler));
}
amendo_moduler_migrer_1446();

// Versjonen som kjører, så neste migrering vet hvor butikken kom fra (1.4.46).
if (get_option('amendo_settings_versjon') !== AMENDO_SETTINGS_VERSION) update_option('amendo_settings_versjon', AMENDO_SETTINGS_VERSION, true);

foreach (amendo_moduler_aktive() as $nokkel) {
    $fil = amendo_moduler_alle()[$nokkel]['fil'];
    if ($fil) require_once AMENDO_SETTINGS_PATH . $fil;
}

// ── Lagring ─────────────────────────────────────────────────────────────────

/**
 * Fra $_POST (allerede wp_unslash-et). Gjør ingenting uten markøren
 * `moduler[finnes]`, så andre skjemaer aldri slår av modulene. Bryterne er
 * tilstanden: avkrysset er på, ellers av.
 */
function amendo_moduler_lagre(array $post) {
    $inn = $post['moduler'] ?? null;
    if (!is_array($inn) || empty($inn['finnes'])) return;

    $paa = is_array($inn['paa'] ?? null) ? array_keys(array_filter($inn['paa'])) : [];
    $aktive = array_values(array_intersect(array_keys(amendo_moduler_alle()), $paa));
    update_option('amendo_moduler', wp_json_encode($aktive));
}

// ── Admin ───────────────────────────────────────────────────────────────────

/** Fanen ⚙️ Moduler. Kalles inne i <form>. */
function amendo_moduler_fane() {
    $aktive = amendo_moduler_aktive();
    ?>
    <div class="amendo-panel" id="tab-moduler">
        <div class="amendo-card">
            <h2>Moduler</h2>
            <p class="amendo-desc">Funksjoner ikke alle butikker trenger. En modul som er av, er helt borte: ingen fane, ingen felter og ingenting i det nettsiden leser. Det som er lagret i en modul, blir liggende til den slås på igjen.</p>
            <input type="hidden" name="moduler[finnes]" value="1">
            <?php foreach (amendo_moduler_alle() as $nokkel => $modul):
                $id = 'modul_' . $nokkel;
            ?>
            <div class="amendo-field amendo-modul">
                <label for="<?php echo esc_attr($id); ?>"><?php echo esc_html($modul['ikon'] . ' ' . $modul['navn']); ?></label>
                <label class="toggle">
                    <input type="checkbox" id="<?php echo esc_attr($id); ?>" name="moduler[paa][<?php echo esc_attr($nokkel); ?>]" value="1" <?php checked(in_array($nokkel, $aktive, true)); ?><?php if (!empty($modul['advarsel'])) echo ' data-advarsel="' . esc_attr($modul['advarsel']) . '"'; ?>>
                    <span class="toggle-slider"></span>
                </label>
                <p class="field-help"><?php echo esc_html($modul['beskrivelse']); ?></p>
                <?php if (!empty($modul['advarsel'])): /* 1.4.61: modulen endrer hva besøkende ser */ ?>
                <p class="amendo-advarsel amendo-modul-advarsel">⚠ <?php echo esc_html($modul['advarsel']); ?></p>
                <?php endif; ?>
                <?php if ($nokkel === 'hodelos' && in_array($nokkel, $aktive, true) && function_exists('amendo_hodelos_mal') && !amendo_hodelos_mal()): ?>
                <p class="amendo-advarsel" id="hodelos-uten-url">⚠ Gjør ingenting nå: Frontend-URL mangler eller er ikke https.</p>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
        <?php /* 1.4.53: kort fra modulene som er på (f.eks. innstillingene til «Amendo som hovedside»). */ ?>
        <?php do_action('amendo_moduler_etter_kort'); ?>
    </div>
    <?php
}
