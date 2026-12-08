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
                $by_parent[$parent][] = array(
                    'id'     => $id,
                    'title'  => (string) $item->title,
                    'url'    => (string) $item->url,
                    'target' => (string) $item->target,
                    'noPjax' => false,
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
          $has_kids  = !empty($item['children']);
          $flat_kids = $has_kids ? self::flatten_children($item['children'], false) : array();
          $no_pjax   = !empty($item['noPjax']) ? ' data-no-pjax="1"' : '';
          $tgt       = !empty($item['target']) ? ' target="' . esc_attr($item['target']) . '"' : '';
      ?>
        <li class="menu-item apda-nav-item<?php echo $has_kids ? ' has-dropdown' : ''; ?><?php echo $is_curr ? ' current-menu-item' : ''; ?>">
          <?php if ($has_kids): ?>
            <a class="apda-nav-link" href="<?php echo esc_url($item['url']); ?>"<?php echo $no_pjax . $tgt; ?>>
              <span><?php echo esc_html($item['title']); ?></span>
              <svg class="apda-nav-caret" width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg>
            </a>
            <div class="apda-dropdown-menu">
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
    <button type="button" id="apda-theme-toggle" class="apda-theme-btn" aria-label="Toggle dark mode" title="Switch appearance">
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
          <div class="apda-dr-sub">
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
    }
}

// 0. Hide the frontend WordPress Admin Bar (staff/admin tools live cleanly inside the unified Admin nav dropdown).
add_filter('show_admin_bar', function ($show) {
    return is_admin() ? $show : false;
}, 1000);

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
    if (saved) {
      localStorage.setItem('darkmode', saved);
      document.documentElement.setAttribute('data-darkmode', saved);
    } else {
      var local = localStorage.getItem('darkmode');
      if (local === 'dark' || local === 'light') {
        document.documentElement.setAttribute('data-darkmode', local);
      } else if (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) {
        document.documentElement.setAttribute('data-darkmode', 'dark');
      }
    }
  } catch (e) {}
})();
</script>
<?php
}, 1);

