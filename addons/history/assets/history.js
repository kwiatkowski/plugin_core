/* _Core – Historia (addons/history): the events' list in its tab (views/tab.php) and in the dashboard widget
   (views/widget.php). Everything over AJAX (core_history): the chips, the pages, the search, the period, „Filtry”;
   every 30 s it asks for newer events – on the first page they come in at the top, marked „nowe”, elsewhere a bar says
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
        var pager = box.querySelector('.core-history__pager');
        var freshBar = box.querySelector('.core-history__fresh');
        var panel = box.querySelector('.core-history__panel');
        var toggle = box.querySelector('.core-history__toggle');
        var period = box.querySelector('.core-history__period');
        var csv = box.querySelector('.core-history__csv');

        var state = {
            page: 1, type: '', days: 7, from: '', to: '', q: '',
            users: [], roles: [], hide_me: false, level: '', source: '', ip: '', object: ''
        };

        // the newest event seen; the ones that came in since – marked; the details left open – open again after a redraw
        var last = 0;
        var fresh = {};
        var opened = {};
        var request = 0;
        var pages = 1;
        // set while the script itself changes the fields – their `change` isn't the user's
        var quiet = false;

        // ---- asking the server

        function query(extra) {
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

        // every 30 s: anything newer than the newest one seen (with the same filters)?
        function poll() {
            if (document.hidden || !last) {
                return;
            }

            query({ since: last, page: 1, per: 5 }).then(function (data) {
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
                clear.hidden = !(state.type || state.users.length || state.from || state.to || state.level === 'problems');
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
                state.page = 1;
                load();
            });
        }

        function draw(data) {
            drawChips(data.counts || {});
            drawPeople(data.people);
            drawDays(data.dayList);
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
            var node = el('div', 'core-history__event core-history__event--' + row.level + ' core-history__event--' + row.action.replace(/_/g, '-') + (fresh[row.id] ? ' is-new' : ''));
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
                var more = el('button', 'core-history__more', rows ? W.changes : W.details);
                var drawer = el('div', 'core-history__drawer');

                more.type = 'button';
                more.setAttribute('aria-expanded', 'false');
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

            ['type', 'days', 'from', 'to', 'q', 'level', 'source', 'ip', 'object'].forEach(function (key) {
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

            var count = [state.users.length, state.roles.length, state.hide_me, state.level, state.source, state.ip, state.object, state.from || state.to]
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
            pages = first.pages;
            draw(first);
        } else {
            load();
        }
    }
})();
