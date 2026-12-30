/* APDA Site-Wide Zero-Dependency PJAX & Mobile/Desktop Preloader
 * Swaps content between #masthead and #colophon inside #page (preserving header, nav, CSS, JS, footer).
 * Pre-parses prefetched HTML in memory for ~14-20 ms pointerdown/tap swaps with 1-vCPU AbortController priority.
 */
(function () {
    'use strict';

    if (window.__apdaSitePjaxInit) return;
    if (!window.history || !window.history.pushState || !window.fetch || !window.DOMParser) return;
    if (document.getElementById('af-wrapper')) return; // Never run on forum pages.

    var pageEl = document.getElementById('page');
    var headerEl = document.getElementById('masthead');
    var footerEl = document.getElementById('colophon');
    var mainEl = document.getElementById('main');
    if (!pageEl || !headerEl || !footerEl || !mainEl) return;

    window.__apdaSitePjaxInit = true;

    var CACHE_TTL_MS = 60000;
    var CACHE_MAX_ENTRIES = 24;
    var PREFETCH_MAX_CONCURRENT = 1;
    var IDLE_PRELOAD_LIMIT = 6;
    var POINTERDOWN_DEDUPE_MS = 800;

    var BLOCKED_PREFIXES = [
        '/forum', '/wp-admin', '/wp-login', '/wp-json', '/wp-cron', '/xmlrpc',
        '/oauth', '/login', '/logout', '/register', '/registration',
        '/password', '/lost-password', '/account', '/profile', '/my-profile',
        '/submissions', '/subscriptions', '/captcha', '/mailpoet',
        '/submit-new-blog-post', '/search-users', '/user-blogs', '/all-groups',
        '/default-user-group', '/users', '/feed', '/schedule'
    ];
    var OPAQUE_LOGIN_RE = /^\/[a-f0-9]{10,}(?:\/|$)/i;
    var FILE_EXT_RE = /\.(pdf|zip|gz|tar|png|jpe?g|gif|webp|svg|ico|css|js|xml|json|txt|csv|docx?|xlsx?|pptx?|mp[34]|mov|ics)$/i;

    var pageCache = new Map();     // canonicalUrl -> { title, bodyClass, navActiveHrefs, nodesHtml, fetchedAt }
    var historyCache = new Map();  // canonicalUrl -> { title, bodyClass, navActiveHrefs, nodesHtml, scrollY, storedAt }
    var inflight = new Map();      // canonicalUrl -> { promise, controller, isIdle }
    var prefetchQueue = [];
    var activePrefetches = 0;
    var activeNavToken = 0;
    var lastPointerSwap = { url: '', at: 0 };
    var displayedUrl = canonicalize(window.location.href);

    // Record existing stylesheet & script signatures so we fall back if a target page requires extra page-specific assets.
    var loadedStyleIds = new Set();
    var loadedScriptSrcs = new Set();
    document.querySelectorAll('link[rel="stylesheet"][id]').forEach(function (el) {
        loadedStyleIds.add(el.id);
    });
    document.querySelectorAll('script[src]').forEach(function (el) {
        try {
            var u = new URL(el.getAttribute('src'), window.location.href);
            loadedScriptSrcs.add(u.origin + u.pathname);
        } catch (e) {}
    });

    function canonicalize(rawHref) {
        try {
            var u = new URL(rawHref, window.location.href);
            if (u.origin !== window.location.origin) return null;
            if (u.protocol !== 'http:' && u.protocol !== 'https:') return null;
            var path = u.pathname || '/';
            var lower = path.toLowerCase();
            if (FILE_EXT_RE.test(lower) || OPAQUE_LOGIN_RE.test(lower)) return null;
            for (var i = 0; i < BLOCKED_PREFIXES.length; i++) {
                var pfx = BLOCKED_PREFIXES[i];
                if (lower === pfx || lower.indexOf(pfx + '/') === 0) return null;
            }
            if (u.search) {
                var sl = u.search.toLowerCase();
                if (sl.indexOf('_wpnonce') !== -1 || sl.indexOf('preview=') !== -1 ||
                    sl.indexOf('action=') !== -1 || sl.indexOf('logout') !== -1 ||
                    sl.indexOf('s=') !== -1 || sl.indexOf('customize_') !== -1 ||
                    sl.indexOf('mailpoet') !== -1 || sl.indexOf('feed=') !== -1 ||
                    sl.indexOf('redirect_to=') !== -1 || sl.indexOf('apda_sso=') !== -1 ||
                    sl.indexOf('login=') !== -1) {
                    return null;
                }
            }
            return u.origin + path + u.search;
        } catch (e) {
            return null;
        }
    }

    function isEligibleAnchor(a) {
        if (!a || a.tagName !== 'A') return null;
        if (a.hasAttribute('download') || a.hasAttribute('data-no-pjax')) return null;
        var target = (a.getAttribute('target') || '').toLowerCase();
        if (target && target !== '_self') return null;
        if (a.closest('#wpadminbar')) return null;
        var raw = a.getAttribute('href');
        if (!raw || raw.charAt(0) === '#' || raw.indexOf('javascript:') === 0 || raw.indexOf('mailto:') === 0 || raw.indexOf('tel:') === 0) {
            return null;
        }
        var canon = canonicalize(a.href);
        if (!canon) return null;
        // Skip same-page hash jumps.
        var curCanon = canonicalize(window.location.href);
        try {
            var u = new URL(a.href, window.location.href);
            if (canon === curCanon && u.hash) return null;
        } catch (e) {}
        return canon;
    }

    function trimMap(map, maxEntries) {
        while (map.size > maxEntries) {
            var firstKey = map.keys().next().value;
            map.delete(firstKey);
        }
    }

    function getCached(url) {
        var entry = pageCache.get(url);
        if (!entry) return null;
        if ((Date.now() - entry.fetchedAt) > CACHE_TTL_MS) {
            pageCache.delete(url);
            return null;
        }
        return entry;
    }

    function extractBetweenHeaderAndFooter(pageNode, headerNode, footerNode) {
        var parts = [];
        var cursor = headerNode.nextSibling;
        while (cursor && cursor !== footerNode) {
            if (cursor.nodeType === 1) {
                parts.push(cursor.outerHTML);
            }
            cursor = cursor.nextSibling;
        }
        return parts.join('');
    }

    function extractActiveNavHrefs(headerNode) {
        var set = new Set();
        if (!headerNode) return set;
        headerNode.querySelectorAll('li.current-menu-item > a, li.current_page_item > a, li.is-current > a').forEach(function (a) {
            var c = canonicalize(a.href);
            if (c) set.add(c);
        });
        return set;
    }

    function findAdminMenu(headerNode, kind) {
        if (!headerNode) return null;
        var marked = headerNode.querySelector('[data-apda-admin-menu="' + kind + '"]');
        if (marked) return marked;
        var sel = kind === 'mobile' ? '.apda-dr-sub' : '.apda-dropdown-menu';
        var nodes = headerNode.querySelectorAll(sel);
        for (var i = 0; i < nodes.length; i++) {
            if (nodes[i].querySelector('a[href*="/wp-admin/"]')) return nodes[i];
        }
        return null;
    }

    function extractAdminMenus(headerNode) {
        if (!headerNode) return null;
        var desktop = findAdminMenu(headerNode, 'desktop');
        var mobile = findAdminMenu(headerNode, 'mobile');
        var authDesktop = headerNode.querySelector('.apda-hdr-auth');
        var authMobile = headerNode.querySelector('.apda-dr-auth');
        return {
            desktop: desktop ? desktop.innerHTML : null,
            mobile: mobile ? mobile.innerHTML : null,
            authDesktop: authDesktop ? authDesktop.innerHTML : null,
            authMobile: authMobile ? authMobile.innerHTML : null
        };
    }

    function syncAdminMenus(adminMenus) {
        if (!adminMenus) return;
        var h = document.getElementById('masthead');
        if (!h) return;
        if (typeof adminMenus.desktop === 'string') {
            var desktop = findAdminMenu(h, 'desktop');
            if (desktop) desktop.innerHTML = adminMenus.desktop;
        }
        if (typeof adminMenus.mobile === 'string') {
            var mobile = findAdminMenu(h, 'mobile');
            if (mobile) mobile.innerHTML = adminMenus.mobile;
        }
        if (typeof adminMenus.authDesktop === 'string') {
            var authDesktop = h.querySelector('.apda-hdr-auth');
            if (authDesktop) authDesktop.innerHTML = adminMenus.authDesktop;
        }
        if (typeof adminMenus.authMobile === 'string') {
            var authMobile = h.querySelector('.apda-dr-auth');
            if (authMobile) authMobile.innerHTML = adminMenus.authMobile;
        }
    }

    function captureCurrentToHistory() {
        var curUrl = canonicalize(window.location.href);
        if (!curUrl) return;
        var p = document.getElementById('page');
        var h = document.getElementById('masthead');
        var f = document.getElementById('colophon');
        if (!p || !h || !f) return;
        historyCache.set(curUrl, {
            title: document.title,
            bodyClass: document.body.className,
            navActiveHrefs: extractActiveNavHrefs(h),
            adminMenus: extractAdminMenus(h),
            nodesHtml: extractBetweenHeaderAndFooter(p, h, f),
            scrollY: window.scrollY || window.pageYOffset || 0,
            storedAt: Date.now()
        });
        trimMap(historyCache, CACHE_MAX_ENTRIES);
    }

    function parsePageHtml(html, expectedUrl) {
        var parser = new DOMParser();
        var doc = parser.parseFromString(html, 'text/html');
        if (!doc || !doc.body) return null;
        if (doc.getElementById('af-wrapper')) return null;

        var p = doc.getElementById('page');
        var h = doc.getElementById('masthead');
        var f = doc.getElementById('colophon');
        var m = doc.getElementById('main');
        if (!p || !h || !f || !m) return null;

        // If target page loads an unfamiliar stylesheet or external script, fall back cleanly to full load.
        var styleOk = true;
        doc.querySelectorAll('link[rel="stylesheet"][id]').forEach(function (el) {
            if (!loadedStyleIds.has(el.id)) styleOk = false;
        });
        if (!styleOk) return null;

        var scriptOk = true;
        doc.querySelectorAll('script[src]').forEach(function (el) {
            try {
                var u = new URL(el.getAttribute('src'), expectedUrl);
                if (u.pathname.indexOf('/cdn-cgi/') === 0) return;
                if (!loadedScriptSrcs.has(u.origin + u.pathname)) scriptOk = false;
            } catch (e) {}
        });
        if (!scriptOk) return null;

        var nodesHtml = extractBetweenHeaderAndFooter(p, h, f);
        if (!nodesHtml) return null;

        // Pre-parse the content nodes into a detached template so swap is synchronous and zero-parse.
        var tpl = document.createElement('template');
        tpl.innerHTML = nodesHtml;

        return {
            title: doc.title || document.title,
            bodyClass: doc.body.className || '',
            navActiveHrefs: extractActiveNavHrefs(h),
            adminMenus: extractAdminMenus(h),
            nodesHtml: nodesHtml,
            template: tpl,
            fetchedAt: Date.now()
        };
    }

    function fetchPage(url, isIdle) {
        var cached = getCached(url);
        if (cached) return Promise.resolve(cached);

        var existing = inflight.get(url);
        if (existing) {
            if (!isIdle) existing.isIdle = false;
            return existing.promise;
        }

        var controller = typeof AbortController === 'function' ? new AbortController() : null;
        var req = {
            controller: controller,
            isIdle: !!isIdle,
            promise: null
        };

        var opts = {
            method: 'GET',
            credentials: 'same-origin',
            headers: { 'X-APDA-Site-Pjax': '1' }
        };
        if (controller) opts.signal = controller.signal;

        req.promise = fetch(url, opts).then(function (resp) {
            if (!resp || !resp.ok || resp.status !== 200) return null;
            var ct = (resp.headers.get('content-type') || '').toLowerCase();
            if (ct.indexOf('text/html') === -1) return null;
            if (resp.url) {
                var finalCanon = canonicalize(resp.url);
                if (!finalCanon) return null;
            }
            return resp.text().then(function (html) {
                var parsed = parsePageHtml(html, resp.url || url);
                if (parsed) {
                    pageCache.set(url, parsed);
                    trimMap(pageCache, CACHE_MAX_ENTRIES);
                }
                return parsed;
            });
        }).catch(function () {
            return null;
        }).finally(function () {
            inflight.delete(url);
        });

        inflight.set(url, req);
        return req.promise;
    }

    function abortIdlePrefetches() {
        prefetchQueue.length = 0;
        inflight.forEach(function (req) {
            if (req.isIdle && req.controller) {
                try { req.controller.abort(); } catch (e) {}
            }
        });
    }

    function pumpPrefetchQueue() {
        while (activePrefetches < PREFETCH_MAX_CONCURRENT && prefetchQueue.length > 0) {
            var nextUrl = prefetchQueue.shift();
            if (!nextUrl || getCached(nextUrl) || inflight.has(nextUrl)) continue;
            activePrefetches++;
            fetchPage(nextUrl, true).finally(function () {
                activePrefetches = Math.max(0, activePrefetches - 1);
                pumpPrefetchQueue();
            });
        }
    }

    function enqueuePrefetch(url, highPriority) {
        if (!url || getCached(url) || inflight.has(url)) return;
        if (url === canonicalize(window.location.href)) return;
        var idx = prefetchQueue.indexOf(url);
        if (idx !== -1) {
            if (highPriority) {
                prefetchQueue.splice(idx, 1);
                prefetchQueue.unshift(url);
            }
            return;
        }
        if (highPriority) {
            prefetchQueue.unshift(url);
        } else {
            prefetchQueue.push(url);
        }
        pumpPrefetchQueue();
    }

    function syncHeaderActiveNav(activeHrefs, targetCanon) {
        var h = document.getElementById('masthead');
        if (!h) return;

        // Close mobile menu and open submenus cleanly.
        document.body.classList.remove('is-mobile-menu-active', 'bloghash-is-mobile-nav-open');
        h.querySelectorAll('.bloghash-mobile-nav-trigger[aria-expanded="true"], .bloghash-hamburger[aria-expanded="true"]').forEach(function (btn) {
            btn.setAttribute('aria-expanded', 'false');
        });
        h.querySelectorAll('.hovered, .focus').forEach(function (el) {
            el.classList.remove('hovered', 'focus');
        });

        var items = h.querySelectorAll('li.menu-item');
        items.forEach(function (li) {
            li.classList.remove('is-current', 'current-menu-item', 'current_page_item', 'current-menu-ancestor', 'current-menu-parent', 'current_page_ancestor', 'current_page_parent');
        });

        items.forEach(function (li) {
            var a = li.querySelector(':scope > a');
            if (!a) return;
            var c = canonicalize(a.href);
            if (!c) return;
            if ((activeHrefs && activeHrefs.has(c)) || c === targetCanon) {
                li.classList.add('is-current', 'current-menu-item', 'current_page_item');
                var parent = li.parentElement ? li.parentElement.closest('li.menu-item') : null;
                while (parent) {
                    parent.classList.add('current-menu-ancestor', 'current-menu-parent');
                    parent = parent.parentElement ? parent.parentElement.closest('li.menu-item') : null;
                }
            }
        });
    }

    function applyParsedPage(parsed, targetUrl, hash, pushHistory, restoreScrollY) {
        var p = document.getElementById('page');
        var h = document.getElementById('masthead');
        var f = document.getElementById('colophon');
        if (!p || !h || !f) return false;

        // Remove all nodes strictly between #masthead and #colophon.
        var cursor = h.nextSibling;
        while (cursor && cursor !== f) {
            var next = cursor.nextSibling;
            p.removeChild(cursor);
            cursor = next;
        }

        // Insert pre-parsed fragment cleanly before #colophon.
        var frag;
        if (parsed.template && parsed.template.content) {
            frag = parsed.template.content.cloneNode(true);
        } else {
            var tpl = document.createElement('template');
            tpl.innerHTML = parsed.nodesHtml;
            frag = tpl.content;
        }
        p.insertBefore(frag, f);

        // Decode any Cloudflare-obfuscated email spans injected into the swapped content.
        p.querySelectorAll('[data-cfemail]').forEach(function (el) {
            var enc = el.getAttribute('data-cfemail');
            if (!enc || enc.length < 4) return;
            var key = parseInt(enc.substr(0, 2), 16);
            var out = '';
            for (var i = 2; i < enc.length; i += 2) {
                out += String.fromCharCode(parseInt(enc.substr(i, 2), 16) ^ key);
            }
            el.textContent = out;
            el.removeAttribute('data-cfemail');
            var parentA = el.closest('a[href*="/cdn-cgi/l/email-protection"]');
            if (parentA) parentA.setAttribute('href', 'mailto:' + out);
        });

        document.title = parsed.title;
        if (parsed.bodyClass) {
            document.body.className = parsed.bodyClass;
        }

        var fullHref = targetUrl + (hash || '');
        displayedUrl = targetUrl;
        if (pushHistory) {
            window.history.pushState({ apdaSitePjax: true, url: targetUrl }, parsed.title, fullHref);
        }

        syncHeaderActiveNav(parsed.navActiveHrefs, targetUrl);
        syncAdminMenus(parsed.adminMenus);

        if (typeof restoreScrollY === 'number') {
            window.scrollTo(0, restoreScrollY);
        } else if (hash && hash.length > 1) {
            var anchor = document.getElementById(hash.slice(1));
            if (anchor) {
                anchor.scrollIntoView();
            } else {
                window.scrollTo(0, 0);
            }
        } else {
            window.scrollTo(0, 0);
        }

        // Notify Google Analytics (if loaded) of SPA page view.
        if (typeof window.gtag === 'function') {
            try {
                var u = new URL(fullHref);
                window.gtag('event', 'page_view', {
                    page_title: document.title,
                    page_location: fullHref,
                    page_path: u.pathname + u.search
                });
            } catch (e) {}
        }

        document.dispatchEvent(new CustomEvent('apda:site-pjax-swapped', { detail: { url: fullHref } }));
        return true;
    }

    function navigateTo(rawHref, pushHistory) {
        var canon = canonicalize(rawHref);
        if (!canon) {
            window.location.href = rawHref;
            return;
        }
        var hash = '';
        try {
            hash = new URL(rawHref, window.location.href).hash || '';
        } catch (e) {}

        var token = ++activeNavToken;
        captureCurrentToHistory();

        var cached = getCached(canon);
        if (cached) {
            if (!applyParsedPage(cached, canon, hash, pushHistory, null)) {
                window.location.href = rawHref;
            }
            return;
        }

        abortIdlePrefetches();
        fetchPage(canon, false).then(function (parsed) {
            if (token !== activeNavToken) return;
            if (!parsed || !applyParsedPage(parsed, canon, hash, pushHistory, null)) {
                window.location.href = rawHref;
            }
        });
    }

    // Desktop synchronous pointerdown swap when already pre-parsed in memory (~14 ms click-to-paint!).
    document.addEventListener('pointerdown', function (e) {
        if (e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        if (e.pointerType && e.pointerType !== 'mouse' && e.pointerType !== 'pen') return;
        var a = e.target && e.target.closest ? e.target.closest('a[href]') : null;
        var canon = isEligibleAnchor(a);
        if (!canon) return;
        if (canon === canonicalize(window.location.href)) return;

        var cached = getCached(canon);
        if (cached) {
            e.preventDefault();
            lastPointerSwap = { url: canon, at: Date.now() };
            navigateTo(a.href, true);
        } else {
            // Start fetching immediately on pointerdown (~60-120 ms head start before mouseup/click!).
            abortIdlePrefetches();
            fetchPage(canon, false);
        }
    }, true);

    // Click handler (handles mobile tap, keyboard Enter, and uncached desktop clicks).
    document.addEventListener('click', function (e) {
        if (e.defaultPrevented) return;
        if (e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        var a = e.target && e.target.closest ? e.target.closest('a[href]') : null;
        var canon = isEligibleAnchor(a);
        if (!canon) return;

        if (lastPointerSwap.url === canon && (Date.now() - lastPointerSwap.at) < POINTERDOWN_DEDUPE_MS) {
            e.preventDefault();
            return;
        }
        if (canon === canonicalize(window.location.href)) return;

        e.preventDefault();
        navigateTo(a.href, true);
    }, false);

    // Hover, focus, and mobile touchstart prefetching.
    function onLinkIntent(e) {
        var a = e.target && e.target.closest ? e.target.closest('a[href]') : null;
        var canon = isEligibleAnchor(a);
        if (canon) enqueuePrefetch(canon, true);
    }
    document.addEventListener('pointerover', onLinkIntent, { passive: true });
    document.addEventListener('focusin', onLinkIntent, { passive: true });
    document.addEventListener('touchstart', onLinkIntent, { passive: true });

    // Back/Forward history navigation (60 s instant RAM restore!).
    window.addEventListener('popstate', function () {
        var canon = canonicalize(window.location.href);
        // Native section links also fire popstate. Replacing the current
        // article with its cached HTML drops focus and all its listeners.
        if (canon && canon === displayedUrl) return;
        if (!canon) {
            window.location.reload();
            return;
        }
        var hist = historyCache.get(canon);
        if (hist && (Date.now() - hist.storedAt) <= CACHE_TTL_MS) {
            if (applyParsedPage(hist, canon, window.location.hash || '', false, hist.scrollY)) {
                return;
            }
        }
        navigateTo(window.location.href, false);
    });

    // Seed current page into historyCache & pre-warm top nav links on idle (1-vCPU friendly).
    try {
        window.history.replaceState({ apdaSitePjax: true, url: canonicalize(window.location.href) }, document.title, window.location.href);
    } catch (e) {}
    captureCurrentToHistory();

    function scheduleIdlePreload() {
        var conn = navigator.connection || navigator.mozConnection || navigator.webkitConnection;
        if (conn && (conn.saveData || conn.effectiveType === '2g' || conn.effectiveType === 'slow-2g')) {
            return;
        }
        var seen = new Set();
        var cur = canonicalize(window.location.href);
        if (cur) seen.add(cur);
        var anchors = headerEl.querySelectorAll('nav a[href]');
        var added = 0;
        for (var i = 0; i < anchors.length && added < IDLE_PRELOAD_LIMIT; i++) {
            var canon = isEligibleAnchor(anchors[i]);
            if (canon && !seen.has(canon)) {
                seen.add(canon);
                enqueuePrefetch(canon, false);
                added++;
            }
        }
    }

    if (typeof window.requestIdleCallback === 'function') {
        window.requestIdleCallback(scheduleIdlePreload, { timeout: 1200 });
    } else {
        window.setTimeout(scheduleIdlePreload, 350);
    }
})();
