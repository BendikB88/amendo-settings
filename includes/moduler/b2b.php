<?php
/**
 * Modulen B2B. Lastes BARE når modulen er på — se includes/moduler.php.
 *
 * Fanen 🏢 B2B har underfanene Bedrifter, Kundesjekk (1.4.50, b2b-kundesjekk.php:
 * alt som avgjør om en bedrift får bestilt, med rettinger som vises før de
 * lagres), Kundegrupper og Helsebygget. Bedrifter:
 *
 * 1. SØKNADER. `/bedrift/registrer` i frontenden lager en kunde med
 *        _orgnr_soknad   org.nummeret slik kunden oppga det
 *        _b2b_status     'venter'
 *        _b2b_sokt       ISO-dato
 *    og gir INGEN tilgang. Godkjenn flytter nummeret til `billing_org_number`
 *    — først da får kunden bedriftsvisning, og dermed innsyn i ordrene til
 *    alle med samme org.nummer. Se includes/bedrift.php for de to nøklene.
 *
 *    ⚠⚠ Org.numre er offentlige. Søknaden beviser at FORETAKET finnes, ikke at
 *    søkeren jobber der. Godkjenning er en manuell kontroll, og knappen ber om
 *    bekreftelse av samme grunn.
 *
 *    Fra 1.4.28 sendes de tre nøklene til POST /b2b-soknad (under): wc/v3
 *    lagrer ikke `_`-nøkler.
 *
 *    ⚠ Avvis sletter `_orgnr_soknad` (nummeret ligger igjen i
 *    `_b2b_avvist_orgnr`). Ellers ville `bedrift-sok` svart «søknad til
 *    behandling» for nummeret for alltid, og den ekte bedriften kunne aldri
 *    søkt etter at noen andre hadde brukt nummeret deres.
 *
 * 2. AKTIVE B2B-KUNDER: alle med `billing_org_number`, søkbart på org.nr og
 *    firmanavn (`billing_company`). Kolonnen Faktura (1.4.27) viser om
 *    kunden får faktura og hvorfor, med bryteren «Ikke faktura» — se
 *    amendo_faktura_for_bruker() i b2b-tellix.php.
 *
 * 3. TELLIX-KOBLING (1.4.22): godkjenning kobler kunden til Tellix-kunden med
 *    samme org.nr/e-post, eller oppretter den. Feiler Tellix, står
 *    godkjenningen. Se b2b-tellix-kunder.php.
 *
 * 4. FLYTT FRA B2B WHOLESALE SUITE (1.4.28): engangsverktøy med tørrkjøring som
 *    gir b2bwhs-kundene godkjenning og Tellix-kobling her. Se b2b-flytting.php.
 *
 * 5. BEDRIFTSKUNDER FRA TELLIX (1.4.29): Tellix bestemmer hvem som er bedrift.
 *    Automatisk godkjenning på e-post, jobben som lager kontoer for nye
 *    Tellix-bedrifter, «Send invitasjon» og velkomst-e-posten. Se
 *    b2b-tellix-bedrifter.php.
 *
 * Org.nr. på ordren (1.4.28): `_billing_org_number` under firmanavnet i
 * fakturaadressen (wp-admin, e-post, PDF) — se b2b-orgnr-ordre.php.
 *
 * Kundegrupper (1.4.17): én rad per Tellix-gruppe med rabatt, hvor den
 * gjelder, faktura, bedriftsvisning og levering — se b2b-kundegrupper.php.
 * Erstatter tabellen `amendo_kundegruppe_config` og Helsebygget-lista.
 *
 * Helsebygget (1.4.17): ansatte med personlige PIN-koder og loggen over
 * endringer i sortimentet — se b2b-helsebygget.php og includes/helsebygget.php.
 * Fra 1.4.23 er det en egen modul (`helsebygget`, includes/moduler/helsebygget.php)
 * som laster den fila. Underfanen Helsebygget vises her bare når den er på.
 */

if (!defined('ABSPATH')) exit;

