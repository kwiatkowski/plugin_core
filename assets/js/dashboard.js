/* _Core – the dashboard: „Informacje o serwisie” and „Próby logowania” asked again every 30 s (while the tab is in
   sight, and at once when it comes back); a changed one is swapped in place, its opened „Pokaż wszystkie” kept open.
   „Historia” keeps itself fresh (addons/history/assets/history.js). */
(function () {
    var config = window.coreDashboard;

    if (!config || !window.fetch) {
        return;
    }

    var last = {};
    // the loader stays at least this long – like „Historia”'s, it shows the widget was asked again
    var LOADER_MIN = 400;

    function busy(inside, on) {
        var root = inside.querySelector('.core-info');

        if (root) {
            root.classList.toggle('is-loading', on);
        }
    }

    function normal(html) {
        // the nonces don't count as a change
        return html.replace(/name="_wpnonce" value="[^"]*"/g, '');
    }

    function refresh(key) {
        var inside = document.querySelector('#' + config.widgets[key] + ' .inside');

        if (!inside || inside.closest('.closed')) {
            return;
        }

        var data = new FormData();

        data.set('action', 'core_widget');
        data.set('_wpnonce', config.nonce);
        data.set('widget', key);

        var started = Date.now();

        busy(inside, true);

        fetch(config.ajaxUrl, { method: 'POST', body: data, credentials: 'same-origin' })
            .then(function (response) { return response.json(); })
            .then(function (json) {
                return new Promise(function (resolve) {
                    setTimeout(function () { resolve(json); }, Math.max(0, LOADER_MIN - (Date.now() - started)));
                });
            })
            .then(function (json) {
                busy(inside, false);

                if (!json || !json.success) {
                    return;
                }

                var html = json.data.html;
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
            .catch(function () { busy(inside, false); });
    }

    function all() {
        if (document.hidden) {
            return;
        }

        Object.keys(config.widgets).forEach(refresh);
    }

    setInterval(all, (parseInt(config.poll, 10) || 30) * 1000);
    document.addEventListener('visibilitychange', all);
})();
