<?php
/**
 * Bestillingsvindu, antallsregler og helligdager i /leveringsregler (1.4.18).
 *
 * Pluginen regner ikke ut hentedatoer selv: frontenden gjør det ut fra
 * /leveringsregler. Her ligger bare reglene og hvordan de lagres og vises.
 *
 * - Bestillingsvindu per avdeling: `avdelinger[].bestillingsvindu_dager`,
 *   kalenderdager fram fra i dag som kan velges. Standard 60, også for
 *   avdelinger lagret før 1.4.18 (feltet er alltid med i svaret).
 * - Klargjøringstid per avdeling (1.4.24): `avdelinger[].klargjoring_minutter`,
 *   heltall 0–1440, standard 15 (også for avdelinger lagret før 1.4.24).
 *   Første hentetidsluke SAMME DAG starter tidligst nå + klargjøringstiden.
 *   Det regner frontenden ut; her ligger bare tallet.
 * - Antallsregler (`global.antall_regler`): «Fra X varer i kurven → minst N
 *   virkedager». Uten kategori telles alle varene i kurven, med kategori bare
 *   varene i den kategorien. `unntatt_avdelinger` er avdelingsnavn, som i
 *   includes/stengte.php (avdelinger har ingen ID).
 * - Helligdager (`global.stengt_helligdager`, `global.helligdager`): norske
 *   helligdager de neste 12 månedene, regnet ut her — de bevegelige ut fra
 *   påskedag. Når bryteren er på (standard), teller de ikke som virkedager og
 *   kan ikke velges. Av: tom liste.
 *
 * Kunden får den LENGSTE tiden av avdelingens produksjonstid, kategoriens
 * produksjonstid (kategori_regler) og antallsreglene. Det står også i admin.
 */

if (!defined('ABSPATH')) exit;

const AMENDO_BESTILLINGSVINDU_STANDARD = 60;
const AMENDO_ANTALL_REGLER_MAKS        = 50;
const AMENDO_KLARGJORING_STANDARD     = 15;

/** Avdelingens klargjøringstid i minutter (0–1440), standard 15. Tomt eller ugyldig = 15; 0 er gyldig. */
function amendo_klargjoring($avd) {
    $m = is_array($avd) ? ($avd['klargjoring_minutter'] ?? null) : null;
    if (is_string($m)) $m = trim($m);
    return is_numeric($m) && (int) $m >= 0 && (float) $m == (int) $m ? min(1440, (int) $m) : AMENDO_KLARGJORING_STANDARD;
}

/** Avdelingens bestillingsvindu i dager (1–365), standard 60. */
function amendo_bestillingsvindu($avd) {
    $d = is_array($avd) ? ($avd['bestillingsvindu_dager'] ?? null) : null;
    return is_numeric($d) && (int) $d >= 1 ? min(365, (int) $d) : AMENDO_BESTILLINGSVINDU_STANDARD;
}

