// Prevent external Font Awesome kits from mutating icon elements into SVG nodes.
window.FontAwesomeConfig = {
    autoReplaceSvg: false
};

(function() {
    'use strict';

    var PARTIAL_TTL_MS = 60000;
    var PARTIAL_MAX_ENTRIES = 32;
    var HISTORY_CACHE_MAX_ENTRIES = 16;
    var PREFETCH_MAX_CONCURRENT = 1;
    var TOPIC_VISIT_DELAY_MS = 350;
    var BLOCKED_URL_PATTERN = /(_wpnonce=|delete_topic=|remove_post=|move_topic=|sticky_topic=|unsticky_topic=|open_topic=|close_topic=|approve_topic=|subscribe_|unsubscribe_|report_|markallread|addtopic|addpost|editpost|movetopic|reply=1|newtopic=1|wp-login|wp-admin|logout|feed=)/i;

    function onReady(fn) {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', fn, { once: true });
        } else {
            fn();
        }
    }

    function getWrapper() {
        return document.getElementById('af-wrapper');
    }

    function sendTopicVisitBeacon(topicId) {
        if (!topicId || typeof window.wpApiSettings === 'undefined' || !window.wpApiSettings.root) {
            return;
        }
        var headers = { 'X-Requested-With': 'XMLHttpRequest' };
        if (window.wpApiSettings.nonce) {
            headers['X-WP-Nonce'] = window.wpApiSettings.nonce;
        }
        window.fetch(window.wpApiSettings.root + 'asgaros-forum/v1/topic-visit/' + encodeURIComponent(topicId), {
            method: 'POST',
            credentials: 'same-origin',
            headers: headers,
            keepalive: true
        }).catch(function() {});
    }

    var pendingTopicVisits = Object.create(null);

    function flushPendingTopicVisits() {
        var ids = Object.keys(pendingTopicVisits);
        for (var i = 0; i < ids.length; i++) {
            var tid = ids[i];
            window.clearTimeout(pendingTopicVisits[tid]);
            delete pendingTopicVisits[tid];
            sendTopicVisitBeacon(tid);
        }
    }

    function scheduleTopicVisitBeacon(topicId) {
        if (!topicId) {
            return;
        }
        var key = String(topicId);
        if (pendingTopicVisits[key]) {
            return;
        }
        pendingTopicVisits[key] = window.setTimeout(function() {
            delete pendingTopicVisits[key];
            sendTopicVisitBeacon(key);
        }, TOPIC_VISIT_DELAY_MS);
    }

    window.addEventListener('pagehide', flushPendingTopicVisits);
    document.addEventListener('visibilitychange', function() {
        if (document.visibilityState === 'hidden') {
            flushPendingTopicVisits();
        }
    });

    function activateSpeculativeVisit(wrapper) {
        if (!wrapper) {
            return;
        }
        var speculativeTopicId = wrapper.getAttribute('data-speculative-topic-id');
        if (!speculativeTopicId) {
            return;
        }
        wrapper.removeAttribute('data-speculative-topic-id');
        if (document.prerendering) {
            document.addEventListener('prerenderingchange', function() {
                scheduleTopicVisitBeacon(speculativeTopicId);
            }, { once: true });
        } else {
            scheduleTopicVisitBeacon(speculativeTopicId);
        }
    }

    function normalizeCacheKey(rawUrl) {
        var parsed = new URL(rawUrl, window.location.href);
        parsed.hash = '';
        var settings = window.wpApiSettings || {};
        if (settings.forumHomeCanonical) {
            try {
                var canonical = new URL(settings.forumHomeCanonical, window.location.href);
                canonical.hash = '';
                if (
                    parsed.origin === canonical.origin
                    && parsed.search === canonical.search
                    && parsed.pathname.replace(/\/+$/, '') === canonical.pathname.replace(/\/+$/, '')
                ) {
                    return canonical.href;
                }
            } catch (err) {
                // Keep parsed URL as-is.
            }
        }
        return parsed.href;
    }

    onReady(function() {
        if (!getWrapper()) {
            return;
        }

        activateSpeculativeVisit(getWrapper());

        var partialCache = new Map();
        var historyCache = new Map();
        var activeIdleControllers = new Map();
        var prefetchQueue = [];
        var activePrefetches = 0;
        var navSeq = 0;
        var pjaxEnabled = (
            typeof window.fetch === 'function'
            && typeof window.DOMParser === 'function'
            && typeof window.history !== 'undefined'
            && typeof window.history.pushState === 'function'
            && (!window.wpApiSettings || window.wpApiSettings.enablePjax !== false)
        );

        function prunePartialCache() {
            var now = Date.now();
            partialCache.forEach(function(entry, key) {
                if ((now - entry.ts) > PARTIAL_TTL_MS) {
                    partialCache.delete(key);
                }
            });
            while (partialCache.size > PARTIAL_MAX_ENTRIES) {
                var oldestKey = partialCache.keys().next().value;
                partialCache.delete(oldestKey);
            }
        }

        function pruneHistoryCache() {
            var now = Date.now();
            historyCache.forEach(function(entry, key) {
                if ((now - entry.ts) > PARTIAL_TTL_MS) {
                    historyCache.delete(key);
                }
            });
            while (historyCache.size > HISTORY_CACHE_MAX_ENTRIES) {
                var oldestKey = historyCache.keys().next().value;
                historyCache.delete(oldestKey);
            }
        }

        function abortIdlePrefetches(keepCacheKey) {
            prefetchQueue.length = 0;
            activeIdleControllers.forEach(function(ctrl, key) {
                if (key !== keepCacheKey) {
                    try {
                        ctrl.abort();
                    } catch (err) {
                        // Ignore abort errors.
                    }
                    activeIdleControllers.delete(key);
                }
            });
        }

        function clearPartialCache() {
            abortIdlePrefetches(null);
            partialCache.clear();
            historyCache.clear();
        }

        function matchesForumScope(parsed) {
            var settings = window.wpApiSettings || {};
            var homePath = typeof settings.forumHomePath === 'string' ? settings.forumHomePath : '';
            var homeQuery = typeof settings.forumHomeQuery === 'string' ? settings.forumHomeQuery : '';

            if (homeQuery) {
                if (homePath && parsed.pathname !== homePath) {
                    return false;
                }
                var required = new URLSearchParams(homeQuery);
                var ok = true;
                required.forEach(function(val, key) {
                    if (parsed.searchParams.get(key) !== val) {
                        ok = false;
                    }
                });
                return ok;
            }

            var prefix = homePath.replace(/\/+$/, '');
            if (!prefix) {
                return true;
            }
            return parsed.pathname === prefix || parsed.pathname.indexOf(prefix + '/') === 0;
        }

        function isPjaxEligible(link, allowSamePath) {
            if (!pjaxEnabled || !link) {
                return false;
            }
            var wrapper = getWrapper();
            if (!wrapper) {
                return false;
            }
            if (link.closest && link.closest('#wpadminbar')) {
                return false;
            }
            var inWrapper = wrapper.contains(link);
            if (!inWrapper) {
                var s = window.wpApiSettings || {};
                var hp = typeof s.forumHomePath === 'string' ? s.forumHomePath.replace(/\/+$/, '') : '';
                var hq = typeof s.forumHomeQuery === 'string' ? s.forumHomeQuery : '';
                if (!hp && !hq) {
                    return false;
                }
            }
            var rawHref = link.getAttribute('href');
            if (!rawHref || rawHref.charAt(0) === '#' || /^(javascript|mailto|tel):/i.test(rawHref)) {
                return false;
            }
            if (link.target && link.target !== '_self') {
                return false;
            }
            if (link.hasAttribute('download') || link.hasAttribute('data-no-pjax') || link.hasAttribute('data-no-prerender')) {
                return false;
            }
            if (
                link.classList.contains('forum-editor-button')
                || link.classList.contains('forum-editor-quote-button')
                || link.classList.contains('delete-forum-post')
                || link.classList.contains('cancel')
            ) {
                return false;
            }
            var href = link.href;
            if (!href || BLOCKED_URL_PATTERN.test(href)) {
                return false;
            }
            try {
                var parsed = new URL(href, window.location.href);
                if (parsed.origin !== window.location.origin) {
                    return false;
                }
                if (!matchesForumScope(parsed)) {
                    return false;
                }
                if (!allowSamePath && parsed.pathname === window.location.pathname && parsed.search === window.location.search) {
                    return false;
                }
            } catch (err) {
                return false;
            }
            return true;
        }

        function fetchPartial(rawUrl, isPrefetch, signal) {
            var cacheKey = normalizeCacheKey(rawUrl);
            var headers = {
                'X-AF-Partial': '1',
                'X-Requested-With': 'XMLHttpRequest'
            };
            if (isPrefetch) {
                headers['X-AF-Prefetch'] = '1';
            }
            var opts = {
                method: 'GET',
                credentials: 'same-origin',
                headers: headers
            };
            if (signal) {
                opts.signal = signal;
            }
            return window.fetch(cacheKey, opts).then(function(res) {
                if (!res.ok) {
                    throw new Error('Partial fetch non-OK');
                }
                if (res.redirected && res.url) {
                    var finalParsed = new URL(res.url, window.location.href);
                    if (finalParsed.origin !== window.location.origin || !matchesForumScope(finalParsed)) {
                        throw new Error('Partial fetch redirected outside forum');
                    }
                }
                var ct = res.headers.get('content-type') || '';
                if (ct.indexOf('application/json') === -1) {
                    throw new Error('Partial fetch non-JSON');
                }
                return res.json();
            }).then(function(data) {
                if (!data || data.ok !== true || typeof data.html !== 'string') {
                    throw new Error('Invalid partial payload');
                }
                // Pre-parse HTML into a detached #af-wrapper during idle prefetch so click/pointerdown does 0 HTML parsing.
                var parsedDoc = new window.DOMParser().parseFromString(data.html, 'text/html');
                var parsedWrapper = parsedDoc.getElementById('af-wrapper');
                if (!parsedWrapper) {
                    throw new Error('Missing #af-wrapper in partial payload');
                }
                data._wrapper = parsedWrapper;
                return data;
            });
        }

        function prefetchPartial(rawUrl, immediate) {
            if (!pjaxEnabled || !rawUrl) {
                return;
            }
            prunePartialCache();
            var cacheKey;
            try {
                cacheKey = normalizeCacheKey(rawUrl);
            } catch (err) {
                return;
            }
            var existing = partialCache.get(cacheKey);
            if (existing && (Date.now() - existing.ts) <= PARTIAL_TTL_MS) {
                return;
            }

            if (!immediate) {
                if (prefetchQueue.indexOf(cacheKey) === -1) {
                    prefetchQueue.push(cacheKey);
                }
                drainPrefetchQueue();
                return;
            }

            startPrefetch(cacheKey);
        }

        function startPrefetch(cacheKey) {
            var existing = partialCache.get(cacheKey);
            if (existing && (Date.now() - existing.ts) <= PARTIAL_TTL_MS) {
                return;
            }
            var entry = { promise: null, resolved: null, ts: Date.now() };
            var promise = fetchPartial(cacheKey, true).then(function(data) {
                entry.resolved = data;
                return data;
            }).catch(function() {
                var current = partialCache.get(cacheKey);
                if (current === entry) {
                    partialCache.delete(cacheKey);
                }
                return null;
            });
            entry.promise = promise;
            partialCache.set(cacheKey, entry);
        }

        function drainPrefetchQueue() {
            while (activePrefetches < PREFETCH_MAX_CONCURRENT && prefetchQueue.length > 0) {
                var nextKey = prefetchQueue.shift();
                var existing = partialCache.get(nextKey);
                if (existing && (Date.now() - existing.ts) <= PARTIAL_TTL_MS) {
                    continue;
                }
                activePrefetches++;
                (function(key) {
                    var ctrl = typeof window.AbortController === 'function' ? new window.AbortController() : null;
                    if (ctrl) {
                        activeIdleControllers.set(key, ctrl);
                    }
                    var entry = { promise: null, resolved: null, ts: Date.now() };
                    var promise = fetchPartial(key, true, ctrl ? ctrl.signal : null).then(function(data) {
                        entry.resolved = data;
                        return data;
                    }).catch(function() {
                        var current = partialCache.get(key);
                        if (current === entry) {
                            partialCache.delete(key);
                        }
                        return null;
                    }).finally(function() {
                        if (ctrl && activeIdleControllers.get(key) === ctrl) {
                            activeIdleControllers.delete(key);
                        }
                        activePrefetches = Math.max(0, activePrefetches - 1);
                        drainPrefetchQueue();
                    });
                    entry.promise = promise;
                    partialCache.set(key, entry);
                })(nextKey);
            }
        }

        function shouldAutoPreload() {
            if (!pjaxEnabled) {
                return false;
            }
            var conn = navigator.connection || navigator.mozConnection || navigator.webkitConnection;
            if (conn) {
                if (conn.saveData) {
                    return false;
                }
                if (conn.effectiveType && /2g/i.test(conn.effectiveType)) {
                    return false;
                }
            }
            return true;
        }

        function scheduleViewportPrefetch() {
            if (!shouldAutoPreload()) {
                return;
            }
            var run = function() {
                var wrapper = getWrapper();
                if (!wrapper) {
                    return;
                }
                var candidates = wrapper.querySelectorAll('a.forum-title, .topic-name > a, .unread-topic .topic-name > a, #forum-navigation a.home-link, #forum-breadcrumbs a');
                var queued = 0;
                var seen = Object.create(null);
                for (var i = 0; i < candidates.length && queued < 6; i++) {
                    var link = candidates[i];
                    if (!isPjaxEligible(link, false)) {
                        continue;
                    }
                    var key = normalizeCacheKey(link.href);
                    if (seen[key]) {
                        continue;
                    }
                    seen[key] = true;
                    prefetchPartial(link.href, false);
                    queued++;
                }
            };
            if (typeof window.requestIdleCallback === 'function') {
                window.requestIdleCallback(run, { timeout: 600 });
            } else {
                window.setTimeout(run, 120);
            }
        }

        function updateBodyViewClass(view) {
            if (!view || !document.body) {
                return;
            }
            var cls = document.body.className.split(/\s+/).filter(function(c) {
                return c && (c === 'asgaros-forum' || c.indexOf('asgaros-forum-') !== 0);
            });
            if (cls.indexOf('asgaros-forum') === -1) {
                cls.push('asgaros-forum');
            }
            cls.push('asgaros-forum-' + view);
            document.body.className = cls.join(' ');
        }

        var lastPointerDownNav = null;

        function getCurrentViewFromBody() {
            if (!document.body) {
                return '';
            }
            var parts = document.body.className.split(/\s+/);
            for (var i = 0; i < parts.length; i++) {
                if (parts[i].indexOf('asgaros-forum-') === 0) {
                    return parts[i].slice('asgaros-forum-'.length);
                }
            }
            return '';
        }

        function saveCurrentHistorySnapshot(clickedUrlKey) {
            var liveWrapper = getWrapper();
            if (!liveWrapper) {
                return;
            }
            var curKey;
            try {
                curKey = normalizeCacheKey(window.location.href);
            } catch (err) {
                return;
            }
            // Optimistically mark the clicked topic row as read in the outgoing snapshot so Back is instant and accurate.
            if (clickedUrlKey) {
                var links = liveWrapper.querySelectorAll('.topic-name > a[href]');
                for (var i = 0; i < links.length; i++) {
                    try {
                        if (normalizeCacheKey(links[i].href) === clickedUrlKey) {
                            var row = links[i].closest('.content-element');
                            var icon = row ? row.querySelector('.topic-status.unread') : null;
                            if (icon) {
                                icon.classList.remove('unread');
                                icon.classList.add('read');
                            }
                            break;
                        }
                    } catch (err) {
                        // Ignore malformed href.
                    }
                }
            }
            pruneHistoryCache();
            historyCache.set(curKey, {
                ok: true,
                title: document.title,
                view: getCurrentViewFromBody(),
                topicId: (window.wpApiSettings && window.wpApiSettings.topicid) ? window.wpApiSettings.topicid : 0,
                html: liveWrapper.outerHTML,
                scrollY: window.pageYOffset,
                ts: Date.now()
            });
        }

        function applySwap(data, parsedTarget, cacheKey, pushState, targetUrl, restoreScrollY) {
            var newWrapper = data._wrapper;
            if (!newWrapper && typeof data.html === 'string') {
                var parsedDoc = new window.DOMParser().parseFromString(data.html, 'text/html');
                newWrapper = parsedDoc.getElementById('af-wrapper');
                // History snapshots include the previous day's client-rendered artwork.
                // Let the current page render it once, even across midnight.
                if (newWrapper) {
                    newWrapper.querySelectorAll('[data-season-piece]').forEach(function (piece) {
                        piece.remove();
                    });
                }
            }
            var liveWrapper = getWrapper();
            if (!newWrapper || !liveWrapper) {
                window.location.href = targetUrl;
                return;
            }
            if (pushState) {
                saveCurrentHistorySnapshot(cacheKey);
            }
            // Clear reference so a detached node is never reused twice.
            data._wrapper = null;

            liveWrapper.replaceWith(newWrapper);
            if (data.title) {
                document.title = data.title;
            }
            updateBodyViewClass(data.view);
            if (window.wpApiSettings) {
                window.wpApiSettings.topicid = data.topicId || 0;
            }
            if (pushState) {
                var historyUrl = cacheKey + (parsedTarget.hash || '');
                window.history.pushState({ afPjax: true, url: historyUrl }, '', historyUrl);
            }

            activateSpeculativeVisit(newWrapper);
            document.dispatchEvent(new CustomEvent('apda:site-pjax-swapped', { detail: { url: window.location.href } }));

            if (typeof restoreScrollY === 'number') {
                window.scrollTo(0, restoreScrollY);
            } else if (parsedTarget.hash) {
                var anchor = document.getElementById(parsedTarget.hash.slice(1));
                if (anchor && typeof anchor.scrollIntoView === 'function') {
                    anchor.scrollIntoView({ behavior: 'auto', block: 'start' });
                }
            } else if (pushState) {
                var rect = newWrapper.getBoundingClientRect();
                var targetTop = Math.max(0, Math.round(rect.top + window.pageYOffset - 16));
                if (window.pageYOffset > targetTop || targetTop < 220) {
                    window.scrollTo(0, targetTop < 220 ? 0 : targetTop);
                }
            }

            scheduleViewportPrefetch();
        }

        function navigatePjax(targetUrl, pushState) {
            var currentWrapper = getWrapper();
            if (!pjaxEnabled || !currentWrapper) {
                window.location.href = targetUrl;
                return;
            }

            var mySeq = ++navSeq;
            var cacheKey;
            var parsedTarget;
            try {
                parsedTarget = new URL(targetUrl, window.location.href);
                cacheKey = normalizeCacheKey(parsedTarget.href);
            } catch (err) {
                window.location.href = targetUrl;
                return;
            }

            // On Back/Forward (popstate), serve instantly from in-memory historyCache (0 network, 0 server CPU).
            if (!pushState) {
                pruneHistoryCache();
                var histEntry = historyCache.get(cacheKey);
                if (histEntry && (Date.now() - histEntry.ts) <= PARTIAL_TTL_MS) {
                    applySwap(histEntry, parsedTarget, cacheKey, false, targetUrl, histEntry.scrollY);
                    return;
                }
            }

            prunePartialCache();
            var cached = partialCache.get(cacheKey);

            // Ultra-fast synchronous path: already prefetched and pre-parsed into a detached DOM node!
            if (cached && (Date.now() - cached.ts) <= PARTIAL_TTL_MS && cached.resolved && cached.resolved._wrapper) {
                partialCache.delete(cacheKey);
                applySwap(cached.resolved, parsedTarget, cacheKey, pushState, targetUrl);
                return;
            }

            // Active navigation miss: immediately abort unrelated idle prefetches so our click gets 100% of the server CPU!
            abortIdlePrefetches(cacheKey);

            var loadingTimer = window.setTimeout(function() {
                var w = getWrapper();
                if (w && mySeq === navSeq) {
                    w.classList.add('af-pjax-loading');
                }
            }, 80);

            var dataPromise;
            if (cached && (Date.now() - cached.ts) <= PARTIAL_TTL_MS) {
                partialCache.delete(cacheKey);
                dataPromise = cached.promise.then(function(prefetchedData) {
                    if (prefetchedData && prefetchedData.ok === true) {
                        return prefetchedData;
                    }
                    return fetchPartial(cacheKey, false);
                });
            } else {
                dataPromise = fetchPartial(cacheKey, false);
            }

            dataPromise.then(function(data) {
                window.clearTimeout(loadingTimer);
                if (mySeq !== navSeq) {
                    return;
                }
                applySwap(data, parsedTarget, cacheKey, pushState, targetUrl);
            }).catch(function() {
                window.clearTimeout(loadingTimer);
                if (mySeq !== navSeq) {
                    return;
                }
                var liveWrapper = getWrapper();
                if (liveWrapper) {
                    liveWrapper.classList.remove('af-pjax-loading');
                }
                window.location.href = targetUrl;
            });
        }

        if (pjaxEnabled) {
            try {
                window.history.replaceState({ afPjax: true, url: window.location.href }, '', window.location.href);
            } catch (err) {
                // Ignore history restrictions.
            }

            window.addEventListener('popstate', function(e) {
                if (!getWrapper()) {
                    return;
                }
                if (e.state && e.state.afPjax) {
                    navigatePjax(window.location.href, false);
                }
            });

            document.addEventListener('touchstart', function(e) {
                var link = e.target && e.target.closest ? e.target.closest('a[href]') : null;
                if (link && isPjaxEligible(link, false)) {
                    prefetchPartial(link.href, true);
                }
            }, { passive: true });

            document.addEventListener('pointerover', function(e) {
                if (e.pointerType === 'touch') {
                    return;
                }
                var link = e.target && e.target.closest ? e.target.closest('a[href]') : null;
                if (link && isPjaxEligible(link, false)) {
                    prefetchPartial(link.href, true);
                }
            }, { passive: true });

            // Instant desktop swap on pointerdown when pre-parsed partial is ready (saves ~50-80ms mouse-up latency).
            document.addEventListener('pointerdown', function(e) {
                if (e.pointerType === 'touch' || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) {
                    return;
                }
                var link = e.target && e.target.closest ? e.target.closest('a[href]') : null;
                if (!link || !isPjaxEligible(link, false)) {
                    return;
                }
                var key;
                try {
                    key = normalizeCacheKey(link.href);
                } catch (err) {
                    return;
                }
                var cached = partialCache.get(key);
                if (cached && (Date.now() - cached.ts) <= PARTIAL_TTL_MS && cached.resolved && cached.resolved._wrapper) {
                    lastPointerDownNav = { key: key, ts: Date.now() };
                    navigatePjax(link.href, true);
                } else {
                    prefetchPartial(link.href, true);
                }
            }, { passive: true });

            scheduleViewportPrefetch();
        }

        function positionReactionPickers() {
            var wrapper = getWrapper();
            if (!wrapper) return;
            var forumRect = wrapper.getBoundingClientRect();
            var left = Math.max(8, forumRect.left);
            var right = Math.min(window.innerWidth - 8, forumRect.right);
            var openPickers = wrapper.querySelectorAll('.reaction-picker[open]');
            for (var i = 0; i < openPickers.length; i++) {
                var options = openPickers[i].querySelector('.reaction-picker-options');
                if (!options) continue;
                options.style.transform = '';
                var bounds = options.getBoundingClientRect();
                var shift = Math.max(left - bounds.left, Math.min(0, right - bounds.right));
                options.style.transform = 'translateX(' + shift + 'px)';
            }
        }

        function showModal(modalContent) {
            var wrapper = getWrapper();
            if (!wrapper) return;
            var layer = document.createElement('div');
            layer.className = 'modal-layer';
            var content = document.createElement('div');
            content.className = 'modal-content';
            content.innerHTML = modalContent;
            layer.appendChild(content);
            wrapper.appendChild(layer);
        }

        function setAreaButtonsDisabled(area, disabled) {
            var buttons = area.querySelectorAll('button');
            for (var i = 0; i < buttons.length; i++) {
                buttons[i].disabled = disabled;
            }
        }

        function checkUploadsMaximumNumber() {
            var wrapper = getWrapper();
            var linkElement = document.getElementById('add_file_link');
            if (!wrapper || !linkElement) return;
            var maximumNumber = parseInt(linkElement.getAttribute('data-maximum-number') || '0', 10);
            if (maximumNumber > 0) {
                var inputsNumber = wrapper.querySelectorAll('.editor-row-uploads input[type="file"]').length;
                var filesNumber = wrapper.querySelectorAll('.uploaded-files li').length;
                linkElement.style.display = (inputsNumber + filesNumber >= maximumNumber) ? 'none' : '';
            }
        }

        function clearFormElements(container) {
            if (!container) return;
            var fields = container.querySelectorAll('input, select, textarea');
            for (var i = 0; i < fields.length; i++) {
                var el = fields[i];
                switch (el.type) {
                    case 'password':
                    case 'text':
                    case 'textarea':
                    case 'file':
                    case 'select-one':
                    case 'select-multiple':
                    case 'date':
                    case 'number':
                    case 'tel':
                    case 'email':
                        el.value = '';
                        break;
                    case 'checkbox':
                    case 'radio':
                        el.checked = false;
                        break;
                }
            }
        }

        function editorNotDirty() {
            if (typeof window.tinyMCE !== 'undefined' && window.tinyMCE.activeEditor) {
                window.tinyMCE.activeEditor.isNotDirty = true;
            }
        }

        // Single delegated click handler inside the document for reactions, modals, spoilers, UI controls, and PJAX links.
        document.addEventListener('click', function(e) {
            var wrapper = getWrapper();
            if (!wrapper) {
                return;
            }

            // Close open reaction pickers when clicking outside them.
            var openPickers = wrapper.querySelectorAll('.reaction-picker[open]');
            for (var i = 0; i < openPickers.length; i++) {
                if (!openPickers[i].contains(e.target)) {
                    openPickers[i].open = false;
                }
            }

            if (!wrapper.contains(e.target)) {
                // Allow top WordPress site nav links (e.g. "Forum") to swap via PJAX when already inside the forum.
                if (pjaxEnabled && !e.defaultPrevented && e.button === 0 && !e.metaKey && !e.ctrlKey && !e.shiftKey && !e.altKey) {
                    var extNavLink = e.target && e.target.closest ? e.target.closest('a[href]') : null;
                    if (extNavLink && isPjaxEligible(extNavLink, false)) {
                        e.preventDefault();
                        if (lastPointerDownNav && (Date.now() - lastPointerDownNav.ts) < 500) {
                            try {
                                if (normalizeCacheKey(extNavLink.href) === lastPointerDownNav.key) {
                                    lastPointerDownNav = null;
                                    return;
                                }
                            } catch (err) {
                                // Continue to navigatePjax.
                            }
                        }
                        navigatePjax(extNavLink.href, true);
                    }
                }
                return;
            }

            // Reaction button toggle (serialized per post via aria-busy).
            var reactionBtn = e.target.closest('.post-reactions button[data-reaction]');
            if (reactionBtn) {
                e.preventDefault();
                var postId = reactionBtn.getAttribute('data-post-id');
                var reaction = reactionBtn.getAttribute('data-reaction');
                var area = reactionBtn.closest('.post-reactions');
                if (!area || area.getAttribute('aria-busy') === 'true') return;

                area.setAttribute('aria-busy', 'true');
                setAreaButtonsDisabled(area, true);
                var feedback = area.querySelector('.reaction-feedback');
                if (feedback) feedback.textContent = '';

                var apiSettings = window.wpApiSettings || {};
                var headers = {};
                if (apiSettings.nonce) {
                    headers['X-WP-Nonce'] = apiSettings.nonce;
                }

                window.fetch((apiSettings.root || '/wp-json/') + 'asgaros-forum/v1/reaction/' + postId + '/' + reaction, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: headers
                }).then(function(res) {
                    if (!res.ok) {
                        throw new Error('HTTP ' + res.status);
                    }
                    return res.json();
                }).then(function(response) {
                    if (response && response.status === true) {
                        clearPartialCache();
                        area.innerHTML = response.data.reactions;
                        var currentWrapper = getWrapper();
                        var summaryEl = currentWrapper ? currentWrapper.querySelector('#postid-' + postId + ' .post-reactions-summary') : null;
                        if (summaryEl) {
                            summaryEl.innerHTML = response.data.summary;
                        }
                        var focusEl = area.querySelector('.reaction-pill[data-reaction="' + reaction + '"]') || area.querySelector('summary');
                        if (focusEl) focusEl.focus();
                    } else {
                        var fb = area.querySelector('.reaction-feedback');
                        if (fb) fb.textContent = apiSettings.reactionError || '';
                    }
                }).catch(function() {
                    var fb = area.querySelector('.reaction-feedback');
                    if (fb) fb.textContent = apiSettings.reactionError || '';
                }).finally(function() {
                    area.removeAttribute('aria-busy');
                    setAreaButtonsDisabled(area, false);
                });
                return;
            }

            // Reaction summary modal.
            var summaryTrigger = e.target.closest('.post-reactions-summary');
            if (summaryTrigger) {
                e.preventDefault();
                var modalSrc = summaryTrigger.querySelector('.temporary-modal-container');
                if (modalSrc) showModal(modalSrc.innerHTML);
                return;
            }

            // Close modal overlay on click.
            var modalLayer = e.target.closest('.modal-layer');
            if (modalLayer) {
                e.preventDefault();
                modalLayer.remove();
                return;
            }

            // Spoiler toggle (runs without needing script-spoilers.js on read views).
            var spoilerHead = e.target.closest('.spoiler .spoiler-head');
            if (spoilerHead) {
                spoilerHead.classList.toggle('closed');
                spoilerHead.classList.toggle('opened');
                var spoilerBody = spoilerHead.nextElementSibling;
                if (spoilerBody) {
                    var isHidden = window.getComputedStyle(spoilerBody).display === 'none';
                    spoilerBody.style.display = isHidden ? 'block' : 'none';
                }
                return;
            }

            // Sticky panel toggle.
            var stickyBtn = e.target.closest('.topic-button-sticky');
            if (stickyBtn) {
                e.preventDefault();
                var stickyPanel = wrapper.querySelector('#sticky-panel');
                if (stickyPanel) {
                    var hidden = window.getComputedStyle(stickyPanel).display === 'none';
                    stickyPanel.style.display = hidden ? 'block' : 'none';
                }
                return;
            }

            // Show inline editor only when an inline #forum-editor-form exists on the page.
            var editorBtn = e.target.closest('a.forum-editor-button');
            if (editorBtn) {
                var editorForm = document.getElementById('forum-editor-form');
                if (!editorForm) {
                    return;
                }
                e.preventDefault();
                var btns = document.querySelectorAll('a.forum-editor-button');
                for (var b = 0; b < btns.length; b++) btns[b].style.display = 'none';
                editorForm.style.display = 'block';
                var subjectInput = editorForm.querySelector('.editor-row-subject input');
                if (subjectInput) {
                    subjectInput.focus();
                } else {
                    editorForm.focus();
                    if (typeof window.tinyMCE !== 'undefined' && window.tinyMCE.activeEditor) {
                        window.tinyMCE.activeEditor.focus();
                    } else {
                        var msg = document.getElementById('message');
                        if (msg) msg.focus();
                    }
                }
                return;
            }

            // Close inline editor.
            var cancelEditorBtn = e.target.closest('.editor-row-submit a.cancel');
            if (cancelEditorBtn) {
                var form = document.getElementById('forum-editor-form');
                if (!form) return;
                e.preventDefault();
                form.style.display = 'none';
                var showBtns = document.querySelectorAll('a.forum-editor-button');
                for (var s = 0; s < showBtns.length; s++) showBtns[s].style.display = '';
                var subj = form.querySelector('.editor-row-subject input');
                if (subj) subj.value = '';
                if (typeof window.tinyMCE !== 'undefined' && window.tinyMCE.activeEditor) {
                    window.tinyMCE.activeEditor.setContent('');
                } else {
                    var msgBox = document.getElementById('message');
                    if (msgBox) msgBox.value = '';
                }
                return;
            }

            // Quote button (inline when #forum-editor-form is present, otherwise navigate to ?reply=1&quote=...).
            var quoteBtn = e.target.closest('a.forum-editor-quote-button');
            if (quoteBtn) {
                var quoteForm = document.getElementById('forum-editor-form');
                if (!quoteForm) {
                    return;
                }
                e.preventDefault();
                var qBtns = document.querySelectorAll('a.forum-editor-button');
                for (var q = 0; q < qBtns.length; q++) qBtns[q].style.display = 'none';
                var quoteID = quoteBtn.getAttribute('data-value-id');
                var container = document.getElementById('post-quote-container-' + quoteID);
                if (container) {
                    var enl = container.querySelectorAll('.EnlighterJSWrapper');
                    for (var k = 0; k < enl.length; k++) enl[k].remove();
                    var raw = container.querySelectorAll('.EnlighterJSRAW');
                    for (var r = 0; r < raw.length; r++) raw[r].removeAttribute('style');
                    var quoteContent = container.innerHTML;
                    if (typeof window.tinyMCE !== 'undefined' && window.tinyMCE.activeEditor) {
                        window.tinyMCE.activeEditor.setContent(window.tinyMCE.activeEditor.getContent() + quoteContent);
                    } else {
                        var msgField = document.getElementById('message');
                        if (msgField) msgField.value += quoteContent;
                    }
                }
                quoteForm.style.display = 'block';
                quoteForm.focus();
                if (typeof window.tinyMCE !== 'undefined' && window.tinyMCE.activeEditor) {
                    window.tinyMCE.activeEditor.focus();
                    window.tinyMCE.activeEditor.selection.select(window.tinyMCE.activeEditor.getBody(), true);
                    window.tinyMCE.activeEditor.selection.collapse(false);
                } else {
                    var msgF = document.getElementById('message');
                    if (msgF) msgF.focus();
                }
                return;
            }

            // File upload add/delete controls.
            var addFileLink = e.target.closest('a#add_file_link');
            if (addFileLink) {
                var input = document.createElement('input');
                input.type = 'file';
                input.name = 'forumfile[]';
                addFileLink.parentNode.insertBefore(input, addFileLink);
                addFileLink.parentNode.insertBefore(document.createElement('br'), addFileLink);
                checkUploadsMaximumNumber();
                return;
            }

            var deleteUploadLink = e.target.closest('.uploaded-files a.delete');
            if (deleteUploadLink) {
                var filename = deleteUploadLink.getAttribute('data-filename');
                var toDelete = document.getElementById('files-to-delete');
                if (toDelete) {
                    var hiddenInput = document.createElement('input');
                    hiddenInput.type = 'hidden';
                    hiddenInput.name = 'deletefile[]';
                    hiddenInput.value = filename || '';
                    toDelete.appendChild(hiddenInput);
                }
                if (deleteUploadLink.parentElement) deleteUploadLink.parentElement.remove();
                checkUploadsMaximumNumber();
                if (wrapper.querySelectorAll('.uploaded-files li').length === 0) {
                    var list = wrapper.querySelector('.uploaded-files');
                    if (list && list.parentElement) list.parentElement.remove();
                }
                return;
            }

            // Toggle truncated quotes.
            var quoteBlock = e.target.closest('.post-message > blockquote');
            if (quoteBlock) {
                quoteBlock.classList.toggle('full-quote');
                return;
            }

            // Mobile navigation toggle.
            if (e.target.closest('#forum-navigation-mobile')) {
                var nav = document.getElementById('forum-navigation');
                if (nav) nav.classList.toggle('show-navigation');
                return;
            }

            // Focus search input when clicking container.
            if (e.target.closest('#forum-search')) {
                var kw = wrapper.querySelector('#forum-search input[name="keywords"]');
                if (kw && e.target.tagName !== 'A' && e.target.tagName !== 'BUTTON') kw.focus();
                return;
            }

            // Memberslist filter toggle.
            if (e.target.closest('#memberslist-filter-toggle')) {
                var filterEl = wrapper.querySelector('#memberslist-filter');
                if (filterEl) {
                    var isHidden = window.getComputedStyle(filterEl).display === 'none';
                    filterEl.style.display = isHidden ? 'block' : 'none';
                    var icon = wrapper.querySelector('#memberslist-filter-toggle .title-element-icon');
                    var text = wrapper.querySelector('#memberslist-filter-toggle .title-element-text');
                    if (icon) {
                        icon.className = isHidden ? 'title-element-icon fas fa-chevron-up' : 'title-element-icon fas fa-chevron-down';
                    }
                    if (text) {
                        text.textContent = filterEl.getAttribute(isHidden ? 'data-value-hide-filters' : 'data-value-show-filters') || '';
                    }
                }
                return;
            }

            // Polls form controls.
            if (e.target.closest('.add-poll')) {
                var pollForm = wrapper.querySelector('#poll-form');
                if (pollForm) pollForm.style.display = 'block';
                return;
            }

            if (e.target.closest('.remove-poll')) {
                var pForm = wrapper.querySelector('#poll-form');
                if (pForm) {
                    pForm.style.display = 'none';
                    clearFormElements(pForm);
                }
                return;
            }

            var pollOptionAdd = e.target.closest('.poll-option-add');
            if (pollOptionAdd) {
                var tpl = wrapper.querySelector('#poll-option-template');
                if (tpl) {
                    var tmp = document.createElement('div');
                    tmp.innerHTML = tpl.innerHTML;
                    while (tmp.firstChild) {
                        pollOptionAdd.parentNode.insertBefore(tmp.firstChild, pollOptionAdd);
                    }
                }
                return;
            }

            var pollOptionDel = e.target.closest('.poll-option-delete');
            if (pollOptionDel) {
                e.preventDefault();
                if (pollOptionDel.parentElement) pollOptionDel.parentElement.remove();
                return;
            }

            if (e.target.closest('.editor-row-submit .button-red')) {
                editorNotDirty();
                return;
            }

            // Instant PJAX navigation for eligible read-only forum links.
            if (pjaxEnabled && !e.defaultPrevented && e.button === 0 && !e.metaKey && !e.ctrlKey && !e.shiftKey && !e.altKey) {
                var navLink = e.target.closest('a[href]');
                if (navLink && isPjaxEligible(navLink, false)) {
                    e.preventDefault();
                    if (lastPointerDownNav && (Date.now() - lastPointerDownNav.ts) < 500) {
                        try {
                            if (normalizeCacheKey(navLink.href) === lastPointerDownNav.key) {
                                lastPointerDownNav = null;
                                return;
                            }
                        } catch (err) {
                            // Continue to navigatePjax.
                        }
                    }
                    navigatePjax(navLink.href, true);
                }
            }
        });

        // Reaction picker toggle positioning & Escape handling.
        document.addEventListener('toggle', function(e) {
            if (e.target && e.target.matches && e.target.matches('#af-wrapper .reaction-picker')) {
                positionReactionPickers();
            }
        }, true);

        window.addEventListener('resize', positionReactionPickers);

        document.addEventListener('keydown', function(e) {
            var wrapper = getWrapper();
            if (!wrapper || !wrapper.contains(e.target)) {
                return;
            }
            if (e.key === 'Escape') {
                var picker = e.target.closest('.reaction-picker');
                if (picker) {
                    picker.open = false;
                    var summary = picker.querySelector('summary');
                    if (summary) summary.focus();
                }
            }
        });

        // Auto-submit for sticky mode & subscription level radios.
        document.addEventListener('change', function(e) {
            var wrapper = getWrapper();
            if (!wrapper || !wrapper.contains(e.target)) {
                return;
            }
            if (e.target && (e.target.name === 'sticky_topic' || e.target.name === 'subscription_level')) {
                clearPartialCache();
                var form = e.target.closest('form');
                if (form) form.submit();
            }
        });

        // Clear cached partials & prevent double submission on forum form submit.
        document.addEventListener('submit', function(e) {
            var wrapper = getWrapper();
            if (!wrapper || !wrapper.contains(e.target)) {
                return;
            }
            clearPartialCache();
            if (e.target.id === 'forum-editor-form') {
                editorNotDirty();
                if (e.target.dataset.submitted === 'true') {
                    e.preventDefault();
                } else {
                    e.target.dataset.submitted = 'true';
                }
            }
        });

        // If the inline editor was opened on demand (?reply=1 / ?newtopic=1), hide duplicate open buttons.
        var initialEditorForm = document.getElementById('forum-editor-form');
        if (initialEditorForm && window.getComputedStyle(initialEditorForm).display !== 'none') {
            var openBtns = document.querySelectorAll('a.forum-editor-button');
            if (openBtns.length) {
                for (var ob = 0; ob < openBtns.length; ob++) openBtns[ob].style.display = 'none';
            }
        }

        window.addEventListener('beforeunload', function(e) {
            if (typeof window.tinyMCE !== 'undefined' && window.tinyMCE.activeEditor && window.tinyMCE.activeEditor.isDirty()) {
                e.preventDefault();
                e.returnValue = '';
                return 'Are you sure you want to leave?';
            }
        });
    });
})();
