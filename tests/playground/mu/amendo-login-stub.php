<?php
// Kun for tests/playground (se CLAUDE.md). Lastes som mu-plugin i Playground,
// aldri i en ekte butikk.
//
// 1.4.55: stubb av mu-pluginen amendo-login, med kontrakten amendo-settings
// bruker (includes/klargjor.php, amendo_nettbutikk_platform_innlogging()):
// amendo_login_token_bruker() = bruker-ID-en platform-tokenet logget inn i
// DENNE forespørselen, ellers 0. Bare når amendo_test_login_stub = '1'.
//
//   X-Amendo-Test-Login: <token>   logger inn brukeren tokenet hører til
//                                  (amendo_test_login_tokens { token: login })
//   X-Amendo-Test-Bruker: <login>  logger inn UTEN token (som kapselen fra wp-admin)
//   amendo_test_login_forskyv = N  funksjonen svarer med ID + N (feil bruker)
if (!defined('ABSPATH')) exit;

add_filter('determine_current_user', function($id) {
    $token = (string) ($_SERVER['HTTP_X_AMENDO_TEST_LOGIN'] ?? '');
    $login = (string) ($_SERVER['HTTP_X_AMENDO_TEST_BRUKER'] ?? '');
    if ($token !== '' && get_option('amendo_test_login_stub') === '1') {
        $tokens = (array) get_option('amendo_test_login_tokens', []);
        $u = isset($tokens[$token]) ? get_user_by('login', (string) $tokens[$token]) : false;
        if ($u) { $GLOBALS['amendo_test_login_bruker'] = (int) $u->ID; return (int) $u->ID; }
    }
    if ($login !== '') {
        $u = get_user_by('login', $login);
        if ($u) return (int) $u->ID;
    }
    return $id;
}, 30);

if (get_option('amendo_test_login_stub') === '1' && !function_exists('amendo_login_token_bruker')) {
    function amendo_login_token_bruker() {
        $id = (int) ($GLOBALS['amendo_test_login_bruker'] ?? 0);
        return $id > 0 ? $id + (int) get_option('amendo_test_login_forskyv', 0) : 0;
    }
}