/** «09:30» (eller «09:30:00» fra en nettleser med sekunder), ellers false. */
function amendo_klokkeslett_gyldig($v) {
    return is_string($v) && (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', trim($v));
}

/**
 * 1.4.57 (Bendik, 18.12.2026): en avdeling som er merket ÅPEN en dag, må ha
 * både fra og til. Før ble en åpen dag uten klokkeslett lagret med tomme
 * felter, og nettsiden viste «Åpen» uten tid. Lagringen avvises da HELT,
 * før noe lagres (som konfliktene i includes/lagring.php), og admin.js
 * stopper skjemaet i nettleseren først.
 *
 * Bare når avdelingene faktisk lagres (amendo_lagring_skal_lagre): en lagret
 * avdeling fra før 1.4.57 stopper ikke lagringen av en annen fane.
 *
 * @return string[] «Avdeling:dag», maks 10, tom = i orden.
 */
function amendo_avdelinger_uten_tid(array $post) {
    if (!isset($post['avdelinger']) || !is_array($post['avdelinger'])) return [];
    if (!amendo_lagring_skal_lagre($post, 'avdelinger')) return [];
    $ut = [];
    $nr = 0;
    foreach ($post['avdelinger'] as $avd) {
        $nr++;
        if (!is_array($avd)) continue;
        $navn = trim(str_replace([',', ':'], ' ', sanitize_text_field((string) ($avd['navn'] ?? ''))));
        if ($navn === '') $navn = 'Avdeling ' . $nr;
        foreach (['mandag', 'tirsdag', 'onsdag', 'torsdag', 'fredag', 'lørdag', 'søndag'] as $dag) {
            $t = $avd['åpningstider'][$dag] ?? null;
            if (!is_array($t) || !isset($t['åpen'])) continue;
            if (amendo_klokkeslett_gyldig($t['fra'] ?? null) && amendo_klokkeslett_gyldig($t['til'] ?? null)) continue;
            if (count($ut) < 10) $ut[] = $navn . ':' . $dag;
        }
    }
    return $ut;
}

// ── Leveringstider (1.4.57) ─────────────────────────────────────────────────
//
// `levering.leveringstider` i /leveringsregler (Bendik, 18.12.2026): dagene og
// klokkeslettene det kan leveres, i SAMME form som en avdelings åpningstider —
// { mandag: { åpen: "1"|"0", fra: "HH:MM", til: "HH:MM" }, …, søndag } — og
// med samme editor i admin (amendo_apningstider_editor()).
//
// ⚠ Standard er null: en butikk som ikke har slått på «Egne leveringstider»,
// får null, og nettsiden gjør som i dag. Slått av igjen = null igjen.
// Lagres som én option med delen `leveringstider` (includes/lagring.php) og
// markøren `levering_leveringstider_finnes`. En åpen dag uten klokkeslett
// avviser hele lagringen, som for avdelingene («Levering:dag»).

const AMENDO_UKEDAGER = ['mandag', 'tirsdag', 'onsdag', 'torsdag', 'fredag', 'lørdag', 'søndag'];

/** «09:30» / «09:30:00» → «09:30», ellers ''. */
function amendo_klokkeslett_hhmm($v) {
    return amendo_klokkeslett_gyldig($v) ? substr(trim($v), 0, 5) : '';
}

/** Alle sju dagene i fast rekkefølge, rensede. Åpen bare med gyldig fra og til. */
function amendo_leveringstider_rens(array $raa) {
    $ut = [];
    foreach (AMENDO_UKEDAGER as $dag) {
        $t = is_array($raa[$dag] ?? null) ? $raa[$dag] : [];
        $fra = amendo_klokkeslett_hhmm($t['fra'] ?? null);
        $til = amendo_klokkeslett_hhmm($t['til'] ?? null);
        $apen = in_array($t['åpen'] ?? '0', ['1', 1, true], true) && $fra !== '' && $til !== '';
        $ut[$dag] = ['åpen' => $apen ? '1' : '0', 'fra' => $fra, 'til' => $til];
    }
    return $ut;
}

/** Til /leveringsregler: null (ikke satt = som i dag) eller de sju dagene. */
function amendo_leveringstider() {
    $v = get_option('amendo_levering_leveringstider', '');
    return is_array($v) ? amendo_leveringstider_rens($v) : null;
}

/** Skal leveringstidene lagres fra dette skjemaet? Markør + lagringsdel. */
function amendo_leveringstider_sendt(array $post) {
    return isset($post['levering_leveringstider_finnes']) && amendo_lagring_skal_lagre($post, 'leveringstider');
}

/** «Levering:dag» for åpne dager uten gyldig klokkeslett, når egne tider er på. */
function amendo_leveringstider_uten_tid(array $post) {
    if (!amendo_leveringstider_sendt($post) || empty($post['levering_leveringstider_aktiv'])) return [];
    $ut = [];
    foreach (AMENDO_UKEDAGER as $dag) {
        $t = $post['levering_leveringstider'][$dag] ?? null;
        if (!is_array($t) || !isset($t['åpen'])) continue;
        if (amendo_klokkeslett_gyldig($t['fra'] ?? null) && amendo_klokkeslett_gyldig($t['til'] ?? null)) continue;
        $ut[] = 'Levering:' . $dag;
    }
    return $ut;
}

/** Fra $_POST (wp_unslash-et). Avkrysset dag = åpen, som avdelingene. */
function amendo_leveringstider_lagre(array $post) {
    if (!amendo_leveringstider_sendt($post)) return;
    if (empty($post['levering_leveringstider_aktiv'])) {
        update_option('amendo_levering_leveringstider', '');
        return;
    }
    $raa = is_array($post['levering_leveringstider'] ?? null) ? $post['levering_leveringstider'] : [];
    $dager = [];
    foreach (AMENDO_UKEDAGER as $dag) {
        $t = is_array($raa[$dag] ?? null) ? $raa[$dag] : [];
        $dager[$dag] = ['åpen' => isset($t['åpen']) ? '1' : '0', 'fra' => $t['fra'] ?? '', 'til' => $t['til'] ?? ''];
    }
    update_option('amendo_levering_leveringstider', amendo_leveringstider_rens($dager));
}

/**
 * Editoren for åpningstider: Dag / Åpen / Fra / Til. Den samme i Avdelinger
 * (`avdelinger[i][åpningstider]`) og Levering (`levering_leveringstider`).
 */
function amendo_apningstider_editor($prefiks, $tider, $standard = ['åpen' => '1', 'fra' => '09:00', 'til' => '17:00']) {
    $p = esc_attr($prefiks);
    ?>
    <div class="åpningstider-grid">
        <div class="åpningstider-header"><span>Dag</span><span>Åpen</span><span>Fra</span><span>Til</span></div>
        <?php foreach (AMENDO_UKEDAGER as $dag):
            $t = (is_array($tider) ? ($tider[$dag] ?? null) : null) ?: $standard;
        ?>
        <div class="åpningstider-rad">
            <span class="dag-navn"><?php echo ucfirst($dag); ?></span>
            <label class="toggle">
                <input type="checkbox" name="<?php echo $p; ?>[<?php echo $dag; ?>][åpen]" <?php checked($t['åpen'] ?? '0', '1'); ?>>
                <span class="toggle-slider"></span>
            </label>
            <input type="time" name="<?php echo $p; ?>[<?php echo $dag; ?>][fra]" value="<?php echo esc_attr($t['fra'] ?? ''); ?>">
            <input type="time" name="<?php echo $p; ?>[<?php echo $dag; ?>][til]" value="<?php echo esc_attr($t['til'] ?? ''); ?>">
        </div>
        <?php endforeach; ?>
    </div>
    <?php
}

/** I Levering-kortet. */
function amendo_leveringstider_felt() {
    $tider = amendo_leveringstider();
    ?>
    <div class="amendo-field" id="levering-leveringstider" data-amendo-del="leveringstider">
        <?php amendo_lagring_felt('leveringstider'); ?>
        <input type="hidden" name="levering_leveringstider_finnes" value="1">
        <label>Leveringstider</label>
        <label><input type="checkbox" name="levering_leveringstider_aktiv" value="1" class="amendo-leveringstider-aktiv" <?php checked($tider !== null); ?>> Egne leveringstider</label>
        <p class="field-help">Dagene og klokkeslettene nettsiden kan levere. Av = som i dag.</p>
        <div class="amendo-leveringstider-tider"<?php echo $tider === null ? ' hidden' : ''; ?>>
            <?php amendo_apningstider_editor('levering_leveringstider', $tider); ?>
        </div>
    </div>
    <?php
}

// ── Antallsregler ───────────────────────────────────────────────────────────

/** De lagrede reglene, rensede. */
function amendo_antall_regler() {
    $raa = json_decode((string) get_option('amendo_antall_regler', '[]'), true);
    $ut = [];
    foreach (is_array($raa) ? $raa : [] as $r) {
        $r = amendo_antall_regel_rens(is_array($r) ? $r : []);
        if ($r) $ut[] = $r;
    }
    return $ut;
}

/** Én regel, eller null når den mangler antall. */
function amendo_antall_regel_rens(array $r) {
    $fra = isset($r['fra_antall']) && is_numeric($r['fra_antall']) ? (int) $r['fra_antall'] : 0;
    if ($fra < 1) return null;
    $min = isset($r['min_virkedager']) && is_numeric($r['min_virkedager']) ? (int) $r['min_virkedager'] : 0;
    $kat = isset($r['kategori_id']) && is_numeric($r['kategori_id']) && (int) $r['kategori_id'] > 0 ? (int) $r['kategori_id'] : null;
    $unntatt = [];
    foreach ((array) ($r['unntatt_avdelinger'] ?? []) as $n) {
        $n = sanitize_text_field((string) $n);
        if ($n !== '' && !in_array($n, $unntatt, true)) $unntatt[] = $n;
    }
    return [
        'fra_antall'         => min(9999, $fra),
        'min_virkedager'     => max(0, min(60, $min)),
        'kategori_id'        => $kat,
        'unntatt_avdelinger' => $unntatt,
    ];
}

/** Fra $_POST (allerede wp_unslash-et). */
function amendo_antall_regler_lagre(array $post) {
    $regler = [];
    foreach (is_array($post['antall_regler'] ?? null) ? $post['antall_regler'] : [] as $r) {
        $r = is_array($r) ? amendo_antall_regel_rens($r) : null;
        if ($r && count($regler) < AMENDO_ANTALL_REGLER_MAKS) $regler[] = $r;
    }
    update_option('amendo_antall_regler', wp_json_encode($regler));
}

/** Navnet på kategorien, eller null (ingen kategori, eller slettet). */
function amendo_leveringsregler_kategorinavn($id) {
    if (!$id) return null;
    $t = get_term((int) $id, 'product_cat');
    return $t && !is_wp_error($t) ? wp_specialchars_decode($t->name, ENT_QUOTES) : null;
}

/** Til /leveringsregler: med kategorinavnet. */
function amendo_antall_regler_rest() {
    return array_map(function($r) {
        return $r + ['kategori_navn' => amendo_leveringsregler_kategorinavn($r['kategori_id'])];
    }, amendo_antall_regler());
}

// ── Helligdager ─────────────────────────────────────────────────────────────

function amendo_stengt_helligdager() {
    return get_option('amendo_stengt_helligdager', '1') === '1';
}

/** Påskedag (gregoriansk, «anonym» algoritme). Ikke easter_date(): krever calendar-utvidelsen. */
function amendo_paaskedag($aar) {
    $a = $aar % 19; $b = intdiv($aar, 100); $c = $aar % 100;
    $d = intdiv($b, 4); $e = $b % 4; $f = intdiv($b + 8, 25);
    $g = intdiv($b - $f + 1, 3); $h = (19 * $a + $b - $d - $g + 15) % 30;
    $i = intdiv($c, 4); $k = $c % 4; $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
    $m = intdiv($a + 11 * $h + 22 * $l, 451);
    $maaned = intdiv($h + $l - 7 * $m + 114, 31);
    $dag = (($h + $l - 7 * $m + 114) % 31) + 1;
    return new DateTimeImmutable(sprintf('%04d-%02d-%02d', $aar, $maaned, $dag));
}

/** Norske helligdager i ett år: ['Y-m-d' => navn], sortert. */
function amendo_helligdager_aar($aar) {
    $p = amendo_paaskedag($aar);
    $flytt = function($dager) use ($p) { return $p->modify(($dager >= 0 ? '+' : '') . $dager . ' days')->format('Y-m-d'); };
    $ut = [
        "$aar-01-01" => '1. nyttårsdag',
        $flytt(-3)   => 'Skjærtorsdag',
        $flytt(-2)   => 'Langfredag',
        $flytt(0)    => '1. påskedag',
        $flytt(1)    => '2. påskedag',
        "$aar-05-01" => '1. mai',
        "$aar-05-17" => '17. mai',
        $flytt(39)   => 'Kristi himmelfartsdag',
        $flytt(49)   => '1. pinsedag',
        $flytt(50)   => '2. pinsedag',
        "$aar-12-25" => '1. juledag',
        "$aar-12-26" => '2. juledag',
    ];
    ksort($ut);
    return $ut;
}

/**
 * Helligdagene fra i dag (butikkens tidssone) og 12 måneder fram:
 * ['Y-m-d' => navn]. $fra er til testene.
 */
function amendo_helligdager_neste($fra = null) {
    $start = $fra ? new DateTimeImmutable($fra, wp_timezone()) : new DateTimeImmutable('today', wp_timezone());
    $slutt = $start->modify('+12 months');
    $ut = [];
    for ($aar = (int) $start->format('Y'); $aar <= (int) $slutt->format('Y'); $aar++) {
        foreach (amendo_helligdager_aar($aar) as $dato => $navn) {
            if ($dato >= $start->format('Y-m-d') && $dato < $slutt->format('Y-m-d')) $ut[$dato] = $navn;
        }
    }
    return $ut;
}

/** Til /leveringsregler: datoene, eller tom liste når bryteren er av. */
function amendo_helligdager_rest() {
    return amendo_stengt_helligdager() ? array_keys(amendo_helligdager_neste()) : [];
}

// ── Admin ───────────────────────────────────────────────────────────────────

/** Én antallsregel. `$i` er et tall, eller «__i__» i malen admin.js kloner. */
function amendo_antall_regel_rad($i, array $r) {
    $p = 'antall_regler[' . $i . ']';
    $unntatt = (array) ($r['unntatt_avdelinger'] ?? []);
    $avdelinger = amendo_stengte_avdelingsnavn();
    // Avdelinger som er unntatt, men har fått nytt navn: vises, så de kan rettes.
    foreach ($unntatt as $n) if (!in_array($n, $avdelinger, true)) $avdelinger[] = $n;
    ?>
    <div class="antall-regel-rad">
        <div class="antall-regel-linje">
            <span>Fra</span>
            <input type="number" name="<?php echo esc_attr($p); ?>[fra_antall]" value="<?php echo esc_attr($r['fra_antall'] ?? ''); ?>" min="1" max="9999" placeholder="10" aria-label="Antall varer">
            <span>varer i kurven →</span>
            <span>minst</span>
            <input type="number" name="<?php echo esc_attr($p); ?>[min_virkedager]" value="<?php echo esc_attr($r['min_virkedager'] ?? ''); ?>" min="0" max="60" placeholder="2" aria-label="Virkedager">
            <span>virkedager</span>
        </div>
        <div class="amendo-grid-2">
            <div class="amendo-field">
                <label>Bare varer i kategorien</label>
                <?php amendo_kategori_velger($p . '[kategori_id]', $r['kategori_id'] ?? 0, '— Alle varer i kurven —'); ?>
            </div>
            <div class="amendo-field">
                <label>Gjelder ikke for</label>
                <?php if (!$avdelinger): ?>
                    <p class="field-help">Ingen avdelinger ennå.</p>
                <?php endif; ?>
                <?php foreach ($avdelinger as $n): ?>
                <label class="antall-regel-unntak">
                    <input type="checkbox" name="<?php echo esc_attr($p); ?>[unntatt_avdelinger][]" value="<?php echo esc_attr($n); ?>" <?php checked(in_array($n, $unntatt, true)); ?>>
                    <?php echo esc_html(in_array($n, amendo_stengte_avdelingsnavn(), true) ? $n : '(finnes ikke: ' . $n . ')'); ?>
                </label>
                <?php endforeach; ?>
            </div>
        </div>
        <button type="button" class="slett-antall-regel amendo-btn-danger">Slett regel</button>
    </div>
    <?php
}

/** Kortet under Levering & Henting. */
function amendo_antall_regler_kort() {
    ?>
    <div class="amendo-card" id="antall-regler" data-amendo-del="antallregler">
        <?php amendo_lagring_felt('antallregler'); ?>
        <input type="hidden" name="antall_regler_finnes" value="1">
        <h2>Antallsregler</h2>
        <p class="amendo-desc">Store bestillinger trenger mer tid. Eksempel: fra 20 varer i kurven må kunden bestille minst 3 virkedager før.</p>
        <p class="amendo-desc amendo-lengste-tid"><strong>Kunden får den lengste tiden av: avdelingens produksjonstid, kategoriens produksjonstid og antallsreglene.</strong></p>
        <div id="antall-regler-liste">
            <?php foreach (amendo_antall_regler() as $i => $r) amendo_antall_regel_rad($i, $r); ?>
        </div>
        <template id="antall-regel-mal"><?php amendo_antall_regel_rad('__i__', []); ?></template>
        <button type="button" class="amendo-btn-secondary" id="legg-til-antall-regel">+ Legg til regel</button>
    </div>
    <?php
}

/** Bryteren i Henting-kortet, med de neste helligdagene. */
function amendo_helligdager_felt() {
    $neste = array_slice(amendo_helligdager_neste(), 0, 4, true);
    $tekst = [];
    foreach ($neste as $dato => $navn) $tekst[] = wp_date('j.n.', strtotime($dato . ' 12:00')) . ' ' . $navn;
    ?>
    <div class="amendo-field">
        <label for="stengt_helligdager">Stengt på helligdager</label>
        <label class="toggle">
            <input type="checkbox" id="stengt_helligdager" name="stengt_helligdager" <?php checked(amendo_stengt_helligdager()); ?>>
            <span class="toggle-slider"></span>
        </label>
        <p class="field-help">Norske helligdager teller ikke som virkedager, og kunden kan ikke velge dem. Neste: <?php echo esc_html(implode(', ', $tekst)); ?>.</p>
    </div>
    <?php
}
