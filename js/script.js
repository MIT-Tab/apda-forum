// Prevent external Font Awesome kits from mutating icon elements into SVG nodes.
window.FontAwesomeConfig = {
    autoReplaceSvg: false
};

(function() {
    'use strict';

    function onReady(fn) {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', fn, { once: true });
        } else {
            fn();
        }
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

    onReady(function() {
        var wrapper = document.getElementById('af-wrapper');
        if (!wrapper) {
            return;
        }

        // If this topic was prerendered/prefetched speculatively, record the visit + read marker only on activation.
        var speculativeTopicId = wrapper.getAttribute('data-speculative-topic-id');
        if (speculativeTopicId) {
            if (document.prerendering) {
                document.addEventListener('prerenderingchange', function() {
                    sendTopicVisitBeacon(speculativeTopicId);
                }, { once: true });
            } else {
                sendTopicVisitBeacon(speculativeTopicId);
            }
        }

        function positionReactionPickers() {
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
            var linkElement = document.getElementById('add_file_link');
            if (!linkElement) return;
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

        // Single delegated click handler inside the document for reactions, modals, spoilers, and forum UI controls.
        document.addEventListener('click', function(e) {
            // Close open reaction pickers when clicking outside them.
            var openPickers = wrapper.querySelectorAll('.reaction-picker[open]');
            for (var i = 0; i < openPickers.length; i++) {
                if (!openPickers[i].contains(e.target)) {
                    openPickers[i].open = false;
                }
            }

            if (!wrapper.contains(e.target)) {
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
                        area.innerHTML = response.data.reactions;
                        var summaryEl = wrapper.querySelector('#postid-' + postId + ' .post-reactions-summary');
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
                    // Navigate normally to addtopic/addpost view when inline editor is omitted.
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

            // Quote button (inline when #forum-editor-form is present, otherwise navigate to addpost?quote=...).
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
            }
        });

        // Reaction picker toggle positioning & Escape handling.
        document.addEventListener('toggle', function(e) {
            if (e.target && e.target.matches && e.target.matches('#af-wrapper .reaction-picker')) {
                positionReactionPickers();
            }
        }, true);

        window.addEventListener('resize', positionReactionPickers);

        wrapper.addEventListener('keydown', function(e) {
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
        wrapper.addEventListener('change', function(e) {
            if (e.target && (e.target.name === 'sticky_topic' || e.target.name === 'subscription_level')) {
                var form = e.target.closest('form');
                if (form) form.submit();
            }
        });

        // If the inline editor was opened on demand (?reply=1 / ?newtopic=1), hide duplicate open buttons and focus it.
        var initialEditorForm = document.getElementById('forum-editor-form');
        if (initialEditorForm && window.getComputedStyle(initialEditorForm).display !== 'none') {
            var openBtns = document.querySelectorAll('a.forum-editor-button');
            if (openBtns.length) {
                for (var ob = 0; ob < openBtns.length; ob++) openBtns[ob].style.display = 'none';
            }
        }

        // Prevent double submission & clear dirty flag on editor form submit.
        var editorFormEl = document.getElementById('forum-editor-form');
        if (editorFormEl) {
            editorFormEl.addEventListener('submit', function(e) {
                editorNotDirty();
                if (editorFormEl.dataset.submitted === 'true') {
                    e.preventDefault();
                } else {
                    editorFormEl.dataset.submitted = 'true';
                }
            });
        }

        window.addEventListener('beforeunload', function(e) {
            if (typeof window.tinyMCE !== 'undefined' && window.tinyMCE.activeEditor && window.tinyMCE.activeEditor.isDirty()) {
                e.preventDefault();
                e.returnValue = '';
                return 'Are you sure you want to leave?';
            }
        });

        // Lightweight hover prefetch fallback for browsers that do not support Speculation Rules.
        var supportsSpeculation = typeof HTMLScriptElement !== 'undefined'
            && typeof HTMLScriptElement.supports === 'function'
            && HTMLScriptElement.supports('speculationrules');

        if (!supportsSpeculation) {
            var prefetched = Object.create(null);
            var blockedPattern = /(_wpnonce=|delete_topic=|remove_post=|move_topic=|sticky_topic=|unsticky_topic=|open_topic=|close_topic=|approve_topic=|subscribe_|unsubscribe_|report_|markallread|addtopic|addpost|editpost|movetopic|reply=1|newtopic=1|wp-login|wp-admin|logout)/i;

            wrapper.addEventListener('pointerover', function(e) {
                var link = e.target && e.target.closest ? e.target.closest('a[href]') : null;
                if (!link || link.target === '_blank' || link.hasAttribute('data-no-prerender')) return;
                if (link.classList.contains('forum-editor-button') || link.classList.contains('forum-editor-quote-button') || link.classList.contains('delete-forum-post')) return;
                var href = link.href;
                if (!href || prefetched[href] || blockedPattern.test(href)) return;
                try {
                    var parsed = new URL(href, window.location.href);
                    if (parsed.origin !== window.location.origin) return;
                    if (parsed.pathname === window.location.pathname && parsed.search === window.location.search) return;
                } catch (err) {
                    return;
                }
                prefetched[href] = true;
                var hint = document.createElement('link');
                hint.rel = 'prefetch';
                hint.href = href;
                hint.as = 'document';
                document.head.appendChild(hint);
            }, { passive: true });
        }
    });
})();