// ── Søknader ────────────────────────────────────────────────────────────────

/** Bare sifrene. */
function amendo_b2b_orgnr($verdi) {
    return preg_replace('/\D/', '', (string) $verdi);
}

/** Søknadene som venter, eldst først. */
function amendo_b2b_soknader() {
    $q = new WP_User_Query([
        'meta_key'   => '_b2b_status',
        'meta_value' => 'venter',
        'orderby'    => 'registered',
        'order'      => 'ASC',
        'number'     => 200,
    ]);
    return $q->get_results();
}

/** Antall brukere som alt er godkjent på org.nummeret. */
function amendo_b2b_antall_med_orgnr($orgnr) {
    if ($orgnr === '') return 0;
    $q = new WP_User_Query(['meta_key' => 'billing_org_number', 'meta_value' => $orgnr, 'fields' => 'ID', 'number' => 1]);
    return (int) $q->get_total();
}

/**
 * Godkjenn eller avvis én søknad. Returnerer 'godkjent', 'avvist' eller en
 * feilkode. Skriver bare til brukere som faktisk har en søknad som venter, så
 * et forfalsket bruker-ID kan ikke gjøre en vilkårlig bruker til bedrift.
 */
function amendo_b2b_behandle($bruker_id, $valg) {
    $bruker_id = (int) $bruker_id;
    if (!$bruker_id || !get_userdata($bruker_id)) return 'ukjent_bruker';
    if (get_user_meta($bruker_id, '_b2b_status', true) !== 'venter') return 'ikke_venter';

    $orgnr = amendo_b2b_orgnr(get_user_meta($bruker_id, '_orgnr_soknad', true));
    $naa   = gmdate('c');

    if ($valg === 'godkjenn') {
        if (strlen($orgnr) !== 9) return 'ugyldig_orgnr';
        update_user_meta($bruker_id, 'billing_org_number', $orgnr);
        update_user_meta($bruker_id, '_b2b_status', 'godkjent');
        $status = 'godkjent';
    } elseif ($valg === 'avvis') {
        update_user_meta($bruker_id, '_b2b_status', 'avvist');
        update_user_meta($bruker_id, '_b2b_avvist_orgnr', $orgnr);
        $status = 'avvist';
    } else {
        return 'ukjent_valg';
    }

    delete_user_meta($bruker_id, '_orgnr_soknad');
    update_user_meta($bruker_id, '_b2b_behandlet', $naa);
    update_user_meta($bruker_id, '_b2b_behandlet_av', get_current_user_id());
    return $status;
}

// ── POST /b2b-soknad (1.4.28) ───────────────────────────────────────────────
//
// `/bedrift/registrer` lager kunden via wc/v3, men WooCommerce lagrer ikke
// `_`-nøkler der (se includes/kundefelter.php), så søknaden kom aldri fram.
// Frontenden sender den hit i stedet:
//
//     { bruker_id, org_nr }  →  200 { ok: true, status: 'venter', org_nr }
//                               200 { ok: true, status: 'godkjent', org_nr }
//                                   (1.4.29: e-posten er en bedrift i Tellix)
//                               400 ugyldig org.nr / ukjent bruker
//                               409 godkjent, har billing_org_number, avvist
//                                   eller er en butikkbruker
//
// Samme fail-closed X-Amendo-Secret som /bedrift-sok. Ruten kan BARE sette
// 'venter', aldri gi tilgang: godkjenning skjer i Søknader. Svaret leses fra
// databasen etter skrivingen og er frontendens fasit.
//
// 1.4.31: med modulen bedriftspakker på tar ruten også `pakker` og `ref`
// (selgerkoden), via filteret amendo_b2b_soknad_tillegg og kroken
// amendo_b2b_soknad_lagret — se includes/moduler/bedriftspakker.php. Svaret
// får da også `pakker` og `ref` (filteret amendo_b2b_soknad_svar); uten
// modulen er det som før. 1.4.37: modulen sender e-post til butikken når
// søknaden har pakker, og har oppfølgingen i Søknader (filteret
// amendo_b2b_soknad_kolonner, kroken amendo_b2b_etter_soknader). 1.4.42:
// `egen_foresporsel` (fritekst, hyppighet, ukedag, oppstart, personer) —
// også alene; svaret får `egen_foresporsel` (null uten).

