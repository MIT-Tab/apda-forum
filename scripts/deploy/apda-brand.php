<?php
/**
 * Plugin Name: APDA Unified Server-Rendered Header, Identical Nav & Complete Dark Mode
 * Description: Server-renders the exact unified APDA header bar and slide-out drawer inside #masthead (zero FOUC, pixel-identical to results.apda.online), moves WP admin tools into an Admin nav dropdown, applies complete slate-navy dark mode (including Asgaros Forum), syncs theme across .apda.online, and brands the APDA Account login screen.
 *
 * Install to wp-content/mu-plugins/apda-brand.php.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('ApdaBrandChrome')) {
    class ApdaBrandChrome {
        const LOGO_SM = 'https://apda.online/wp-content/uploads/2020/05/APDA-Logo-Squarized-150x150.png';
        const LOGO_LG = 'https://apda.online/wp-content/uploads/2020/05/APDA-Logo-Squarized-300x300.png';
        const NAV_ASSET_VERSION = '4';
        const SCHEDULE_URL = 'https://results.apda.online/core/schedules/';

        public static function canonicalize_schedule_url($url) {
            $url = (string) $url;
            if ($url === '') {
                return $url;
            }
            $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
            $path = strtolower(trim((string) wp_parse_url($url, PHP_URL_PATH), '/'));
            if ($path !== 'schedule') {
                return $url;
            }
            if ($host !== '' && $host !== 'apda.online' && $host !== 'www.apda.online') {
                $site_host = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
                if ($host !== $site_host) {
                    return $url;
                }
            }
            $query = (string) wp_parse_url($url, PHP_URL_QUERY);
            if ($query !== '') {
                parse_str($query, $params);
                if (isset($params['season']) && is_string($params['season']) && preg_match('/^\d{4}$/', $params['season'])) {
                    return self::SCHEDULE_URL . '?season=' . $params['season'];
                }
            }
            return self::SCHEDULE_URL;
        }

        public static function redirect_legacy_schedule() {
            if (is_admin() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST)) {
                return;
            }
            $uri  = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
            $path = strtolower(trim((string) wp_parse_url($uri, PHP_URL_PATH), '/'));
            if ($path !== 'schedule') {
                return;
            }
            $target = self::SCHEDULE_URL;
            $query  = (string) wp_parse_url($uri, PHP_URL_QUERY);
            if ($query !== '') {
                parse_str($query, $params);
                if (isset($params['season']) && is_string($params['season']) && preg_match('/^\d{4}$/', $params['season'])) {
                    $target .= '?season=' . $params['season'];
                }
            }
            wp_redirect($target, 301, 'APDA Unified Schedule');
            exit;
        }

        public static function current_url() {
            $uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '/';
            if ($uri === '' || $uri[0] !== '/') {
                $uri = '/';
            }
            return home_url($uri);
        }

        public static function is_forum_request() {
            $uri  = isset($_SERVER['REQUEST_URI']) ? strtolower((string) $_SERVER['REQUEST_URI']) : '';
            $path = (string) wp_parse_url($uri, PHP_URL_PATH);
            return ($path === '/forum' || strpos($path, '/forum/') === 0);
        }

        public static function is_standings_login_redirect() {
            $req = isset($_REQUEST['redirect_to']) ? (string) wp_unslash($_REQUEST['redirect_to']) : '';
            return (stripos($req, 'results.apda.online') !== false);
        }

        private static function get_menu_tree() {
            $locations = get_nav_menu_locations();
            $menu_id   = isset($locations['bloghash-primary']) ? (int) $locations['bloghash-primary'] : 0;
            $items     = $menu_id ? wp_get_nav_menu_items($menu_id) : array();
            if (!is_array($items)) {
                $items = array();
            }

            $by_parent = array();
            foreach ($items as $item) {
                $id = (int) $item->ID;
                // Skip duplicate top-level Forum (#27) & Standings (#2280) since they live in the pillar bar.
                if ($id === 27 || $id === 2280) {
                    continue;
                }
                $parent = (int) $item->menu_item_parent;
                if (!isset($by_parent[$parent])) {
                    $by_parent[$parent] = array();
                }
                $url = self::canonicalize_schedule_url((string) $item->url);
                $title = html_entity_decode((string) $item->title, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $by_parent[$parent][] = array(
                    'id'     => $id,
                    'title'  => $title,
                    'url'    => $url,
                    'target' => (string) $item->target,
                    'noPjax' => (strpos($url, self::SCHEDULE_URL) === 0),
                );
            }

            $build = function ($parent_id) use (&$build, &$by_parent) {
                $out = array();
                if (empty($by_parent[$parent_id])) {
                    return $out;
                }
                foreach ($by_parent[$parent_id] as $node) {
                    $node['children'] = $build($node['id']);
                    $out[] = $node;
                }
                return $out;
            };

            $tree = $build(0);

            // Append staff/admin dropdown (replaces the frontend WordPress Admin Bar).
            if (is_user_logged_in() && current_user_can('edit_posts')) {
                $current_url = self::current_url();
                $admin_children = array(
                    array('id' => 0, 'title' => 'WP Dashboard', 'url' => admin_url(), 'target' => '', 'noPjax' => true, 'children' => array()),
                );
                if (is_singular()) {
                    $edit_url = get_edit_post_link(get_queried_object_id(), 'raw');
                    if ($edit_url) {
                        $admin_children[] = array('id' => 0, 'title' => 'Edit This Page', 'url' => $edit_url, 'target' => '', 'noPjax' => true, 'children' => array());
                    }
                }
                $admin_children[] = array('id' => 0, 'title' => 'New Post', 'url' => admin_url('post-new.php'), 'target' => '', 'noPjax' => true, 'children' => array());
                $admin_children[] = array('id' => 0, 'title' => 'New Page', 'url' => admin_url('post-new.php?post_type=page'), 'target' => '', 'noPjax' => true, 'children' => array());
                if (current_user_can('list_users')) {
                    $admin_children[] = array('id' => 0, 'title' => 'Users', 'url' => admin_url('users.php'), 'target' => '', 'noPjax' => true, 'children' => array());
                }
                if (current_user_can('manage_options')) {
                    $admin_children[] = array('id' => 0, 'title' => 'Forum Admin', 'url' => admin_url('admin.php?page=asgarosforum-structure'), 'target' => '', 'noPjax' => true, 'children' => array());
                    $admin_children[] = array('id' => 0, 'title' => 'Customize Theme', 'url' => admin_url('customize.php?url=' . rawurlencode($current_url)), 'target' => '', 'noPjax' => true, 'children' => array());
                    $admin_children[] = array('id' => 0, 'title' => 'Redis Cache', 'url' => admin_url('options-general.php?page=redis-cache'), 'target' => '', 'noPjax' => true, 'children' => array());
                }
                $tree[] = array(
                    'id'          => -1,
                    'title'       => 'Admin',
                    'url'         => admin_url(),
                    'target'      => '',
                    'noPjax'      => true,
                    'isAdminMenu' => true,
                    'children'    => $admin_children,
                );
            }

            return $tree;
        }

        private static function flatten_children($children, $nested = false) {
            $flat = array();
            foreach ($children as $ch) {
                $flat[] = array(
                    'title'  => $ch['title'],
                    'url'    => $ch['url'],
                    'target' => $ch['target'],
                    'noPjax' => !empty($ch['noPjax']),
                    'nested' => $nested,
                );
                if (!empty($ch['children'])) {
                    foreach (self::flatten_children($ch['children'], true) as $sub) {
                        $flat[] = $sub;
                    }
                }
            }
            return $flat;
        }

        public static function render_unified_header() {
            $is_forum    = self::is_forum_request();
            $current_url = self::current_url();
            $logged_in   = is_user_logged_in();
            $user_label  = '';
            $user_init   = '';
            if ($logged_in) {
                $u = wp_get_current_user();
                $user_label = !empty($u->display_name) ? (string) $u->display_name : (string) $u->user_login;
                $user_init  = strtoupper(substr(trim($user_label), 0, 1) ?: 'A');
            }
            $login_url  = wp_login_url($current_url);
            $logout_url = wp_logout_url($current_url);
            $tree       = self::get_menu_tree();
            $cur_path   = strtolower(trim((string) wp_parse_url($current_url, PHP_URL_PATH), '/'));
            ?>
<nav class="apda-unified-nav" role="navigation" aria-label="Primary Navigation">
  <div class="apda-nav-left">
    <button class="apda-nav-toggler" type="button" id="apda-mobile-toggle" aria-controls="apda-mobile-drawer" aria-expanded="false" aria-label="Toggle navigation">
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
        <line x1="3" y1="6" x2="21" y2="6" />
        <line x1="3" y1="12" x2="21" y2="12" />
        <line x1="3" y1="18" x2="21" y2="18" />
      </svg>
    </button>

    <a class="apda-brand-home" href="https://apda.online/" data-no-pjax aria-label="American Parliamentary Debate Association">
      <img class="apda-nav-crest" src="<?php echo esc_url(self::LOGO_SM); ?>" alt="" width="24" height="24" decoding="async">
      <span class="apda-brand-text">APDA</span>
    </a>

    <div class="apda-pillar-bar" role="navigation" aria-label="APDA Sections">
      <a class="apda-pillar-link<?php echo !$is_forum ? ' is-active' : ''; ?>" href="https://apda.online/"<?php echo !$is_forum ? ' aria-current="page"' : ''; ?>>Home</a>
      <a class="apda-pillar-link<?php echo $is_forum ? ' is-active' : ''; ?>" href="https://apda.online/forum/" data-no-pjax<?php echo $is_forum ? ' aria-current="page"' : ''; ?>>Forum</a>
      <a class="apda-pillar-link" href="https://results.apda.online/" data-no-pjax>Standings</a>
    </div>

    <span class="apda-nav-sep" aria-hidden="true"></span>
  </div>

  <div class="apda-desktop-nav">
    <ul class="apda-nav-menu">
      <?php foreach ($tree as $item):
          $item_path = strtolower(trim((string) wp_parse_url($item['url'], PHP_URL_PATH), '/'));
          $is_curr   = ($item_path !== '' && $item_path === $cur_path);
          $has_kids      = !empty($item['children']);
          $flat_kids     = $has_kids ? self::flatten_children($item['children'], false) : array();
          $is_admin_menu = !empty($item['isAdminMenu']);
          $no_pjax       = !empty($item['noPjax']) ? ' data-no-pjax="1"' : '';
          $tgt           = !empty($item['target']) ? ' target="' . esc_attr($item['target']) . '"' : '';
      ?>
        <li class="menu-item apda-nav-item<?php echo $has_kids ? ' has-dropdown' : ''; ?><?php echo $is_curr ? ' is-current current-menu-item' : ''; ?>">
          <?php if ($has_kids): ?>
            <a class="apda-nav-link" href="<?php echo esc_url($item['url']); ?>"<?php echo $no_pjax . $tgt; ?>>
              <span><?php echo esc_html($item['title']); ?></span>
              <svg class="apda-nav-caret" width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg>
            </a>
            <div class="apda-dropdown-menu"<?php echo $is_admin_menu ? ' data-apda-admin-menu="desktop"' : ''; ?>>
              <?php foreach ($flat_kids as $sub):
                  $s_nopjax = $sub['noPjax'] ? ' data-no-pjax="1"' : '';
                  $s_tgt    = !empty($sub['target']) ? ' target="' . esc_attr($sub['target']) . '"' : '';
              ?>
                <a class="apda-dropdown-item<?php echo $sub['nested'] ? ' is-nested' : ''; ?>" href="<?php echo esc_url($sub['url']); ?>"<?php echo $s_nopjax . $s_tgt; ?>><?php echo esc_html($sub['title']); ?></a>
              <?php endforeach; ?>
            </div>
          <?php else: ?>
            <a class="apda-nav-link" href="<?php echo esc_url($item['url']); ?>"<?php echo $no_pjax . $tgt; ?>><?php echo esc_html($item['title']); ?></a>
          <?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>

    <form class="apda-desktop-search" method="get" action="https://apda.online/" role="search">
      <input type="search" name="s" placeholder="Search APDA" aria-label="Search APDA" value="<?php echo esc_attr(get_search_query()); ?>">
      <button type="submit">Search</button>
    </form>
  </div>

  <div class="apda-hdr-right">
    <button type="button" id="apda-theme-toggle" class="apda-theme-btn" aria-label="Switch appearance" title="Switch appearance">
      <svg class="apda-ico-sun" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" aria-hidden="true">
        <circle cx="12" cy="12" r="4" />
        <path d="M12 2v2m0 16v2M2 12h2m16 0h2M5 5l1.5 1.5m11 11L19 19M5 19l1.5-1.5m11-11L19 5" />
      </svg>
      <svg class="apda-ico-moon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linejoin="round" aria-hidden="true">
        <path d="M20.9 13.1A9 9 0 0 1 10.9 3.1 9 9 0 1 0 20.9 13.1Z" />
      </svg>
    </button>

    <div class="apda-hdr-auth">
      <?php if ($logged_in): ?>
        <a class="apda-hdr-user" href="https://results.apda.online/core/my-profile/" data-no-pjax title="<?php echo esc_attr($user_label); ?>">
          <span class="apda-hdr-avatar" aria-hidden="true"><?php echo esc_html($user_init); ?></span>
          <span class="apda-hdr-username"><?php echo esc_html($user_label); ?></span>
        </a>
        <a class="apda-hdr-btn apda-hdr-btn-logout" href="<?php echo esc_url($logout_url); ?>" data-no-pjax>Log Out</a>
      <?php else: ?>
        <a class="apda-hdr-btn" href="<?php echo esc_url($login_url); ?>" data-no-pjax>Sign In</a>
      <?php endif; ?>
    </div>
  </div>
</nav>

<div id="apda-mobile-backdrop" aria-hidden="true"></div>
<aside id="apda-mobile-drawer" role="navigation" aria-label="APDA Mobile Navigation">
  <div class="apda-dr-head">
    <a class="apda-dr-brand" href="https://apda.online/" data-no-pjax>
      <img class="apda-nav-crest" src="<?php echo esc_url(self::LOGO_SM); ?>" alt="" width="24" height="24" decoding="async">
      <span><?php echo $is_forum ? 'APDA Forum' : 'APDA'; ?></span>
    </a>
    <button type="button" class="apda-dr-close" id="apda-mobile-close" aria-label="Close menu">&times;</button>
  </div>

  <ul class="apda-dr-list">
    <?php foreach ($tree as $item):
        $has_kids  = !empty($item['children']);
        $flat_kids = $has_kids ? self::flatten_children($item['children'], false) : array();
        $is_admin_menu = !empty($item['isAdminMenu']);
    ?>
      <?php if ($has_kids): ?>
        <li class="apda-dr-group">
          <button type="button" class="apda-dr-toggle" aria-expanded="false">
            <span><?php echo esc_html($item['title']); ?></span>
            <svg class="apda-dr-chev" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg>
          </button>
          <div class="apda-dr-sub"<?php echo $is_admin_menu ? ' data-apda-admin-menu="mobile"' : ''; ?>>
            <?php if (!$is_admin_menu && !empty($item['url']) && $item['url'] !== '#'): ?>
              <a class="apda-dr-sublink" href="<?php echo esc_url($item['url']); ?>"><?php echo esc_html($item['title'] . ' Overview'); ?></a>
            <?php endif; ?>
            <?php foreach ($flat_kids as $sub):
                $s_nopjax = $sub['noPjax'] ? ' data-no-pjax="1"' : '';
                $s_tgt    = !empty($sub['target']) ? ' target="' . esc_attr($sub['target']) . '"' : '';
            ?>
              <a class="apda-dr-sublink<?php echo $sub['nested'] ? ' is-nested' : ''; ?>" href="<?php echo esc_url($sub['url']); ?>"<?php echo $s_nopjax . $s_tgt; ?>><?php echo esc_html($sub['title']); ?></a>
            <?php endforeach; ?>
          </div>
        </li>
      <?php else:
          $no_pjax = !empty($item['noPjax']) ? ' data-no-pjax="1"' : '';
          $tgt     = !empty($item['target']) ? ' target="' . esc_attr($item['target']) . '"' : '';
      ?>
        <li>
          <a class="apda-dr-link" href="<?php echo esc_url($item['url']); ?>"<?php echo $no_pjax . $tgt; ?>><?php echo esc_html($item['title']); ?></a>
        </li>
      <?php endif; ?>
    <?php endforeach; ?>
  </ul>

  <form class="apda-dr-search" method="get" action="https://apda.online/" role="search">
    <input type="search" name="s" placeholder="Search APDA" aria-label="Search APDA">
    <button type="submit">Search</button>
  </form>

  <div class="apda-dr-auth">
    <?php if ($logged_in): ?>
      <a class="apda-dr-auth-btn" href="<?php echo esc_url($logout_url); ?>" data-no-pjax>Log Out (<?php echo esc_html($user_label); ?>)</a>
    <?php else: ?>
      <a class="apda-dr-auth-btn" href="<?php echo esc_url($login_url); ?>" data-no-pjax>Sign In with APDA Account</a>
    <?php endif; ?>
  </div>
</aside>
<?php
        }

        private static function fetch_recent_results_embed() {
            $cache_key = 'apda_recent_results_embed_v2';
            $cached = wp_cache_get($cache_key, 'apda');
            if (is_string($cached) && $cached !== '') {
                return $cached;
            }
            $transient = get_transient($cache_key);
            if (is_string($transient) && $transient !== '') {
                wp_cache_set($cache_key, $transient, 'apda', 300);
                return $transient;
            }

            $internal_url = defined('APDA_RESULTS_WIDGET_INTERNAL_URL')
                ? (string) APDA_RESULTS_WIDGET_INTERNAL_URL
                : 'http://127.0.0.1:9092/core/widgets/recent-results/?embed=1';

            $response = wp_remote_get($internal_url, array(
                'timeout'   => 1.5,
                'sslverify' => false,
                'headers'   => array(
                    'Host'   => 'results.apda.online',
                    'Accept' => 'text/html',
                ),
            ));
            if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
                return '';
            }
            $body = trim((string) wp_remote_retrieve_body($response));
            if ($body === '' || strpos($body, 'apda-rr-widget') === false) {
                return '';
            }
            wp_cache_set($cache_key, $body, 'apda', 300);
            set_transient($cache_key, $body, 300);
            return $body;
        }

        public static function upgrade_recent_results_embed($content) {
            if (is_admin() || !is_string($content) || stripos($content, 'results.apda.online/core/widgets/recent-results') === false) {
                return $content;
            }
            $pattern = '#<iframe\b[^>]*\bsrc=["\']https?://results\.apda\.online/core/widgets/recent-results/?(?:\?[^"\']*)?["\'][^>]*>.*?</iframe>#is';
            if (!preg_match($pattern, $content)) {
                return $content;
            }

            $fragment = self::fetch_recent_results_embed();
            if ($fragment !== '') {
                $replacement = '<div class="apda-rr-embed-host">' . $fragment . '</div>';
            } else {
                // Graceful fallback if local standings service is unreachable: eager, auto-resizing, theme-synced iframe.
                $replacement = '<div class="apda-rr-embed-host">'
                    . '<iframe class="apda-rr-iframe" src="https://results.apda.online/core/widgets/recent-results/"'
                    . ' title="Recent APDA Tournament Results" scrolling="no"'
                    . ' style="width:100%;min-height:360px;border:0;display:block;overflow:hidden;"'
                    . ' referrerpolicy="no-referrer-when-downgrade"></iframe>'
                    . '<script>(function(){var f=document.currentScript&&document.currentScript.previousElementSibling;if(!f)return;'
                    . 'window.addEventListener("message",function(e){if(e.origin==="https://results.apda.online"&&e.data&&e.data.type==="apda:recent-results-height"&&e.data.height>0){f.style.height=Math.ceil(e.data.height)+"px";}});'
                    . 'function sync(){try{var t=document.documentElement.getAttribute("data-darkmode")==="dark"?"dark":"light";f.contentWindow&&f.contentWindow.postMessage({type:"apda:theme",theme:t},"https://results.apda.online");}catch(e){}}'
                    . 'f.addEventListener("load",sync);document.addEventListener("apda:themechange",sync);})();</script>'
                    . '</div>';
            }

            $updated = preg_replace($pattern, $replacement, $content, 1);
            if (!is_string($updated)) {
                return $content;
            }
            // Strip empty Gutenberg spacer blocks surrounding the homepage widget embed.
            $updated = preg_replace('#<div class="wp-block-group[^"]*">\s*</div>#i', '', $updated);
            $updated = preg_replace('#<p class="wp-block-paragraph">\s*</p>#i', '', $updated);
            return $updated;
        }

        private static function normalize_anchor_label($html_text) {
            $plain = html_entity_decode(wp_strip_all_tags((string) $html_text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $plain = preg_replace('/\s+/u', ' ', trim($plain));
            return function_exists('mb_strtolower') ? mb_strtolower((string) $plain, 'UTF-8') : strtolower((string) $plain);
        }

        public static function restore_bylaws_heading_anchors($content) {
            if (is_admin() || !is_string($content) || stripos($content, 'bylaws-toc') === false) {
                return $content;
            }
            $nav_end = stripos($content, '</nav>');
            if ($nav_end === false) {
                return $content;
            }
            $split_at = $nav_end + 6;
            $toc      = substr($content, 0, $split_at);
            $body     = substr($content, $split_at);

            if (!preg_match_all('~<a\b[^>]*\bhref=["\']#([A-Za-z0-9_-]+)["\'][^>]*>(.*?)</a>~is', $toc, $matches, PREG_SET_ORDER)) {
                return $content;
            }

            $id_queues = array();
            foreach ($matches as $m) {
                $id    = $m[1];
                $label = self::normalize_anchor_label($m[2]);
                if ($label === '') {
                    continue;
                }
                if (!isset($id_queues[$label])) {
                    $id_queues[$label] = array();
                }
                $id_queues[$label][] = $id;
            }
            if (empty($id_queues)) {
                return $content;
            }

            $updated_body = preg_replace_callback(
                '#<(h[1-6])\b([^>]*)>(.*?)</\1>#is',
                function ($m) use (&$id_queues) {
                    $tag   = $m[1];
                    $attrs = $m[2];
                    $inner = $m[3];
                    if (preg_match('/\bid\s*=/i', $attrs)) {
                        return $m[0];
                    }
                    $label = self::normalize_anchor_label($inner);
                    if ($label === '' || empty($id_queues[$label])) {
                        return $m[0];
                    }
                    $id = array_shift($id_queues[$label]);
                    return '<' . $tag . ' id="' . esc_attr($id) . '"' . $attrs . '>' . $inner . '</' . $tag . '>';
                },
                $body
            );

            return is_string($updated_body) ? ($toc . $updated_body) : $content;
        }
    }
}

// 0. Hide the frontend WordPress Admin Bar (staff/admin tools live cleanly inside the unified Admin nav dropdown).
add_filter('show_admin_bar', function ($show) {
    return is_admin() ? $show : false;
}, 1000);

// 0c. Upgrade the homepage Recent Results iframe into a native server-rendered embed (zero clipping, instant theme sync).
add_filter('the_content', array('ApdaBrandChrome', 'upgrade_recent_results_embed'), 20);

// 0d. Restore heading id anchors stripped by the WordPress visual editor on pages with .bylaws-toc.
add_filter('the_content', array('ApdaBrandChrome', 'restore_bylaws_heading_anchors'), 25);

// 0e. Redirect legacy /schedule/ URL to the unified Standings schedule page.
add_action('template_redirect', array('ApdaBrandChrome', 'redirect_legacy_schedule'), 1);

// 0a. Self-hosted Be Vietnam Pro (400,500,600,700) Latin woff2 preloaded with font-display:block for zero-jitter rendering.
// (Loaded inline at wp_head priority 1 below — zero external Google Fonts round trips.)

// 0b. Replace BlogHash's server-rendered header with our exact unified APDA header (ZERO FOUC!).
add_action('wp', function () {
    if (is_admin() || is_customize_preview()) {
        return;
    }
    remove_action('bloghash_header', 'bloghash_topbar_output', 10);
    remove_action('bloghash_header', 'bloghash_header_output', 20);
    add_action('bloghash_header', array('ApdaBrandChrome', 'render_unified_header'), 20);
}, 20);

// 1. Pre-paint synchronous theme cookie sync + self-hosted Be Vietnam Pro preloads & @font-face (priority 1, zero FOUC & zero font-swap jitter).
add_action('wp_head', function () {
    if (is_admin() || is_customize_preview()) {
        return;
    }
    $font_base = content_url('apda-fonts');
    ?>
<link rel="preload" as="font" type="font/woff2" href="<?php echo esc_url($font_base . '/bvp-600.woff2'); ?>" crossorigin>
<link rel="preload" as="font" type="font/woff2" href="<?php echo esc_url($font_base . '/bvp-400.woff2'); ?>" crossorigin>
<style id="apda-fonts-css">
@font-face{font-family:"Be Vietnam Pro";font-style:normal;font-weight:400;font-display:block;src:url("<?php echo esc_url($font_base . '/bvp-400.woff2'); ?>") format("woff2")}
@font-face{font-family:"Be Vietnam Pro";font-style:normal;font-weight:500;font-display:block;src:url("<?php echo esc_url($font_base . '/bvp-500.woff2'); ?>") format("woff2")}
@font-face{font-family:"Be Vietnam Pro";font-style:normal;font-weight:600;font-display:block;src:url("<?php echo esc_url($font_base . '/bvp-600.woff2'); ?>") format("woff2")}
@font-face{font-family:"Be Vietnam Pro";font-style:normal;font-weight:700;font-display:block;src:url("<?php echo esc_url($font_base . '/bvp-700.woff2'); ?>") format("woff2")}
</style>
<script id="apda-theme-sync-head">
(function(){
  try {
    var m = document.cookie.match(/(?:^|;\s*)apda_theme=(light|dark)(?:;|$)/);
    var saved = m ? m[1] : null;
    if (!saved) {
      var local = localStorage.getItem('darkmode') || localStorage.getItem('theme');
      if (local === 'dark' || local === 'light') saved = local;
    }
    var resolved = saved || ((window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) ? 'dark' : 'light');
    document.documentElement.setAttribute('data-darkmode', resolved);
    document.documentElement.setAttribute('data-theme', resolved);
    if (saved) {
      localStorage.setItem('darkmode', saved);
      localStorage.setItem('theme', saved);
    }
  } catch (e) {}
})();
</script>
<?php
}, 1);

// 2. Canonical Unified Nav CSS (shared identically with Forum & Standings) + WordPress Dark Mode (priority 999).
add_action('wp_head', function () {
    if (is_admin() || is_customize_preview()) {
        return;
    }
    $nav_css_url = content_url('apda-nav/apda-nav.css') . '?v=' . ApdaBrandChrome::NAV_ASSET_VERSION;
    ?>
<link rel="stylesheet" id="apda-unified-nav-css" href="<?php echo esc_url($nav_css_url); ?>">
<style id="apda-unified-chrome-css">
:root{
  --apda-font:"Be Vietnam Pro",-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;
}
html[data-darkmode="dark"]{
  --apda-bg:#10151d;
  --apda-surface:#19212c;
  --apda-surface-alt:#202b38;
  --apda-surface-hover:#2a3848;
  --apda-ink:#e5ebf4;
  --apda-muted:#aebccc;
  --apda-line:#3c4a5b;
  --apda-link:#8bc4ff;
  --apda-link-hover:#bedfff;
  --bloghash-white:#19212c;
  --bloghash-secondary:#e5ebf4;
  --bloghash-primary:#8bc4ff;
  color-scheme:dark;
}
#masthead{
  margin:0 !important;
  padding:0 !important;
  border:0 !important;
  background:transparent !important;
}
.apda-rr-embed-host{
  width:100%;
  margin:0;
}
body.home #primary article .entry-content > .apda-rr-embed-host:first-child{
  margin-top:0;
}
#main h1[id],
#main h2[id],
#main h3[id]{
  scroll-margin-top:24px;
}
html[data-darkmode="dark"] .bylaws-toc details{
  background:var(--apda-surface-alt) !important;
  border-color:var(--apda-line) !important;
  color:var(--apda-ink) !important;
}
html[data-darkmode="dark"] .bylaws-toc summary{
  color:var(--apda-link) !important;
}

/* Unify Forum typography with Be Vietnam Pro (both light & dark) */
body.asgaros-forum #af-wrapper{
  font-family:var(--apda-font) !important;
}