// 2. Pixel-Identical Unified Nav CSS + Complete APDA Slate-Navy Dark Mode (priority 999).
add_action('wp_head', function () {
    if (is_admin() || is_customize_preview()) {
        return;
    }
    ?>
<style id="apda-unified-chrome-css">
:root{
  --apda-nav-bg:#045fb0;
  --apda-nav-border:rgba(255,255,255,.14);
  --apda-font:"Be Vietnam Pro",-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;
}
html[data-darkmode="dark"]{
  --apda-nav-bg:#172e49;
  --apda-nav-border:rgba(255,255,255,.12);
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

/* =====================================================================
   PIXEL-IDENTICAL UNIFIED SINGLE HEADER BAR (exact twin of results.apda.online)
   ===================================================================== */
#masthead{
  margin:0 !important;
  padding:0 !important;
  border:0 !important;
  background:transparent !important;
}
.apda-unified-nav{
  background:var(--apda-nav-bg);
  border-bottom:1px solid var(--apda-nav-border);
  box-shadow:0 2px 10px rgba(9,34,59,.14);
  font-family:var(--apda-font);
  letter-spacing:0;
  height:54px;
  min-height:54px;
  padding:0 16px;
  display:flex;
  align-items:center;
  justify-content:space-between;
  gap:8px;
  flex-wrap:nowrap;
  box-sizing:border-box;
  position:relative;
  z-index:1040;
}
.apda-unified-nav *{
  box-sizing:border-box;
}
.apda-nav-left{
  display:flex;
  align-items:center;
  gap:6px;
  flex:0 0 auto;
  min-width:0;
}
.apda-nav-toggler{
  display:none;
  width:34px;
  height:34px;
  padding:0;
  border-radius:8px;
  border:1px solid rgba(255,255,255,.28);
  background:rgba(255,255,255,.08);
  color:#fff;
  align-items:center;
  justify-content:center;
  flex:0 0 auto;
  cursor:pointer;
  transition:background-color .14s ease;
}
.apda-nav-toggler:hover{
  background:rgba(255,255,255,.18);
}
.apda-nav-toggler svg{
  width:18px;
  height:18px;
  display:block;
  stroke:currentColor;
}
.apda-brand-home{
  display:inline-flex;
  align-items:center;
  gap:7px;
  color:#fff !important;
  font-size:15px;
  font-weight:700;
  line-height:1;
  text-decoration:none !important;
  white-space:nowrap;
}
.apda-brand-home:hover{
  opacity:.92;
  color:#fff !important;
}
.apda-nav-crest{
  width:24px !important;
  height:24px !important;
  min-width:24px !important;
  max-width:24px !important;
  max-height:24px !important;
  border-radius:5px;
  background:#fff;
  padding:2px;
  object-fit:contain;
  display:block;
  flex:0 0 auto;
}
.apda-pillar-bar{
  display:inline-flex;
  align-items:center;
  gap:2px;
  margin-left:2px;
}
.apda-pillar-link{
  display:inline-flex;
  align-items:center;
  padding:6px 10px;
  border-radius:7px;
  font-size:13.5px;
  font-weight:600;
  line-height:1.15;
  color:rgba(255,255,255,.84) !important;
  text-decoration:none !important;
  white-space:nowrap;
  transition:background-color .14s ease,color .14s ease;
}
.apda-pillar-link:hover{
  color:#fff !important;
  background:rgba(255,255,255,.12);
}
.apda-pillar-link.is-active{
  color:#fff !important;
  background:rgba(255,255,255,.2);
}
.apda-nav-sep{
  width:1px;
  height:18px;
  background:rgba(255,255,255,.24);
  margin:0 4px;
  flex:0 0 auto;
}

/* Desktop inline nav + dropdown cards + compact search */
.apda-desktop-nav{
  display:flex;
  align-items:center;
  justify-content:space-between;
  gap:8px;
  flex:1 1 auto;
  min-width:0;
}
.apda-nav-menu{
  display:flex;
  align-items:center;
  gap:2px;
  margin:0 auto 0 0;
  padding:0;
  list-style:none;
}
.apda-nav-item{
  position:relative;
  margin:0;
  padding:0;
}
.apda-nav-link{
  display:inline-flex;
  align-items:center;
  gap:4px;
  padding:7px 9px;
  border-radius:7px;
  font-size:13.5px;
  font-weight:600;
  line-height:1.2;
  color:rgba(255,255,255,.88) !important;
  text-decoration:none !important;
  white-space:nowrap;
  transition:background-color .14s ease,color .14s ease;
}
.apda-nav-link:hover,
.apda-nav-item.current-menu-item > .apda-nav-link,
.apda-nav-item.is-open > .apda-nav-link{
  color:#fff !important;
  background:rgba(255,255,255,.14);
}
.apda-nav-caret{
  opacity:.78;
  flex:0 0 auto;
}
.apda-dropdown-menu{
  display:none;
  position:absolute;
  top:calc(100% + 6px);
  left:0;
  min-width:210px;
  max-height:75vh;
  overflow-y:auto;
  background:#fff;
  border:1px solid #d8e1ec;
  border-radius:10px;
  box-shadow:0 12px 28px rgba(9,34,59,.18);
  padding:6px;
  z-index:1060;
}
.apda-nav-item:last-child .apda-dropdown-menu{
  left:auto;
  right:0;
}
.apda-nav-item.has-dropdown:hover > .apda-dropdown-menu,
.apda-nav-item.has-dropdown:focus-within > .apda-dropdown-menu,
.apda-nav-item.is-open > .apda-dropdown-menu{
  display:block;
}
.apda-dropdown-item{
  display:block;
  padding:8px 12px;
  border-radius:6px;
  font-size:13.5px;
  font-weight:500;
  line-height:1.3;
  color:#16202a !important;
  text-decoration:none !important;
  white-space:nowrap;
}
.apda-dropdown-item.is-nested{
  padding-left:22px;
  font-size:13px;
  color:#596677 !important;
}
.apda-dropdown-item:hover{
  background:#edf3fa;
  color:#045fb0 !important;
}
html[data-darkmode="dark"] .apda-dropdown-menu{
  background:#19212c;
  border-color:#3c4a5b;
  box-shadow:0 14px 32px rgba(0,0,0,.45);
}
html[data-darkmode="dark"] .apda-dropdown-item{
  color:#e5ebf4 !important;
}
html[data-darkmode="dark"] .apda-dropdown-item.is-nested{
  color:#aebccc !important;
}
html[data-darkmode="dark"] .apda-dropdown-item:hover{
  background:#2a3848;
  color:#8bc4ff !important;
}
.apda-desktop-search{
  display:flex;
  align-items:center;
  gap:5px;
  flex:0 1 195px;
  min-width:135px;
  margin:0;
}
.apda-desktop-search input{
  flex:1 1 0;
  min-width:0;
  height:32px;
  padding:0 10px !important;
  border-radius:6px !important;
  border:1px solid rgba(255,255,255,.22) !important;
  background:rgba(255,255,255,.14) !important;
  color:#fff !important;
  font-family:var(--apda-font);
  font-size:13px;
  outline:none;
}
.apda-desktop-search input::placeholder{
  color:rgba(255,255,255,.72);
}
.apda-desktop-search input:focus{
  background:rgba(255,255,255,.22) !important;
  border-color:rgba(255,255,255,.48) !important;
}
.apda-desktop-search button{
  height:32px;
  padding:0 10px;
  border-radius:6px;
  border:1px solid rgba(255,255,255,.3);
  background:transparent;
  color:#fff;
  font-family:var(--apda-font);
  font-size:12.5px;
  font-weight:600;
  cursor:pointer;
  white-space:nowrap;
}
.apda-desktop-search button:hover{
  background:rgba(255,255,255,.16);
}

/* Right-side unified controls: Theme toggle (Moon in dark, Sun in light — matches Standings!) + Account pill */
.apda-hdr-right{
  display:flex;
  align-items:center;
  gap:8px;
  flex:0 0 auto;
}
.apda-theme-btn{
  width:32px;
  height:32px;
  min-width:32px;
  border-radius:999px;
  background:rgba(255,255,255,.14);
  border:1px solid rgba(255,255,255,.26);
  color:#fff;
  display:inline-flex;
  align-items:center;
  justify-content:center;
  padding:0;
  cursor:pointer;
  transition:background-color .14s ease;
}
.apda-theme-btn:hover{
  background:rgba(255,255,255,.24);
}
.apda-theme-btn svg{
  width:16px;
  height:16px;
  display:block;
  stroke:currentColor;
}
/* Sun in light mode, Moon in dark mode — matches results.apda.online _theme_picker.html */
.apda-theme-btn .apda-ico-sun{display:block}
.apda-theme-btn .apda-ico-moon{display:none}
html[data-darkmode="dark"] .apda-theme-btn .apda-ico-sun{display:none}
html[data-darkmode="dark"] .apda-theme-btn .apda-ico-moon{display:block}

.apda-hdr-auth{
  display:inline-flex;
  align-items:center;
  gap:7px;
  flex:0 0 auto;
}
.apda-hdr-user{
  display:inline-flex;
  align-items:center;
  gap:6px;
  color:#fff !important;
  text-decoration:none !important;
  font-size:13px;
  font-weight:600;
  max-width:140px;
  overflow:hidden;
  text-overflow:ellipsis;
  white-space:nowrap;
}
.apda-hdr-user:hover{
  opacity:.92;
}
.apda-hdr-avatar{
  width:26px;
  height:26px;
  border-radius:999px;
  background:rgba(255,255,255,.2);
  border:1px solid rgba(255,255,255,.38);
  color:#fff;
  font-size:12px;
  font-weight:700;
  display:inline-flex;
  align-items:center;
  justify-content:center;
  flex:0 0 auto;
}
.apda-hdr-btn{
  display:inline-flex;
  align-items:center;
  padding:5px 11px;
  border-radius:999px;
  font-size:12.5px;
  font-weight:600;
  line-height:1.2;
  color:#fff !important;
  background:rgba(255,255,255,.16);
  border:1px solid rgba(255,255,255,.32);
  text-decoration:none !important;
  white-space:nowrap;
  transition:background-color .14s ease;
}
.apda-hdr-btn:hover{
  background:rgba(255,255,255,.26);
}

@media (max-width:1249.98px){
  .apda-hdr-username{display:none !important}
}

/* =====================================================================
   MOBILE BAR & SLIDE-OUT DRAWER (< 992px) — EXACT TWIN OF results.apda.online
   ===================================================================== */
#apda-mobile-backdrop{
  display:none;
  position:fixed;
  inset:0;
  background:rgba(0,0,0,.45);
  z-index:100040;
}
#apda-mobile-backdrop.is-open{
  display:block;
}
#apda-mobile-drawer{
  position:fixed;
  inset:0 auto 0 0;
  width:min(336px,calc(100vw - 48px));
  height:100vh;
  height:100dvh;
  display:flex;
  flex-direction:column;
  justify-content:flex-start;
  align-items:stretch;
  gap:12px;
  padding:0 16px 20px;
  margin:0;
  background:var(--apda-nav-bg);
  color:#fff;
  font-family:var(--apda-font);
  font-size:16px;
  border-top-right-radius:24px;
  border-bottom-right-radius:24px;
  box-shadow:4px 0 18px rgba(0,0,0,.32);
  overflow-y:auto;
  -webkit-overflow-scrolling:touch;
  transform:translateX(-104%);
  transition:transform 160ms cubic-bezier(.33,1,.68,1);
  pointer-events:none;
  visibility:hidden;
  z-index:100050;
  box-sizing:border-box;
}
#apda-mobile-drawer *{box-sizing:border-box}
#apda-mobile-drawer.is-open{
  transform:translateX(0);
  pointer-events:auto;
  visibility:visible;
}
#apda-mobile-drawer .apda-dr-head{
  display:flex;
  align-items:center;
  justify-content:space-between;
  gap:10px;
  padding:14px 0 12px;
  border-bottom:1px solid rgba(255,255,255,.16);
  flex:0 0 auto;
}
#apda-mobile-drawer .apda-dr-brand{
  display:inline-flex;
  align-items:center;
  gap:8px;
  color:#fff !important;
  font-size:16px;
  font-weight:700;
  text-decoration:none !important;
}
#apda-mobile-drawer .apda-dr-close{
  width:34px;
  height:34px;
  border-radius:8px;
  border:1px solid rgba(255,255,255,.28);
  background:rgba(255,255,255,.1);
  color:#fff;
  font-size:22px;
  line-height:1;
  display:inline-flex;
  align-items:center;
  justify-content:center;
  padding:0;
  cursor:pointer;
}
#apda-mobile-drawer .apda-dr-close:hover{background:rgba(255,255,255,.2)}
#apda-mobile-drawer .apda-dr-list{
  display:flex;
  flex-direction:column;
  gap:6px;
  margin:0;
  padding:0;
  list-style:none;
  flex:0 0 auto;
}
#apda-mobile-drawer .apda-dr-link,
#apda-mobile-drawer .apda-dr-toggle{
  display:flex;
  align-items:center;
  justify-content:space-between;
  gap:10px;
  width:100%;
  padding:12px 16px;
  font-family:var(--apda-font);
  font-size:16px;
  font-weight:600;
  line-height:1.3;
  color:#fff !important;
  background:transparent;
  border:0;
  border-radius:8px;
  text-decoration:none !important;
  text-align:left;
  cursor:pointer;
  transition:background-color 140ms ease;
}
#apda-mobile-drawer .apda-dr-link:hover,
#apda-mobile-drawer .apda-dr-toggle:hover{
  background:rgba(255,255,255,.12);
}
#apda-mobile-drawer .apda-dr-chev{
  width:15px;
  height:15px;
  flex:0 0 auto;
  opacity:.72;
  transition:transform 140ms ease;
}
#apda-mobile-drawer .apda-dr-group.is-open > .apda-dr-toggle .apda-dr-chev{
  transform:rotate(180deg);
}
#apda-mobile-drawer .apda-dr-sub{
  display:none;
  flex-direction:column;
  gap:2px;
  padding:8px;
  margin:4px 0 6px;
  background:rgba(0,0,0,.18);
  border-radius:12px;
}
#apda-mobile-drawer .apda-dr-group.is-open > .apda-dr-sub{display:flex}
#apda-mobile-drawer .apda-dr-sublink{
  display:block;
  padding:11px 15px;
  font-size:15px;
  font-weight:500;
  line-height:1.35;
  color:rgba(255,255,255,.95) !important;
  border-radius:8px;
  text-decoration:none !important;
}
#apda-mobile-drawer .apda-dr-sublink.is-nested{
  padding-left:26px;
  font-size:14px;
  color:rgba(255,255,255,.84) !important;
}
#apda-mobile-drawer .apda-dr-sublink:hover{background:rgba(255,255,255,.12)}
#apda-mobile-drawer .apda-dr-search{
  display:flex;
  flex-direction:column;
  gap:8px;
  margin:8px 0;
  flex:0 0 auto;
}
#apda-mobile-drawer .apda-dr-search input{
  width:100%;
  padding:10px 14px;
  border-radius:8px;
  border:1px solid rgba(255,255,255,.26) !important;
  background:rgba(0,0,0,.22) !important;
  color:#fff !important;
  font-family:var(--apda-font);
  font-size:16px;
  outline:none;
}
#apda-mobile-drawer .apda-dr-search input::placeholder{color:rgba(255,255,255,.72)}
#apda-mobile-drawer .apda-dr-search button{
  width:100%;
  padding:10px 14px;
  border-radius:8px;
  border:1px solid rgba(255,255,255,.45);
  background:transparent;
  color:#fff;
  font-family:var(--apda-font);
  font-size:16px;
  font-weight:600;
  cursor:pointer;
}
#apda-mobile-drawer .apda-dr-search button:hover{background:rgba(255,255,255,.14)}
#apda-mobile-drawer .apda-dr-auth{
  margin-top:auto;
  padding-top:12px;
  border-top:1px solid rgba(255,255,255,.16);
  flex:0 0 auto;
}
#apda-mobile-drawer .apda-dr-auth-btn{
  display:flex;
  align-items:center;
  justify-content:center;
  width:100%;
  padding:11px 16px;
  border-radius:8px;
  background:rgba(255,255,255,.14);
  border:1px solid rgba(255,255,255,.26);
  color:#fff !important;
  font-size:15px;
  font-weight:600;
  text-decoration:none !important;
}
#apda-mobile-drawer .apda-dr-auth-btn:hover{background:rgba(255,255,255,.22)}

