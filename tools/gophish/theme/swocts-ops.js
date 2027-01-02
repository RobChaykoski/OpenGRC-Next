/* SWOCTS GoPhish operator helper add-on (no backend, no data access).
 *
 * Adds a collapsible "Before you launch" panel on the Dashboard and Campaigns
 * pages with the current landing bases (copy buttons), the preflight checklist
 * and links to the surrounding GRC tools. Static client-side hints only; it
 * makes no API calls and reads no campaign/target data.
 */
(function () {
    'use strict';

    var PANEL_ID = 'sw-ops-panel';
    var STORAGE_KEY = 'sw-ops-checklist-v1';

    var LANDING_URLS = [
        { label: 'SWOCTS console landing', url: 'https://gophish.swocts.com/landing' },
        { label: 'Secure Vault landing', url: 'https://sim.secure-vault.me/landing' },
        { label: 'BankingAI landing', url: 'https://sim.bankingai.cloud/landing' }
    ];

    var CHECKS = [
        'Cohort is approved/consented and has at least 10 recipients (or is a documented rehearsal).',
        'Template and landing page have capture_credentials=0 and capture_passwords=0.',
        'Sending profile is strict-TLS external (profile 3) or the internal sink (profile 1) for rehearsals only.',
        'Campaign URL uses an HTTPS landing base for external delivery.',
        'Approval/consent reference and test window are recorded outside GoPhish.',
        'An explicit send-by date is set; complete the campaign after the window.',
        'Collect and validate evidence in OpenGRC; regenerate Reporting after completion.'
    ];

    var LINKS = [
        { label: 'OpenGRC', href: 'https://opengrc.swocts.com/' },
        { label: 'Beyond baseline', href: 'https://opengrc.swocts.com/app/beyond-baseline' },
        { label: 'Reporting', href: 'https://reporting.swocts.com/' },
        { label: 'ARTEX', href: 'https://artex.swocts.com/' }
    ];

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    }

    function loadState() {
        try {
            var raw = window.localStorage.getItem(STORAGE_KEY);
            if (!raw) return [];
            var parsed = JSON.parse(raw);
            return Array.isArray(parsed) ? parsed : [];
        } catch (err) {
            return [];
        }
    }

    function saveState(state) {
        try {
            window.localStorage.setItem(STORAGE_KEY, JSON.stringify(state));
        } catch (err) {
            /* Storage unavailable: checklist still works for this view. */
        }
    }

    function copyText(text, statusNode) {
        function done(ok) {
            statusNode.textContent = ok ? 'Copied' : 'Copy failed - select the URL';
            window.setTimeout(function () { statusNode.textContent = ''; }, 1800);
        }
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(function () { done(true); }, function () { done(false); });
            return;
        }
        try {
            var area = document.createElement('textarea');
            area.value = text;
            area.setAttribute('readonly', 'readonly');
            area.style.position = 'fixed';
            area.style.left = '-9999px';
            document.body.appendChild(area);
            area.select();
            var ok = document.execCommand('copy');
            document.body.removeChild(area);
            done(ok);
        } catch (err) {
            done(false);
        }
    }

    function buildPanel() {
        var panel = el('section', 'sw-ops-panel');
        panel.id = PANEL_ID;
        panel.setAttribute('aria-label', 'Operator quick reference');

        var head = el('div', 'sw-ops-head');
        var titleWrap = el('div', 'sw-ops-title-wrap');
        titleWrap.appendChild(el('span', 'sw-ops-eyebrow', 'Operator quick reference'));
        titleWrap.appendChild(el('h2', 'sw-ops-title', 'Before you launch'));
        head.appendChild(titleWrap);

        var body = el('div', 'sw-ops-body');
        body.id = 'sw-ops-body';

        var toggle = el('button', 'sw-ops-toggle', 'Hide');
        toggle.type = 'button';
        toggle.setAttribute('aria-expanded', 'true');
        toggle.setAttribute('aria-controls', 'sw-ops-body');
        toggle.addEventListener('click', function () {
            var hidden = body.hasAttribute('hidden');
            if (hidden) {
                body.removeAttribute('hidden');
                toggle.textContent = 'Hide';
                toggle.setAttribute('aria-expanded', 'true');
            } else {
                body.setAttribute('hidden', 'hidden');
                toggle.textContent = 'Show';
                toggle.setAttribute('aria-expanded', 'false');
            }
        });
        head.appendChild(toggle);
        panel.appendChild(head);
        panel.appendChild(body);

        var grid = el('div', 'sw-ops-grid');

        var landingCard = el('div', 'sw-ops-card');
        var landingHead = el('h3', 'sw-ops-card-title', 'Landing bases');
        landingCard.appendChild(landingHead);
        landingCard.appendChild(el('span', 'sw-ops-hint', 'Click copy, then paste into the campaign URL field.'));
        var urlList = el('ul', 'sw-ops-urls');
        LANDING_URLS.forEach(function (item) {
            var li = el('li', 'sw-ops-url-item');
            var label = el('span', 'sw-ops-url-label', item.label);
            var code = el('code', 'sw-ops-url-code', item.url);
            var status = el('span', 'sw-ops-copy-status');
            status.setAttribute('aria-live', 'polite');
            var copy = el('button', 'sw-ops-copy', 'Copy');
            copy.type = 'button';
            copy.setAttribute('aria-label', 'Copy ' + item.url);
            copy.addEventListener('click', function () { copyText(item.url, status); });
            li.appendChild(label);
            li.appendChild(code);
            li.appendChild(copy);
            li.appendChild(status);
            urlList.appendChild(li);
        });
        landingCard.appendChild(urlList);
        landingCard.appendChild(el('p', 'sw-ops-note',
            'External delivery requires an HTTPS landing URL. The sim domains are landing-only; the admin console stays on gophish.swocts.com behind Authentik.'));
        grid.appendChild(landingCard);

        var checkCard = el('div', 'sw-ops-card');
        checkCard.appendChild(el('h3', 'sw-ops-card-title', 'Preflight checklist'));
        var saved = loadState();
        var checkList = el('ul', 'sw-ops-checks');
        CHECKS.forEach(function (text, index) {
            var li = el('li', 'sw-ops-check-item');
            var label = el('label', 'sw-ops-check-label');
            var input = document.createElement('input');
            input.type = 'checkbox';
            input.checked = Boolean(saved[index]);
            input.addEventListener('change', function () {
                var state = loadState();
                state[index] = input.checked;
                saveState(state);
            });
            label.appendChild(input);
            label.appendChild(el('span', null, text));
            li.appendChild(label);
            checkList.appendChild(li);
        });
        checkCard.appendChild(checkList);
        var reset = el('button', 'sw-ops-reset', 'Reset checklist');
        reset.type = 'button';
        reset.addEventListener('click', function () {
            saveState([]);
            Array.prototype.forEach.call(checkList.querySelectorAll('input[type="checkbox"]'), function (box) {
                box.checked = false;
            });
        });
        checkCard.appendChild(reset);
        grid.appendChild(checkCard);
        body.appendChild(grid);

        var links = el('div', 'sw-ops-links');
        links.appendChild(el('span', 'sw-ops-links-label', 'Related'));
        LINKS.forEach(function (item) {
            var link = el('a', 'sw-ops-link', item.label);
            link.href = item.href;
            link.target = '_blank';
            link.rel = 'noopener noreferrer';
            links.appendChild(link);
        });
        body.appendChild(links);

        return panel;
    }

    function isTargetPath() {
        var path = (window.location.pathname || '/').replace(/\/+$/, '') || '/';
        return path === '/' || path === '/campaigns' || path.indexOf('/campaigns/') === 0;
    }

    function ensurePanel() {
        var existing = document.getElementById(PANEL_ID);
        if (!isTargetPath()) {
            if (existing && existing.parentNode) existing.parentNode.removeChild(existing);
            return;
        }
        if (existing) return;

        var main = document.querySelector('.main');
        if (!main) return;

        var panel = buildPanel();
        var anchor = main.querySelector('h1.page-header');
        while (anchor && anchor.parentElement && anchor.parentElement !== main) {
            anchor = anchor.parentElement;
        }
        if (anchor && anchor.parentElement === main) {
            main.insertBefore(panel, anchor.nextSibling);
        } else {
            main.insertBefore(panel, main.firstChild);
        }
    }

    function start() {
        ensurePanel();
        window.setInterval(ensurePanel, 1000);
        window.addEventListener('popstate', ensurePanel);
        window.addEventListener('hashchange', ensurePanel);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