/* =====================================================================
   COMPLETE SHARED SLATE-NAVY DARK MODE (WordPress + Asgaros Forum)
   Matches results.apda.online palette: #10151d / #19212c / #202b38 / #3c4a5b
   ===================================================================== */
html[data-darkmode="dark"] body,
html[data-darkmode="dark"] #page,
html[data-darkmode="dark"] #main,
html[data-darkmode="dark"] .site-content{
  background-color:var(--apda-bg) !important;
  color:var(--apda-ink) !important;
}
html[data-darkmode="dark"] #primary article,
html[data-darkmode="dark"] .bloghash-article,
html[data-darkmode="dark"] .bloghash-blog-entry-wrapper,
html[data-darkmode="dark"] .bloghash-card-items .bloghash-card-item,
html[data-darkmode="dark"] #secondary .widget,
html[data-darkmode="dark"] .bloghash-widget,
html[data-darkmode="dark"] #colophon,
html[data-darkmode="dark"] #bloghash-footer,
html[data-darkmode="dark"] #bloghash-copyright{
  background-color:var(--apda-surface) !important;
  color:var(--apda-ink) !important;
  border-color:var(--apda-line) !important;
}
html[data-darkmode="dark"] body.page-id-15 #primary article,
html[data-darkmode="dark"] body.asgaros-forum #primary article{
  background-color:transparent !important;
  border-color:transparent !important;
  box-shadow:none !important;
}
html[data-darkmode="dark"] h1,
html[data-darkmode="dark"] h2,
html[data-darkmode="dark"] h3,
html[data-darkmode="dark"] h4,
html[data-darkmode="dark"] h5,
html[data-darkmode="dark"] h6{
  color:var(--apda-ink) !important;
}
html[data-darkmode="dark"] #main a:not(.profile-link):not(.button):not(.button-normal):not(.button-red):not(.bloghash-btn):not([style*="color"]),
html[data-darkmode="dark"] #colophon a:not(.bloghash-btn){
  color:var(--apda-link) !important;
}
html[data-darkmode="dark"] #main a:not(.profile-link):not(.button):not(.button-normal):not(.button-red):not(.bloghash-btn):not([style*="color"]):hover,
html[data-darkmode="dark"] #colophon a:not(.bloghash-btn):hover{
  color:var(--apda-link-hover) !important;
}
html[data-darkmode="dark"] #main input[type="text"],
html[data-darkmode="dark"] #main input[type="search"],
html[data-darkmode="dark"] #main input[type="email"],
html[data-darkmode="dark"] #main input[type="password"],
html[data-darkmode="dark"] #main input[type="url"],
html[data-darkmode="dark"] #main input[type="date"],
html[data-darkmode="dark"] #main input[type="number"],
html[data-darkmode="dark"] #main textarea,
html[data-darkmode="dark"] #main select{
  background-color:var(--apda-bg) !important;
  color:var(--apda-ink) !important;
  border-color:var(--apda-line) !important;
}
html[data-darkmode="dark"] table,
html[data-darkmode="dark"] table th,
html[data-darkmode="dark"] table td{
  border-color:var(--apda-line) !important;
  color:var(--apda-ink) !important;
}
html[data-darkmode="dark"] table thead th{background-color:var(--apda-surface-alt) !important}
html[data-darkmode="dark"] table tbody tr:nth-child(odd){background-color:var(--apda-surface) !important}
html[data-darkmode="dark"] table tbody tr:nth-child(even){background-color:var(--apda-surface-alt) !important}