@media (min-width:992px){
  #apda-mobile-drawer,
  #apda-mobile-backdrop{display:none !important}
}
@media (max-width:991.98px){
  .apda-unified-nav{
    height:52px;
    min-height:52px;
    padding:0 10px;
    gap:6px;
  }
  .apda-nav-toggler{display:inline-flex}
  .apda-desktop-nav,
  .apda-brand-text,
  .apda-nav-sep{display:none !important}
  .apda-pillar-link{
    padding:5px 8px;
    font-size:13px;
  }
}
@media (max-width:480px){
  .apda-hdr-btn-logout{display:none !important}
  .apda-pillar-link{padding:5px 7px;font-size:12.5px}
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

// 3. Minimal interactive wiring for server-rendered theme toggle & slide-out drawer (ZERO DOM mutation on load!).
add_action('wp_footer', function () {
    if (is_admin() || is_customize_preview()) {
        return;
    }
    ?>
<script id="apda-unified-header-init">
(function(){
  function writeCookie(val){
    try {
      var host = location.hostname || '';
      var dom = (host === 'apda.online' || host.slice(-12) === '.apda.online') ? '; domain=.apda.online' : '';
      var sec = location.protocol === 'https:' ? '; Secure' : '';
      document.cookie = 'apda_theme=' + val + dom + '; path=/; max-age=31536000; SameSite=Lax' + sec;
    } catch (e) {}
  }

  var toggleBtn = document.getElementById('apda-mobile-toggle');
  var closeBtn  = document.getElementById('apda-mobile-close');
  var drawer    = document.getElementById('apda-mobile-drawer');
  var backdrop  = document.getElementById('apda-mobile-backdrop');
  var themeBtn  = document.getElementById('apda-theme-toggle');

  function setDrawer(open){
    if (!drawer || !backdrop) return;
    drawer.classList.toggle('is-open', open);
    backdrop.classList.toggle('is-open', open);
    if (toggleBtn) toggleBtn.setAttribute('aria-expanded', String(open));
  }

  if (toggleBtn) {
    toggleBtn.addEventListener('click', function(){
      setDrawer(!drawer.classList.contains('is-open'));
    });
  }
  if (closeBtn) {
    closeBtn.addEventListener('click', function(){ setDrawer(false); });
  }
  if (backdrop) {
    backdrop.addEventListener('click', function(){ setDrawer(false); });
  }
  document.addEventListener('keydown', function(e){
    if (e.key === 'Escape' && drawer && drawer.classList.contains('is-open')) {
      setDrawer(false);
    }
  });
  if (drawer) {
    drawer.querySelectorAll('.apda-dr-toggle').forEach(function(btn){
      btn.addEventListener('click', function(){
        var grp = btn.closest('.apda-dr-group');
        if (!grp) return;
        var open = grp.classList.toggle('is-open');
        btn.setAttribute('aria-expanded', String(open));
      });
    });
  }
  if (themeBtn) {
    themeBtn.addEventListener('click', function(){
      var isDark = document.documentElement.getAttribute('data-darkmode') === 'dark';
      var next = isDark ? 'light' : 'dark';
      document.documentElement.setAttribute('data-darkmode', next);
      try { localStorage.setItem('darkmode', next); } catch (e) {}
      writeCookie(next);
    });
  }
  document.addEventListener('apda:site-pjax-swapped', function(){
    setDrawer(false);
  });
})();
</script>
<?php
}, 99);

// 4. Brand the shared WordPress / APDA Account login screen.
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