add_action('rest_api_init', function() {
    register_rest_route('amendo-settings/v1', '/b2b-soknad', [
        'methods'             => 'POST',
        'callback'            => 'amendo_b2b_soknad_rest',
        'permission_callback' => 'amendo_bedrift_sok_tilgang',
    ]);
});

function amendo_b2b_soknad_feil($status, $kode, $melding) {
    return new WP_REST_Response(['ok' => false, 'code' => $kode, 'message' => $melding], $status);
}

function amendo_b2b_soknad_rest(WP_REST_Request $req) {
    $id    = is_numeric($req->get_param('bruker_id')) ? (int) $req->get_param('bruker_id') : 0;
    $orgnr = is_scalar($req->get_param('org_nr')) ? amendo_b2b_orgnr($req->get_param('org_nr')) : '';

    if (strlen($orgnr) !== 9) return amendo_b2b_soknad_feil(400, 'amendo_b2b_soknad_ugyldig_orgnr', 'org_nr må være ni siffer.');
    // ⚠ 400, ikke 404: frontenden leser 404 som «ruten finnes ikke».
    if ($id <= 0 || !get_userdata($id)) return amendo_b2b_soknad_feil(400, 'amendo_b2b_soknad_ukjent_bruker', 'Ukjent bruker.');

    // 1.4.31: felter fra andre moduler (bedriftspakker: `pakker` og `ref`),
    // sjekket før noe lagres. Er modulen av, finnes ikke filteret, og feltene
    // ignoreres som før.
    $tillegg = apply_filters('amendo_b2b_soknad_tillegg', [], $req);
    if (is_wp_error($tillegg)) return amendo_b2b_soknad_feil(400, $tillegg->get_error_code(), $tillegg->get_error_message());

    // En butikkbruker skal aldri bli en søknad (og senere bedriftskunde) via et API-kall.
    if (user_can($id, 'edit_users') || user_can($id, amendo_settings_kapabilitet())) {
        return amendo_b2b_soknad_feil(409, 'amendo_b2b_soknad_ikke_kunde', 'Brukeren er ikke en kunde.');
    }
    $status = (string) get_user_meta($id, '_b2b_status', true);
    if ($status === 'godkjent' || (string) get_user_meta($id, 'billing_org_number', true) !== '') {
        return amendo_b2b_soknad_feil(409, 'amendo_b2b_soknad_godkjent', 'Brukeren er allerede godkjent bedriftskunde.');
    }
    if ($status === 'avvist') {
        return amendo_b2b_soknad_feil(409, 'amendo_b2b_soknad_avvist', 'Søknaden er avvist. Kunden må kontakte butikken.');
    }

    // 1.4.29: er e-posten en bedrift i Tellix (med samme org.nr), godkjennes
    // kunden med en gang — ingen søknad. Se b2b-tellix-bedrifter.php.
    if (amendo_b2b_auto($id, $orgnr) === 'godkjent') {
        do_action('amendo_b2b_soknad_lagret', $id, $tillegg);
        return apply_filters('amendo_b2b_soknad_svar', ['ok' => true, 'status' => 'godkjent', 'org_nr' => amendo_b2b_orgnr(get_user_meta($id, 'billing_org_number', true))], $id);
    }

    update_user_meta($id, '_orgnr_soknad', $orgnr);
    update_user_meta($id, '_b2b_status', 'venter');
    // Første innsending gjelder; et nytt kall flytter ikke søknaden bakerst i lista.
    if ((string) get_user_meta($id, '_b2b_sokt', true) === '') update_user_meta($id, '_b2b_sokt', gmdate('c'));

    wp_cache_delete($id, 'user_meta');
    $lagret_status = (string) get_user_meta($id, '_b2b_status', true);
    $lagret_orgnr  = amendo_b2b_orgnr(get_user_meta($id, '_orgnr_soknad', true));
    if ($lagret_status !== 'venter' || $lagret_orgnr !== $orgnr) {
        return amendo_b2b_soknad_feil(500, 'amendo_b2b_soknad_ikke_lagret', 'Søknaden ble ikke lagret.');
    }
    do_action('amendo_b2b_soknad_lagret', $id, $tillegg);
    return apply_filters('amendo_b2b_soknad_svar', ['ok' => true, 'status' => 'venter', 'org_nr' => $lagret_orgnr], $id);
}

