/* Trip watch: "Going later than this week?" on the trip planner (partials/trip-later.htm). Shows what's known
   about some days weeks away, and signs up to be emailed when the forecast reaches them. Everything is
   posted: no place, pass or date of a visitor's goes into an address, and nothing new is kept in the browser.
   (site.js runs first and gives the helpers in CTMS.kit; each part starts with CTMS.ready.) */
(function () {
    'use strict';
    var CTMS = window.CTMS;
    var kit = CTMS.kit;
    var MAX_RESORTS = 4;
    var MAX_DAYS = 10;

    CTMS.ready(function () {
        var box = document.querySelector('[data-trip-later]');
        if (!box) {
            return;
        }
        var form = box.querySelector('.trip-later__form');
        var el = form.elements;
        var known = box.querySelector('[data-trip-known]');
        var add = box.querySelector('[data-trip-add]');
        var picked = box.querySelector('[data-trip-picked]');
        var onlyMine = box.querySelector('[data-trip-pass-only]');
        var planner = document.getElementById('tripForm');
        var busy = false;

        // ---- Days ----
        function ymd(date) {
            return date.getFullYear() + '-' + ('0' + (date.getMonth() + 1)).slice(-2) + '-' + ('0' + date.getDate()).slice(-2);
        }
        function shift(day, n) {
            var d = new Date(day + 'T12:00:00');
            d.setDate(d.getDate() + n);
            return ymd(d);
        }
        // From the visitor's own tomorrow on (the server only knows New York's).
        var tomorrow = shift(ymd(new Date()), 1);
        el.from.min = el.to.min = tomorrow;
        function syncDays() {
            var from = el.from.value;
            if (!/^\d{4}-\d{2}-\d{2}$/.test(from)) {
                return;
            }
            var last = shift(from, MAX_DAYS - 1);
            el.to.min = from;
            if (!el.to.value || el.to.value < from) {
                el.to.value = from;
            } else if (el.to.value > last) {
                el.to.value = last;
            }
        }
        // (On leaving the field: a date being typed passes through others.)
        el.from.addEventListener('blur', syncDays);
        el.from.addEventListener('change', function () {
            if (el.from.value >= tomorrow) {
                syncDays();
            }
        });

        // ---- Resorts they pick ----
        var names = {};
        function slugs() {
            return Array.prototype.map.call(picked.children, function (li) { return li.getAttribute('data-slug'); });
        }
        function syncPicked() {
            var mine = slugs();
            picked.hidden = !mine.length;
            add.disabled = mine.length >= MAX_RESORTS;
            add.options[0].textContent = add.disabled ? 'Up to four resorts' : 'Choose a resort';
            box.querySelectorAll('[data-trip-quick]').forEach(function (b) {
                var on = mine.indexOf(b.getAttribute('data-trip-quick')) !== -1;
                b.hidden = on;
                b.disabled = add.disabled;
            });
            var list = box.querySelector('[data-trip-mine-list]');
            list.hidden = !list.querySelector('[data-trip-quick]:not([hidden])');
            box.querySelector('[data-trip-picks]').hidden = picked.hidden && list.hidden;
        }
        function pick(slug) {
            if (!slug || slugs().indexOf(slug) !== -1 || slugs().length >= MAX_RESORTS) {
                return;
            }
            var li = kit.el('li', 'pass-chip pass-chip--removable', names[slug] || slug);
            li.setAttribute('data-slug', slug);
            var remove = kit.el('button', 'pass-chip__remove', '\u00d7');
            remove.type = 'button';
            remove.setAttribute('data-trip-remove', slug);
            remove.setAttribute('aria-label', 'Remove ' + (names[slug] || slug));
            li.appendChild(remove);
            picked.appendChild(li);
            syncPicked();
        }
        add.addEventListener('change', function () {
            pick(add.value);
            add.value = '';
            if (add.disabled) {
                form.querySelector('[type="submit"]').focus();
            }
        });
        box.addEventListener('click', function (event) {
            var remove = event.target.closest('[data-trip-remove]');
            var quick = event.target.closest('[data-trip-quick]');
            if (remove) {
                var li = remove.closest('li');
                var next = li.nextElementSibling || li.previousElementSibling;
                li.remove();
                syncPicked();
                // A keyboard carries on from here, not from the top of the page.
                (next ? next.querySelector('button') : add).focus();
            } else if (quick) {
                pick(quick.getAttribute('data-trip-quick'));
                if (quick.hidden) {
                    var other = box.querySelector('[data-trip-quick]:not([hidden]):not([disabled])');
                    (other || (add.disabled ? form.querySelector('[type="submit"]') : add)).focus();
                }
            }
        });

        // The list of every resort, fetched when this is first opened, in the planner's own groups.
        var COUNTRIES = { 'United States': 'us', 'Canada': 'ca', 'Austria': 'at', 'Switzerland': 'ch', 'France': 'fr', 'Italy': 'it', 'Japan': 'jp', 'Australia': 'au', 'New Zealand': 'nz' };
        function fillList(resorts) {
            var groups = {};
            resorts.forEach(function (r) {
                names[r.slug] = r.name + ', ' + kit.stateLabel(r.state);
                (groups[r.state] = groups[r.state] || []).push(r);
            });
            var fragment = document.createDocumentFragment();
            var states = planner && planner.elements.state ? planner.elements.state.querySelectorAll('optgroup option') : [];
            Array.prototype.forEach.call(states, function (state) {
                if (!groups[state.value]) {
                    return;
                }
                var group = document.createElement('optgroup');
                var cc = COUNTRIES[state.parentNode.label] || '';
                group.label = state.textContent;
                if (cc) {
                    group.setAttribute('data-cc', cc);
                    if (cc !== 'us' && cc !== 'ca') {
                        group.setAttribute('data-cc-nav', '');
                    }
                }
                groups[state.value].forEach(function (r) {
                    var option = kit.el('option', '', r.name);
                    option.value = r.slug;
                    group.appendChild(option);
                });
                fragment.appendChild(group);
            });
            add.appendChild(fragment);
        }
        // Their saved resorts, then the ones they've looked at lately: one tap each.
        function fillMine() {
            var list = box.querySelector('[data-trip-mine-list]');
            var seen = {};
            kit.store.get('ctms.favorites', []).concat(kit.store.get('ctms.recents', [])).forEach(function (f) {
                var match = /[?&]resort=([a-z0-9-]+)/.exec((f && f.search) || '');
                var slug = match && match[1];
                if (!slug || seen[slug] || !names[slug] || Object.keys(seen).length >= 6) {
                    return;
                }
                seen[slug] = true;
                var button = kit.el('button', 'saved__chip', names[slug].replace(/, [^,]+$/, ''));
                button.type = 'button';
                button.setAttribute('data-trip-quick', slug);
                button.setAttribute('aria-label', 'Add ' + names[slug]);
                list.appendChild(button);
            });
            syncPicked();
        }

        // ---- Near a town ----
        function where() {
            return box.querySelector('[data-trip-where]:checked').value;
        }
        function setWhere(value) {
            box.querySelectorAll('[data-trip-where]').forEach(function (b) { b.checked = b.value === value; });
            box.querySelectorAll('[data-trip-part]').forEach(function (p) { p.hidden = p.getAttribute('data-trip-part') !== value; });
            syncPasses();
        }
        box.querySelectorAll('[data-trip-where]').forEach(function (b) {
            b.addEventListener('change', function () { setWhere(b.value); });
        });
        el.place.addEventListener('input', function () {
            el.lat.value = el.lon.value = '';
            form.removeAttribute('data-point');
        });
        box.querySelector('[data-trip-later-locate]').addEventListener('click', function () {
            if (!navigator.geolocation) {
                return;
            }
            navigator.geolocation.getCurrentPosition(function (position) {
                el.lat.value = position.coords.latitude.toFixed(2);
                el.lon.value = position.coords.longitude.toFixed(2);
                el.place.value = 'My location';
                form.setAttribute('data-point', 'My location');
            }, function () { el.place.focus(); }, { maximumAge: 600000, timeout: 10000 });
        });
        // The place and distance in the planner above, else where they said they start from.
        function takePlace() {
            if (el.place.value) {
                return true;
            }
            var from = planner && planner.elements;
            if (!from || !from.near || !from.near.value) {
                return kit.prefillNear(form, 'place');
            }
            el.place.value = from.near.value;
            el.lat.value = from.lat.value;
            el.lon.value = from.lon.value;
            if (from.lat.value) {
                form.setAttribute('data-point', from.near.value);
            }
            el.radius.value = from.radius.value;
            if (!el.radius.value) {
                el.radius.value = '300'; // (the planner goes further)
            }
            return true;
        }

        // ---- Passes ----
        // Their saved ones, else the one picked in the planner above; but not once they've taken their last one out here.
        var touched = false;
        function passes() {
            var mine = kit.myPasses();
            var above = !touched && planner && planner.elements.pass ? planner.elements.pass.value : '';
            return mine.length ? mine : above.split(',').filter(Boolean);
        }
        function syncPasses() {
            onlyMine.hidden = where() !== 'near' || !passes().length;
        }
        document.addEventListener('ctms:pass', function () {
            touched = true;
            syncPasses();
        });

        // ---- Opening it ----
        var ready = false;
        function open() {
            if (ready) {
                return;
            }
            ready = true;
            var near = takePlace();
            if (!slugs().length && near) {
                setWhere('near');
            }
            el.pass_only.checked = !!(planner && planner.elements.pass && planner.elements.pass.value);
            syncPasses();
            syncPicked();
            fetch('/data/resorts.json').then(function (r) { return r.json(); }).then(function (list) {
                fillList(list);
                fillMine();
            }).catch(function () {
                ready = false; // (asked again the next time it's opened)
            });
        }
        box.addEventListener('toggle', function () {
            if (box.open) {
                open();
            }
        });
        function fromHash() {
            if (window.location.hash === '#going-later' && !box.open) {
                box.open = true;
                box.scrollIntoView();
            }
        }
        fromHash();
        window.addEventListener('hashchange', fromHash);
        // (A second click on a link here, with the address already on it, is no hashchange.)
        document.addEventListener('click', function (event) {
            if (event.target.closest('a[href="#going-later"]')) {
                box.open = true;
            }
        });
        if (box.open) {
            open();
        }

        // ---- What's known, and the watch ----
        function say(target, text, ok) {
            var message = target.querySelector('.alerts-form__message');
            message.textContent = text;
            message.hidden = !text;
            message.classList.toggle('is-error', !ok);
        }
        function ask(target, handler, data, then) {
            if (busy || !window.oc) {
                return;
            }
            busy = true;
            var submit = target.querySelector('[type="submit"]');
            submit.disabled = true;
            window.oc.ajax(handler, {
                data: data,
                successFunc: function (e, context, answer) { then(answer || {}); },
                errorFunc: function () {
                    say(target, 'Something went wrong. Please try again.', false);
                    return false;
                },
                completeFunc: function () {
                    busy = false;
                    submit.disabled = false;
                }
            });
        }
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            var near = where() === 'near';
            var place = el.place.value.trim();
            // (The point goes only with the name it came with; a name that isn't a town's isn't one.)
            var point = el.lat.value && place === form.getAttribute('data-point');
            var unnamed = /^(my location|your |a spot |the spot )/i.test(place);
            if (!el.from.value || !el.to.value) {
                say(form, 'Pick the first and last day of your trip.', false);
                (el.from.value ? el.to : el.from).focus();
                return;
            }
            if (near ? !point && (!place || unnamed) : !slugs().length) {
                say(form, near ? 'Enter a town or use your location.' : 'Pick a resort, or look near a place.', false);
                (near ? el.place : add).focus();
                return;
            }
            say(form, '', true);
            ask(form, 'Alerts::onTripLook', {
                from: el.from.value, to: el.to.value, where: near ? 'near' : 'resorts',
                resorts: near ? '' : slugs().join(','),
                place: near && !unnamed ? place : '', lat: near && point ? el.lat.value : '', lon: near && point ? el.lon.value : '',
                within: el.radius.value, passes: passes().join(','), pass_only: near && passes().length && el.pass_only.checked ? 1 : '', units: kit.units()
            }, function (answer) {
                if (!answer.ok) {
                    say(form, answer.message || 'Something went wrong. Please try again.', false);
                    return;
                }
                known.innerHTML = answer.html;
                known.querySelector('#tripKnownTitle').focus({ preventScroll: true });
                known.scrollIntoView();
                kit.track('trip_look', { where: near ? 'area' : 'resorts' });
            });
        });
        known.addEventListener('submit', function (event) {
            event.preventDefault();
            var watch = event.target;
            var email = watch.elements.email;
            if (!email.value.trim() || !email.checkValidity()) {
                say(watch, 'Please enter a valid email address.', false);
                email.focus();
                return;
            }
            var data = { units: kit.units() };
            ['from', 'to', 'where', 'resorts', 'area', 'within', 'passes', 'pass_only', 'email', 'website'].forEach(function (name) { data[name] = watch.elements[name].value.trim(); });
            ask(watch, 'Alerts::onSubscribeTrip', data, function (answer) {
                say(watch, answer.message || 'Check your inbox to confirm.', !!answer.ok);
                if (answer.ok) {
                    email.value = '';
                    kit.track('alert_signup', { alert_type: 'trip', placement: 'trip' });
                }
            });
        });
    });

    // The manage page after a save or a removal: what came of it is said at the top, which can be off the screen.
    document.addEventListener('ajax:update', function (event) {
        var notice = event.target.id === 'alertsManage' && event.target.querySelector('.alerts-page__notice');
        if (notice) {
            notice.setAttribute('tabindex', '-1');
            notice.focus({ preventScroll: true });
            notice.scrollIntoView({ block: 'center' });
        }
    });
})();
