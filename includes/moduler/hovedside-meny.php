<?php
/**
 * Del av modulen «Amendo som hovedside» (1.4.53), lastes av hovedside.php.
 *
 * 1. INNLOGGING: brukere med en av butikkrollene (standard: Butikkansvarlig,
 *    `shop_manager`) havner i Amendo etter innlogging, ikke i WordPress sitt
 *    kontrollpanel — men bare når de ikke har bedt om en annen side
 *    (`redirect_to`). Inntil Oversikt finnes (1.4.54) er det første fane.
 *
 * 2. ENKEL MENY (egen bryter, av som standard): for de samme rollene står
 *    Amendo øverst, så Produkter, Ordre og Kunder, så Sider, Media og Profil.
 *    Alt annet i venstremenyen (Astra, Snippets, ACF, LiteSpeed, AppMySite,
 *    YayCommerce, Product Feed …) skjules — en TILLATT-LISTE, ikke en
 *    svarteliste, så menyer fra utvidelser vi ikke kjenner også skjules.
 *    Toppfeltet får samme behandling. Filtrene `amendo_enkel_meny_tillatt`
 *    og `amendo_enkel_toppfelt_tillatt` utvider listene.
 *
 *    ⚠ Å skjule en meny fjerner IKKE tilgangen. Sidene virker fortsatt med
 *    adressen; rollene har de samme rettighetene som før. Det er presentasjon,
 *    ikke en sperre. $submenu røres ikke (WordPress bruker den til å sjekke
 *    tilgang til admin.php?page=…).
 *
 * Gjelder aldri administratorer (`manage_options`) eller «Amendo-teknikere»
 * (brukerne som er krysset av i kortet). Innstillingene står i fanen
 * Moduler, og bare administratorer kan endre dem (en butikkansvarlig skal ikke
 * kunne slå av sin egen enkle meny).
 *
 * Lagret i `amendo_hovedside` (JSON): { enkel_meny: bool, roller: [..],
 * teknikere: [bruker-ID-er] }. Uten lagret verdi: av, ['shop_manager'], [].
 */

if (!defined('ABSPATH')) exit;

/** Innstillingene, med standardverdier. */
function amendo_hovedside_innst() {
    $lagret = json_decode((string) get_option('amendo_hovedside', ''), true);
    $lagret = is_array($lagret) ? $lagret : [];
    return [
        'enkel_meny' => !empty($lagret['enkel_meny']),
        'roller'     => isset($lagret['roller']) && is_array($lagret['roller']) ? array_values(array_filter($lagret['roller'], 'is_string')) : ['shop_manager'],
        'teknikere'  => isset($lagret['teknikere']) && is_array($lagret['teknikere']) ? array_values(array_unique(array_filter(array_map('intval', $lagret['teknikere'])))) : [],
    ];
}

/**
 * Er brukeren en butikkbruker: har en av rollene, er ikke administrator og
 * ikke tekniker? (Uavhengig av bryteren for den enkle menyen.)
 */
function amendo_hovedside_er_butikkbruker($bruker = null) {
    $bruker = $bruker instanceof WP_User ? $bruker : wp_get_current_user();
    if (!$bruker instanceof WP_User || !$bruker->exists()) return false;
    if (user_can($bruker, 'manage_options')) return false;
    $innst = amendo_hovedside_innst();
    if (in_array((int) $bruker->ID, $innst['teknikere'], true)) return false;
    return (bool) array_intersect((array) $bruker->roles, $innst['roller']);
}

/** Skal brukeren ha den enkle menyen og toppfeltet? */
function amendo_hovedside_enkel_for($bruker = null) {
    return amendo_hovedside_innst()['enkel_meny'] && amendo_hovedside_er_butikkbruker($bruker);
}

/** Ordrelista: HPOS (admin.php?page=wc-orders) eller innlegg. */
function amendo_hovedside_ordre_url() {
    $hpos = class_exists('Automattic\WooCommerce\Utilities\OrderUtil')
        && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
    return $hpos ? 'admin.php?page=wc-orders' : 'edit.php?post_type=shop_order';
}

/**
 * Er dette ordrelista eller en ordre? Fra forespørselen (HPOS: admin.php?page=wc-orders,
 * innlegg: shop_order), så det virker allerede i admin_menu.
 */