add_action('admin_post_amendo_b2b_soknad', function() {
    if (!current_user_can(amendo_settings_kapabilitet())) wp_die('Ingen tilgang', 403);
    check_admin_referer('amendo_b2b_soknad');

    $valg = isset($_POST['godkjenn']) ? 'godkjenn' : (isset($_POST['avvis']) ? 'avvis' : '');
    $id   = (int) ($_POST['godkjenn'] ?? $_POST['avvis'] ?? 0);
    $svar = amendo_b2b_behandle($id, $valg);

    // Tellix (1.4.22): godkjenningen over er lagret uansett hvordan dette går.
    // Butikker uten Tellix merker ingenting.
    $tellix = '';
    if ($svar === 'godkjent' && amendo_b2b_tellix_i_bruk()) {
        $gruppe = amendo_b2b_tellix_gruppe_fra_skjema(wp_unslash(((array) ($_POST['gruppe'] ?? []))[$id] ?? ''));
        $r = amendo_b2b_tellix_kjor([$id => $gruppe])[$id] ?? null;
        if ($r) $tellix = '&tellix=' . rawurlencode($r['status']) . '&tb=' . $id;
    }

    wp_redirect(admin_url('admin.php?page=amendo-settings&b2b=' . rawurlencode($svar) . $tellix . '#b2b'));
    exit;
});

// ── Aktive B2B-kunder ───────────────────────────────────────────────────────

const AMENDO_B2B_PER_SIDE = 50;

/** Brukere med org.nummer, eventuelt filtrert på org.nr eller firmanavn. */
function amendo_b2b_kunder($sok, $side) {
    $har_orgnr = ['key' => 'billing_org_number', 'value' => '', 'compare' => '!='];
    $meta = [$har_orgnr];

    $sok = trim((string) $sok);
    if ($sok !== '') {
        $treff = ['relation' => 'OR', ['key' => 'billing_company', 'value' => $sok, 'compare' => 'LIKE']];
        // «923 207 074» og «923207074» skal gi samme treff.
        $siffer = amendo_b2b_orgnr($sok);
        if ($siffer !== '' && preg_match('/^[\d\s.]+$/', $sok)) {
            $treff[] = ['key' => 'billing_org_number', 'value' => $siffer, 'compare' => 'LIKE'];
        }
        $meta = ['relation' => 'AND', $har_orgnr, $treff];
    }

    $q = new WP_User_Query([
        'meta_query' => $meta,
        'orderby'    => 'registered',
        'order'      => 'DESC',
        'number'     => AMENDO_B2B_PER_SIDE,
        'paged'      => max(1, (int) $side),
    ]);
    return ['kunder' => $q->get_results(), 'totalt' => (int) $q->get_total()];
}

// ── Admin ───────────────────────────────────────────────────────────────────

add_action('amendo_admin_faner', function() {
    echo '<button type="button" class="amendo-tab" data-tab="b2b">🏢 B2B</button>';
});

