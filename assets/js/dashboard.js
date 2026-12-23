/* _Core – „Pulpit”: „Informacje o serwisie”, „Treści” and „Próby logowania” asked again every 10 s, all of them in one
   request (while the tab is in sight, and at once when it comes back). Quietly: a small ring in the widget's title bar while asking, and of what came
   back only what changed is put in – those elements light up for a moment, as the new events in „Historia”.
   A page or a chip of „Próby logowania” (the user's own click) – the loader on that list.
   „Historia” keeps itself fresh (addons/history/assets/history.js), with the same ring (window.coreFetching). */
(function () {
    var config = window.coreDashboard;

    // the ring in the title bar of the widget the element is in – asked by this script and by „Historia”
    var pending = new WeakMap();
    var RING_MIN = 800;

    function fetching(element, on) {
        var box = element && element.closest ? element.closest('.postbox') : null;

        if (!box) {
            return;
        }

        var state = pending.get(box) || { count: 0, since: 0, timer: null };

        if (on) {
            clearTimeout(state.timer);
            state.since = state.count ? state.since : Date.now();
            state.count++;
            box.classList.add('core-fetching');
        } else {
            state.count = Math.max(0, state.count - 1);

            if (!state.count) {
                // seen at least for a moment – a quick answer doesn't just blink
                state.timer = setTimeout(function () {
                    if (!state.count) {
                        box.classList.remove('core-fetching');
                    }
                }, Math.max(0, RING_MIN - (Date.now() - state.since)));
            }
        }

        pending.set(box, state);
    }

    window.coreFetching = fetching;

    if (!config || !window.fetch) {
        return;
    }

    // the page of „Próby logowania”'s list and its filter (Wszystkie / Udane / Nieudane) – the refresh keeps them
    var page = {};
    var kind = {};
    // and the day and the person („Wszystkie dni ▾ | Wszyscy ▾”)
    var day = {};
    var who = {};
    // „Błędy”: the marks' filter (Oznaczenia ▾)
    var markFilter = {};
    // the list's loader (a click) stays at least this long – like „Historia”'s
    var LOADER_MIN = 400;
    // what lights up when something in it changed – the smallest whole thing, not a single number
    var UNITS = '.core-package, .core-info__row, .core-addon, .core-logins__item, .core-logins__period, .core-logins__day, .core-info__note, .core-info__site, .core-info__env';

    function busy(inside, on, part) {
        var root = inside.querySelector('[data-core-part="' + part + '"]');

        if (root) {
            root.classList.toggle('is-loading', on);
        }
    }

    // the light of the last change off – the server's markup doesn't have it, so left on it would count as a change and
    // light up again with every refresh
    function unlight(root) {
        Array.prototype.forEach.call(root.querySelectorAll('.core-live-changed'), function (node) {
            node.classList.remove('core-live-changed');

            if (!node.classList.length) {
                node.removeAttribute('class');
            }
        });
    }

    // a list (the attempts, the errors, the mails): its rows matched by what they say, not by their place – a new one at
    // the top moves the others down, it doesn't change them; only the new and the changed ones light up
    function syncList(old, fresh, changed) {
        var left = Array.prototype.slice.call(old.children);
        var rows = Array.prototype.map.call(fresh.children, function (row) {
            var at = left.findIndex(function (mine) { return mine.isEqualNode(row); });

            if (at !== -1) {
                return left.splice(at, 1)[0];
            }

            var node = row.cloneNode(true);

            // a day's name („Dziś” → „Wczoraj”) is not news
            if (!node.classList.contains('core-day')) {
                changed.push(node);
            }

            return node;
        });

        left.forEach(function (row) { row.remove(); });
        rows.forEach(function (row, i) {
            if (old.children[i] !== row) {
                old.insertBefore(row, old.children[i] || null);
            }
        });
    }

    // the new markup into the old, node by node: only what differs is changed, the rest stays as it is (an opened
    // <details>, a focused button); the changed ones collected to light up
    function sync(old, fresh, changed) {
        if (old.isEqualNode(fresh)) {
            return;
        }

        if (old.nodeType === 3 && fresh.nodeType === 3) {
            old.textContent = fresh.textContent;
            changed.push(old.parentNode);
            return;
        }

        if (old.nodeType === 1 && fresh.nodeType === 1 && old.matches('.core-logins__list') && fresh.matches('.core-logins__list')) {
            syncList(old, fresh, changed);
            return;
        }

        var same = old.nodeType === 1 && fresh.nodeType === 1 && old.tagName === fresh.tagName && old.childNodes.length === fresh.childNodes.length;

        if (!same) {
            var parent = old.parentNode;
            var node = fresh.cloneNode(true);

            parent.replaceChild(node, old);
            changed.push(node.nodeType === 1 ? node : parent);
            return;
        }

        // the attributes: a class, a style (the chart's bars), a value
        var differs = false;

        Array.prototype.forEach.call(fresh.attributes, function (attribute) {
            if (old.getAttribute(attribute.name) !== attribute.value) {
                old.setAttribute(attribute.name, attribute.value);
                differs = true;
            }
        });
        Array.prototype.slice.call(old.attributes).forEach(function (attribute) {
            if (!fresh.hasAttribute(attribute.name) && attribute.name !== 'open') {
                old.removeAttribute(attribute.name);
                differs = true;
            }
        });

        if (differs) {
            changed.push(old);
        }

        for (var i = 0; i < fresh.childNodes.length; i++) {
            sync(old.childNodes[i], fresh.childNodes[i], changed);
        }
    }

    function light(changed) {
        var seen = [];

        changed.forEach(function (node) {
            if (!node || node.nodeType !== 1 || node.closest('form') && node.matches('input')) {
                return;
            }

            var unit = node.closest(UNITS) || node;

            if (seen.indexOf(unit) !== -1 || seen.some(function (other) { return other.contains(unit); })) {
                return;
            }

            seen.push(unit);
        });

        seen.forEach(function (unit) {
            unit.classList.remove('core-live-changed');
            void unit.offsetWidth;
            unit.classList.add('core-live-changed');
        });
    }

    // part: a click on a page or a chip – that part gets the loader and is swapped whole; without – the quiet refresh
    function refresh(key, part) {
        var inside = document.querySelector('#' + config.widgets[key] + ' .inside');

        if (!inside || inside.closest('.closed') || (!part && inside.querySelector('.core-dropdown.is-open'))) {
            return;
        }

        var data = new FormData();

        data.set('action', 'core_widget');
        data.set('_wpnonce', config.nonce);
        data.set('widget', key);
        data.set('page', String(page[key] || 1));
        data.set('kind', kind[key] || 'all');
        data.set('day', day[key] || '');
        data.set('who', who[key] || '');
        data.set('mark', markFilter[key] || '');

        var started = Date.now();

        fetching(inside, true);

        if (part) {
            busy(inside, true, part);
        }

        fetch(config.ajaxUrl, { method: 'POST', body: data, credentials: 'same-origin' })
            .then(function (response) { return response.json(); })
            .then(function (json) {
                return new Promise(function (resolve) {
                    setTimeout(function () { resolve(json); }, part ? Math.max(0, LOADER_MIN - (Date.now() - started)) : 0);
                });
            })
            .then(function (json) {
                if (part) {
                    busy(inside, false, part);
                }

                if (json && json.success) {
                    apply(inside, json.data.html, part);
                }
            })
            .catch(function () {
                if (part) {
                    busy(inside, false, part);
                }
            })
            .finally(function () { fetching(inside, false); });
    }

    // what came back put in: a part (a click) swapped whole; else only what changed, lit up for a moment
    function apply(inside, html, part) {
        var holder = document.createElement('div');

        holder.innerHTML = html;

        if (part) {
            var old = inside.querySelector('[data-core-part="' + part + '"]');
            var fresh = holder.querySelector('[data-core-part="' + part + '"]');

            if (old && fresh) {
                old.replaceWith(fresh);
                return;
            }
        }

        var root = inside.querySelector('.core-info');
        var next = holder.querySelector('.core-info');

        if (!root || !next) {
            inside.innerHTML = html;
            return;
        }

        // the nonces don't count as a change
        Array.prototype.forEach.call(next.querySelectorAll('input[name="_wpnonce"]'), function (input) {
            var mine = root.querySelector('input[name="_wpnonce"]');

            if (mine) {
                input.value = mine.value;
                input.setAttribute('value', mine.getAttribute('value'));
            }
        });

        var changed = [];

        unlight(root);
        // Cloudflare hides the e-mail addresses in the page and its script puts them back as separate pieces of text –
        // joined again, else a row with an address and more words would differ from the same row in the answer
        root.normalize();
        next.normalize();
        sync(root, next, changed);
        light(changed);
    }

    // every tile on the page in one request – each with its page and filters; a tile with an open dropdown waits
    function all() {
        if (document.hidden) {
            return;
        }

        var insides = {};
        var data = new FormData();

        Object.keys(config.widgets).forEach(function (key) {
            var inside = document.querySelector('#' + config.widgets[key] + ' .inside');

            if (!inside || inside.closest('.closed') || inside.querySelector('.core-dropdown.is-open')) {
                return;
            }

            insides[key] = inside;
            data.append('widgets[]', key);
            data.set('state[' + key + '][page]', String(page[key] || 1));
            data.set('state[' + key + '][kind]', kind[key] || 'all');
            data.set('state[' + key + '][day]', day[key] || '');
            data.set('state[' + key + '][who]', who[key] || '');
            data.set('state[' + key + '][mark]', markFilter[key] || '');
        });

        var keys = Object.keys(insides);

        if (!keys.length) {
            return;
        }

        data.set('action', 'core_widget');
        data.set('_wpnonce', config.nonce);
        data.set('widget', 'batch');
        keys.forEach(function (key) { fetching(insides[key], true); });

        fetch(config.ajaxUrl, { method: 'POST', body: data, credentials: 'same-origin' })
            .then(function (response) { return response.json(); })
            .then(function (json) {
                if (!json || !json.success) {
                    return;
                }

                keys.forEach(function (key) {
                    // a tile clicked meanwhile (a page, a filter) – its own answer counts, not this one
                    if (typeof json.data.html[key] === 'string' && !insides[key].querySelector('.is-loading')) {
                        apply(insides[key], json.data.html[key]);
                    }
                });
            })
            .catch(function () {})
            .finally(function () {
                keys.forEach(function (key) { fetching(insides[key], false); });
            });
    }

    // the dropdowns of these widgets („Historia” opens its own): one open at a time, a click elsewhere closes it
    function openMenu(menu, on) {
        var list = menu.querySelector('.core-dropdown__list');

        list.hidden = !on;
        menu.classList.toggle('is-open', on);
        menu.querySelector('.core-dropdown__toggle, .core-history__flag-toggle').setAttribute('aria-expanded', on ? 'true' : 'false');
    }

    function ours(node) {
        return Object.keys(config.widgets).some(function (key) { return node.closest('#' + config.widgets[key]); });
    }

    document.addEventListener('click', function (event) {
        var toggle = event.target.closest ? event.target.closest('.core-dropdown__toggle, .core-history__flag-toggle') : null;

        Array.prototype.forEach.call(document.querySelectorAll('.core-dropdown.is-open'), function (menu) {
            if (ours(menu) && (!toggle || !menu.contains(toggle))) {
                openMenu(menu, false);
            }
        });

        if (toggle && ours(toggle)) {
            var menu = toggle.closest('.core-dropdown');

            openMenu(menu, menu.querySelector('.core-dropdown__list').hidden);
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            Array.prototype.forEach.call(document.querySelectorAll('.core-dropdown.is-open'), function (menu) {
                if (ours(menu)) {
                    openMenu(menu, false);
                }
            });
        }
    });

    // the chart: the chosen day in colour (the server draws it so too – the refresh sees no change)
    function markChart(inside, value) {
        var chart = inside.querySelector('.core-logins__chart');

        if (!chart) {
            return;
        }

        chart.classList.toggle('has-pick', !!value);
        Array.prototype.forEach.call(chart.querySelectorAll('[data-core-chart-day]'), function (node) {
            node.classList.toggle('is-picked', node.getAttribute('data-core-chart-day') === value);
        });
    }

    // a day of the chart: the list of that day (again – all days); on a bar – also its kind
    function chartPick(event) {
        var target = event.target.closest ? event.target.closest('[data-core-chart-day]') : null;

        if (!target || (event.type === 'keydown' && event.key !== 'Enter' && event.key !== ' ')) {
            return;
        }

        Object.keys(config.widgets).forEach(function (key) {
            var inside = target.closest('#' + config.widgets[key] + ' .inside');

            if (!inside) {
                return;
            }

            event.preventDefault();

            var value = target.getAttribute('data-core-chart-day');
            var bar = event.target.closest('[data-core-chart-kind]');

            if (bar) {
                day[key] = value;
                kind[key] = bar.getAttribute('data-core-chart-kind');
            } else {
                day[key] = day[key] === value ? '' : value;
            }

            page[key] = 1;
            markChart(inside, day[key]);
            refresh(key, 'attempts');
        });
    }

    document.addEventListener('click', chartPick);
    document.addEventListener('keydown', chartPick);

    // the pager, the chips and the dropdowns' choices – asked at once, with the list's loader
    document.addEventListener('click', function (event) {
        var button = event.target.closest ? event.target.closest('[data-core-page], [data-core-kind], [data-core-day], [data-core-who], [data-core-markfilter], [data-core-clear]') : null;

        if (!button || button.disabled) {
            return;
        }

        Object.keys(config.widgets).forEach(function (key) {
            if (button.closest('#' + config.widgets[key])) {
                event.preventDefault();

                // „Wyczyść filtry”: all of them off; a chip or a choice: its list from the first page
                if (button.hasAttribute('data-core-clear')) {
                    kind[key] = 'all';
                    day[key] = '';
                    who[key] = '';
                    markFilter[key] = '';
                    page[key] = 1;
                    markChart(button.closest('.inside'), '');
                } else if (button.hasAttribute('data-core-kind')) {
                    kind[key] = button.getAttribute('data-core-kind');
                    page[key] = 1;
                } else if (button.hasAttribute('data-core-day')) {
                    day[key] = button.getAttribute('data-core-day');
                    page[key] = 1;
                    markChart(button.closest('.inside'), day[key]);
                } else if (button.hasAttribute('data-core-who')) {
                    who[key] = button.getAttribute('data-core-who');
                    page[key] = 1;
                } else if (button.hasAttribute('data-core-markfilter')) {
                    markFilter[key] = button.getAttribute('data-core-markfilter');
                    page[key] = 1;
                } else {
                    page[key] = Math.max(1, parseInt(button.getAttribute('data-core-page'), 10) || 1);
                }

                var part = button.closest('[data-core-part]');

                refresh(key, part ? part.getAttribute('data-core-part') : 'attempts');
            }
        });
    });

    // „Błędy”: a row's flag – the mark set (or taken off), then the list drawn again with it
    document.addEventListener('click', function (event) {
        var item = event.target.closest ? event.target.closest('[data-core-mark]') : null;

        if (!item || !ours(item)) {
            return;
        }

        event.preventDefault();

        var menu = item.closest('.core-dropdown');
        var data = new FormData();

        openMenu(menu, false);
        data.set('action', 'core_errors_mark');
        data.set('_wpnonce', config.nonce);
        data.set('id', item.getAttribute('data-core-error'));
        data.set('mark', item.getAttribute('data-core-mark'));
        fetching(item, true);

        fetch(config.ajaxUrl, { method: 'POST', body: data, credentials: 'same-origin' })
            .then(function (response) { return response.json(); })
            .then(function (json) {
                if (!json || !json.success) {
                    throw new Error('mark');
                }

                refresh('errors', 'errors');
            })
            .catch(function () {
                if (window.coreNotice) {
                    window.coreNotice(config.markError, true);
                }
            })
            .finally(function () { fetching(menu, false); });
    });

    setInterval(all, (parseInt(config.poll, 10) || 10) * 1000);
    document.addEventListener('visibilitychange', all);
})();
