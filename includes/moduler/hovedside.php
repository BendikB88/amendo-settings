<?php
/**
 * Modulen «Amendo som hovedside» (1.4.53). Lastes bare når modulen er på —
 * se includes/moduler.php.
 *
 * Bare en ny PRESENTASJON av den samme siden. Ingen innstilling flyttes,
 * ingen lagret verdi endres og REST er urørt:
 *
 *  - Sidemenyen med grupper. Fanene (`.amendo-tab`) og panelene er de samme
 *    som før, i det samme skjemaet; assets/hovedside.js flytter knappene inn
 *    i gruppene i AMENDO_HOVEDSIDE_GRUPPER. En gruppe uten faner (modulen er
 *    av) vises ikke, og en fane som ikke står i noen gruppe havner i «Annet»
 *    — en ny fane forsvinner aldri. Lagre-knappene i kortene og varselet om
 *    ulagrede endringer virker som før, fordi ingenting i panelene endres.
 *  - Søket leser fanenavn, kortoverskrifter og feltetiketter fra siden selv
 *    (ingen liste å holde ved like).
 *  - Fanen ⚙️ System → «Versjon og logg».
 *  - Innstillingene til den enkle WordPress-menyen i fanen Moduler
 *    (includes/moduler/hovedside-meny.php), bare for administratorer.
 *
 * Fane-lenkene (?tab= og hel #hash) og lagring tilbake til samme fane er
 * kjerne (admin.js, amendo_admin_fane_param()) og virker også med modulen av.
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/hovedside-meny.php';
require_once __DIR__ . '/hovedside-oversikt.php'; // 1.4.54

/**
 * Gruppene i sidemenyen, i rekkefølge: nøkkel => [navn, fanene i rekkefølge].
 * «Nettbutikk» har ingen faner ennå (plass til frontend-status), og vises
 * derfor ikke. Oversikt (1.4.54) står øverst og er fanen siden åpner med.
 */
const AMENDO_HOVEDSIDE_GRUPPER = [
    'oversikt'   => ['Oversikt', ['oversikt']],
    'butikk'     => ['Butikk', ['butikk', 'kontakt', 'sosiale', 'om-oss']],
    'utseende'   => ['Utseende', ['design', 'forside', 'meny', 'sesong', 'produktvisning']],
    'bestilling' => ['Bestilling og levering', ['avdelinger', 'levering', 'wolt']],
    'bedrift'    => ['Bedrift', ['b2b', 'bedriftspakker', 'helsebygget']],
    'nettbutikk' => ['Nettbutikk', []],
    'system'     => ['System', ['moduler', 'system']],
];

add_filter('amendo_admin_wrap_klasser', function($klasser) {
    $klasser[] = 'amendo-hovedside';
    return $klasser;
});

add_action('admin_enqueue_scripts', function($hook) {
    if ($hook !== 'toplevel_page_amendo-settings') return;
    wp_enqueue_style('amendo-hovedside', AMENDO_SETTINGS_URL . 'assets/hovedside.css', ['amendo-settings'], AMENDO_SETTINGS_VERSION);
    wp_enqueue_script('amendo-hovedside', AMENDO_SETTINGS_URL . 'assets/hovedside.js', ['jquery', 'amendo-settings'], AMENDO_SETTINGS_VERSION, true);
}, 20);

/** Grupper med navn og faner, filtrerbart (`amendo_hovedside_grupper`). */
function amendo_hovedside_grupper() {
    $ut = [];
    foreach ((array) apply_filters('amendo_hovedside_grupper', AMENDO_HOVEDSIDE_GRUPPER) as $nokkel => $g) {
        if (!is_array($g) || !isset($g[0], $g[1]) || !is_array($g[1])) continue;
        $ut[] = ['nokkel' => (string) $nokkel, 'navn' => (string) $g[0], 'faner' => array_values(array_map('strval', $g[1]))];
    }
    return $ut;
}

