(function () {
    var bootstrapNode = document.getElementById('wikitooltip-bootstrap');
    if (!bootstrapNode) {
        return;
    }

    var bootstrap = {};
    try {
        bootstrap = JSON.parse(bootstrapNode.textContent || '{}');
    } catch (e) {
        bootstrap = {};
    }

    var cfg = bootstrap.config || {};
    var actionUrl = String(bootstrap.actionUrl || '');
    var siteHost = String(bootstrap.siteHost || '').toLowerCase();
    var cid = Number(bootstrap.cid || 0);
    var cache = new Map();
    var showTimer = 0;
    var hideTimer = 0;
    var activeEl = null;
    var HIDE_DELAY = 220;
    var excludeCombinedSelector = '';

    var root = document.getElementById('wtt-root');
    if (!root) {
        return;
    }
    if (Number(cfg.enableDarkMode || 0) === 1) {
        root.classList.add('wtt-dark');
    }

    (function initExcludeSelectors() {
        var list = [];
        if (Array.isArray(cfg.excludeContainers)) {
            list = cfg.excludeContainers;
        } else if (typeof cfg.excludeContainers === 'string') {
            list = String(cfg.excludeContainers || '').split(/\r?\n/);
        }

        var clean = [];
        list.forEach(function (sel) {
            sel = String(sel || '').trim();
            if (!sel) {
                return;
            }
            if (sel[0] === '#') {
                return;
            }
            if (sel.length > 240) {
                sel = sel.slice(0, 240);
            }
            try {
                document.querySelector(sel);
                clean.push(sel);
            } catch (e) {
                // ignore invalid selector
            }
        });

        if (clean.length > 0) {
            excludeCombinedSelector = clean.slice(0, 60).join(',');
        }
    })();

    var pop = document.createElement('div');
    pop.className = 'wtt-pop';
    pop.style.display = 'none';
    root.appendChild(pop);

    pop.addEventListener('mouseenter', function () {
        clearTimeout(hideTimer);
    });

    pop.addEventListener('mouseleave', function () {
        scheduleHide();
    });

    function esc(text) {
        return String(text || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function isInExcludedContainer(el) {
        if (!excludeCombinedSelector || !el || typeof el.closest !== 'function') {
            return false;
        }
        try {
            return !!el.closest(excludeCombinedSelector);
        } catch (e) {
            return false;
        }
    }

    function decodeBase64Url(input) {
        try {
            var base = String(input || '').replace(/-/g, '+').replace(/_/g, '/');
            while (base.length % 4 !== 0) {
                base += '=';
            }
            var raw = atob(base);
            var out = '';
            for (var i = 0; i < raw.length; i++) {
                out += '%' + ('00' + raw.charCodeAt(i).toString(16)).slice(-2);
            }
            return decodeURIComponent(out);
        } catch (e) {
            return '';
        }
    }

    function findContentRoot() {
        var selector = String(cfg.contentSelector || '').trim();
        if (selector) {
            var node = document.querySelector(selector);
            if (node) {
                return node;
            }
        }

        var candidates = [
            '.post-content',
            '.entry-content',
            '.markdown-body',
            '[data-post-content-body]',
            'article'
        ];
        for (var i = 0; i < candidates.length; i++) {
            var el = document.querySelector(candidates[i]);
            if (el) {
                return el;
            }
        }
        return document.body;
    }

    function registerTrigger(el) {
        if (!el || el.dataset.wttBound === '1') {
            return;
        }
        el.dataset.wttBound = '1';

        el.addEventListener('mouseenter', function () {
            clearTimeout(hideTimer);
            clearTimeout(showTimer);
            showTimer = window.setTimeout(function () {
                showFor(el);
            }, 120);
        });

        el.addEventListener('mouseleave', function () {
            clearTimeout(showTimer);
            scheduleHide();
        });

        el.addEventListener('focus', function () {
            showFor(el);
        });

        el.addEventListener('blur', scheduleHide);

        if (Number(cfg.enableLongPress || 0) === 1) {
            var t = 0;
            var delay = Number(cfg.longPressMs || 520);
            el.addEventListener('touchstart', function () {
                clearTimeout(t);
                t = window.setTimeout(function () {
                    showFor(el);
                }, delay);
            }, { passive: true });
            ['touchend', 'touchcancel', 'touchmove'].forEach(function (evt) {
                el.addEventListener(evt, function () {
                    clearTimeout(t);
                }, { passive: true });
            });
        }
    }

    function markTagLinks() {
        if (Number(cfg.enableTagCard || 0) !== 1) {
            return;
        }

        var selectors = [
            'a[rel~="tag"]',
            '.post-tags a',
            '.tags a',
            'a[href*="/tag/"]'
        ];
        var list = document.querySelectorAll(selectors.join(','));
        list.forEach(function (a) {
            if (a.dataset.wttKind) {
                return;
            }
            if (isInExcludedContainer(a)) {
                return;
            }
            var key = String(a.textContent || '').replace(/^#/, '').trim();
            if (!key) {
                return;
            }
            a.dataset.wttKind = 'tag';
            a.dataset.wttKey = key;
            registerTrigger(a);
        });
    }

    function isExternal(urlObj) {
        if (!urlObj || !urlObj.host) {
            return false;
        }
        return String(urlObj.host).toLowerCase() !== siteHost;
    }

    function markLinks() {
        var links = document.querySelectorAll('a[href]');
        links.forEach(function (a) {
            if (a.dataset.wttKind) {
                return;
            }
            if (isInExcludedContainer(a)) {
                return;
            }
            var href = String(a.getAttribute('href') || '').trim();
            if (!href || href[0] === '#') {
                return;
            }
            if (/^(javascript|mailto|tel):/i.test(href)) {
                return;
            }

            var urlObj;
            try {
                urlObj = new URL(href, location.href);
            } catch (e) {
                return;
            }

            var path = String(urlObj.pathname || '').toLowerCase();
            if (path.indexOf('/tag/') >= 0 || path.indexOf('/category/') >= 0) {
                return;
            }
            if (path.indexOf('/author/') >= 0) {
                return;
            }
            if (/\/page\/\d+\/?$/.test(path)) {
                return;
            }

            if (isExternal(urlObj)) {
                if (Number(cfg.enableLinkPreview || 0) !== 1) {
                    return;
                }
                a.dataset.wttKind = 'link';
                a.dataset.wttUrl = urlObj.href;
                registerTrigger(a);
                return;
            }

            if (Number(cfg.enablePostPreview || 0) !== 1) {
                return;
            }
            a.dataset.wttKind = 'post';
            a.dataset.wttUrl = urlObj.href;
            registerTrigger(a);
        });
    }

    function markInlineTerms() {
        var nodes = document.querySelectorAll('.wtt-inline-term[data-wtt-kind]');
        nodes.forEach(function (el) {
            if (isInExcludedContainer(el)) {
                return;
            }
            registerTrigger(el);
        });
    }

    function autoMatchKeywords() {
        if (Number(cfg.enableAutoKeyword || 0) !== 1) {
            return;
        }
        if (!bootstrap.page || Number(bootstrap.page.isSingle || 0) !== 1) {
            return;
        }

        var words = Array.isArray(bootstrap.keywords) ? bootstrap.keywords.slice() : [];
        if (!words.length) {
            return;
        }
        words = words
            .map(function (w) { return String(w || '').trim(); })
            .filter(function (w) { return !!w; })
            .sort(function (a, b) { return b.length - a.length; });

        var rootEl = findContentRoot();
        if (!rootEl) {
            return;
        }

        var counts = {};
        var maxEach = Number(cfg.maxMatchPerWord || 1);

        var walker = document.createTreeWalker(rootEl, NodeFilter.SHOW_TEXT, {
            acceptNode: function (node) {
                if (!node || !node.nodeValue || !node.nodeValue.trim()) {
                    return NodeFilter.FILTER_REJECT;
                }
                var p = node.parentElement;
                if (!p) {
                    return NodeFilter.FILTER_REJECT;
                }
                if (isInExcludedContainer(p)) {
                    return NodeFilter.FILTER_REJECT;
                }
                var tag = p.tagName;
                if (/^(A|CODE|PRE|SCRIPT|STYLE|NOSCRIPT|TEXTAREA)$/i.test(tag)) {
                    return NodeFilter.FILTER_REJECT;
                }
                if (p.closest('.wtt-keyword,.wtt-inline-term')) {
                    return NodeFilter.FILTER_REJECT;
                }
                return NodeFilter.FILTER_ACCEPT;
            }
        });

        var nodes = [];
        var n;
        while ((n = walker.nextNode())) {
            nodes.push(n);
        }

        nodes.forEach(function (node) {
            var text = node.nodeValue || '';
            var lower = text.toLowerCase();
            for (var i = 0; i < words.length; i++) {
                var word = words[i];
                var key = word.toLowerCase();
                if ((counts[key] || 0) >= maxEach) {
                    continue;
                }

                var idx = lower.indexOf(key);
                if (idx < 0) {
                    continue;
                }

                var before = document.createTextNode(text.slice(0, idx));
                var mark = document.createElement('span');
                mark.className = 'wtt-keyword';
                mark.textContent = text.slice(idx, idx + word.length);
                mark.dataset.wttKind = 'term';
                mark.dataset.wttKey = word;
                var after = document.createTextNode(text.slice(idx + word.length));

                var frag = document.createDocumentFragment();
                frag.appendChild(before);
                frag.appendChild(mark);
                frag.appendChild(after);
                node.parentNode.replaceChild(frag, node);

                counts[key] = (counts[key] || 0) + 1;
                registerTrigger(mark);
                break;
            }
        });
    }

    function getInlineCard(el) {
        var raw = String(el.getAttribute('data-wtt-inline') || '');
        if (!raw) {
            return null;
        }
        try {
            return JSON.parse(decodeBase64Url(raw));
        } catch (e) {
            return null;
        }
    }

    function getCachedCard(el) {
        var kind = String(el.dataset.wttKind || '').trim();
        var key = String(el.dataset.wttKey || '').trim();
        var url = String(el.dataset.wttUrl || '').trim();
        var inline = getInlineCard(el);
        if (inline) {
            return inline;
        }

        var manualMap = bootstrap.manualTerms || {};
        if (kind === 'term' && key && manualMap[key]) {
            return manualMap[key];
        }

        var cacheKey = [kind, key, url].join('|');
        return cache.has(cacheKey) ? cache.get(cacheKey) : null;
    }

    function fetchCard(el) {
        var kind = String(el.dataset.wttKind || '').trim();
        var key = String(el.dataset.wttKey || '').trim();
        var url = String(el.dataset.wttUrl || '').trim();
        var inline = getInlineCard(el);
        if (inline) {
            return Promise.resolve(inline);
        }

        var manualMap = bootstrap.manualTerms || {};
        if (kind === 'term' && key && manualMap[key]) {
            return Promise.resolve(manualMap[key]);
        }

        var cacheKey = [kind, key, url].join('|');
        if (cache.has(cacheKey)) {
            return Promise.resolve(cache.get(cacheKey));
        }
        if (!actionUrl) {
            return Promise.resolve(null);
        }

        var params = new URLSearchParams();
        params.set('do', 'card');
        params.set('kind', kind);
        if (key) {
            params.set('key', key);
        }
        if (url) {
            params.set('url', url);
        }
        if (cid > 0) {
            params.set('cid', String(cid));
        }

        return fetch(actionUrl + '?' + params.toString(), {
            method: 'GET',
            credentials: 'same-origin',
            headers: { Accept: 'application/json' }
        }).then(function (r) {
            return r.json();
        }).then(function (data) {
            if (data && data.ok && data.card) {
                cache.set(cacheKey, data.card);
                return data.card;
            }
            return null;
        }).catch(function () {
            return null;
        });
    }

    function renderCard(card) {
        if (!card) {
            pop.innerHTML = '<div class="wtt-loading">暂无可展示内容</div>';
            return;
        }

        var html = '';
        if (card.image) {
            html += '<img class="wtt-cover" src="' + esc(card.image) + '" alt="">';
        }
        html += '<div class="wtt-body">';
        var title = esc(card.title || '');
        if (card.url) {
            html += '<h4 class="wtt-title"><a href="' + esc(card.url) + '" target="_blank" rel="noopener noreferrer">' + title + '</a></h4>';
        } else {
            html += '<h4 class="wtt-title">' + title + '</h4>';
        }
        html += '<div class="wtt-summary">' + String(card.summary || '') + '</div>';

        if (Array.isArray(card.meta) && card.meta.length) {
            html += '<div class="wtt-meta">';
            card.meta.forEach(function (m) {
                html += '<span class="wtt-chip">' + esc(m.label || '') + (m.value ? ' ' + esc(m.value) : '') + '</span>';
            });
            html += '</div>';
        }

        if (Array.isArray(card.items) && card.items.length) {
            html += '<ul class="wtt-list">';
            card.items.forEach(function (item) {
                html += '<li><a href="' + esc(item.url || '#') + '" target="_blank" rel="noopener noreferrer">' + esc(item.title || '') + '</a>';
                if (item.meta) {
                    html += '<small>' + esc(item.meta) + '</small>';
                }
                html += '</li>';
            });
            html += '</ul>';
        }
        html += '</div>';

        pop.innerHTML = html;
    }

    function positionAt(el) {
        var rect = el.getBoundingClientRect();
        pop.style.display = 'block';
        root.classList.add('wtt-visible');

        var margin = 10;
        var popRect = pop.getBoundingClientRect();
        var left = rect.left + rect.width / 2 - popRect.width / 2;
        var top = rect.bottom + margin;

        if (left < margin) {
            left = margin;
        }
        if (left + popRect.width > window.innerWidth - margin) {
            left = window.innerWidth - popRect.width - margin;
        }
        if (top + popRect.height > window.innerHeight - margin) {
            top = rect.top - popRect.height - margin;
        }
        if (top < margin) {
            top = margin;
        }

        pop.style.left = left + 'px';
        pop.style.top = top + 'px';
    }

    function showFor(el) {
        activeEl = el;
        clearTimeout(hideTimer);

        var cached = getCachedCard(el);
        if (cached) {
            renderCard(cached);
            positionAt(el);
            trackOpen(el);
            return;
        }

        renderCard(null);
        positionAt(el);
        fetchCard(el).then(function (card) {
            if (activeEl !== el) {
                return;
            }
            renderCard(card);
            positionAt(el);
            trackOpen(el);
        });
    }

    function trackOpen(el) {
        if (Number(cfg.enableStats || 0) !== 1 || !actionUrl) {
            return;
        }
        var target = String(el.dataset.wttKey || el.dataset.wttUrl || '').trim();
        if (!target) {
            return;
        }
        var params = new URLSearchParams();
        params.set('do', 'track');
        params.set('kind', String(el.dataset.wttKind || 'unknown'));
        params.set('target', target);
        if (cid > 0) {
            params.set('cid', String(cid));
        }
        fetch(actionUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: params.toString()
        }).catch(function () {});
    }

    function prewarmCards() {
        var limit = Number(cfg.prewarmLimit || 0);
        if (limit <= 0) {
            return;
        }
        var nodes = document.querySelectorAll('[data-wtt-kind]');
        var count = 0;
        nodes.forEach(function (el) {
            if (count >= limit) {
                return;
            }
            fetchCard(el).catch(function () {});
            count++;
        });
    }

    function scheduleHide() {
        clearTimeout(hideTimer);
        hideTimer = window.setTimeout(function () {
            activeEl = null;
            pop.style.display = 'none';
            root.classList.remove('wtt-visible');
        }, HIDE_DELAY);
    }

    document.addEventListener('scroll', scheduleHide, true);
    document.addEventListener('click', function (e) {
        if (!pop.contains(e.target)) {
            scheduleHide();
        }
    });

    markTagLinks();
    markLinks();
    markInlineTerms();
    autoMatchKeywords();
    prewarmCards();
})();
