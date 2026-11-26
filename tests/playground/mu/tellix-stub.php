<?php
// Kun for tests/playground (se CLAUDE.md). Stubb av \Amendo\Customers i
// amendo-core 3.0.1, med samme form på svarene som den ekte koden på
// garcon.no (20.10.2026). Finnes BARE når optionen amendo_test_tellix = '1',
// så de andre suitene ser en butikk uten amendo-core.
//
//   get_tellix_discounts()        [customerGroupId => stdClass {discountPercent, categories}], bare aktive
//   search_customers($e, $t)      [id, groupId, uuid, name, email, phone] eller null
//   get_tellix_customer_groups()  gruppene med navn (den ekte logger hele svaret
//                                 til error_log — derfor telles kallene her)
namespace Amendo;

if (!defined('ABSPATH')) exit;

// Grensen amendo-core henter kundelista med (wp-config på garcon.no).
if (get_option('amendo_test_sync_size') && !defined('AMENDO_CUSTOMER_SYNC_SIZE')) {
    define('AMENDO_CUSTOMER_SYNC_SIZE', (int) get_option('amendo_test_sync_size'));
}

if (get_option('amendo_test_tellix') === '1' && !class_exists(__NAMESPACE__ . '\\Customers')) {
    class Customers {
        /** Testdata: [{id, name, discountPercent, categories, active?}] */
        private static function grupper() {
            return json_decode((string) get_option('amendo_test_tellix_grupper', '[]'), true) ?: [];
        }

        public static function get_tellix_discounts() {
            // 1.4.45: Tellix nede midt i et rabattoppslag.
            if (get_option('amendo_test_tellix_rabattkast') === '1') throw new \RuntimeException('Tellix nede');
            // 1.4.50: som amendo-core når HTTP-kallet feiler — ingen grupper.
            if (!tellix_http('discounts')) return [];
            $ut = [];
            foreach (self::grupper() as $g) {
                if (isset($g['active']) && !$g['active']) continue;
                $o = new \stdClass();
                $o->discountPercent = $g['discountPercent'] ?? 0;
                $o->categories = $g['categories'] ?? [];
                $ut[(int) $g['id']] = $o;
            }
            return $ut;
        }

        public static function get_tellix_customer_groups() {
            update_option('amendo_test_tellix_navnkall', (int) get_option('amendo_test_tellix_navnkall', 0) + 1, false);
            error_log('Tellix-svar (stubb): ' . wp_json_encode(self::grupper()));
            return array_map(function($g) { return (object) ['id' => $g['id'], 'name' => $g['name'] ?? '']; }, self::grupper());
        }

        public static function search_customers($email, $phone) {
            update_option('amendo_test_tellix_kall', (int) get_option('amendo_test_tellix_kall', 0) + 1, false);
            $sist = get_option('amendo_test_tellix_args', []);
            $sist[] = [$email, $phone];
            update_option('amendo_test_tellix_args', $sist, false);
            $sov = (float) get_option('amendo_test_tellix_sov', 0);
            if ($sov > 0) usleep((int) ($sov * 1000000));
            if (get_option('amendo_test_tellix_kast') === '1') throw new \RuntimeException('Tellix nede');
            foreach (json_decode((string) get_option('amendo_test_tellix_kunder', '[]'), true) ?: [] as $k) {
                // Som amendo-core: e-post likt (store/små bokstaver teller), telefon renset.
                $e = !empty($email) && ($k['email'] ?? '') === $email;
                $t = !empty($phone) && ($k['phone'] ?? '') === '+47' . substr(preg_replace('/\D/', '', (string) $phone), -8);
                if ($e || $t) {
                    return ['id' => $k['id'], 'groupId' => $k['groupId'], 'uuid' => $k['uuid'], 'name' => $k['name'] ?? '', 'email' => $k['email'] ?? '', 'phone' => $k['phone'] ?? ''];
                }
            }
            return null;
        }
    }
}

/**
 * 1.4.50: Tellix over HTTP, slik amendo-core snakker med den (wp_remote_get/
 * wp_remote_post med WordPress sin `timeout`). Bare når
 * amendo_test_tellix_http = '1'; ellers svarer stubben som før, uten HTTP.
 * Kallet går til https://tellix.test/<sti> og besvares under:
 *   amendo_test_tellix_http_sov  = sekunder Tellix bruker per kall. Er det mer
 *                                  enn `timeout`, sover vi `timeout` og svarer
 *                                  med cURL-feil 28, som WordPress gjør.
 *   amendo_test_tellix_http_nede = '1': tilkoblingen feiler med en gang.
 * Hvert kall logges i amendo_test_tellix_http_logg (sti, timeout, sov).
 * true = Tellix svarte.
 */