/* --- Asgaros Forum (#af-wrapper) Complete Dark Mode --- */
html[data-darkmode="dark"] #af-wrapper{color:var(--apda-ink) !important;background:transparent !important}
html[data-darkmode="dark"] #af-wrapper h1.main-title,
html[data-darkmode="dark"] #af-wrapper .main-title,
html[data-darkmode="dark"] #af-wrapper .forum-title,
html[data-darkmode="dark"] #af-wrapper .topic-title,
html[data-darkmode="dark"] #af-wrapper .post-title{color:var(--apda-ink) !important}
html[data-darkmode="dark"] #af-wrapper .main-description,
html[data-darkmode="dark"] #af-wrapper #forum-breadcrumbs,
html[data-darkmode="dark"] #af-wrapper #forum-breadcrumbs span,
html[data-darkmode="dark"] #af-wrapper .forum-description,
html[data-darkmode="dark"] #af-wrapper .forum-stats,
html[data-darkmode="dark"] #af-wrapper .forum-poster,
html[data-darkmode="dark"] #af-wrapper .topic-stats,
html[data-darkmode="dark"] #af-wrapper .topic-poster,
html[data-darkmode="dark"] #af-wrapper .forum-post-date,
html[data-darkmode="dark"] #af-wrapper .forum-post-date a,
html[data-darkmode="dark"] #af-wrapper .post-date,
html[data-darkmode="dark"] #af-wrapper .post-footer,
html[data-darkmode="dark"] #af-wrapper .post-footer a,
html[data-darkmode="dark"] #af-wrapper .signature,
html[data-darkmode="dark"] #af-wrapper .post-author-block-meta,
html[data-darkmode="dark"] #af-wrapper .post-author-block-group,
html[data-darkmode="dark"] #af-wrapper .member-last-seen,
html[data-darkmode="dark"] #af-wrapper .history-time,
html[data-darkmode="dark"] #af-wrapper small{color:var(--apda-muted) !important}
html[data-darkmode="dark"] #af-wrapper #forum-header,
html[data-darkmode="dark"] #af-wrapper .title-element,
html[data-darkmode="dark"] #af-wrapper #profile-header,
html[data-darkmode="dark"] #af-wrapper #profile-navigation{
  background:var(--apda-nav-bg) !important;
  border-color:var(--apda-line) !important;
  color:#fff !important;
  box-shadow:0 4px 14px rgba(0,0,0,.35) !important;
}
html[data-darkmode="dark"] #af-wrapper #profile-header .background-avatar{opacity:.2 !important;filter:blur(14px) brightness(.42) !important}
html[data-darkmode="dark"] #af-wrapper #profile-header .background-contrast{background-color:#0b1320 !important;opacity:.72 !important}
html[data-darkmode="dark"] #af-wrapper #profile-header .user-info,
html[data-darkmode="dark"] #af-wrapper #profile-header .profile-display-name{color:#fff !important;text-shadow:0 1px 4px rgba(0,0,0,.55)}
html[data-darkmode="dark"] #af-wrapper #forum-header a,
html[data-darkmode="dark"] #af-wrapper .title-element,
html[data-darkmode="dark"] #af-wrapper .title-element a,
html[data-darkmode="dark"] #af-wrapper #forum-navigation a,
html[data-darkmode="dark"] #af-wrapper #forum-navigation-mobile,
html[data-darkmode="dark"] #af-wrapper #forum-navigation-mobile a,
html[data-darkmode="dark"] #af-wrapper #profile-navigation a{color:#fff !important}
html[data-darkmode="dark"] #af-wrapper #forum-navigation-mobile{background:var(--apda-nav-bg) !important}
html[data-darkmode="dark"] #af-wrapper #forum-navigation a:hover,
html[data-darkmode="dark"] #af-wrapper #forum-navigation-mobile a:hover{background:rgba(255,255,255,.12) !important}
html[data-darkmode="dark"] #af-wrapper #forum-search,
html[data-darkmode="dark"] #af-wrapper .forum-search-filters{background:var(--apda-surface) !important;border:1px solid var(--apda-line) !important;color:var(--apda-ink) !important}
html[data-darkmode="dark"] #af-wrapper #forum-search input,
html[data-darkmode="dark"] #af-wrapper #forum-search button,
html[data-darkmode="dark"] #af-wrapper #forum-search .search-filters-toggle{background:transparent !important;color:var(--apda-ink) !important;border-color:var(--apda-line) !important}
html[data-darkmode="dark"] #af-wrapper .forum-search-bar input,
html[data-darkmode="dark"] #af-wrapper .forum-search-filters input,
html[data-darkmode="dark"] #af-wrapper .forum-search-filters select{background:var(--apda-bg) !important;color:var(--apda-ink) !important;border-color:var(--apda-line) !important}
html[data-darkmode="dark"] #af-wrapper #forum-search input::placeholder{color:var(--apda-muted) !important}
html[data-darkmode="dark"] #af-wrapper #forum-search .search-filters-toggle,
html[data-darkmode="dark"] #af-wrapper #forum-search a{color:var(--apda-link) !important}
html[data-darkmode="dark"] #af-wrapper .content-container,
html[data-darkmode="dark"] #af-wrapper .content-element,
html[data-darkmode="dark"] #af-wrapper .forum-element,
html[data-darkmode="dark"] #af-wrapper .topic-element,
html[data-darkmode="dark"] #af-wrapper .forum-poster,
html[data-darkmode="dark"] #af-wrapper .topic-poster,
html[data-darkmode="dark"] #af-wrapper .post,
html[data-darkmode="dark"] #af-wrapper .post-element,
html[data-darkmode="dark"] #af-wrapper .topic-post,
html[data-darkmode="dark"] #af-wrapper .post-wrapper,
html[data-darkmode="dark"] #af-wrapper .post-message,
html[data-darkmode="dark"] #af-wrapper .post-footer,
html[data-darkmode="dark"] #af-wrapper .message,
html[data-darkmode="dark"] #af-wrapper #statistics-body,
html[data-darkmode="dark"] #af-wrapper #statistics-online-users,
html[data-darkmode="dark"] #af-wrapper #read-unread,
html[data-darkmode="dark"] #af-wrapper #profile-layer,
html[data-darkmode="dark"] #af-wrapper #profile-content,
html[data-darkmode="dark"] #af-wrapper #profile-content .profile-row,
html[data-darkmode="dark"] #af-wrapper .editor-element,
html[data-darkmode="dark"] #af-wrapper .editor-row,
html[data-darkmode="dark"] #af-wrapper .editor-row-subject,
html[data-darkmode="dark"] #af-wrapper .editor-row-uploads,
html[data-darkmode="dark"] #af-wrapper .action-panel-option,
html[data-darkmode="dark"] #af-wrapper .history-element,
html[data-darkmode="dark"] #af-wrapper .member-element,
html[data-darkmode="dark"] #af-wrapper .search-element,
html[data-darkmode="dark"] #af-wrapper .unread-topic,
html[data-darkmode="dark"] #af-wrapper .activity-element,
html[data-darkmode="dark"] #af-wrapper .subscription-option{
  background:var(--apda-surface) !important;
  color:var(--apda-ink) !important;
  border-color:var(--apda-line) !important;
  box-shadow:none !important;
}
html[data-darkmode="dark"] #af-wrapper .topic-sticky,
html[data-darkmode="dark"] #af-wrapper .topic-sticky .topic-poster{background-color:#1c2c3f !important}
html[data-darkmode="dark"] #af-wrapper .forum-post-header-container{
  background:var(--apda-surface-alt) !important;
  border-bottom:1px solid var(--apda-line) !important;
  border-radius:10px 10px 0 0;
  color:var(--apda-ink) !important;
}
html[data-darkmode="dark"] #af-wrapper .post-author{background:transparent !important;color:var(--apda-ink) !important}
html[data-darkmode="dark"] #af-wrapper .forum-post-header,
html[data-darkmode="dark"] #af-wrapper .signature,
html[data-darkmode="dark"] #af-wrapper #profile-content .profile-section-header{border-color:var(--apda-line) !important}
html[data-darkmode="dark"] #af-wrapper .content-container{box-shadow:0 6px 18px rgba(0,0,0,.32) !important}
html[data-darkmode="dark"] #af-wrapper .content-element:hover,
html[data-darkmode="dark"] #af-wrapper .forum-element:hover,
html[data-darkmode="dark"] #af-wrapper .topic-element:hover{background:var(--apda-surface-alt) !important}
html[data-darkmode="dark"] #af-wrapper .reaction-pill:not(.reaction-vote),
html[data-darkmode="dark"] #af-wrapper .reaction-picker summary{
  background:var(--apda-surface-alt) !important;
  border-color:var(--apda-line) !important;
  color:var(--apda-ink) !important;
}
html[data-darkmode="dark"] #af-wrapper .reaction-pill.reaction-active:not(.reaction-vote){
  background:rgba(96,165,250,.22) !important;
  border-color:#60a5fa !important;
  color:#dbeafe !important;
}
html[data-darkmode="dark"] #af-wrapper .reaction-picker-options{
  background:var(--apda-surface) !important;
  border-color:var(--apda-line) !important;
  box-shadow:0 8px 24px rgba(0,0,0,.45) !important;
}
html[data-darkmode="dark"] #af-wrapper .reaction-picker button:hover,
html[data-darkmode="dark"] #af-wrapper .reaction-picker button[aria-pressed="true"]{
  background:var(--apda-surface-hover) !important;
  border-color:#60a5fa !important;
}
html[data-darkmode="dark"] #af-wrapper .post-reactions-summary,
html[data-darkmode="dark"] #af-wrapper .post-reactions-summary .reaction-names,
html[data-darkmode="dark"] #af-wrapper .pages,
html[data-darkmode="dark"] #af-wrapper .spoiler,
html[data-darkmode="dark"] #af-wrapper .spoiler-head,
html[data-darkmode="dark"] #af-wrapper .spoiler-body,
html[data-darkmode="dark"] #af-wrapper .uploaded-file,
html[data-darkmode="dark"] #af-wrapper blockquote,
html[data-darkmode="dark"] #af-wrapper .af-quote{
  background:var(--apda-surface-alt) !important;
  color:var(--apda-ink) !important;
  border-color:var(--apda-line) !important;
}
html[data-darkmode="dark"] #af-wrapper blockquote,
html[data-darkmode="dark"] #af-wrapper .af-quote{border-left:3px solid #045fb0 !important}
html[data-darkmode="dark"] #af-wrapper .post-message > blockquote::after{background:linear-gradient(rgba(32,43,56,0),rgba(32,43,56,1)) !important}
html[data-darkmode="dark"] #af-wrapper .pages a,
html[data-darkmode="dark"] #af-wrapper .pages strong{background:var(--apda-surface-alt) !important;border-color:var(--apda-line) !important;color:var(--apda-ink) !important}
html[data-darkmode="dark"] #af-wrapper .pages strong{background:#045fb0 !important;border-color:#045fb0 !important;color:#fff !important}
html[data-darkmode="dark"] #af-wrapper .button,
html[data-darkmode="dark"] #af-wrapper .button-normal,
html[data-darkmode="dark"] #af-wrapper input[type="submit"]{background:#045fb0 !important;border-color:#045fb0 !important;color:#fff !important}
html[data-darkmode="dark"] #af-wrapper .button:hover,
html[data-darkmode="dark"] #af-wrapper .button-normal:hover,
html[data-darkmode="dark"] #af-wrapper input[type="submit"]:hover{background:#0b6ec7 !important}
html[data-darkmode="dark"] #af-wrapper .forum-status,
html[data-darkmode="dark"] #af-wrapper .topic-status{color:var(--apda-link) !important}
html[data-darkmode="dark"] #af-wrapper .read .forum-status,
html[data-darkmode="dark"] #af-wrapper .read .topic-status{color:#64748b !important}
html[data-darkmode="dark"] #af-wrapper .wp-editor-container,
html[data-darkmode="dark"] #af-wrapper .quicktags-toolbar,
html[data-darkmode="dark"] #af-wrapper .mce-toolbar-grp,
html[data-darkmode="dark"] #af-wrapper .mce-statusbar{background:var(--apda-surface-alt) !important;border-color:var(--apda-line) !important;color:var(--apda-ink) !important}
html[data-darkmode="dark"] #af-wrapper .info,
html[data-darkmode="dark"] #af-wrapper .notice,
html[data-darkmode="dark"] #af-wrapper .notices-panel{background:var(--apda-surface-alt) !important;border-color:var(--apda-line) !important;color:var(--apda-ink) !important}
</style>
<?php
}, 999);