add_action('amendo_admin_etter_skjema', function() {
    // Egne skjemaer: hovedskjemaet kan ikke inneholde dem. Knappene og
    // søkefeltet i fanen peker hit med `form="…"`.
    ?>
    <form id="amendo-b2b-behandle" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('amendo_b2b_soknad'); ?>
        <input type="hidden" name="action" value="amendo_b2b_soknad">
    </form>
    <form id="amendo-b2b-faktura" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('amendo_b2b_faktura'); ?>
        <input type="hidden" name="action" value="amendo_b2b_faktura">
    </form>
    <form id="amendo-b2b-sok" method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>#b2b">
        <input type="hidden" name="page" value="amendo-settings">
    </form>
    <?php do_action('amendo_b2b_skjemaer'); // bedriftspakker (1.4.37) ?>
    <?php
});

const AMENDO_B2B_MELDINGER = [
    'godkjent'      => ['ok', 'Søknaden er godkjent. Kunden har nå bedriftstilgang.'],
    'avvist'        => ['ok', 'Søknaden er avvist.'],
    'ikke_venter'   => ['feil', 'Søknaden er allerede behandlet.'],
    'ugyldig_orgnr' => ['feil', 'Søknaden har ikke et gyldig org.nummer (ni siffer) og kan ikke godkjennes. Rett nummeret på brukeren først.'],
    'ukjent_bruker' => ['feil', 'Fant ikke brukeren.'],
    'ukjent_valg'   => ['feil', 'Ukjent handling.'],
    'faktura_sperret'  => ['ok', '«Ikke faktura» er satt. Kunden får ikke betale med faktura.'],
    'faktura_tillatt'  => ['ok', '«Ikke faktura» er fjernet.'],
];

// Bryteren «Ikke faktura» i Aktive B2B-kunder (1.4.27). Verdien er «<id>:1» (sett) eller «<id>:0» (fjern).
add_action('admin_post_amendo_b2b_faktura', function() {
    if (!current_user_can(amendo_settings_kapabilitet())) wp_die('Ingen tilgang', 403);
    check_admin_referer('amendo_b2b_faktura');
    $v = is_scalar($_POST['ingen_faktura'] ?? null) ? (string) $_POST['ingen_faktura'] : '';
    $svar = 'ukjent_bruker';
    if (preg_match('/^(\d+):([01])$/', $v, $m) && get_userdata((int) $m[1])) {
        amendo_faktura_sett_sperre((int) $m[1], $m[2] === '1');
        $svar = $m[2] === '1' ? 'faktura_sperret' : 'faktura_tillatt';
    }
    wp_redirect(admin_url('admin.php?page=amendo-settings&b2b=' . $svar . '#b2b'));
    exit;
});