function tellix_http($sti) {
    if (get_option('amendo_test_tellix_http') !== '1') return true;
    $r = wp_remote_get('https://tellix.test/' . $sti);
    return !is_wp_error($r) && (int) wp_remote_retrieve_response_code($r) === 200;
}

add_filter('pre_http_request', function($pre, $args, $url) {
    if ($pre !== false || parse_url($url, PHP_URL_HOST) !== 'tellix.test') return $pre;
    $timeout = (float) ($args['timeout'] ?? 5);
    $sov = (float) get_option('amendo_test_tellix_http_sov', 0);
    $nede = get_option('amendo_test_tellix_http_nede') === '1';
    $logg = get_option('amendo_test_tellix_http_logg', []);
    $logg[] = ['sti' => (string) parse_url($url, PHP_URL_PATH), 'timeout' => $timeout, 'sov' => $nede ? 0 : min($sov, $timeout)];
    update_option('amendo_test_tellix_http_logg', $logg, false);
    if ($nede) return new \WP_Error('http_request_failed', 'cURL error 7: Failed to connect to tellix.test');
    if ($sov > $timeout) {
        usleep((int) ($timeout * 1000000));
        return new \WP_Error('http_request_failed', 'cURL error 28: Operation timed out after ' . (int) ($timeout * 1000) . ' milliseconds');
    }
    if ($sov > 0) usleep((int) ($sov * 1000000));
    return ['headers' => [], 'body' => '{}', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
}, 10, 3);

// Sidestørrelsen for vår egen kopi av kundelista (b2b-tellix.php), så testene
// kan sjekke at alle sider hentes.
add_filter('amendo_tellix_side', function($n) {
    $s = (int) get_option('amendo_test_tellix_side', 0);
    return $s > 0 ? $s : $n;
});

/**
 * Stubb av \Amendo\TellixAPI::call_API for v2/customer/list (offset/limit), med
 * Tellix sin rå form (customerId, customerUuid, customerGroupId, name, email,
 * phoneNumber, isActive, isDeleted). Testkundene er de samme som
 * search_customers bruker. amendo_test_tellix_api_feil = siden (1, 2 …) som
 * svarer feil.
 */
if (get_option('amendo_test_tellix') === '1' && !class_exists(__NAMESPACE__ . '\TellixAPI')) {
    class TellixAPI {
        public static function call_API($endpoint, $data, $method, $dept = 1, $creds = null) {
            if ($endpoint !== 'v2/customer/list') return null;
            // 1.4.50: som amendo-core — json_decode av en tom kropp = null.
            if (!tellix_http($endpoint)) return null;
            $kall = (int) get_option('amendo_test_tellix_api_kall', 0) + 1;
            update_option('amendo_test_tellix_api_kall', $kall, false);
            $offsets = get_option('amendo_test_tellix_api_offsets', []);
            $offsets[] = (int) $data['offset'];
            update_option('amendo_test_tellix_api_offsets', $offsets, false);
            $side = intdiv((int) $data['offset'], max(1, (int) $data['limit'])) + 1;
            if ((int) get_option('amendo_test_tellix_api_feil', 0) === $side) return (object) ['code' => 500];
            $alle = array_map(function($k) {
                // 1.4.19: `raa` = et kundeobjekt nøyaktig som Tellix svarer;
                // `form` 'core' = gruppen som `groupId` (amendo-core sin liste),
                // 'uten' = ingen gruppefelt i det hele tatt.
                if (isset($k['raa'])) return json_decode(wp_json_encode($k['raa']));
                $form = $k['form'] ?? 'raa';
                $o = (object) [
                    'customerId'      => $k['id'],
                    'customerUuid'    => $k['uuid'] ?? '',
                    'customerGroupId' => $k['groupId'] ?? null,
                    'name'            => $k['name'] ?? '',
                    'email'           => $k['email'] ?? null,
                    'phoneNumber'     => $k['phone'] ?? '',
                    'isActive'        => $k['aktiv'] ?? true,
                    'isDeleted'       => $k['slettet'] ?? false,
                ];
                // 1.4.22: org.nummeret, som sync-pluginen sender det.
                if (isset($k['orgnr'])) $o->orgNumber = $k['orgnr'];
                if ($form !== 'raa') unset($o->customerGroupId);
                if ($form === 'core') $o->groupId = $k['groupId'] ?? null;
                return $o;
            }, json_decode((string) get_option('amendo_test_tellix_kunder', '[]'), true) ?: []);
            return (object) ['code' => 200, 'total_count' => count($alle), 'customers' => array_slice($alle, (int) $data['offset'], (int) $data['limit'])];
        }
    }
}