// 3. Canonical Unified Nav JS (shared identically with Forum & Standings).
add_action('wp_footer', function () {
    if (is_admin() || is_customize_preview()) {
        return;
    }
    $nav_js_url = content_url('apda-nav/apda-nav.js') . '?v=' . ApdaBrandChrome::NAV_ASSET_VERSION;
    ?>
<script id="apda-unified-nav-js" src="<?php echo esc_url($nav_js_url); ?>" defer></script>
<?php
}, 99);

// 4. Brand the shared WordPress / APDA Account login screen.
// Keep Really Simple SSL's & WPMasterToolkit's generic login error masking scoped to login only,
// so registration and password-reset screens display real validation errors and preserve the username input.
add_action('login_init', function () {
    $action = isset($_REQUEST['action']) ? strtolower(trim((string) wp_unslash($_REQUEST['action']))) : 'login';
    if (!in_array($action, array('register', 'rp', 'resetpass'), true)) {
        return;
    }
    remove_filter('login_errors', 'rsssl_no_wp_login_errors', 10);
    remove_action('login_footer', 'rsssl_clear_username_on_correct_username', 10);
    global $wp_filter;
    if (isset($wp_filter['login_errors']) && is_object($wp_filter['login_errors']) && !empty($wp_filter['login_errors']->callbacks)) {
        foreach ($wp_filter['login_errors']->callbacks as $priority => $callbacks) {
            foreach ($callbacks as $cb) {
                $fn = isset($cb['function']) ? $cb['function'] : null;
                if (is_array($fn) && isset($fn[0]) && is_object($fn[0])
                    && get_class($fn[0]) === 'WPMastertoolkit_Hide_Login_Errors') {
                    remove_filter('login_errors', $fn, (int) $priority);
                }
            }
        }
    }
}, 20);