function amendo_hovedside_er_ordreside() {
    global $pagenow, $typenow;
    $side = isset($_GET['page']) && is_string($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
    return ($pagenow === 'admin.php' && $side === 'wc-orders') || $typenow === 'shop_order';
}

// ── 1. Innlogging ───────────────────────────────────────────────────────────

add_filter('login_redirect', function($til, $bedt, $bruker) {
    if (!$bruker instanceof WP_User || !amendo_hovedside_er_butikkbruker($bruker)) return $til;
    // Bare når ingen side er bedt om (wp-login.php bruker admin_url() da).
    $bedt = (string) $bedt;
    $standard = [untrailingslashit(admin_url()), untrailingslashit(admin_url('index.php'))];
    if ($bedt !== '' && !in_array(untrailingslashit($bedt), $standard, true)) return $til;
    return admin_url('admin.php?page=amendo-settings');
}, 100, 3);

// ── 2. Enkel meny ───────────────────────────────────────────────────────────

add_action('admin_menu', function() {
    global $menu;
    if (!is_array($menu) || !amendo_hovedside_enkel_for()) return;

    $ordre = amendo_hovedside_ordre_url();
    // Våre egne punkter: [tittel, rettighet, lenke, sidetittel, klasser, id, ikon].
    $egne = [
        // «current» direkte på punktet: ordrelista er en side under WooCommerce
        // (admin.php?page=…), og der setter WordPress forelderen på nytt etter
        // parent_file-filteret, så filteret alene markerte den ikke.
        $ordre                     => ['Ordre', 'edit_shop_orders', $ordre, 'Ordre', 'menu-top' . (amendo_hovedside_er_ordreside() ? ' current' : ''), 'menu-amendo-ordre', 'dashicons-cart'],
        'users.php?role=customer'  => ['Kunder', 'list_users', 'users.php?role=customer', 'Kunder', 'menu-top', 'menu-amendo-kunder', 'dashicons-groups'],
        'profile.php'              => ['Profil', 'read', 'profile.php', 'Profil', 'menu-top', 'menu-amendo-profil', 'dashicons-admin-users'],
    ];
    $rekkefolge = ['amendo-settings', 'edit.php?post_type=product', $ordre, 'users.php?role=customer', 'separator-amendo',
                   'edit.php?post_type=page', 'upload.php', 'profile.php'];
    $ekstra = array_values(array_filter((array) apply_filters('amendo_enkel_meny_tillatt', []), 'is_string'));

    $finnes = [];
    foreach ($menu as $punkt) if (isset($punkt[2])) $finnes[$punkt[2]] = $punkt;

    $ny = [];
    $ny_slugs = [];
    $pos = 1;
    foreach (array_merge($rekkefolge, $ekstra) as $slug) {
        if ($slug === 'separator-amendo') { $ny[$pos++] = ['', 'read', 'separator-amendo', '', 'wp-menu-separator']; continue; }
        $punkt = $finnes[$slug] ?? ($egne[$slug] ?? null);
        if (!$punkt || isset($ny_slugs[$slug])) continue;
        if (!current_user_can($punkt[1])) continue;
        $ny[$pos++] = $punkt;
        $ny_slugs[$slug] = true;
    }
    $menu = $ny;
}, PHP_INT_MAX);

// Riktig punkt markert på ordre- og kundesidene (de hører egentlig til
// WooCommerce- og Brukere-menyene, som er skjult).
// Ordresiden kjennes på forespørselen (page=wc-orders eller shop_order), ikke
// på skjerm-ID-en, og filteret kjører sist: på ordresiden ble Ordre ikke
// markert i 1.4.53 før dette (WooCommerce setter sin egen forelder der).
add_filter('parent_file', function($fil) {
    if (!amendo_hovedside_enkel_for() || !function_exists('get_current_screen')) return $fil;
    if (amendo_hovedside_er_ordreside()) return amendo_hovedside_ordre_url();
    $skjerm = get_current_screen();
    $id = $skjerm ? (string) $skjerm->id : '';
    if (in_array($id, ['users', 'user-edit'], true)) return 'users.php?role=customer';
    if ($id === 'profile') return 'profile.php';
    return $fil;
}, PHP_INT_MAX);

add_action('admin_bar_menu', function($bar) {
    if (!$bar instanceof WP_Admin_Bar || !amendo_hovedside_enkel_for()) return;
    $bar->add_node(['id' => 'amendo', 'title' => 'Amendo', 'href' => admin_url('admin.php?page=amendo-settings')]);
    $tillatt = array_merge(
        ['top-secondary', 'my-account', 'user-actions', 'user-info', 'edit-profile', 'logout', 'site-name', 'view-site', 'menu-toggle', 'amendo'],
        array_values(array_filter((array) apply_filters('amendo_enkel_toppfelt_tillatt', []), 'is_string'))
    );
    foreach ((array) $bar->get_nodes() as $node) {
        if (!in_array($node->id, $tillatt, true)) $bar->remove_node($node->id);
    }
}, PHP_INT_MAX);

// ── Innstillingene (fanen Moduler) ──────────────────────────────────────────

/** Rollene man kan velge: alle unntatt administrator og kunde/abonnent. */
function amendo_hovedside_valgbare_roller() {
    $ut = [];
    foreach (wp_roles()->roles as $nokkel => $r) {
        if (in_array($nokkel, ['administrator', 'customer', 'subscriber'], true)) continue;
        $ut[$nokkel] = translate_user_role($r['name']);
    }
    return $ut;
}

/** Brukerne som kan bli teknikere: de med en valgbar rolle (maks 200). */
function amendo_hovedside_valgbare_brukere() {
    return get_users(['role__in' => array_keys(amendo_hovedside_valgbare_roller()), 'number' => 200, 'orderby' => 'display_name', 'fields' => ['ID', 'display_name', 'user_email']]);
}

add_action('amendo_moduler_etter_kort', function() {
    $innst = amendo_hovedside_innst();
    $admin = current_user_can('manage_options');
    ?>
    <div class="amendo-card" id="amendo-hovedside-kort">
        <h2>🧭 Amendo som hovedside</h2>
        <p class="amendo-desc">Butikkrollene havner her etter innlogging. Med den enkle menyen ser de bare Amendo, Produkter, Ordre, Kunder, Sider, Media og Profil i WordPress — de har fortsatt de samme rettighetene. Administratorer og teknikerne under ser alltid alt.</p>
        <?php if (!$admin): ?>
            <p class="amendo-desc">Bare en administrator kan endre dette. Nå: enkel meny <?php echo $innst['enkel_meny'] ? 'på' : 'av'; ?>.</p>
        <?php else: ?>
        <input type="hidden" name="hovedside[finnes]" value="1">
        <div class="amendo-field">
            <label for="hovedside_enkel_meny">Enkel WordPress-meny for butikkrollene</label>
            <label class="toggle">
                <input type="checkbox" id="hovedside_enkel_meny" name="hovedside[enkel_meny]" value="1" <?php checked($innst['enkel_meny']); ?>>
                <span class="toggle-slider"></span>
            </label>
        </div>
        <div class="amendo-field">
            <label>Butikkroller</label>
            <?php foreach (amendo_hovedside_valgbare_roller() as $nokkel => $navn): ?>
                <label class="amendo-hovedside-valg"><input type="checkbox" name="hovedside[roller][]" value="<?php echo esc_attr($nokkel); ?>" <?php checked(in_array($nokkel, $innst['roller'], true)); ?>> <?php echo esc_html($navn); ?></label>
            <?php endforeach; ?>
            <p class="field-help">Administratorer er aldri med.</p>
        </div>
        <div class="amendo-field">
            <label>Amendo-teknikere (ser alltid hele menyen)</label>
            <?php $brukere = amendo_hovedside_valgbare_brukere();
            if (!$brukere): ?><p class="field-help">Ingen brukere med disse rollene.</p><?php endif;
            foreach ($brukere as $b): ?>
                <label class="amendo-hovedside-valg"><input type="checkbox" name="hovedside[teknikere][]" value="<?php echo (int) $b->ID; ?>" <?php checked(in_array((int) $b->ID, $innst['teknikere'], true)); ?>> <?php echo esc_html($b->display_name . ' (' . $b->user_email . ')'); ?></label>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>
    <?php
});

add_action('amendo_lagre_innstillinger', function($post) {
    $inn = $post['hovedside'] ?? null;
    if (!is_array($inn) || empty($inn['finnes']) || !current_user_can('manage_options')) return;
    $gyldige = array_keys(amendo_hovedside_valgbare_roller());
    $roller = is_array($inn['roller'] ?? null) ? array_values(array_intersect($gyldige, array_map('strval', $inn['roller']))) : [];
    $teknikere = is_array($inn['teknikere'] ?? null) ? array_values(array_unique(array_filter(array_map('intval', $inn['teknikere'])))) : [];
    update_option('amendo_hovedside', wp_json_encode([
        'enkel_meny' => !empty($inn['enkel_meny']),
        'roller'     => $roller,
        'teknikere'  => $teknikere,
    ]), false);
});
