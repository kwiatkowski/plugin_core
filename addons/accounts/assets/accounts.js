/* MK Core – Settings → MK Core → Użytkownicy: the accounts list (addons/accounts/views/tab.php). The rows come as JSON;
   here: sorting (admins first, then the last active – by default; any column on a click), 15 a page with a pager –
   all without a reload – and per account a new password (a dialog with a generator) and logging it out (AJAX). */
(function () {
    var box = document.querySelector('.mk-core-accounts');
    var data = document.getElementById('mk-core-accounts-data');

    if (!box || !data || !window.mkCoreAccounts) {
        return;
    }

    var config = window.mkCoreAccounts;
    var rows = JSON.parse(data.textContent || '[]');
    var body = box.querySelector('.mk-core-accounts__rows');
    var pager = box.querySelector('.mk-core-accounts__pager');
    var perPage = 15;
    var page = 1;
    var sort = { key: '', dir: 1 };
    // the ticked accounts, by id – kept across pages and sorts
    var ticked = {};

    // the page and the sort – remembered in this browser (nothing else depends on it, so a failure is fine)
    var STORE = 'mkCoreAccountsView';

    // the search and the filter above the list
    var query = '';
    var filter = '';

    try {
        var saved = JSON.parse(window.localStorage.getItem(STORE) || 'null');

        if (saved) {
            page = parseInt(saved.page, 10) || 1;
            sort = saved.sort && typeof saved.sort.key === 'string' ? { key: saved.sort.key, dir: saved.sort.dir < 0 ? -1 : 1 } : sort;
            query = typeof saved.query === 'string' ? saved.query : '';
            filter = typeof saved.filter === 'string' && config.filters[saved.filter] !== undefined ? saved.filter : '';
        }
    } catch (e) {}

    function remember() {
        try {
            window.localStorage.setItem(STORE, JSON.stringify({ page: page, sort: sort, query: query, filter: filter }));
        } catch (e) {}
    }

    // ---- search and filter: the rows that show

    function matches(row) {
        var words = query.toLowerCase().trim();
        var found = !words || [row.login, row.name, row.email].join(' ').toLowerCase().indexOf(words) !== -1;

        switch (filter) {
            case 'online': return found && row.online;
            case 'admins': return found && !!row.admin;
            case 'blocked': return found && row.blocked;
            case 'inactive': return found && row.inactive;
            case 'temporary': return found && !!row.expires;
            case 'force': return found && row.force;
            case 'no2fa': return found && row.twofa === false;
        }

        return found;
    }

    function visible() {
        return rows.filter(matches).sort(compare);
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

    // ---- sorting

    function value(row, key) {
        switch (key) {
            case 'login': return row.login.toLowerCase();
            case 'email': return row.email.toLowerCase();
            case 'role': return row.roles.length ? row.roles[0].name.toLowerCase() : '~';
            case 'registered': return row.registered;
            case 'seen': return row.online ? Infinity : row.seen;
            case 'sessions': return row.sessions;
            case 'twofa': return row.twofa === null ? -1 : (row.twofa ? 1 : 0);
        }

        return 0;
    }

    function compare(a, b) {
        if (!sort.key) {
            // the default: administrators first, then the last active (never active – last), then by login
            return (b.admin - a.admin) || (value(b, 'seen') - value(a, 'seen')) || a.login.localeCompare(b.login, 'pl');
        }

        var x = value(a, sort.key);
        var y = value(b, sort.key);
        var order = typeof x === 'string' ? x.localeCompare(y, 'pl') : (x > y ? 1 : (x < y ? -1 : 0));

        return order * sort.dir || a.login.localeCompare(b.login, 'pl');
    }

    // ---- a row

    function cell(row, key) {
        var td = el('td');

        if (key === 'login') {
            var line = el('span', 'mk-core-accounts__who');
            var link = el('a', 'mk-core-accounts__login');

            link.href = row.edit;
            link.appendChild(el('strong', '', row.login));
            line.appendChild(link);

            if (row.me) {
                line.appendChild(el('span', 'mk-core-set__pill mk-core-accounts__me', config.you));
            }

            // its state: blocked, inactive, expired / valid until, a password to change
            function state(kind, iconName, text) {
                var pill = el('span', 'mk-core-set__pill mk-core-accounts__state mk-core-accounts__state--' + kind);

                pill.appendChild(icon(iconName));
                pill.appendChild(document.createTextNode(text));
                line.appendChild(pill);
            }

            if (row.blocked) {
                state('blocked', 'lock', config.blocked);
            }

            if (row.inactive) {
                state('inactive', 'clock', config.inactive);
            }

            if (row.expires) {
                state(row.expired ? 'expired' : 'until', 'calendar-alt', row.expired ? config.expired : config.until.replace('%s', row.expiresText));
            }

            if (row.force) {
                state('force', 'admin-network', config.force);
            }

            td.appendChild(line);

            if (row.name) {
                td.appendChild(el('span', 'mk-core-set__muted mk-core-accounts__name', row.name));
            }
        } else if (key === 'email') {
            td.appendChild(el('code', '', row.email));
        } else if (key === 'role') {
            if (!row.roles.length) {
                td.appendChild(el('span', 'mk-core-set__muted', '—'));
            }

            row.roles.forEach(function (role) {
                var pill = el('span', 'mk-core-accounts__role mk-core-accounts__role--' + role.slug);

                pill.appendChild(icon(role.icon));
                pill.appendChild(document.createTextNode(role.name));
                td.appendChild(pill);
            });
        } else if (key === 'registered') {
            td.appendChild(el('span', 'mk-core-set__muted', row.registeredText || '—'));
        } else if (key === 'seen') {
            // the time, then how fresh it is: online – a green pulsing dot; the last 24 hours – yellow; the last week –
            // orange; older – how long ago
            var age = row.seen ? Date.now() / 1000 - row.seen : Infinity;
            var fresh = row.online ? 'online' : (age < 86400 ? 'day' : (age < 7 * 86400 ? 'week' : ''));

            if (row.seen || row.online) {
                td.appendChild(el('span', 'mk-core-set__muted mk-core-accounts__when', row.seenText));

                if (fresh) {
                    var dot = el('span', 'mk-core-accounts__dot mk-core-accounts__dot--' + fresh);
                    var said = fresh === 'online' ? 'online' : row.ago;

                    dot.title = said;
                    dot.setAttribute('aria-label', said);
                    td.appendChild(dot);
                } else {
                    td.appendChild(el('span', 'mk-core-set__pill', row.ago));
                }
            } else {
                td.appendChild(el('span', 'mk-core-set__muted', '—'));
            }
        } else if (key === 'sessions') {
            // the count opens the sessions: where from, which browser, since / until when – each can be ended
            var count = el('button', 'mk-core-accounts__sessions' + (row.sessions ? '' : ' is-none'), row.sessions ? String(row.sessions) : '—');

            count.type = 'button';
            count.setAttribute('aria-haspopup', 'dialog');
            count.setAttribute('aria-label', config.sessionsTitle + ': ' + row.login);

            if (row.apps) {
                count.appendChild(el('span', 'mk-core-accounts__apps-dot'));
            }

            count.addEventListener('click', function (event) {
                event.stopPropagation();

                // opened by hovering – a click keeps it open; otherwise it opens it
                if (floating && floating.anchor === count) {
                    floating.pinned = !floating.pinned;

                    if (!floating.pinned) {
                        closeFloating();
                    }

                    return;
                }

                sessions(row, count);
                floating.pinned = true;
            });

            // hovering shows them too – leaving the number and the panel hides them again (unless clicked)
            count.addEventListener('mouseenter', function () {
                clearTimeout(hoverTimer);
                hoverTimer = setTimeout(function () {
                    if (!floating || floating.anchor !== count) {
                        sessions(row, count);
                    }
                }, 180);
            });
            count.addEventListener('mouseleave', leaveSoon);
            td.appendChild(count);
        } else if (key === 'twofa') {
            if (row.twofa === null) {
                td.appendChild(el('span', 'mk-core-set__muted', '—'));
            } else {
                td.appendChild(el('span', 'mk-core-set__pill mk-core-set__pill--' + (row.twofa ? 'on' : 'off'), row.twofa ? config.on : config.off));
            }
        }

        return td;
    }

    function action(name, label, handler, disabled) {
        var button = el('button', 'mk-core-accounts__action mk-core-accounts__action--' + name);

        button.type = 'button';
        button.title = label;
        button.setAttribute('aria-label', label);
        button.appendChild(icon({ password: 'admin-network', logout: 'exit', block: 'lock', unblock: 'unlock', more: 'ellipsis' }[name]));
        button.disabled = !!disabled;
        button.addEventListener('click', handler);

        return button;
    }

    function draw() {
        var sorted = visible();
        var pages = Math.max(1, Math.ceil(sorted.length / perPage));

        page = Math.min(Math.max(1, page), pages);
        body.textContent = '';

        sorted.slice((page - 1) * perPage, page * perPage).forEach(function (row) {
            var tr = el('tr', (row.blocked ? 'is-blocked' : '') + (ticked[row.id] ? ' is-ticked' : ''));
            var actions = el('td', 'mk-core-accounts__actions');
            var tickCell = el('td', 'mk-core-accounts__check-cell');
            var tickLabel = el('label', 'mk-core-accounts__check');
            var tick = el('input');

            tick.type = 'checkbox';
            tick.checked = !!ticked[row.id];
            tick.setAttribute('aria-label', config.tick.replace('%s', row.login));
            tick.addEventListener('change', function () {
                if (tick.checked) {
                    ticked[row.id] = row;
                } else {
                    delete ticked[row.id];
                }

                tr.classList.toggle('is-ticked', tick.checked);
                drawBulk();
            });
            tickLabel.appendChild(tick);
            tickLabel.appendChild(el('span'));
            tickCell.appendChild(tickLabel);
            tr.appendChild(tickCell);

            ['login', 'email', 'role', 'registered', 'seen', 'sessions', 'twofa'].forEach(function (key) {
                tr.appendChild(cell(row, key));
            });

            actions.appendChild(action('password', config.passwordFor.replace('%s', row.login), function () { password(row); }));
            actions.appendChild(action('logout', row.me ? config.logoutOthers : config.logoutUser.replace('%s', row.login), function () { logout(row); }, !row.sessions || (row.me && row.sessions < 2)));
            actions.appendChild(row.blocked
                ? action('unblock', config.unblockUser.replace('%s', row.login), function () { block(row, false); })
                : action('block', row.me ? config.blockSelf : config.blockUser.replace('%s', row.login), function () { block(row, true); }, row.me));
            actions.appendChild(action('more', config.more, function (event) {
                event.stopPropagation();
                more(row, event.currentTarget);
            }, row.me && !row.inactive));
            tr.appendChild(actions);
            body.appendChild(tr);
        });

        if (!sorted.length) {
            var empty = el('tr');
            var td = el('td', 'mk-core-set__muted mk-core-accounts__nothing', rows.length ? config.nothing : '—');

            td.colSpan = 9;
            empty.appendChild(td);
            body.appendChild(empty);
        }

        drawPager(sorted.length, pages);
        drawSort();
        drawBulk();
        remember();
    }

    // ---- ticked accounts: the bar with what to do, „all on this page” in the header

    var bulk = box.querySelector('.mk-core-accounts__bulk');
    var all = box.querySelector('.mk-core-accounts__all');

    function drawBulk() {
        var list = Object.keys(ticked).map(function (id) { return ticked[id]; });
        var onPage = Array.prototype.slice.call(body.querySelectorAll('.mk-core-accounts__check input'));
        var tickedHere = onPage.filter(function (box) { return box.checked; }).length;

        bulk.hidden = !list.length;

        if (!list.length && menuList) {
            menu(false);
        }
        bulk.querySelector('.mk-core-accounts__bulk-count').textContent = config.ticked.replace('%d', list.length);
        bulk.querySelector('[data-bulk="logout"]').disabled = !list.some(function (row) { return row.sessions && !(row.me && row.sessions < 2); });
        bulk.querySelector('[data-bulk="block"]').disabled = !list.some(function (row) { return !row.blocked && !row.me; });
        bulk.querySelector('[data-bulk="unblock"]').disabled = !list.some(function (row) { return row.blocked; });
        bulk.querySelector('[data-bulk="force"]').disabled = !list.some(function (row) { return !row.force && !row.me; });
        bulk.querySelector('[data-bulk="activate"]').disabled = !list.some(function (row) { return row.inactive; });
        bulk.querySelector('[data-bulk="role"]').disabled = !list.some(function (row) { return !row.me; });

        all.checked = onPage.length > 0 && tickedHere === onPage.length;
        all.indeterminate = tickedHere > 0 && tickedHere < onPage.length;
    }

    all.addEventListener('change', function () {
        var sorted = visible().slice((page - 1) * perPage, page * perPage);

        sorted.forEach(function (row) {
            if (all.checked) {
                ticked[row.id] = row;
            } else {
                delete ticked[row.id];
            }
        });

        draw();
    });

    bulk.querySelector('.mk-core-accounts__bulk-clear').addEventListener('click', function () {
        ticked = {};
        draw();
    });

    // one call after another – one toast at the end
    function each(list, fields, done) {
        var ok = 0;

        return list.reduce(function (chain, row) {
            return chain.then(function () {
                return post(Object.assign({ user: row.id }, fields(row)))
                    .then(function (answer) { done(row, answer); ok++; })
                    .catch(function () {});
            });
        }, Promise.resolve()).then(function () {
            draw();
            window.mkCoreNotice(config.bulkDone.replace('%1$d', ok).replace('%2$d', list.length), ok < list.length);
        });
    }

    // „Akcje”: the dropdown – open / close, a click elsewhere or Esc closes it
    var menuToggle = bulk.querySelector('.mk-core-accounts__menu-toggle');
    var menuList = bulk.querySelector('.mk-core-accounts__menu-list');

    function menu(open) {
        menuList.hidden = !open;
        menuToggle.setAttribute('aria-expanded', open ? 'true' : 'false');

        if (open) {
            var first = menuList.querySelector('button:not(:disabled)');

            if (first) {
                first.focus();
            }
        }
    }

    menuToggle.addEventListener('click', function () { menu(menuList.hidden); });

    document.addEventListener('click', function (event) {
        if (!menuList.hidden && !event.target.closest('.mk-core-accounts__menu')) {
            menu(false);
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && !menuList.hidden) {
            menu(false);
            menuToggle.focus();
        }
    });

    bulk.addEventListener('click', function (event) {
        var button = event.target.closest('[data-bulk]');

        if (!button) {
            return;
        }

        menu(false);

        var what = button.getAttribute('data-bulk');
        var list = Object.keys(ticked).map(function (id) { return ticked[id]; }).filter(function (row) {
            switch (what) {
                case 'logout': return row.sessions && !(row.me && row.sessions < 2);
                case 'block': return !row.blocked && !row.me;
                case 'unblock': return row.blocked;
                case 'force': return !row.force && !row.me;
                case 'activate': return row.inactive;
                case 'role': return !row.me;
            }

            return false;
        });

        if (!list.length) {
            return;
        }

        function run(fields, done) {
            bulk.classList.add('is-busy');
            each(list, fields, done).then(function () { bulk.classList.remove('is-busy'); });
        }

        // a role: chosen in a dialog, then for each
        if (what === 'role') {
            chooseRole(config.roleMany.replace('%d', list.length), '').then(function (role) {
                if (role) {
                    run(function () { return { action: 'mk_core_set_role', role: role }; }, function (row, answer) {
                        row.roles = answer.roles;
                        row.admin = answer.admin;
                    });
                }
            });
            return;
        }

        var question = {
            logout: config.confirmBulkLogout,
            block: config.confirmBulkBlock,
            unblock: config.confirmBulkUnblock,
            force: config.confirmBulkForce,
            activate: config.confirmBulkActivate,
        }[what].replace('%d', list.length);
        var ok = { logout: config.logoutOk, block: config.blockOk, unblock: config.unblockOk, force: config.forceOk, activate: config.activateOk }[what];

        window.mkCoreConfirm(question, { ok: ok, danger: what === 'logout' || what === 'block' || what === 'force' }).then(function (yes) {
            if (!yes) {
                return;
            }

            run(function () {
                switch (what) {
                    case 'logout': return { action: 'mk_core_logout_user' };
                    case 'force': return { action: 'mk_core_force_password', on: 1 };
                    case 'activate': return { action: 'mk_core_activate' };
                }

                return { action: 'mk_core_block_user', block: what === 'block' ? 1 : 0 };
            }, function (row, answer) {
                apply(row, answer);
            });
        });
    });

    // an answer from the server – what it says about the account, on its row
    function apply(row, answer) {
        ['sessions', 'blocked', 'force', 'inactive', 'expires', 'expiresText', 'expiresDate', 'expired', 'roles', 'admin'].forEach(function (key) {
            if (answer[key] !== undefined) {
                row[key] = answer[key];
            }
        });

        if (answer.sessionList !== undefined) {
            row.sessionList = answer.sessionList;
            row.sessions = answer.sessionList.length;
        }

        if (answer.blocked) {
            row.online = false;
        }
    }

    // ---- search and filter

    var search = box.querySelector('.mk-core-accounts__search');
    var filterSelect = box.querySelector('.mk-core-accounts__filter');
    var searchTimer;

    search.value = query;
    filterSelect.value = filter;

    search.addEventListener('input', function () {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(function () {
            query = search.value;
            page = 1;
            draw();
        }, 120);
    });

    filterSelect.addEventListener('change', function () {
        filter = filterSelect.value;
        page = 1;
        draw();
    });

    // ---- a floating panel by a button: the sessions, a row's „more” – one at a time, closed by a click elsewhere / Esc

    var floating = null;
    var hoverTimer;

    // the pointer left the number or the panel: close a moment later, unless it came back or the panel was clicked
    function leaveSoon() {
        clearTimeout(hoverTimer);
        hoverTimer = setTimeout(function () {
            if (floating && !floating.pinned && !floating.anchor.matches(':hover') && !floating.node.matches(':hover')) {
                closeFloating();
            }
        }, 250);
    }

    function closeFloating() {
        if (floating) {
            floating.node.remove();
            floating.anchor.setAttribute('aria-expanded', 'false');
            floating = null;
        }
    }

    function openFloating(anchor, node) {
        var same = floating && floating.anchor === anchor;

        closeFloating();

        if (same) {
            return false;
        }

        document.body.appendChild(node);

        // under the button, its right edge by the button's (on the screen, whatever the scroll)
        var rect = anchor.getBoundingClientRect();
        var left = Math.max(8, Math.min(rect.right - node.offsetWidth, document.documentElement.clientWidth - node.offsetWidth - 8));
        var top = rect.bottom + 8;

        if (top + node.offsetHeight > window.innerHeight - 8 && rect.top - node.offsetHeight - 8 > 0) {
            top = rect.top - node.offsetHeight - 8;
            node.classList.add('is-above');
        }

        node.style.left = (left + window.scrollX) + 'px';
        node.style.top = (top + window.scrollY) + 'px';
        node.style.setProperty('--mk-core-tail', Math.max(14, Math.min(node.offsetWidth - 14, rect.left + rect.width / 2 - left)) + 'px');
        anchor.setAttribute('aria-expanded', 'true');
        floating = { anchor: anchor, node: node };

        return true;
    }

    document.addEventListener('click', function (event) {
        if (floating && !floating.node.contains(event.target) && !floating.anchor.contains(event.target)) {
            closeFloating();
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && floating) {
            var anchor = floating.anchor;

            closeFloating();
            anchor.focus();
        }
    });

    // a narrower or wider window moves the buttons – the panel goes; a height change (a phone's address bar) doesn't
    var width = window.innerWidth;

    window.addEventListener('resize', function () {
        if (window.innerWidth !== width) {
            width = window.innerWidth;
            closeFloating();
        }
    });

    // the sessions of an account: each – the device, the IP, since and until when, an × to end it
    function sessions(row, anchor) {
        var panel = el('div', 'mk-core-accounts__float mk-core-accounts__sessions-panel');

        panel.setAttribute('role', 'dialog');
        panel.setAttribute('aria-label', config.sessionsTitle + ': ' + row.login);

        function fill() {
            panel.textContent = '';

            var head = el('div', 'mk-core-accounts__float-head');

            head.appendChild(el('strong', '', config.sessionsTitle));
            head.appendChild(el('span', 'mk-core-set__muted', row.login));
            panel.appendChild(head);

            if (!row.sessionList || !row.sessionList.length) {
                panel.appendChild(el('p', 'mk-core-accounts__float-empty', config.noSessions));
            }

            (row.sessionList || []).forEach(function (session) {
                var item = el('div', 'mk-core-accounts__session' + (session.current ? ' is-current' : ''));
                var info = el('div', 'mk-core-accounts__session-info');
                var title = el('div', 'mk-core-accounts__session-device');

                title.appendChild(icon(/iPhone|Android|iPad/.test(session.device) ? 'smartphone' : (session.device === 'WP-CLI' ? 'editor-code' : 'desktop')));
                title.appendChild(document.createTextNode(session.device));

                if (session.current) {
                    title.appendChild(el('span', 'mk-core-set__pill mk-core-set__pill--on', config.thisBrowser));
                }

                info.appendChild(title);
                info.appendChild(el('div', 'mk-core-accounts__session-meta', [session.ip, session.login ? config.loggedIn + ' ' + session.login : '', config.validTo + ' ' + session.expires].filter(Boolean).join(' · ')));
                item.appendChild(info);

                if (!session.current) {
                    var end = el('button', 'mk-core-accounts__session-end');

                    end.type = 'button';
                    end.title = config.endSession;
                    end.setAttribute('aria-label', config.endSession);
                    end.appendChild(icon('no-alt'));
                    end.addEventListener('click', function () {
                        end.disabled = true;
                        post({ action: 'mk_core_end_session', user: row.id, session: session.id })
                            .then(function (answer) {
                                apply(row, answer);
                                fill();
                                draw();
                                window.mkCoreNotice(answer.message);
                            })
                            .catch(function (error) {
                                end.disabled = false;
                                window.mkCoreNotice((error && error.message) || config.error, true);
                            });
                    });
                    item.appendChild(end);
                }

                panel.appendChild(item);
            });

            if (row.apps) {
                var apps = el('div', 'mk-core-accounts__float-foot');

                apps.appendChild(icon('admin-network'));
                apps.appendChild(document.createTextNode(config.apps + ': ' + row.apps));
                panel.appendChild(apps);
            }
        }

        fill();
        openFloating(anchor, panel);
        panel.addEventListener('mouseenter', function () { clearTimeout(hoverTimer); });
        panel.addEventListener('mouseleave', leaveSoon);
    }

    // a row's „more”: activate, a forced password change, valid until, the role
    function more(row, anchor) {
        var panel = el('div', 'mk-core-accounts__float mk-core-accounts__menu-list mk-core-accounts__more');

        panel.setAttribute('role', 'menu');

        function item(iconName, label, handler, danger) {
            var button = el('button', 'mk-core-accounts__bulk-do' + (danger ? ' is-danger' : ''));

            button.type = 'button';
            button.setAttribute('role', 'menuitem');
            button.appendChild(icon(iconName));
            button.appendChild(document.createTextNode(label));
            button.addEventListener('click', function () {
                closeFloating();
                handler();
            });
            panel.appendChild(button);
        }

        if (row.inactive) {
            item('yes-alt', config.activate, function () { single(row, { action: 'mk_core_activate' }); });
        }

        if (!row.me) {
            if (row.force) {
                item('dismiss', config.forceOff, function () { single(row, { action: 'mk_core_force_password', on: 0 }); });
            } else {
                item('admin-network', config.forceOn, function () {
                    window.mkCoreConfirm(config.confirmForce.replace('%s', row.login), { ok: config.forceOk, danger: true }).then(function (yes) {
                        if (yes) {
                            single(row, { action: 'mk_core_force_password', on: 1 });
                        }
                    });
                }, true);
            }

            item('calendar-alt', config.expiry, function () { expiry(row); });
            item('groups', config.changeRole, function () {
                chooseRole(row.login, row.roles.length ? row.roles[0].slug : '').then(function (role) {
                    if (role) {
                        single(row, { action: 'mk_core_set_role', role: role });
                    }
                });
            });
        }

        if (openFloating(anchor, panel)) {
            var first = panel.querySelector('button');

            if (first) {
                first.focus();
            }
        }
    }

    // one call for one account – its row follows, a toast says how it went
    function single(row, fields) {
        return post(Object.assign({ user: row.id }, fields))
            .then(function (answer) {
                apply(row, answer);
                draw();
                window.mkCoreNotice(answer.message);
            })
            .catch(function (error) { window.mkCoreNotice((error && error.message) || config.error, true); });
    }

    // ---- small dialogs with a field: the role, the expiry date

    function ask(title, field, note, okLabel, extra) {
        // mk-core-set: the panel's look inside (the dropdowns, the date picker)
        var dialog = el('div', 'mk-core-dialog mk-core-accounts__dialog mk-core-set');
        var form = el('form', 'mk-core-dialog__box');
        var actions = el('div', 'mk-core-dialog__actions');
        var cancel = el('button', 'mk-core-dialog__cancel', config.cancel);
        var ok = el('button', 'mk-core-dialog__ok', okLabel);
        var back = document.activeElement;

        form.setAttribute('role', 'dialog');
        form.setAttribute('aria-modal', 'true');
        form.appendChild(el('h2', 'mk-core-accounts__dialog-title', title));
        form.appendChild(field);
        form.appendChild(el('p', 'mk-core-accounts__dialog-note', note));
        cancel.type = 'button';
        ok.type = 'submit';

        if (extra) {
            extra.classList.add('mk-core-accounts__dialog-extra');
            actions.appendChild(extra);
        }

        actions.appendChild(cancel);
        actions.appendChild(ok);
        form.appendChild(actions);
        dialog.appendChild(form);
        document.body.appendChild(dialog);
        requestAnimationFrame(function () { dialog.classList.add('is-open'); });

        // a select – MK Core's dropdown, a date – its picker (settings.js)
        Array.prototype.forEach.call(field.querySelectorAll('select'), function (select) {
            if (window.mkCoreDropdown) {
                window.mkCoreDropdown(select);
            }
        });
        Array.prototype.forEach.call(field.querySelectorAll('input[type="date"]'), function (input) {
            if (window.mkCorePicker) {
                window.mkCorePicker(input);
            }
        });

        (field.querySelector('.mk-core-set__choices-toggle, .mk-core-set__dt-toggle, select, input') || ok).focus();

        return new Promise(function (resolve) {
            function close(value) {
                document.removeEventListener('keydown', keys, true);
                dialog.remove();

                if (back && back.focus) {
                    back.focus();
                }

                resolve(value);
            }

            function keys(event) {
                if (event.key === 'Escape') {
                    event.preventDefault();
                    close(null);
                }
            }

            document.addEventListener('keydown', keys, true);
            dialog.addEventListener('click', function (event) {
                if (event.target === dialog || event.target === cancel) {
                    close(null);
                }
            });

            if (extra) {
                extra.addEventListener('click', function () { close(''); });
            }

            form.addEventListener('submit', function (event) {
                event.preventDefault();
                close((field.querySelector('select, input') || {}).value || '');
            });
        });
    }

    function chooseRole(who, current) {
        var field = el('label', 'mk-core-accounts__dialog-field');
        var select = el('select', 'mk-core-accounts__dialog-input');

        config.roles.forEach(function (role) {
            var option = el('option', '', role.name);

            option.value = role.slug;
            option.selected = role.slug === current;
            select.appendChild(option);
        });

        field.appendChild(select);

        return ask(config.roleTitle.replace('%s', who), field, config.roleNote, config.roleOk);
    }

    function expiry(row) {
        var field = el('label', 'mk-core-accounts__dialog-field');
        var input = el('input', 'mk-core-accounts__dialog-input');
        var clear = el('button', 'mk-core-dialog__cancel', config.expiryClear);
        var tomorrow = new Date(Date.now() + 86400000);

        input.type = 'date';
        input.value = row.expiresDate || '';
        input.min = tomorrow.toISOString().slice(0, 10);
        clear.type = 'button';
        field.appendChild(input);

        ask(config.expiryTitle.replace('%s', row.login), field, config.expiryNote, config.expiryOk, row.expires ? clear : null).then(function (date) {
            if (date !== null) {
                single(row, { action: 'mk_core_set_expiry', date: date });
            }
        });
    }

    // ---- the pager: „16–30 z 42”, ‹ 1 2 3 › – the panel's tabs look

    function drawPager(count, pages) {
        // always there – with one page too (its arrows off)
        pager.textContent = '';
        pager.hidden = false;

        var first = count ? (page - 1) * perPage + 1 : 0;

        pager.appendChild(el('span', 'mk-core-accounts__range', first + '–' + Math.min(count, page * perPage) + ' ' + config.of + ' ' + count));

        var list = el('span', 'mk-core-accounts__pages');

        function go(target, label, content, current) {
            var button = el('button', 'mk-core-accounts__page' + (current ? ' is-current' : ''));

            button.type = 'button';
            button.setAttribute('aria-label', label);

            if (current) {
                button.setAttribute('aria-current', 'page');
            }

            if (typeof content === 'string') {
                button.textContent = content;
            } else {
                button.appendChild(content);
            }

            button.disabled = target < 1 || target > pages || (current && pages < 2);
            button.addEventListener('click', function () {
                page = target;
                draw();
                box.querySelector('.mk-core-accounts__table').scrollIntoView({ block: 'nearest' });
            });
            list.appendChild(button);
        }

        go(page - 1, config.prev, icon('arrow-left-alt2'));

        // 1 … 4 5 6 … 12 – the first, the last and the ones by the current
        var shown = [];

        for (var i = 1; i <= pages; i++) {
            if (i === 1 || i === pages || Math.abs(i - page) <= 1) {
                shown.push(i);
            }
        }

        shown.forEach(function (n, index) {
            if (index && n - shown[index - 1] > 1) {
                list.appendChild(el('span', 'mk-core-accounts__gap', '…'));
            }

            go(n, config.pageLabel.replace('%d', n), String(n), n === page);
        });

        go(page + 1, config.next, icon('arrow-right-alt2'));
        pager.appendChild(list);
    }

    // ---- the headers: a click sorts, again – the other way; a third – back to the default

    function drawSort() {
        box.querySelectorAll('.mk-core-accounts__sort').forEach(function (button) {
            var on = button.getAttribute('data-sort') === sort.key;

            button.classList.toggle('is-sorted', on);
            button.classList.toggle('is-desc', on && sort.dir < 0);
            button.parentNode.setAttribute('aria-sort', on ? (sort.dir > 0 ? 'ascending' : 'descending') : 'none');
        });
    }

    box.querySelectorAll('.mk-core-accounts__sort').forEach(function (button) {
        button.addEventListener('click', function () {
            var key = button.getAttribute('data-sort');
            // text from A, dates and counts from the newest / the most
            var first = ['login', 'email', 'role'].indexOf(key) !== -1 ? 1 : -1;

            if (sort.key !== key) {
                sort = { key: key, dir: first };
            } else if (sort.dir === first) {
                sort.dir = -first;
            } else {
                sort = { key: '', dir: 1 };
            }

            page = 1;
            draw();
        });
    });

    // ---- AJAX

    function post(fields) {
        var form = new FormData();

        form.append('_wpnonce', config.nonce);
        Object.keys(fields).forEach(function (key) { form.append(key, fields[key]); });

        return fetch(config.ajaxUrl, { method: 'POST', body: form, credentials: 'same-origin' })
            .then(function (response) { return response.json(); })
            .then(function (json) {
                if (!json || !json.success) {
                    throw new Error(json && json.data && json.data.message);
                }

                return json.data;
            });
    }

    function logout(row) {
        var question = row.me ? config.confirmOthers : config.confirmLogout.replace('%s', row.login);

        window.mkCoreConfirm(question, { ok: config.logoutOk, danger: true }).then(function (yes) {
            if (!yes) {
                return;
            }

            post({ action: 'mk_core_logout_user', user: row.id })
                .then(function (answer) {
                    row.sessions = answer.sessions;
                    draw();
                    window.mkCoreNotice(answer.message);
                })
                .catch(function (error) { window.mkCoreNotice((error && error.message) || config.error, true); });
        });
    }

    // a block asks first (it logs the account out); an unblock just happens
    function block(row, on) {
        var ask = on ? window.mkCoreConfirm(config.confirmBlock.replace('%s', row.login), { ok: config.blockOk, danger: true }) : Promise.resolve(true);

        ask.then(function (yes) {
            if (!yes) {
                return;
            }

            post({ action: 'mk_core_block_user', user: row.id, block: on ? 1 : 0 })
                .then(function (answer) {
                    row.blocked = answer.blocked;
                    row.sessions = answer.sessions;
                    row.online = row.online && !answer.blocked;
                    draw();
                    window.mkCoreNotice(answer.message);
                })
                .catch(function (error) { window.mkCoreNotice((error && error.message) || config.error, true); });
        });
    }

    // ---- a new password: a dialog with a generator, the length rule, show / hide, copy

    var dialog;

    function generate() {
        var chars = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789!@#$%^&*()-_=+[]{};:,.?';
        var length = Math.max(16, config.min);
        var random = new Uint32Array(length);
        var out = '';

        window.crypto.getRandomValues(random);

        for (var i = 0; i < length; i++) {
            out += chars[random[i] % chars.length];
        }

        return out;
    }

    function build() {
        dialog = el('div', 'mk-core-dialog mk-core-accounts__dialog');
        dialog.hidden = true;
        dialog.innerHTML = '<form class="mk-core-dialog__box" role="dialog" aria-modal="true" aria-labelledby="mk-core-password-title" novalidate>'
            + '<h2 class="mk-core-accounts__dialog-title" id="mk-core-password-title"></h2>'
            + '<label class="screen-reader-text" for="mk-core-password"></label>'
            + '<div class="mk-core-accounts__password">'
            + '<input type="text" id="mk-core-password" class="mk-core-accounts__password-input" autocomplete="new-password" spellcheck="false">'
            + '<button type="button" class="mk-core-accounts__icon" data-do="toggle"><span class="dashicons dashicons-hidden" aria-hidden="true"></span></button>'
            + '<button type="button" class="mk-core-accounts__icon" data-do="copy"><span class="dashicons dashicons-admin-page" aria-hidden="true"></span></button>'
            + '</div>'
            + '<div class="mk-core-accounts__password-bar"><span class="mk-core-accounts__password-rule"></span>'
            + '<button type="button" class="mk-core-accounts__generate" data-do="generate"><span class="dashicons dashicons-randomize" aria-hidden="true"></span><span class="mk-core-accounts__generate-text"></span></button></div>'
            + '<p class="mk-core-accounts__dialog-note"></p>'
            + '<div class="mk-core-dialog__actions">'
            + '<button type="button" class="mk-core-dialog__cancel"></button>'
            + '<button type="submit" class="mk-core-dialog__ok"></button>'
            + '</div></form>';
        document.body.appendChild(dialog);

        dialog.querySelector('label').textContent = config.newPassword;
        dialog.querySelector('[data-do="toggle"]').title = config.showHide;
        dialog.querySelector('[data-do="toggle"]').setAttribute('aria-label', config.showHide);
        dialog.querySelector('[data-do="copy"]').title = config.copy;
        dialog.querySelector('[data-do="copy"]').setAttribute('aria-label', config.copy);
        dialog.querySelector('.mk-core-accounts__generate-text').textContent = config.generate;
        dialog.querySelector('.mk-core-accounts__dialog-note').textContent = config.note;
        dialog.querySelector('.mk-core-dialog__cancel').textContent = config.cancel;
        dialog.querySelector('.mk-core-dialog__ok').textContent = config.save;
    }

    function password(row) {
        if (!dialog) {
            build();
        }

        var form = dialog.querySelector('form');
        var input = dialog.querySelector('#mk-core-password');
        var rule = dialog.querySelector('.mk-core-accounts__password-rule');
        var save = dialog.querySelector('.mk-core-dialog__ok');
        var back = document.activeElement;

        dialog.querySelector('#mk-core-password-title').textContent = config.passwordFor.replace('%s', row.login);
        input.type = 'text';
        input.value = generate();

        // the length against the rule – Zapisz only when it's met
        function check() {
            var length = input.value.length;
            var ok = length >= config.min && input.value.indexOf('\\') === -1;

            rule.textContent = length + ' / ' + config.minText;
            rule.classList.toggle('is-short', !ok);
            save.disabled = !ok;
        }

        function close() {
            dialog.classList.remove('is-open');
            dialog.hidden = true;
            document.removeEventListener('keydown', keys, true);
            dialog.removeEventListener('click', clicks);
            form.removeEventListener('submit', submit);
            input.removeEventListener('input', check);
            input.value = '';

            if (back && back.focus) {
                back.focus();
            }
        }

        function keys(event) {
            if (event.key === 'Escape') {
                event.preventDefault();
                close();
            }
        }

        function clicks(event) {
            var what = event.target.closest('[data-do]');

            if (event.target === dialog || event.target.closest('.mk-core-dialog__cancel')) {
                close();
            } else if (what && what.getAttribute('data-do') === 'generate') {
                input.value = generate();
                input.type = 'text';
                check();
                input.focus();
            } else if (what && what.getAttribute('data-do') === 'toggle') {
                input.type = input.type === 'password' ? 'text' : 'password';
                what.querySelector('.dashicons').className = 'dashicons dashicons-' + (input.type === 'password' ? 'visibility' : 'hidden');
            } else if (what && what.getAttribute('data-do') === 'copy') {
                navigator.clipboard.writeText(input.value).then(function () {
                    window.mkCoreNotice(config.copied);
                }).catch(function () {
                    input.select();
                    window.mkCoreNotice(config.copyError, true);
                });
            }
        }

        function submit(event) {
            event.preventDefault();

            if (save.disabled) {
                return;
            }

            save.disabled = true;

            post({ action: 'mk_core_set_password', user: row.id, password: input.value })
                .then(function (answer) {
                    row.sessions = answer.sessions;
                    close();
                    draw();
                    window.mkCoreNotice(answer.message);
                })
                .catch(function (error) {
                    save.disabled = false;
                    window.mkCoreNotice((error && error.message) || config.error, true);
                });
        }

        document.addEventListener('keydown', keys, true);
        dialog.addEventListener('click', clicks);
        form.addEventListener('submit', submit);
        input.addEventListener('input', check);
        check();

        dialog.hidden = false;
        requestAnimationFrame(function () { dialog.classList.add('is-open'); });
        input.focus();
        input.select();
    }

    draw();
})();