add_filter('login_headerurl', function () {
    return ApdaBrandChrome::is_standings_login_redirect()
        ? 'https://results.apda.online/'
        : 'https://apda.online/';
});

add_filter('login_headertext', function () {
    return 'APDA Account';
});

add_filter('login_title', function ($title) {
    return str_replace('WordPress', 'APDA Account', (string) $title);
});

add_action('login_enqueue_scripts', function () {
    $font_base = content_url('apda-fonts');
    ?>
<link rel="preload" as="font" type="font/woff2" href="<?php echo esc_url($font_base . '/bvp-600.woff2'); ?>" crossorigin>
<style id="apda-login-fonts-css">
@font-face{font-family:"Be Vietnam Pro";font-style:normal;font-weight:400;font-display:block;src:url("<?php echo esc_url($font_base . '/bvp-400.woff2'); ?>") format("woff2")}
@font-face{font-family:"Be Vietnam Pro";font-style:normal;font-weight:500;font-display:block;src:url("<?php echo esc_url($font_base . '/bvp-500.woff2'); ?>") format("woff2")}
@font-face{font-family:"Be Vietnam Pro";font-style:normal;font-weight:600;font-display:block;src:url("<?php echo esc_url($font_base . '/bvp-600.woff2'); ?>") format("woff2")}
@font-face{font-family:"Be Vietnam Pro";font-style:normal;font-weight:700;font-display:block;src:url("<?php echo esc_url($font_base . '/bvp-700.woff2'); ?>") format("woff2")}
</style>
<script id="apda-login-theme-init">
(function(){
  try {
    var m = document.cookie.match(/(?:^|;\s*)apda_theme=(light|dark)(?:;|$)/);
    var t = m ? m[1] : (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
    document.documentElement.setAttribute('data-apda-theme', t);
  } catch (e) {}
})();
</script>
<style id="apda-login-brand-css">
:root{--apda-bg:#f4f7fb;--apda-card:#ffffff;--apda-ink:#16202a;--apda-muted:#596677;--apda-line:#d8e1ec;--apda-accent:#045fb0;--apda-accent-hover:#034c8c;--apda-input-bg:#ffffff}
html[data-apda-theme="dark"]{--apda-bg:#10151d;--apda-card:#19212c;--apda-ink:#e5ebf4;--apda-muted:#aebccc;--apda-line:#3c4a5b;--apda-accent:#045fb0;--apda-accent-hover:#0b6ec7;--apda-input-bg:#10151d}
body.login{background:var(--apda-bg);color:var(--apda-ink);font-family:"Be Vietnam Pro",-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;min-height:100vh;display:flex;flex-direction:column;justify-content:center;padding:24px 16px;box-sizing:border-box}
body.login #login{width:100%;max-width:400px;margin:0 auto;padding:0 !important}
body.login h1{margin:0 0 18px}
body.login h1 a{background-image:url("<?php echo esc_url(ApdaBrandChrome::LOGO_LG); ?>") !important;background-size:56px 56px !important;background-position:center top !important;background-repeat:no-repeat !important;width:auto !important;height:auto !important;padding-top:68px !important;text-indent:0 !important;font-size:22px !important;font-weight:700 !important;line-height:1.25 !important;color:var(--apda-ink) !important;text-align:center !important;margin:0 auto 4px !important;letter-spacing:-.015em;display:block;text-decoration:none}
body.login form{background:var(--apda-card) !important;border:1px solid var(--apda-line) !important;border-radius:12px !important;box-shadow:0 8px 28px rgba(9,34,59,.08) !important;padding:24px !important;margin-top:0 !important}
html[data-apda-theme="dark"] body.login form{box-shadow:0 12px 32px rgba(0,0,0,.4) !important}
body.login label{color:var(--apda-ink);font-size:13px;font-weight:600;margin-bottom:6px;display:inline-block}
body.login input[type="text"],
body.login input[type="password"],
body.login input[type="email"]{background:var(--apda-input-bg) !important;color:var(--apda-ink) !important;border:1px solid var(--apda-line) !important;border-radius:8px !important;padding:9px 12px !important;font-size:15px !important;box-shadow:none !important;transition:border-color .14s ease,box-shadow .14s ease}
body.login input[type="text"]:focus,
body.login input[type="password"]:focus,
body.login input[type="email"]:focus{border-color:var(--apda-accent) !important;box-shadow:0 0 0 3px rgba(4,95,176,.22) !important;outline:none}
body.login .wp-pwd .button.wp-hide-pw{color:var(--apda-muted);top:2px;right:2px}
body.login .c4wp_captcha_field{margin:12px 0 14px !important;display:flex;justify-content:center}
body.login .forgetmenot{margin:6px 0 14px !important;float:none !important}
body.login .forgetmenot label{font-weight:500;color:var(--apda-muted)}
body.login p.submit{margin:0 !important;float:none !important}
body.login .button-primary{width:100% !important;float:none !important;background:var(--apda-accent) !important;border:1px solid var(--apda-accent) !important;border-radius:8px !important;padding:10px 16px !important;height:auto !important;line-height:1.3 !important;font-size:15px !important;font-weight:600 !important;color:#fff !important;text-shadow:none !important;box-shadow:none !important;transition:background-color .14s ease,opacity .14s ease}
body.login .button-primary:hover,
body.login .button-primary:focus{background:var(--apda-accent-hover) !important;border-color:var(--apda-accent-hover) !important}
body.login .button-primary.disabled,
body.login .button-primary[disabled]{opacity:.55 !important;cursor:not-allowed}
body.login #nav,
body.login #backtoblog{text-align:center !important;padding:0 !important;margin:14px 0 0 !important;font-size:13px}
body.login #nav a,
body.login #backtoblog a{color:var(--apda-muted) !important;text-decoration:none}
body.login #nav a:hover,
body.login #backtoblog a:hover{color:var(--apda-accent) !important;text-decoration:underline}
html[data-apda-theme="dark"] body.login #nav a:hover,
html[data-apda-theme="dark"] body.login #backtoblog a:hover{color:#8bc4ff !important}
body.login .message,
body.login .notice,
body.login #login_error{background:var(--apda-card) !important;color:var(--apda-ink) !important;border-radius:8px !important;border:1px solid var(--apda-line) !important;border-left-width:4px !important;box-shadow:none !important;margin-bottom:14px !important}
body.login #login_error{border-left-color:#d63638 !important}
body.login .message{border-left-color:var(--apda-accent) !important}
body.login .language-switcher{display:none !important}
@media (max-width:420px){
  body.login form{padding:20px 16px !important}
  body.login .c4wp_captcha_field{transform:scale(.92);transform-origin:center}
}
</style>
<?php
});

add_action('login_footer', function () {
    if (ApdaBrandChrome::is_standings_login_redirect()) {
        ?>
<script>
(function(){
  var a = document.querySelector('#backtoblog a');
  if (a) {
    a.href = 'https://results.apda.online/';
    a.textContent = '\u2190 Back to APDA Standings';
  }
})();
</script>
<?php
    }
});
