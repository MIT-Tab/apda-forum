<?php
/**
 * Plugin Name: APDA Unified SSO (.apda.online)
 * Description: Issues and revokes an HMAC-SHA256-signed parent-domain apda_sso cookie on .apda.online so WordPress (apda.online) and Standings (results.apda.online) share a single login and single logout.
 *
 * Install to wp-content/mu-plugins/apda-sso.php.
 * Reads APDA_SSO_SECRET from /etc/default/apda-sso (0640 root:apda-sso).
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('ApdaUnifiedSso')) {
    class ApdaUnifiedSso {
        const COOKIE_NAME   = 'apda_sso';
        const COOKIE_DOMAIN = '.apda.online';
        const ENV_FILE      = '/etc/default/apda-sso';
        const REVOKE_URL    = 'http://127.0.0.1:9092/accounts/sso/revoke/';
        const DEFAULT_TTL   = 1209600; // 14 days

        private static $secret = null;

        public static function get_secret() {
            if (self::$secret !== null) {
                return self::$secret;
            }
            $val = getenv('APDA_SSO_SECRET');
            if (is_string($val) && strlen($val) >= 32) {
                self::$secret = trim($val);
                return self::$secret;
            }
            if (is_readable(self::ENV_FILE)) {
                $lines = @file(self::ENV_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
                if (is_array($lines)) {
                    foreach ($lines as $line) {
                        $line = trim($line);
                        if ($line === '' || $line[0] === '#') {
                            continue;
                        }
                        if (strpos($line, 'APDA_SSO_SECRET=') === 0) {
                            $v = trim(substr($line, 16), " \t\"'");
                            if (strlen($v) >= 32) {
                                self::$secret = $v;
                                return self::$secret;
                            }
                        }
                    }
                }
            }
            self::$secret = '';
            return '';
        }

        private static function b64u_encode($raw) {
            return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
        }

        private static function b64u_decode($str) {
            $pad = strlen($str) % 4;
            if ($pad > 0) {
                $str .= str_repeat('=', 4 - $pad);
            }
            return base64_decode(strtr($str, '-_', '+/'), true);
        }

        public static function current_sid($logged_in_cookie = '') {
            if ($logged_in_cookie === '') {
                if (defined('LOGGED_IN_COOKIE') && !empty($_COOKIE[LOGGED_IN_COOKIE])) {
                    $logged_in_cookie = (string) $_COOKIE[LOGGED_IN_COOKIE];
                } else {
                    foreach ($_COOKIE as $k => $v) {
                        if (strpos((string) $k, 'wordpress_logged_in_') === 0 && is_string($v) && $v !== '') {
                            $logged_in_cookie = $v;
                            break;
                        }
                    }
                }
            }
            if ($logged_in_cookie === '') {
                return '';
            }
            return substr(hash('sha256', $logged_in_cookie), 0, 24);
        }

        public static function build_token($user, $sid, $exp) {
            $secret = self::get_secret();
            if ($secret === '' || !($user instanceof WP_User) || $user->ID <= 0) {
                return '';
            }
            $now = time();
            $exp_ts = ($exp > $now) ? (int) $exp : ($now + self::DEFAULT_TTL);
            $payload = array(
                'v'     => 1,
                'uid'   => (int) $user->ID,
                'login' => (string) $user->user_login,
                'email' => (string) $user->user_email,
                'first' => (string) $user->first_name,
                'last'  => (string) $user->last_name,
                'roles' => array_values(array_map('strval', (array) $user->roles)),
                'sid'   => (string) $sid,
                'iat'   => $now,
                'exp'   => $exp_ts,
            );
            $json = wp_json_encode($payload, JSON_UNESCAPED_SLASHES);
            if (!is_string($json) || $json === '') {
                return '';
            }
            $body = self::b64u_encode($json);
            $sig  = self::b64u_encode(hash_hmac('sha256', $body, $secret, true));
            return $body . '.' . $sig;
        }

        public static function parse_token($cookie_val) {
            $secret = self::get_secret();
            if ($secret === '' || !is_string($cookie_val) || strpos($cookie_val, '.') === false) {
                return null;
            }
            $parts = explode('.', $cookie_val, 2);
            if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
                return null;
            }
            $expected = self::b64u_encode(hash_hmac('sha256', $parts[0], $secret, true));
            if (!hash_equals($expected, $parts[1])) {
                return null;
            }
            $raw = self::b64u_decode($parts[0]);
            if (!is_string($raw) || $raw === '') {
                return null;
            }
            $data = json_decode($raw, true);
            if (!is_array($data) || ($data['v'] ?? 0) !== 1 || empty($data['uid']) || empty($data['exp'])) {
                return null;
            }
            if ((int) $data['exp'] <= time()) {
                return null;
            }
            return $data;
        }

        public static function set_sso_cookie($user, $sid = '', $expire = 0, $expiration = 0) {
            if (headers_sent()) {
                return;
            }
            if ($sid === '') {
                $sid = self::current_sid();
            }
            if ($sid === '') {
                $sid = substr(hash('sha256', (string) $user->ID . '|' . wp_generate_password(24, false)), 0, 24);
            }
            $token = self::build_token($user, $sid, $expiration);
            if ($token === '') {
                return;
            }
            $cookie_exp = ($expire > time()) ? (int) $expire : 0; // 0 = session cookie if "remember me" unchecked
            setcookie(self::COOKIE_NAME, $token, array(
                'expires'  => $cookie_exp,
                'path'     => '/',
                'domain'   => self::COOKIE_DOMAIN,
                'secure'   => true,
                'httponly' => true,
                'samesite' => 'Lax',
            ));
            $_COOKIE[self::COOKIE_NAME] = $token;
        }

        public static function clear_sso_cookie() {
            if (!headers_sent()) {
                setcookie(self::COOKIE_NAME, '', array(
                    'expires'  => time() - 3600,
                    'path'     => '/',
                    'domain'   => self::COOKIE_DOMAIN,
                    'secure'   => true,
                    'httponly' => true,
                    'samesite' => 'Lax',
                ));
            }
            unset($_COOKIE[self::COOKIE_NAME]);
        }

        public static function notify_standings_revoke($sid) {
            $secret = self::get_secret();
            if ($secret === '' || $sid === '') {
                return;
            }
            $ts  = (string) time();
            $sig = hash_hmac('sha256', "revoke|{$ts}|{$sid}", $secret);
            $payload = array(
                'sid' => $sid,
                'ts'  => $ts,
                'sig' => $sig,
            );
            wp_remote_post(self::REVOKE_URL, array(
                'timeout'   => 0.25,
                'blocking'  => false,
                'sslverify' => false,
                'headers'   => array('Host' => 'results.apda.online'),
                'body'      => $payload,
            ));
            wp_remote_post('http://127.0.0.1:9093/forum/sso/revoke/', array(
                'timeout'   => 0.25,
                'blocking'  => false,
                'sslverify' => false,
                'headers'   => array('Host' => 'apda.online'),
                'body'      => $payload,
            ));
        }

        public static function sanitize_redirect($url) {
            $default = 'https://results.apda.online/';
            if (!is_string($url) || $url === '') {
                return $default;
            }
            $url = trim($url);
            $parts = wp_parse_url($url);
            if (!is_array($parts)) {
                return $default;
            }
            $scheme = isset($parts['scheme']) ? strtolower((string) $parts['scheme']) : '';
            $host   = isset($parts['host']) ? strtolower((string) $parts['host']) : '';
            if ($scheme !== 'https' || ($host !== 'results.apda.online' && $host !== 'apda.online')) {
                return $default;
            }
            if (!empty($parts['user']) || !empty($parts['pass'])) {
                return $default;
            }
            return $url;
        }

        public static function verify_logout_sig($ts, $redirect_to, $sig) {
            $secret = self::get_secret();
            if ($secret === '' || !is_string($sig) || $sig === '') {
                return false;
            }
            $ts_int = (int) $ts;
            if (abs(time() - $ts_int) > 180) {
                return false;
            }
            $expected = hash_hmac('sha256', "logout|{$ts_int}|{$redirect_to}", $secret);
            return hash_equals($expected, $sig);
        }
    }
}

// 1. Allow wp_safe_redirect() to return to results.apda.online.
add_filter('allowed_redirect_hosts', function ($hosts) {
    if (!in_array('results.apda.online', $hosts, true)) {
        $hosts[] = 'results.apda.online';
    }
    return $hosts;
});

// 2. Ensure LoginWP (peters-login-redirect, priority 999999999) does not hijack SSO redirects returning to results.apda.online.
add_filter('login_redirect', function ($redirect_to, $requested_redirect_to, $user) {
    if (is_string($requested_redirect_to) && $requested_redirect_to !== '') {
        $host = strtolower((string) wp_parse_url($requested_redirect_to, PHP_URL_HOST));
        if ($host === 'results.apda.online' || strpos($requested_redirect_to, 'apda_sso=login') !== false) {
            return $requested_redirect_to;
        }
    }
    return $redirect_to;
}, PHP_INT_MAX, 3);

// 3. Mint apda_sso immediately when WordPress sets the logged-in cookie.
add_action('set_logged_in_cookie', function ($logged_in_cookie, $expire, $expiration, $user_id) {
    $user = get_userdata((int) $user_id);
    if ($user) {
        $sid = ApdaUnifiedSso::current_sid((string) $logged_in_cookie);
        ApdaUnifiedSso::set_sso_cookie($user, $sid, (int) $expire, (int) $expiration);
    }
}, 10, 4);

// 4. Clear apda_sso & notify Standings immediately on WordPress logout.
add_action('clear_auth_cookie', function () {
    $sid = '';
    if (!empty($_COOKIE[ApdaUnifiedSso::COOKIE_NAME])) {
        $parsed = ApdaUnifiedSso::parse_token((string) $_COOKIE[ApdaUnifiedSso::COOKIE_NAME]);
        if (is_array($parsed) && !empty($parsed['sid'])) {
            $sid = (string) $parsed['sid'];
        }
    }
    if ($sid === '') {
        $sid = ApdaUnifiedSso::current_sid();
    }
    ApdaUnifiedSso::clear_sso_cookie();
    if ($sid !== '') {
        ApdaUnifiedSso::notify_standings_revoke($sid);
    }
}, 5);

// 5. Handle ?apda_sso=login and ?apda_sso=logout handoffs + lazily mint cookie for already-logged-in users.
add_action('init', function () {
    if ((defined('WP_CLI') && WP_CLI) || (defined('DOING_CRON') && DOING_CRON)) {
        return;
    }

    $sso_action = isset($_GET['apda_sso']) ? strtolower((string) $_GET['apda_sso']) : '';

    if ($sso_action === 'login') {
        $raw_target = isset($_GET['redirect_to']) ? wp_unslash((string) $_GET['redirect_to']) : '';
        $target = ApdaUnifiedSso::sanitize_redirect($raw_target);
        if (!headers_sent()) {
            header('Cache-Control: private, no-store, max-age=0');
        }
        if (is_user_logged_in()) {
            $user = wp_get_current_user();
            ApdaUnifiedSso::set_sso_cookie($user);
            wp_safe_redirect($target, 302);
            exit;
        }
        $return_url = add_query_arg(array(
            'apda_sso'    => 'login',
            'redirect_to' => $target,
        ), home_url('/'));
        wp_safe_redirect(wp_login_url($return_url), 302);
        exit;
    }

    if ($sso_action === 'logout') {
        $raw_target = isset($_GET['redirect_to']) ? wp_unslash((string) $_GET['redirect_to']) : '';
        $target = ApdaUnifiedSso::sanitize_redirect($raw_target);
        $ts  = isset($_GET['ts']) ? (string) $_GET['ts'] : '';
        $sig = isset($_GET['sig']) ? (string) $_GET['sig'] : '';
        if (!headers_sent()) {
            header('Cache-Control: private, no-store, max-age=0');
        }
        if (ApdaUnifiedSso::verify_logout_sig($ts, $target, $sig)) {
            if (is_user_logged_in()) {
                add_filter('logout_redirect', function () use ($target) {
                    return $target;
                }, PHP_INT_MAX);
                wp_logout();
            } else {
                ApdaUnifiedSso::clear_sso_cookie();
            }
        }
        wp_safe_redirect($target, 302);
        exit;
    }

    // Lazily mint or refresh apda_sso for users already logged into WordPress.
    if (is_user_logged_in()) {
        $user = wp_get_current_user();
        $sid  = ApdaUnifiedSso::current_sid();
        $cur  = !empty($_COOKIE[ApdaUnifiedSso::COOKIE_NAME])
            ? ApdaUnifiedSso::parse_token((string) $_COOKIE[ApdaUnifiedSso::COOKIE_NAME])
            : null;
        $cur_roles = (is_array($cur) && isset($cur['roles']) && is_array($cur['roles'])) ? $cur['roles'] : array();
        $new_roles = array_values(array_map('strval', (array) $user->roles));
        $needs_mint = !is_array($cur)
            || ((int) $cur['uid'] !== (int) $user->ID)
            || ($sid !== '' && (string) ($cur['sid'] ?? '') !== $sid)
            || ($cur_roles !== $new_roles);
        if ($needs_mint) {
            ApdaUnifiedSso::set_sso_cookie($user, $sid);
        }
    } elseif (!empty($_COOKIE[ApdaUnifiedSso::COOKIE_NAME])) {
        // User is no longer logged into WordPress; clear stale apda_sso cookie.
        ApdaUnifiedSso::clear_sso_cookie();
    }
}, 2);
