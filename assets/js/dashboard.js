/* _Core – the dashboard: „Informacje o serwisie” and „Próby logowania” asked again every 30 s (while the tab is in
   sight, and at once when it comes back); a changed one is swapped in place, its opened „Pokaż wszystkie” kept open.
   „Historia” keeps itself fresh (addons/history/assets/history.js). */
(function () {
    var config = window.coreDashboard;

    if (!config || !window.fetch) {
        return;
    }

    var last = {};
    // the page of „Próby logowania”'s list – the refresh keeps it
    var page = {};
    // its filter (Wszystkie / Udane / Nieudane)
    var kind = {};
    // the loader stays at least this long – like „Historia”'s, it shows the widget was asked again
    var LOADER_MIN = 400;

    function busy(inside, on, part) {
        var root = part ? inside.querySelector('[data-core-part="' + part + '"]') : inside.querySelector('.core-info');

        if (root) {
            root.classList.toggle('is-loading', on);
        }
    }

    function normal(html) {
        // the nonces don't count as a change
        return html.replace(/name="_wpnonce" value="[^"]*"/g, '');
    }

    // part: only that one ([data-core-part]) gets the loader and is swapped – a page of a list, the rest is the same
    function refresh(key, part) {
        var inside = document.querySelector('#' + config.widgets[key] + ' .inside');

        if (!inside || inside.closest('.closed')) {
            return;
        }

        var data = new FormData();

        data.set('action', 'core_widget');
        data.set('_wpnonce', config.nonce);
        data.set('widget', key);
        data.set('page', String(page[key] || 1));
        data.set('kind', kind[key] || 'all');

        var started = Date.now();

        busy(inside, true, part);

        fetch(config.ajaxUrl, { method: 'POST', body: data, credentials: 'same-origin' })
            .then(function (response) { return response.json(); })
            .then(function (json) {
                return new Promise(function (resolve) {
                    setTimeout(function () { resolve(json); }, Math.max(0, LOADER_MIN - (Date.now() - started)));
                });
            })
            .then(function (json) {
                busy(inside, false, part);

                if (!json || !json.success) {
                    return;
                }

                var html = json.data.html;

                if (part) {
                    var old = inside.querySelector('[data-core-part="' + part + '"]');
                    var holder = document.createElement('div');

                    holder.innerHTML = html;

                    var fresh = holder.querySelector('[data-core-part="' + part + '"]');

                    if (old && fresh) {
                        old.replaceWith(fresh);
                        last[key] = normal(inside.innerHTML);

                        return;
                    }
                }

                var before = last[key] !== undefined ? last[key] : normal(inside.innerHTML);

                last[key] = normal(html);

                if (last[key] === before || normal(inside.innerHTML) === last[key]) {
                    return;
                }

                // what was opened stays open
                var opened = Array.prototype.map.call(inside.querySelectorAll('details'), function (node) { return node.open; });

                inside.innerHTML = html;
                Array.prototype.forEach.call(inside.querySelectorAll('details'), function (node, i) {
                    if (opened[i]) {
                        node.open = true;
                    }
                });

                inside.classList.remove('core-live-updated');
                void inside.offsetWidth;
                inside.classList.add('core-live-updated');
            })
            .catch(function () { busy(inside, false, part); });
    }

    function all() {
        if (document.hidden) {
            return;
        }

        Object.keys(config.widgets).forEach(refresh);
    }

    // the pager – the page asked at once, with the loader
    document.addEventListener('click', function (event) {
        var button = event.target.closest ? event.target.closest('[data-core-page], [data-core-kind]') : null;

        if (!button || button.disabled) {
            return;
        }

        Object.keys(config.widgets).forEach(function (key) {
            if (button.closest('#' + config.widgets[key])) {
                event.preventDefault();

                // a chip: its list from the first page
                if (button.hasAttribute('data-core-kind')) {
                    kind[key] = button.getAttribute('data-core-kind');
                    page[key] = 1;
                } else {
                    page[key] = Math.max(1, parseInt(button.getAttribute('data-core-page'), 10) || 1);
                }

                var part = button.closest('[data-core-part]');

                refresh(key, part ? part.getAttribute('data-core-part') : null);
            }
        });
    });

    setInterval(all, (parseInt(config.poll, 10) || 30) * 1000);
    document.addEventListener('visibilitychange', all);
})();