add_action('amendo_admin_paneler', function() {
    $melding  = AMENDO_B2B_MELDINGER[(string) ($_GET['b2b'] ?? '')] ?? null;
    $soknader = amendo_b2b_soknader();
    $sok      = sanitize_text_field(wp_unslash((string) ($_GET['b2b_sok'] ?? '')));
    $side     = max(1, (int) ($_GET['b2b_side'] ?? 1));
    $kunder   = amendo_b2b_kunder($sok, $side);
    $sider    = (int) ceil($kunder['totalt'] / AMENDO_B2B_PER_SIDE);
    $tellix_i_bruk = amendo_b2b_tellix_i_bruk();
    ?>
    <div class="amendo-panel" id="tab-b2b">
        <?php if ($melding): ?>
            <div class="amendo-b2b-melding amendo-b2b-melding-<?php echo esc_attr($melding[0]); ?>"><?php echo esc_html($melding[1]); ?></div>
        <?php endif; ?>
        <?php if ($tm = amendo_b2b_tellix_melding()): ?>
            <div class="amendo-b2b-melding amendo-b2b-melding-<?php echo esc_attr($tm[0]); ?>" id="b2b-tellix-melding"><?php echo esc_html($tm[1]); ?><?php if ($tm[0] !== 'ok'): ?> <a href="#b2b-tellix">Til Tellix-kobling</a><?php endif; ?></div>
        <?php endif; ?>

        <?php // Underfaner. Alt står i hovedskjemaet; admin.js viser én om gangen. ?>
        <div class="amendo-undernav" role="tablist">
            <button type="button" class="amendo-undertab active" data-under="bedrifter">Bedrifter</button>
            <button type="button" class="amendo-undertab" data-under="kundesjekk">Kundesjekk</button>
            <button type="button" class="amendo-undertab" data-under="kundegrupper">Kundegrupper</button>
            <?php if (function_exists('amendo_hb_kort')): ?>
            <button type="button" class="amendo-undertab" data-under="helsebygget">Helsebygget</button>
            <?php endif; ?>
        </div>

        <div class="amendo-underpanel active" data-under-panel="bedrifter">
        <?php amendo_b2b_helse_kort(); // 1.4.48 ?>

        <div class="amendo-card" id="b2b-soknader">
            <h2>Søknader (<?php echo count($soknader); ?>)</h2>
            <p class="amendo-desc">Bedrifter som har registrert seg på nettsiden. De har ingen bedriftstilgang før søknaden er godkjent. ⚠ Org.numre er offentlige: sjekk at søkeren faktisk jobber i bedriften før du godkjenner — en godkjent kunde ser bestillingene til alle med samme org.nummer.</p>
            <?php if (!$soknader): ?>
                <p class="field-help">Ingen søknader venter.</p>
            <?php else: ?>
            <table class="amendo-tabell">
                <?php // Kolonner fra andre moduler: bedriftspakker (1.4.31: Pakke; 1.4.37: Ref og Oppfølging). [nøkkel => overskrift]
                $ekstra = (array) apply_filters('amendo_b2b_soknad_kolonner', []); ?>
                <thead><tr><th>Sendt</th><th>Firma</th><th>Org.nr</th><th>Kontaktperson</th><?php foreach ($ekstra as $overskrift): ?><th><?php echo esc_html($overskrift); ?></th><?php endforeach; ?><th>Allerede godkjent på nummeret</th><?php if ($tellix_i_bruk): ?><th>Kundegruppe i Tellix</th><?php endif; ?><th></th></tr></thead>
                <tbody>
                <?php foreach ($soknader as $u):
                    $orgnr = amendo_b2b_orgnr(get_user_meta($u->ID, '_orgnr_soknad', true));
                    $sokt  = (string) get_user_meta($u->ID, '_b2b_sokt', true);
                    $tid   = strtotime($sokt ?: $u->user_registered);
                    $andre = amendo_b2b_antall_med_orgnr($orgnr);
                ?>
                <tr class="b2b-soknad" data-bruker="<?php echo (int) $u->ID; ?>">
                    <td><?php echo esc_html($tid ? wp_date('d.m.Y H:i', $tid) : '—'); ?></td>
                    <td><?php echo esc_html(get_user_meta($u->ID, 'billing_company', true) ?: '—'); ?></td>
                    <td><?php if ($orgnr): ?><a href="<?php echo esc_url('https://virksomhet.brreg.no/oppslag/enheter/' . $orgnr); ?>" target="_blank" rel="noopener"><?php echo esc_html($orgnr); ?></a><?php else: ?>—<?php endif; ?>
                        <?php if ($hint = amendo_b2b_tellix_hint($orgnr)): // 1.4.29 ?><br><span class="field-help b2b-tellix-hint">Finnes i Tellix: <?php echo esc_html(($hint['navn'] ?: 'kunde ' . $hint['id']) . ', ' . ($hint['epost'] ?: 'uten e-post')); ?>. Sjekk at søkeren hører til bedriften før du godkjenner.</span><?php endif; ?></td>
                    <td><a href="<?php echo esc_url(get_edit_user_link($u->ID)); ?>"><?php echo esc_html(trim($u->first_name . ' ' . $u->last_name) ?: $u->display_name); ?></a><br><span class="field-help"><?php echo esc_html($u->user_email); ?></span></td>
                    <?php foreach (array_keys($ekstra) as $nokkel): ?><td class="b2b-<?php echo esc_attr($nokkel); ?>"><?php do_action('amendo_b2b_soknad_celle', $u, $nokkel); ?></td><?php endforeach; ?>
                    <td><?php echo $andre ? esc_html($andre . ' bruker' . ($andre === 1 ? '' : 'e')) : 'Ingen'; ?></td>
                    <?php if ($tellix_i_bruk): ?>
                    <td><select form="amendo-b2b-behandle" name="gruppe[<?php echo (int) $u->ID; ?>]" aria-label="Kundegruppe hvis kunden opprettes i Tellix"><?php amendo_b2b_tellix_gruppevalg(null); ?></select><br><span class="field-help">Valgfritt. Brukes hvis kunden opprettes i Tellix, og må uansett settes i Tellix backoffice. Styrer rabatt og levering, ikke faktura.</span></td>
                    <?php endif; ?>
                    <td class="b2b-knapper">
                        <button type="submit" form="amendo-b2b-behandle" name="godkjenn" value="<?php echo (int) $u->ID; ?>" class="amendo-btn-secondary b2b-bekreft" data-bekreft="<?php echo esc_attr('Godkjenne ' . (get_user_meta($u->ID, 'billing_company', true) ?: $orgnr) . '? Kunden får se bestillingene til alle med org.nr ' . $orgnr . '.'); ?>">Godkjenn</button>
                        <button type="submit" form="amendo-b2b-behandle" name="avvis" value="<?php echo (int) $u->ID; ?>" class="amendo-btn-danger b2b-bekreft" data-bekreft="Avvise søknaden? Kunden beholder kontoen som privatkunde.">Avvis</button>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </div>

        <?php do_action('amendo_b2b_etter_soknader'); // bedriftspakker (1.4.37): oppfølgingen ?>

        <div class="amendo-card" id="b2b-kunder">
            <h2>Aktive B2B-kunder (<?php echo (int) $kunder['totalt']; ?>)</h2>
            <p class="amendo-desc">Kunder med godkjent org.nummer. Kunder med samme org.nummer hører til samme bedrift.</p>
            <div class="b2b-sok">
                <input type="search" form="amendo-b2b-sok" name="b2b_sok" value="<?php echo esc_attr($sok); ?>" placeholder="Søk på org.nr eller firmanavn" aria-label="Søk i B2B-kunder">
                <button type="submit" form="amendo-b2b-sok" class="amendo-btn-secondary">Søk</button>
                <?php if ($sok !== ''): ?><a href="<?php echo esc_url(admin_url('admin.php?page=amendo-settings#b2b')); ?>">Vis alle</a><?php endif; ?>
            </div>
            <?php if (!$kunder['kunder']): ?>
                <p class="field-help"><?php echo $sok !== '' ? 'Ingen treff.' : 'Ingen bedriftskunder ennå.'; ?></p>
            <?php else: ?>
            <table class="amendo-tabell">
                <thead><tr><th>Firma</th><th>Org.nr</th><th>Kontaktperson</th><th>Kundegruppe</th><?php if ($tellix_i_bruk): ?><th>Tellix-kunde</th><?php endif; ?><th>Faktura</th><th>Godkjent</th></tr></thead>
                <tbody>
                <?php foreach ($kunder['kunder'] as $u):
                    $behandlet = (string) get_user_meta($u->ID, '_b2b_behandlet', true);
                ?>
                <tr class="b2b-kunde">
                    <td><?php echo esc_html(get_user_meta($u->ID, 'billing_company', true) ?: '—'); ?></td>
                    <td><?php echo esc_html(get_user_meta($u->ID, 'billing_org_number', true)); ?></td>
                    <td><a href="<?php echo esc_url(get_edit_user_link($u->ID)); ?>"><?php echo esc_html(trim($u->first_name . ' ' . $u->last_name) ?: $u->display_name); ?></a><br><span class="field-help"><?php echo esc_html($u->user_email); ?></span></td>
                    <td><?php $gid = (int) get_user_meta($u->ID, '_tellixGroupId', true); echo esc_html($gid ? ((amendo_tellix_grupper()[$gid]['navn'] ?? '') ?: (string) $gid) : '—'); ?></td>
                    <?php if ($tellix_i_bruk): ?><td class="b2b-tellix-kunde"><?php echo esc_html(amendo_b2b_tellix_er_koblet($u->ID) ? ((string) get_user_meta($u->ID, '_tellixCustomerId', true) ?: 'Koblet') : 'Ikke koblet'); ?></td><?php endif; ?>
                    <?php $sperret = amendo_faktura_sperret($u->ID); $f = amendo_faktura_for_bruker($u->ID, (int) get_user_meta($u->ID, '_tellixGroupId', true)); ?>
                    <td class="b2b-faktura b2b-faktura-<?php echo $f['faktura'] ? 'ja' : 'nei'; ?>">
                        <?php echo esc_html(amendo_faktura_tekst($f)); ?><br>
                        <button type="submit" form="amendo-b2b-faktura" name="ingen_faktura" value="<?php echo (int) $u->ID . ($sperret ? ':0' : ':1'); ?>" class="amendo-btn-secondary b2b-ingen-faktura" aria-pressed="<?php echo $sperret ? 'true' : 'false'; ?>"><?php echo $sperret ? '✓ Ikke faktura – fjern' : 'Ikke faktura'; ?></button>
                    </td>
                    <td><?php echo esc_html($behandlet ? wp_date('d.m.Y', strtotime($behandlet)) : '—'); ?></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php if ($sider > 1): ?>
                <p class="b2b-sider">Side <?php echo $side; ?> av <?php echo $sider; ?>
                <?php foreach ([['‹ Forrige', $side - 1], ['Neste ›', $side + 1]] as [$tekst, $til]):
                    if ($til < 1 || $til > $sider) continue; ?>
                    · <a href="<?php echo esc_url(add_query_arg(['page' => 'amendo-settings', 'b2b_sok' => $sok, 'b2b_side' => $til], admin_url('admin.php')) . '#b2b'); ?>"><?php echo esc_html($tekst); ?></a>
                <?php endforeach; ?>
                </p>
            <?php endif; ?>
            <?php endif; ?>
        </div>

        <?php if ($tellix_i_bruk) amendo_b2b_tellix_kort(); ?>

        <?php amendo_b2b_tellix_bedrifter_kort(); ?>

        <?php amendo_b2b_passordlenker_kort(); // 1.4.46 ?>

        <?php amendo_b2b_flytt_kort(); ?>

        </div>

        <div class="amendo-underpanel" data-under-panel="kundesjekk">
            <?php amendo_ks_kort(); // 1.4.50 ?>
        </div>

        <div class="amendo-underpanel" data-under-panel="kundegrupper">
            <?php amendo_kg_kort(); ?>
        </div>

        <?php // Modulen helsebygget (1.4.23) — se includes/moduler/helsebygget.php. ?>
        <?php if (function_exists('amendo_hb_kort')): ?>
        <div class="amendo-underpanel" data-under-panel="helsebygget">
            <?php amendo_hb_navn_kort(); ?>
            <?php amendo_hb_kort(); ?>
        </div>
        <?php endif; ?>
    </div>
    <?php
});

require_once __DIR__ . '/b2b-tellix.php';
require_once __DIR__ . '/b2b-tellix-kunder.php';
require_once __DIR__ . '/b2b-flytting.php';
require_once __DIR__ . '/b2b-tellix-bedrifter.php';
require_once __DIR__ . '/b2b-kundegrupper.php';
require_once __DIR__ . '/b2b-orgnr-ordre.php';
require_once __DIR__ . '/b2b-faktura-kasse.php'; // 1.4.43, bare uten Frontend-URL
require_once __DIR__ . '/b2b-helsesjekk.php';    // 1.4.48
require_once __DIR__ . '/b2b-kundesjekk.php';    // 1.4.50
require_once __DIR__ . '/b2b-kolleger.php';      // 1.4.50: GET /b2b/kolleger/{id}
