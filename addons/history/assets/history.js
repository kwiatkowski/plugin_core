/* _Core – Historia (addons/history): the events' list in its tab (views/tab.php) and in the dashboard widget
   (views/widget.php). Everything over AJAX (core_history): the chips, the pages, the search, the period, „Filtry”;
   every few seconds (config.poll) it asks for newer events – on the first page they come in at the top, marked „nowe”, elsewhere a bar says
   how many there are. */
(function () {
    var config = window.coreHistory;

    if (!config) {
        return;
    }

    var W = config.words;

    var TYPE_ICON = {
        content: 'edit',
        media: 'format-image',
        login: 'admin-network',
        users: 'admin-users',
        plugins: 'admin-plugins',
        settings: 'admin-settings',
        forms: 'email'
    };

    var ACTION_ICON = {
        post_trashed: 'trash',
        post_deleted: 'trash',
        media_deleted: 'trash',
        user_deleted: 'trash',
        removed: 'trash',
        updated: 'update',
        downgraded: 'undo',
        installed: 'download',
        post_published: 'visibility',
        post_created: 'plus',
        media_added: 'upload',
        user_created: 'plus',
        user_role: 'groups',
        password_reset: 'admin-network',
        password_reset_asked: 'email-alt'
    };

    // the badge's colour says what happened: removed – red, changed – yellow, updated – green, the rest – blue
    var ACTION_TONE = {
        post_trashed: 'removed', post_deleted: 'removed', media_deleted: 'removed', user_deleted: 'removed',
        removed: 'removed', login_failed: 'removed', login_locked: 'removed', form_failed: 'removed',
        post_updated: 'changed', post_unpublished: 'changed', media_updated: 'changed', user_updated: 'changed',
        user_role: 'changed', settings: 'changed', theme_switched: 'changed', plugin_off: 'changed', downgraded: 'changed',
        updated: 'updated'
    };

    function tone(row) {
        return ACTION_TONE[row.action] || (row.level === 'error' ? 'removed' : row.level === 'warning' ? 'changed' : 'done');
    }

    // Polish: 1 zdarzenie, 2–4 zdarzenia, 5+ zdarzeń (12–14 too)
    function plural(count, forms) {
        var tens = count % 100;
        var ones = count % 10;

        if (count === 1) {
            return forms[0];
        }

        return ones >= 2 && ones <= 4 && (tens < 12 || tens > 14) ? forms[1] : forms[2];
    }

    function el(tag, className, text) {
        var node = document.createElement(tag);

        if (className) {
            node.className = className;
        }

        if (text !== undefined && text !== null) {
            node.textContent = text;
        }

        return node;
    }

    function icon(name) {
        var node = el('span', 'dashicons dashicons-' + name);

        node.setAttribute('aria-hidden', 'true');

        return node;
    }

    function number(value) {
        return Number(value || 0).toLocaleString('pl-PL');
    }

    // once per box: the widget starts itself right after its markup (views/widget.php), the rest when the page is read
    function start(box) {
        if (!box || box.hasAttribute('data-ready')) {
            return;
        }

        box.setAttribute('data-ready', '1');
        init(box);
    }

    function startAll() {
        Array.prototype.forEach.call(document.querySelectorAll('.core-history[data-mode]'), start);
    }

    window.coreHistoryStart = start;

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', startAll);
    } else {
        startAll();
    }

    function init(box) {
        var widget = box.getAttribute('data-mode') === 'widget';
        // wp_localize_script() hands numbers over as strings
        var per = parseInt(widget ? config.widgetPer : config.tabPer, 10) || 10;
        var list = box.querySelector('.core-history__list');
        var chips = box.querySelector('.core-history__chips');
        var person = box.querySelector('.core-history__who') || box.querySelector('.core-dropdown');
        var dateMenu = box.querySelector('.core-history__date');
        var markMenu = box.querySelector('.core-history__marks');
        var kindMenu = box.querySelector('.core-history__kind');
        var pager = box.querySelector('.core-history__pager');
        var freshBar = box.querySelector('.core-history__fresh');
        var panel = box.querySelector('.core-history__panel');
        var toggle = box.querySelector('.core-history__toggle');
        var period = box.querySelector('.core-history__period');
        var csv = box.querySelector('.core-history__csv');

        var state = {
            page: 1, type: '', days: 7, from: '', to: '', q: '',
            users: [], roles: [], hide_me: false, level: '', source: '', ip: '', object: '', mark: ''
        };

        // the newest event seen; the ones that came in since – marked; the details left open – open again after a redraw
        var last = 0;
        // the marks' counter of the list on screen – another device marking changes it
        var marked = null;
        var fresh = {};
        var opened = {};
        var request = 0;
        var pages = 1;
        // set while the script itself changes the fields – their `change` isn't the user's
        var quiet = false;

        // ---- asking the server

        // the answer to a stale nonce (logged in again since the page loaded) carries a new one: kept, asked once more
        function renewed(json) {
            var nonce = json && !json.success && json.data && json.data.nonce;

            if (!nonce || nonce === config.nonce) {
                return false;
            }

            config.nonce = nonce;

            return true;
        }

        function query(extra, again) {
            var data = new FormData();
            var all = Object.assign({}, state, extra || {});

            data.set('action', 'core_history');
            data.set('_wpnonce', config.nonce);
            data.set('per', String(all.per || per));

            if (widget) {
                data.set('widget', '1');
            }

            Object.keys(all).forEach(function (key) {
                var value = all[key];

                if (key === 'per') {
                    return;
                }

                if (Array.isArray(value)) {
                    value.forEach(function (item) { data.append(key + '[]', item); });
                } else if (typeof value === 'boolean') {
                    if (value) {
                        data.set(key, '1');
                    }
                } else if (value !== '' && value !== null && value !== undefined) {
                    data.set(key, String(value));
                }
            });

            // the ring in the widget's title bar (assets/js/dashboard.js)
            var ring = window.coreFetching || function () {};

            ring(box, true);

            return fetch(config.ajaxUrl, { method: 'POST', body: data, credentials: 'same-origin' })
                .then(function (response) { return response.json(); })
                .then(function (json) {
                    if (!again && renewed(json)) {
                        return query(extra, true);
                    }

                    if (!json || !json.success) {
                        throw new Error('history');
                    }

                    return json.data;
                })
                .finally(function () { ring(box, false); });
        }

        // a click (a page, a chip, a filter): the loader stays at least this long – it shows something happened
        var LOADER_MIN = 400;

        function load(mark) {
            var mine = ++request;
            var before = last;
            var started = Date.now();

            // the new ones coming in by themselves: only the ring in the title bar; the user's own: the list's loader
            if (!mark) {
                box.classList.add('is-loading');
            }

            return query({ stats: widget ? 1 : 0 }).then(function (data) {
                // the new ones coming in by themselves – at once; the user's own – after the loader's moment
                var wait = mark ? 0 : Math.max(0, LOADER_MIN - (Date.now() - started));

                return new Promise(function (resolve) { setTimeout(function () { resolve(data); }, wait); });
            }).then(function (data) {
                if (mine !== request) {
                    return;
                }

                if (mark && before) {
                    data.rows.forEach(function (row) {
                        if (row.id > before) {
                            fresh[row.id] = true;
                        }
                    });
                }

                last = Math.max(last, data.last || 0);
                marked = data.marked || 0;
                pages = data.pages;
                freshBar.hidden = true;
                draw(data);
            }).catch(function () {
                if (mine === request) {
                    list.textContent = '';
                    list.appendChild(el('p', 'core-history__empty', W.error));
                }
            }).finally(function () {
                if (mine === request) {
                    box.classList.remove('is-loading');
                }
            });
        }

        // every config.poll seconds: anything newer than the newest one seen (with the same filters)?
        function poll() {
            if (document.hidden || !last) {
                return;
            }

            query({ since: last, page: 1, per: 5 }).then(function (data) {
                // marked or unmarked on another device: this page drawn again, quietly (no counter yet – this one's it)
                if (marked === null) {
                    marked = data.marked || 0;
                } else if ((data.marked || 0) !== marked) {
                    load(true);
                    return;
                }

                if (!data.total) {
                    last = Math.max(last, data.last || 0);
                    return;
                }

                if (state.page === 1) {
                    load(true);
                } else {
                    freshBar.textContent = W.newOnes.replace('%d', data.total);
                    freshBar.hidden = false;
                }
            }).catch(function () {});
        }

        setInterval(poll, (parseInt(config.poll, 10) || 30) * 1000);

        // back to the tab (the tablet woken up) – asked at once, not after the next interval
        document.addEventListener('visibilitychange', function () {
            if (!document.hidden) {
                poll();
            }
        });

        // the page taken back from the browser's memory (back, the tablet's browser restoring its tab) – drawn anew
        window.addEventListener('pageshow', function (event) {
            if (event.persisted) {
                load(true);
            }
        });

        // the widget: „ostrzeżenia” – only those on the list; a second click, „Wszystko” or the chip's × – all again
        function problems(on) {
            state.level = on ? 'problems' : '';
            state.page = 1;
            Array.prototype.forEach.call(box.querySelectorAll('.core-history__stat-warnings'), function (other) {
                // the list is always the 7 days – that's the one lit
                other.classList.toggle('is-on', on && !!other.closest('[data-period="week"]'));
                other.setAttribute('aria-pressed', on ? 'true' : 'false');
            });
        }

        // the widget: „ostrzeżenia” – only those on the list (again – all)
        Array.prototype.forEach.call(box.querySelectorAll('.core-history__stat-warnings'), function (stat) {
            function pick(event) {
                if (event.type === 'keydown' && event.key !== 'Enter' && event.key !== ' ') {
                    return;
                }

                event.preventDefault();
                problems(state.level !== 'problems');
                load();
            }

            stat.addEventListener('click', pick);
            stat.addEventListener('keydown', pick);
        });

        freshBar.addEventListener('click', function () {
            state.page = 1;
            load(true);
        });

        // ---- drawing

        // „Wyczyść filtry” (the widget): there while a kind, a day, a person or the warnings are chosen
        var clear = box.querySelector('.core-dropdowns__clear');

        function drawClear() {
            if (clear) {
                clear.hidden = !(state.type || state.users.length || state.from || state.to || state.mark || state.level === 'problems');
            }
        }

        if (clear) {
            clear.addEventListener('click', function () {
                if (state.level === 'problems') {
                    problems(false);
                }

                state.type = '';
                state.users = [];
                state.from = '';
                state.to = '';
                state.mark = '';
                state.page = 1;
                load();
            });
        }

        function draw(data) {
            drawChips(data.counts || {});
            drawPeople(data.people);
            drawDays(data.dayList);
            drawMarks(data.markList);
            drawClear();
            drawStats(data.stats);
            drawList(data.rows);
            drawPager(data.total);
            syncCsv();

            // „nowe” for a minute
            setTimeout(function () {
                fresh = {};
                Array.prototype.forEach.call(list.querySelectorAll('.is-new'), function (node) { node.classList.remove('is-new'); });
            }, 60000);
        }

        function drawChips(counts) {
            if (!chips) {
                return;
            }

            // the widget: the mockup's few – content, logins, plugins (and the one chosen)
            var types = Object.keys(config.types).filter(function (type) {
                return ((counts[type] || 0) > 0 && (!widget || ['content', 'login', 'plugins'].indexOf(type) > -1)) || state.type === type;
            });
            var total = Object.keys(counts).reduce(function (sum, type) { return sum + counts[type]; }, 0);

            chips.textContent = '';

            var only = widget && state.level === 'problems';

            drawKinds(types, counts, total, only);

            [''].concat(types).forEach(function (type) {
                var on = state.type === type && !(only && !type);
                var chip = el('button', 'core-chip core-history__chip' + (on ? ' is-on' : ''));

                chip.type = 'button';
                chip.setAttribute('role', 'tab');
                chip.setAttribute('aria-selected', on ? 'true' : 'false');
                chip.appendChild(document.createTextNode(type ? (widget && config.short[type]) || config.types[type] : W.all));

                chip.appendChild(el('b', '', number(type ? counts[type] || 0 : total)));

                chip.addEventListener('click', function () {
                    if (only && !type) {
                        problems(false);
                    }

                    state.type = type;
                    state.page = 1;
                    load();
                });
                chips.appendChild(chip);
            });

            // the warnings only – a chip that says so, × to go back
            if (only) {
                var off = el('button', 'core-chip core-history__chip core-history__chip--problems is-on', W.problemsOnly);

                off.type = 'button';
                off.title = W.problemsOff;
                off.appendChild(icon('no-alt'));
                off.addEventListener('click', function () {
                    problems(false);
                    load();
                });
                chips.appendChild(off);
            }
        }

        // the widget: „Wszyscy ▾” – the people on this list, the chosen one filters it
        function face(who, className) {
            var node = el('span', className + ' core-history__avatar core-history__avatar--' + who.hue);

            node.appendChild(el('span', 'core-history__initials', who.initials));

            if (who.avatar) {
                var photo = new Image();

                photo.className = 'core-history__photo';
                photo.alt = '';
                photo.onerror = function () { photo.remove(); };
                photo.src = who.avatar;
                node.appendChild(photo);
            }

            return node;
        }

        // the dropdowns on the right – the date and the person, one look
        function openMenu(menu, on) {
            if (!menu) {
                return;
            }

            var button = menu.querySelector('.core-dropdown__toggle');

            menu.querySelector('.core-dropdown__list').hidden = !on;
            menu.classList.toggle('is-open', on);
            button.setAttribute('aria-expanded', on ? 'true' : 'false');
        }

        function openPeople(on) {
            openMenu(person, on);
        }

        // „Wszystkie dni ▾”: the days on this list – one chosen, the list of that day
        function drawDays(days) {
            if (!dateMenu || !days) {
                return;
            }

            var chosen = state.from && state.from === state.to ? state.from : '';
            var button = dateMenu.querySelector('.core-dropdown__toggle');
            var menu = dateMenu.querySelector('.core-dropdown__list');
            var found = days.filter(function (day) { return day.day === chosen; })[0];

            if (chosen && !found) {
                found = { day: chosen, label: chosen, count: 0 };
                days = [found].concat(days);
            }

            dateMenu.hidden = !days.length;
            dateMenu.classList.toggle('is-chosen', !!chosen);
            button.textContent = '';
            button.title = found ? found.label : W.allDays;
            button.appendChild(icon('calendar-alt'));
            button.appendChild(el('span', 'core-dropdown__name', found ? found.label : W.allDays));
            button.appendChild(icon('arrow-down-alt2'));
            menu.textContent = '';

            [null].concat(days).forEach(function (day) {
                var value = day ? day.day : '';
                var item = el('button', 'core-dropdown__item' + (value === chosen ? ' is-on' : ''));

                item.type = 'button';
                item.setAttribute('role', 'option');
                item.setAttribute('aria-selected', value === chosen ? 'true' : 'false');
                item.appendChild(icon(day ? 'calendar' : 'calendar-alt'));
                item.appendChild(el('span', 'core-dropdown__name', day ? day.label : W.allDays));

                if (day) {
                    item.appendChild(el('b', '', number(day.count)));
                }

                item.addEventListener('click', function () {
                    openMenu(dateMenu, false);
                    state.from = value;
                    state.to = value;
                    state.page = 1;
                    load();
                });
                menu.appendChild(item);
            });
        }

        if (dateMenu) {
            dateMenu.querySelector('.core-dropdown__toggle').addEventListener('click', function () {
                openMenu(dateMenu, dateMenu.querySelector('.core-dropdown__list').hidden);
            });
            document.addEventListener('click', function (event) {
                if (!dateMenu.contains(event.target)) {
                    openMenu(dateMenu, false);
                }
            });
            dateMenu.addEventListener('keydown', function (event) {
                if (event.key === 'Escape') {
                    openMenu(dateMenu, false);
                    dateMenu.querySelector('.core-dropdown__toggle').focus();
                }
            });
        }

        // a narrow widget: the chips' choices in a dropdown – the same kinds, counts and clicks
        function drawKinds(types, counts, total, only) {
            if (!kindMenu) {
                return;
            }

            var button = kindMenu.querySelector('.core-dropdown__toggle');
            var menu = kindMenu.querySelector('.core-dropdown__list');
            var name = function (type) { return type ? (widget && config.short[type]) || config.types[type] : W.all; };
            var chosen = only ? W.problemsOnly : name(state.type);

            kindMenu.classList.toggle('is-chosen', !!state.type || only);
            button.textContent = '';
            button.title = chosen;
            button.appendChild(el('span', 'core-dropdown__name', chosen));
            button.appendChild(el('b', 'core-filterbar__count', number(only ? (counts[state.type] || total) : state.type ? counts[state.type] || 0 : total)));
            button.appendChild(icon('arrow-down-alt2'));
            menu.textContent = '';

            [''].concat(types).forEach(function (type) {
                var on = state.type === type && !only;
                var item = el('button', 'core-dropdown__item' + (on ? ' is-on' : ''));

                item.type = 'button';
                item.setAttribute('role', 'option');
                item.setAttribute('aria-selected', on ? 'true' : 'false');
                item.appendChild(icon(type ? TYPE_ICON[type] || 'marker' : 'list-view'));
                item.appendChild(el('span', 'core-dropdown__name', name(type)));
                item.appendChild(el('b', '', number(type ? counts[type] || 0 : total)));
                item.addEventListener('click', function () {
                    openMenu(kindMenu, false);

                    if (only) {
                        problems(false);
                    }

                    state.type = type;
                    state.page = 1;
                    load();
                });
                menu.appendChild(item);
            });
        }

        if (kindMenu) {
            kindMenu.querySelector('.core-dropdown__toggle').addEventListener('click', function () {
                openMenu(kindMenu, kindMenu.querySelector('.core-dropdown__list').hidden);
            });
            document.addEventListener('click', function (event) {
                if (!kindMenu.contains(event.target)) {
                    openMenu(kindMenu, false);
                }
            });
            kindMenu.addEventListener('keydown', function (event) {
                if (event.key === 'Escape') {
                    openMenu(kindMenu, false);
                    kindMenu.querySelector('.core-dropdown__toggle').focus();
                }
            });
        }

        // the marks' icons – the filter, the row's menu
        var MARK_ICON = { ok: 'yes', suspicious: 'warning', unclear: 'editor-help', any: 'flag', none: 'marker' };

        // „Oznaczenia ▾”: all, the marked ones, each mark, the unmarked – with how many
        function drawMarks(counts) {
            if (!markMenu || !counts) {
                return;
            }

            var chosen = state.mark;
            var button = markMenu.querySelector('.core-dropdown__toggle');
            var menu = markMenu.querySelector('.core-dropdown__list');
            var names = Object.assign({ any: W.anyMark, none: W.noMark }, W.marks);

            // nothing marked yet on this list – the filter would only say „0”
            markMenu.hidden = !counts.any && !chosen;
            markMenu.classList.toggle('is-chosen', !!chosen);
            markMenu.className = markMenu.className.replace(/ ?core-history__marks--\w+/g, '') + (chosen ? ' core-history__marks--' + chosen : '');
            button.textContent = '';
            button.title = chosen ? names[chosen] : W.allMarks;
            button.appendChild(icon(chosen ? MARK_ICON[chosen] : 'flag'));
            button.appendChild(el('span', 'core-dropdown__name', chosen ? names[chosen] : W.allMarks));
            button.appendChild(icon('arrow-down-alt2'));
            menu.textContent = '';

            // no „all” – the filter goes with × (Wyczyść filtry); the marks in their colours
            ['any'].concat(Object.keys(W.marks), ['none']).forEach(function (value) {
                var item = el('button', 'core-dropdown__item core-history__flag-item--' + value + (value === chosen ? ' is-on' : ''));

                item.type = 'button';
                item.setAttribute('role', 'option');
                item.setAttribute('aria-selected', value === chosen ? 'true' : 'false');
                item.appendChild(icon(value ? MARK_ICON[value] : 'flag'));
                item.appendChild(el('span', 'core-dropdown__name', value ? names[value] : W.allMarks));

                if (value) {
                    item.appendChild(el('b', '', number(counts[value] || 0)));
                }

                item.addEventListener('click', function () {
                    openMenu(markMenu, false);
                    state.mark = value;
                    state.page = 1;
                    load();
                });
                menu.appendChild(item);
            });
        }

        if (markMenu) {
            markMenu.querySelector('.core-dropdown__toggle').addEventListener('click', function () {
                openMenu(markMenu, markMenu.querySelector('.core-dropdown__list').hidden);
            });
            document.addEventListener('click', function (event) {
                if (!markMenu.contains(event.target)) {
                    openMenu(markMenu, false);
                }
            });
            markMenu.addEventListener('keydown', function (event) {
                if (event.key === 'Escape') {
                    openMenu(markMenu, false);
                    markMenu.querySelector('.core-dropdown__toggle').focus();
                }
            });
        }

        // a row's mark set (or taken off) – the row drawn again, then the list and its counts quietly
        function mark(row, value, node, again) {
            var data = new FormData();

            data.set('action', 'core_history_mark');
            data.set('_wpnonce', config.nonce);
            data.set('id', String(row.id));
            data.set('mark', value);

            fetch(config.ajaxUrl, { method: 'POST', body: data, credentials: 'same-origin' })
                .then(function (response) { return response.json(); })
                .then(function (json) {
                    if (!again && renewed(json)) {
                        mark(row, value, node, true);

                        return;
                    }

                    if (!json || !json.success) {
                        throw new Error('mark');
                    }

                    node.replaceWith(event(json.data));
                    load(true);
                })
                .catch(function () {
                    if (window.coreNotice) {
                        window.coreNotice(W.markError, true);
                    }
                });
        }

        // the round button at the row's end: its mark's sign; a click – the marks in the dropdown's look
        function flag(row, node) {
            var wrap = el('div', 'core-dropdown core-history__flag' + (row.mark ? ' core-history__flag--' + row.mark : ''));
            var button = el('button', 'core-history__flag-toggle');
            var menu = el('div', 'core-dropdown__list');

            button.type = 'button';
            button.title = row.mark ? W.marks[row.mark] + (row.markedBy ? ' – ' + row.markedBy : '') : W.markIt;
            button.setAttribute('aria-label', button.title);
            button.setAttribute('aria-haspopup', 'listbox');
            button.setAttribute('aria-expanded', 'false');
            button.appendChild(icon(row.mark ? MARK_ICON[row.mark] : 'flag'));
            menu.setAttribute('role', 'listbox');
            menu.hidden = true;

            Object.keys(W.marks).concat(['']).forEach(function (value) {
                var item = el('button', 'core-dropdown__item core-history__flag-item--' + (value || 'none') + (value === row.mark ? ' is-on' : ''));

                item.type = 'button';
                item.setAttribute('role', 'option');
                item.setAttribute('aria-selected', value === row.mark ? 'true' : 'false');
                item.appendChild(icon(value ? MARK_ICON[value] : 'dismiss'));
                item.appendChild(el('span', 'core-dropdown__name', value ? W.marks[value] : W.noMark));
                item.addEventListener('click', function () {
                    shut();

                    if (value !== row.mark) {
                        mark(row, value, node);
                    }
                });
                menu.appendChild(item);
            });

            function shut() {
                menu.hidden = true;
                wrap.classList.remove('is-open');
                button.setAttribute('aria-expanded', 'false');
            }

            button.addEventListener('click', function () {
                var on = menu.hidden;

                // one open at a time
                Array.prototype.forEach.call(list.querySelectorAll('.core-history__flag.is-open'), function (other) {
                    other.classList.remove('is-open');
                    other.querySelector('.core-dropdown__list').hidden = true;
                });
                menu.hidden = !on;
                wrap.classList.toggle('is-open', on);
                button.setAttribute('aria-expanded', on ? 'true' : 'false');
            });
            wrap.addEventListener('keydown', function (key) {
                if (key.key === 'Escape') {
                    shut();
                    button.focus();
                }
            });

            wrap.appendChild(button);
            wrap.appendChild(menu);

            return wrap;
        }

        // a click beside an open row menu closes it
        document.addEventListener('click', function (click) {
            Array.prototype.forEach.call(list.querySelectorAll('.core-history__flag.is-open'), function (open) {
                if (!open.contains(click.target)) {
                    open.classList.remove('is-open');
                    open.querySelector('.core-dropdown__list').hidden = true;
                    open.querySelector('.core-history__flag-toggle').setAttribute('aria-expanded', 'false');
                }
            });
        });

        function drawPeople(people) {
            if (!person || !people) {
                return;
            }

            var chosen = state.users[0] || '';
            var button = person.querySelector('.core-dropdown__toggle');
            var menu = person.querySelector('.core-dropdown__list');
            var found = people.filter(function (who) { return who.login === chosen; })[0];

            // the chosen one stays a choice even when the rest of the filters leave nobody
            if (chosen && !found) {
                found = { login: chosen, name: chosen, count: 0, avatar: '', initials: chosen.slice(0, 2).toUpperCase(), hue: 0 };
                people = [found].concat(people);
            }

            person.hidden = !people.length;
            person.classList.toggle('is-chosen', !!chosen);
            button.textContent = '';

            if (found) {
                button.appendChild(face(found, 'core-dropdown__face'));
            } else {
                button.appendChild(icon('groups'));
            }

            button.title = found ? found.name : W.everybody;
            button.appendChild(el('span', 'core-dropdown__name', found ? found.name : W.everybody));
            button.appendChild(icon('arrow-down-alt2'));

            menu.textContent = '';

            [null].concat(people).forEach(function (who) {
                var login = who ? who.login : '';
                var item = el('button', 'core-dropdown__item' + (login === chosen ? ' is-on' : ''));

                item.type = 'button';
                item.setAttribute('role', 'option');
                item.setAttribute('aria-selected', login === chosen ? 'true' : 'false');
                item.appendChild(who ? face(who, 'core-dropdown__face') : icon('groups'));
                item.appendChild(el('span', 'core-dropdown__name', who ? who.name : W.everybody));

                if (who) {
                    item.title = who.login;
                    item.appendChild(el('b', '', number(who.count)));
                }

                item.addEventListener('click', function () {
                    openPeople(false);
                    state.users = login ? [login] : [];
                    state.page = 1;
                    load();
                });
                menu.appendChild(item);
            });
        }

        if (person) {
            person.querySelector('.core-dropdown__toggle').addEventListener('click', function () {
                openPeople(person.querySelector('.core-dropdown__list').hidden);
            });
            document.addEventListener('click', function (event) {
                if (!person.contains(event.target)) {
                    openPeople(false);
                }
            });
            person.addEventListener('keydown', function (event) {
                if (event.key === 'Escape') {
                    openPeople(false);
                    person.querySelector('.core-dropdown__toggle').focus();
                }
            });
        }

        function drawStats(stats) {
            if (!stats) {
                return;
            }

            ['today', 'week'].forEach(function (key) {
                var wrap = box.querySelector('[data-period="' + key + '"]');
                var numbers = stats[key];

                if (!wrap || !numbers) {
                    return;
                }

                ['events', 'people', 'warnings'].forEach(function (stat) {
                    var value = wrap.querySelector('[data-stat="' + stat + '"]');
                    var word = wrap.querySelector('[data-word="' + stat + '"]');
                    var forms = stat === 'events' ? (config.admin ? W.eventsWord : W.contentWord) : W[stat + 'Word'];

                    if (value) {
                        value.textContent = number(numbers[stat]);
                    }

                    if (word) {
                        word.textContent = plural(numbers[stat], forms);

                        if (stat !== 'warnings') {
                            word.parentNode.title = value.textContent + ' ' + word.textContent;
                        }
                    }

                    if (stat === 'warnings' && value) {
                        value.parentNode.classList.toggle('core-history__stat--warn', numbers[stat] > 0);
                    }
                });
            });
        }

        function drawList(rows) {
            var day = '';

            list.textContent = '';

            if (!rows.length) {
                list.appendChild(el('p', 'core-history__empty', W.nothing));
                return;
            }

            rows.forEach(function (row) {
                // where the next day starts – its name on a line (assets/css/day.css), the widget too
                if (row.day !== day) {
                    day = row.day;
                    list.appendChild(el('div', 'core-day core-history__day', row.dayLabel));
                }

                list.appendChild(event(row));
            });
        }

        function event(row) {
            var node = el('div', 'core-history__event core-history__event--' + row.level + ' core-history__event--' + row.action.replace(/_/g, '-') + (fresh[row.id] ? ' is-new' : '') + (row.mark ? ' is-marked core-history__event--mark-' + row.mark : ''));
            // done from the shell (wp-cli, composer on the server): a graphite circle with „CLI” instead of the person
            var shell = row.source === 'cli' || row.source === 'server';
            var avatar = el('span', 'core-history__avatar core-history__avatar--' + (shell ? 'cli' : row.hue >= 0 ? row.hue : 'none'));
            var badge = el('span', 'core-history__type core-history__type--' + tone(row));
            var body = el('div', 'core-history__body');
            var what = el('div', 'core-history__what');
            var meta = el('div', 'core-history__meta');
            var extra = [];

            avatar.appendChild(el('span', 'core-history__initials', shell ? 'CLI' : row.hue >= 0 ? row.initials : '?'));

            if (shell) {
                avatar.title = config.sources[row.source] || 'CLI';
            } else if (row.avatar) {
                var photo = new Image();

                photo.className = 'core-history__photo';
                photo.alt = '';
                photo.loading = 'lazy';
                photo.onerror = function () { photo.remove(); };
                photo.src = row.avatar;
                avatar.appendChild(photo);
            }

            badge.appendChild(icon(ACTION_ICON[row.action] || TYPE_ICON[row.type] || 'marker'));
            avatar.appendChild(badge);
            node.appendChild(avatar);

            // the sentence – it comes escaped, the object in <b>
            var sentence = el('span', 'core-history__sentence');

            sentence.innerHTML = row.message;
            what.appendChild(sentence);

            if (row.count > 1) {
                what.appendChild(el('span', 'core-history__pill', row.count + ' ' + plural(row.count, W.attempts)));
            }

            body.appendChild(what);

            // who · role · address · browser · a word about it · from where · when (the widget)
            if (row.login) {
                var who = el('span', 'core-history__who', row.login);

                if (row.me) {
                    who.title = W.you;
                }

                extra.push(who);
            }

            // the tab: who · role · address · browser · a word; the widget: who · address · when · a word
            if (row.role && !widget) {
                extra.push(el('span', '', row.role));
            }

            if (row.ip) {
                extra.push(el('code', 'core-history__ip', row.ip));
            }

            if (row.client && !widget) {
                extra.push(el('span', '', row.client));
            }

            if (widget) {
                extra.push(el('span', 'core-history__date', row.date));
            }

            if (row.note) {
                extra.push(el('span', '', row.note));
            }

            if (!widget && row.source && ['admin', 'front'].indexOf(row.source) === -1 && config.sources[row.source]) {
                extra.push(el('span', 'core-history__source', config.sources[row.source]));
            }

            if (row.link && !widget) {
                var link = el('a', 'core-history__link', W.edit);

                link.href = row.link;
                extra.push(link);
            }

            var rows = (row.diff || []).length ? row.diff : null;
            var details = (row.details || []).length ? row.details : null;

            if (rows || details) {
                var more = el('button', 'core-history__more');
                var drawer = el('div', 'core-history__drawer');

                more.type = 'button';
                more.setAttribute('aria-expanded', 'false');
                // the words in their own span – only they are underlined on hover, not the arrow
                more.appendChild(el('span', 'core-history__more-label', rows ? W.changes : W.details));
                more.appendChild(icon('arrow-down-alt2'));

                if (rows) {
                    drawer.appendChild(table([W.field, W.before, W.after], rows, true));
                }

                if (details) {
                    drawer.appendChild(table(null, details, false));
                }

                drawer.hidden = true;

                function show(open) {
                    drawer.hidden = !open;
                    more.setAttribute('aria-expanded', open ? 'true' : 'false');
                    more.classList.toggle('is-open', open);
                }

                more.addEventListener('click', function () {
                    var open = drawer.hidden;

                    show(open);
                    if (open) {
                        opened[row.id] = true;
                    } else {
                        delete opened[row.id];
                    }
                });

                if (opened[row.id]) {
                    show(true);
                }

                extra.push(more);
                body.appendChild(meta);
                body.appendChild(drawer);
            } else {
                body.appendChild(meta);
            }

            extra.forEach(function (item, i) {
                if (i) {
                    meta.appendChild(el('span', 'core-history__dot', '·'));
                }

                meta.appendChild(item);
            });

            node.appendChild(body);

            // the right column: „nowe” (and in the tab the date under it)
            var side = el('div', 'core-history__when');

            if (fresh[row.id]) {
                side.appendChild(el('span', 'core-history__new', W['new']));
            }

            if (!widget) {
                side.appendChild(document.createTextNode(row.date));
                side.appendChild(el('small', '', row.ago));
                side.title = row.ago;
            }

            if (side.childNodes.length) {
                node.appendChild(side);
            }

            if (config.canMark) {
                node.appendChild(flag(row, node));
            }

            return node;
        }

        // before / after – or label / value
        function table(head, rows, diff) {
            var wrap = el('div', 'core-history__table' + (diff ? ' core-history__table--diff' : ''));

            if (head) {
                var top = el('div', 'core-history__tr core-history__tr--head');

                head.forEach(function (text) { top.appendChild(el('span', '', text)); });
                wrap.appendChild(top);
            }

            rows.forEach(function (cells) {
                var line = el('div', 'core-history__tr');

                line.appendChild(el('span', 'core-history__th', cells[0]));

                if (diff) {
                    line.appendChild(el('span', cells[1] ? 'core-history__old' : 'core-history__none', cells[1] || '—'));
                    line.appendChild(el('span', cells[2] ? 'core-history__newer' : 'core-history__none', cells[2] || '—'));
                } else {
                    line.appendChild(el('span', '', cells[1]));
                }

                wrap.appendChild(line);
            });

            return wrap;
        }

        // the range on the left, the pages on the right: 1 … 4 5 6 … 12
        function drawPager(total) {
            var from = total ? (state.page - 1) * per + 1 : 0;
            var to = Math.min(total, state.page * per);
            var numbers = el('span', 'core-pager__pages');
            var shown = [];

            pager.textContent = '';
            pager.hidden = total === 0;
            pager.appendChild(el('span', 'core-pager__range', number(from) + '–' + number(to) + ' ' + W.of + ' ' + number(total)));

            for (var page = 1; page <= pages; page++) {
                if (page === 1 || page === pages || Math.abs(page - state.page) <= 1) {
                    shown.push(page);
                }
            }

            function button(label, page, current, title) {
                var node = el('button', 'core-pager__page' + (current ? ' is-current' : ''));

                node.type = 'button';
                node.disabled = current || page < 1 || page > pages;

                if (typeof label === 'string') {
                    node.textContent = label;
                } else {
                    node.appendChild(label);
                }

                if (title) {
                    node.title = title;
                    node.setAttribute('aria-label', title);
                }

                if (current) {
                    node.setAttribute('aria-current', 'page');
                }

                node.addEventListener('click', function () {
                    state.page = page;
                    load().then(function () {
                        if (!widget) {
                            box.scrollIntoView({ block: 'start', behavior: 'smooth' });
                        }
                    });
                });

                return node;
            }

            numbers.appendChild(button(icon('arrow-left-alt2'), state.page - 1, false, W.prev));

            shown.forEach(function (page, i) {
                if (i && page - shown[i - 1] > 1) {
                    numbers.appendChild(el('span', 'core-pager__gap', '…'));
                }

                numbers.appendChild(button(String(page), page, page === state.page));
            });

            numbers.appendChild(button(icon('arrow-right-alt2'), state.page + 1, false, W.next));
            // one page only – the pager barely there
            numbers.classList.toggle('is-single', pages <= 1);
            pager.appendChild(numbers);
        }

        // ---- the tab: search, period, „Filtry”

        function syncCsv() {
            if (!csv) {
                return;
            }

            var url = new URL(csv.getAttribute('data-base'), window.location.href);

            ['type', 'days', 'from', 'to', 'q', 'level', 'source', 'ip', 'object', 'mark'].forEach(function (key) {
                if (state[key] !== '' && state[key] !== null) {
                    url.searchParams.set(key, String(state[key]));
                }
            });

            ['users', 'roles'].forEach(function (key) {
                state[key].forEach(function (value) { url.searchParams.append(key + '[]', value); });
            });

            if (state.hide_me) {
                url.searchParams.set('hide_me', '1');
            }

            csv.href = url.toString();
        }

        // a select set by the script – its _Core dropdown told (it listens to a bubbling `change`), our listeners not
        function say(select, value) {
            quiet = true;
            select.value = value;
            select.dispatchEvent(new Event('change', { bubbles: true }));
            quiet = false;
        }

        function later(fn, wait) {
            var timer;

            return function () {
                clearTimeout(timer);
                timer = setTimeout(fn, wait);
            };
        }

        function changed() {
            if (quiet) {
                return;
            }

            state.page = 1;
            countFilters();
            load();
        }

        var search = box.querySelector('.core-history__search');

        if (search) {
            search.addEventListener('input', later(function () {
                state.q = search.value.trim();
                changed();
            }, 300));
        }

        if (period) {
            period.addEventListener('change', function () {
                if (quiet) {
                    return;
                }

                if (period.value === 'custom') {
                    open(true);
                    box.querySelector('.core-history__from').focus();
                    return;
                }

                state.days = parseInt(period.value, 10) || 0;
                state.from = '';
                state.to = '';
                Array.prototype.forEach.call(box.querySelectorAll('.core-history__from, .core-history__to'), function (input) { input.value = ''; });
                changed();
            });
        }

        function countFilters() {
            if (!toggle) {
                return;
            }

            var count = [state.users.length, state.roles.length, state.hide_me, state.level, state.mark, state.source, state.ip, state.object, state.from || state.to]
                .filter(function (value) { return !!value; }).length;
            var badge = toggle.querySelector('.core-history__badge-count');

            badge.textContent = String(count);
            badge.hidden = !count;
            toggle.classList.toggle('has-filters', count > 0);
        }

        function open(yes) {
            if (!panel) {
                return;
            }

            panel.hidden = !yes;
            toggle.setAttribute('aria-expanded', yes ? 'true' : 'false');
            toggle.classList.toggle('is-open', yes);
        }

        if (panel) {
            // the source: _Core's dropdown over the select (assets/js/settings.js)
            var source = panel.querySelector('.core-history__source');

            if (window.coreDropdown && source) {
                window.coreDropdown(source);
            }

            toggle.addEventListener('click', function () { open(panel.hidden); });

            document.addEventListener('click', function (event) {
                if (!panel.hidden && !panel.contains(event.target) && !toggle.contains(event.target) && !event.target.closest('.core-set__choices-list')) {
                    open(false);
                }
            });

            document.addEventListener('keydown', function (event) {
                if (event.key === 'Escape' && !panel.hidden && !panel.querySelector('.core-set__choices.is-open, .core-set__dropdown.is-open')) {
                    open(false);
                    toggle.focus();
                }
            });

            panel.addEventListener('change', function (event) {
                var target = event.target;
                var group = target.closest('[data-filter]');

                if (group) {
                    state[group.getAttribute('data-filter')] = Array.prototype.filter.call(group.querySelectorAll('input'), function (input) { return input.checked; })
                        .map(function (input) { return input.value; });
                    changed();
                } else if (target.classList.contains('core-history__hide-me')) {
                    state.hide_me = target.checked;
                    changed();
                } else if (target === source) {
                    state.source = source.value;
                    changed();
                } else if (target.classList.contains('core-history__from') || target.classList.contains('core-history__to')) {
                    state.from = panel.querySelector('.core-history__from').value;
                    state.to = panel.querySelector('.core-history__to').value;

                    if (period && (state.from || state.to)) {
                        say(period, 'custom');
                    }

                    changed();
                }
            });

            ['ip', 'object'].forEach(function (key) {
                var input = panel.querySelector('.core-history__' + key);

                input.addEventListener('input', later(function () {
                    state[key] = input.value.trim();
                    changed();
                }, 400));
            });

            Array.prototype.forEach.call(panel.querySelectorAll('[data-level]'), function (button) {
                button.addEventListener('click', function () {
                    Array.prototype.forEach.call(panel.querySelectorAll('[data-level]'), function (other) {
                        other.classList.toggle('is-on', other === button);
                        other.setAttribute('aria-checked', other === button ? 'true' : 'false');
                    });
                    state.level = button.getAttribute('data-level');
                    changed();

                });
            });

            // „Oznaczenie”: the same buttons as „Poziom”
            Array.prototype.forEach.call(panel.querySelectorAll('[data-mark]'), function (button) {
                button.addEventListener('click', function () {
                    Array.prototype.forEach.call(panel.querySelectorAll('[data-mark]'), function (other) {
                        other.classList.toggle('is-on', other === button);
                        other.setAttribute('aria-checked', other === button ? 'true' : 'false');
                    });
                    state.mark = button.getAttribute('data-mark');
                    changed();
                });
            });

            panel.querySelector('.core-history__clear').addEventListener('click', function () {
                quiet = true;
                Array.prototype.forEach.call(panel.querySelectorAll('input[type="checkbox"]'), function (input) { input.checked = false; });
                Array.prototype.forEach.call(panel.querySelectorAll('input[type="text"], input[type="date"]'), function (input) { input.value = ''; });
                // the choices' buttons say „wszyscy” again (assets/js/settings.js listens)
                Array.prototype.forEach.call(panel.querySelectorAll('[data-filter]'), function (group) {
                    var input = group.querySelector('input');

                    if (input) {
                        input.dispatchEvent(new Event('change', { bubbles: true }));
                    }
                });
                say(source, '');
                panel.querySelector('[data-level=""]').click();
                panel.querySelector('[data-mark=""]').click();
                quiet = false;

                state.users = [];
                state.roles = [];
                state.hide_me = false;
                state.source = '';
                state.ip = '';
                state.object = '';
                state.from = '';
                state.to = '';

                state.level = '';
                state.mark = '';

                if (period && period.value === 'custom') {
                    say(period, '7');
                    state.days = 7;
                }

                changed();
            });
        }

        // the period's dropdown – „Własne daty” chosen there says it itself
        if (period && period.value !== 'custom') {
            state.days = parseInt(period.value, 10) || 0;
        }

        // the widget: its first page came with the dashboard – drawn at once, no loader
        var initial = box.querySelector('.core-history__initial');
        var first = null;

        try {
            first = initial ? JSON.parse(initial.textContent) : null;
        } catch (error) {
            first = null;
        }

        if (first && first.rows) {
            last = Math.max(last, first.last || 0);
            marked = first.marked || 0;
            pages = first.pages;
            draw(first);
        } else {
            load();
        }
    }
})();