// Sidemenyen: tom ramme her, fylles av assets/hovedside.js med fanene som finnes.
add_action('amendo_admin_for_faner', function() {
    ?>
    <nav class="amendo-sidemeny" aria-label="Amendo">
        <div class="amendo-sok">
            <input type="search" id="amendo-sok" class="amendo-sok-felt" placeholder="Søk i innstillingene …" autocomplete="off" aria-label="Søk i innstillingene">
            <div class="amendo-sok-treff" role="listbox" hidden></div>
        </div>
        <label class="amendo-sidemeny-velg-etikett" for="amendo-sidemeny-velg">Gå til</label>
        <select id="amendo-sidemeny-velg" class="amendo-sidemeny-velg"></select>
        <div class="amendo-sidemeny-grupper"></div>
    </nav>
    <script type="application/json" id="amendo-hovedside-grupper"><?php echo wp_json_encode(amendo_hovedside_grupper(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?></script>
    <?php
});

// ── ⚙️ System: versjon og logg ───────────────────────────────────────────────

add_action('amendo_admin_faner', function() {
    echo '<button type="button" class="amendo-tab" data-tab="system">🧰 Versjon og logg</button>';
}, 99);

add_action('amendo_admin_paneler', function() {
    global $wp_version;
    $aktive = amendo_moduler_alle();
    $paa = array_map(function($n) use ($aktive) { return $aktive[$n]['navn'] ?? $n; }, amendo_moduler_aktive());
    $rader = [
        'Amendo Innstillinger' => AMENDO_SETTINGS_VERSION,
        'WordPress'            => (string) $wp_version,
        'WooCommerce'          => defined('WC_VERSION') ? WC_VERSION : 'ikke aktiv',
        'PHP'                  => PHP_VERSION,
        'Moduler som er på'    => $paa ? implode(', ', $paa) : 'ingen',
        'Frontend-URL'         => (string) get_option('amendo_frontend_url', '') ?: 'ikke satt',
    ];
    ?>
    <div class="amendo-panel" id="tab-system">
        <div class="amendo-card">
            <h2>Versjon</h2>
            <table class="amendo-system-tabell">
                <?php foreach ($rader as $navn => $verdi): ?>
                <tr><th><?php echo esc_html($navn); ?></th><td><?php echo esc_html($verdi); ?></td></tr>
                <?php endforeach; ?>
            </table>
        </div>
        <div class="amendo-card">
            <h2>Logg</h2>
            <?php if (!current_user_can('manage_options')): ?>
                <p class="amendo-desc">Loggen vises bare for administratorer.</p>
            <?php else:
                $logg = amendo_hovedside_logg(); ?>
                <p class="amendo-desc">De siste linjene fra Amendo-loggene i WooCommerce (kildene som begynner med «amendo»). Hele loggen står under WooCommerce → Status → Logger.</p>
                <?php if ($logg === null): ?>
                    <p class="amendo-desc">Ingen Amendo-logg som fil (loggen ligger kanskje i databasen — se WooCommerce → Status → Logger).</p>
                <?php else: ?>
                    <p class="field-help"><?php echo esc_html($logg['fil']); ?></p>
                    <pre class="amendo-logg"><?php echo esc_html(implode("\n", $logg['linjer'])); ?></pre>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
    <?php
});

/**
 * De siste linjene (maks 50) fra den nyeste Amendo-loggfila i WC_LOG_DIR
 * (`amendo*.log` — både den gamle og den nye filloggeren i WooCommerce
 * navngir filene etter kilden). Leser bare de siste 64 KB. null uten fil.
 */
function amendo_hovedside_logg($maks = 50) {
    if (!defined('WC_LOG_DIR') || !is_dir(WC_LOG_DIR)) return null;
    $filer = glob(trailingslashit(WC_LOG_DIR) . 'amendo*.log') ?: [];
    if (!$filer) return null;
    usort($filer, function($a, $b) { return filemtime($b) <=> filemtime($a); });
    $fil = $filer[0];
    $str = @filesize($fil);
    $h = @fopen($fil, 'rb');
    if (!$h) return null;
    if ($str > 65536) fseek($h, -65536, SEEK_END);
    $tekst = (string) stream_get_contents($h);
    fclose($h);
    $linjer = preg_split('/\r?\n/', rtrim($tekst));
    if ($str > 65536) array_shift($linjer); // første linje kan være kuttet
    return ['fil' => basename($fil), 'linjer' => array_slice($linjer, -$maks)];
}
