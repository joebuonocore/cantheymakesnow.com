/* Your hills and your settings: home, My resorts, the starting point offered after a tool is used. (site.js runs first and gives the helpers in CTMS.kit; each part starts with CTMS.ready.) */
(function () {
    'use strict';
    var CTMS = window.CTMS;
    var kit = CTMS.kit;
    var el = kit.el;
    var KEEPS_NOTHING = "Your browser isn't letting this site keep your starting point.";

    // ---- One place to set up (partials/your-setup.htm) -----------------------------------
    // Where they start from, how far they'll go and their passes: the question until something's set, then one line
    // with Change. The pass card has controls of its own for the same settings: both follow ctms:near and ctms:pass.

    function initSetup() {
        var card = document.querySelector('[data-setup]');
        if (!card) {
            return;
        }
        var form = card.querySelector('[data-setup-form]');
        var line = card.querySelector('[data-setup-line]');
        var input = form.querySelector('#setupFrom');
        var far = form.querySelector('[data-setup-far]');
        var note = form.querySelector('[data-setup-note]');
        var error = form.querySelector('[data-setup-error]');

        function say(message) {
            error.textContent = message || '';
            error.hidden = !message;
        }
        // "within 2 hours' drive", "any distance", or by distance where we have no drive times.
        function reach() {
            if (!kit.hasLimit()) {
                return 'any distance';
            }
            return 'within ' + (kit.noDriveTimes() ? kit.radiusText(kit.myRadius()) + ' (no drive times from there)' : kit.limitText());
        }
        // "From Lehighton, PA · within 2 hours' drive · Ikon Base".
        function writeLine(near, passes) {
            line.textContent = '';
            // (Each part stays on one line, so it wraps between them.)
            if (near) {
                line.appendChild(document.createTextNode('From '));
                line.appendChild(el('strong', '', near.label));
                line.appendChild(document.createTextNode('\u00a0· ' + reach().replace(/ (?!\()/g, '\u00a0')));
            }
            if (passes.length) {
                var names = passes.slice(0, 2).map(function (id) { return kit.shortPass(kit.passName(id) || 'your pass'); }).join(', ');
                line.appendChild(document.createTextNode((near ? '\u00a0· ' : '') + names + (passes.length > 2 ? ' and ' + (passes.length - 2) + ' more' : '') + (near ? '' : ' · no starting point yet')));
            }
        }
        // A starting point on its own changes little on the home page, so the line leads to what it's good for.
        var nearest = card.querySelector('[data-setup-nearest]');
        function show(open) {
            var near = kit.myNear();
            nearest.hidden = !near;
            var passes = kit.myPasses();
            var set = !!near || passes.length > 0;
            card.setAttribute('data-state', set ? 'set' : 'ask');
            card.toggleAttribute('data-near', !!near);
            card.toggleAttribute('data-open', set && !!open);
            writeLine(near, passes);
            // (Not while they're typing another place.)
            if (document.activeElement !== input || !input.value) {
                input.value = near ? near.label : '';
            }
            far.value = !kit.hasLimit() ? '0' : (kit.myUnit() === 'h' ? 'h' + kit.myHours() : String(kit.myRadius()));
            note.textContent = near && kit.hasLimit() && kit.noDriveTimes() ? "We don't have drive times from there, so distances are in " + (kit.units() === 'c' ? 'kilometers' : 'miles') + '.' : '';
        }
        // What they set here keeps the form open until Done; a change from elsewhere (the pass card) only redraws it.
        function redraw() {
            var asking = card.getAttribute('data-state') === 'ask';
            show(card.hasAttribute('data-open') || (asking && !outside));
            // In hours: once we know whether we have drive times from there.
            if (kit.myNear() && kit.myUnit() === 'h' && card.offsetParent) {
                kit.driveMinutes().then(function () { show(card.hasAttribute('data-open')); });
            }
        }
        function save(place, method) {
            if (place.error) {
                say(place.error);
                return;
            }
            say('');
            kit.setNear(place, kit.myNear() ? kit.myRadius() : kit.NEAR_DEFAULT);
            if (!kit.myNear()) {
                say(KEEPS_NOTHING);
                return;
            }
            input.value = kit.myNear().label;
            kit.track('location_saved', { method: method, from: 'setup' });
        }
        var fields = Array.prototype.slice.call(form.querySelectorAll('.setup__from button, #setupFrom'));
        function busy(state) {
            fields.forEach(function (f) { f.disabled = state; });
            form.setAttribute('aria-busy', state ? 'true' : 'false');
        }
        function look(params, method) {
            var button = document.activeElement;
            busy(true);
            return kit.findPlace(params).then(function (place) {
                busy(false);
                save(place, method);
                // (A disabled field loses the keyboard's place.)
                (place.error || !form.contains(button) ? input : button).focus({ preventScroll: true });
                return !place.error;
            });
        }
        function typed() {
            var q = input.value.trim();
            var near = kit.myNear();
            return q && !(near && near.label === q) ? q : '';
        }
        function close() {
            card.removeAttribute('data-open');
            show(false);
            // Back to the line, or to the pass card where that's what has taken over.
            var change = card.querySelector('[data-setup-change]');
            var next = change.offsetParent ? change : document.querySelector('.pass-best .pass-best__near [data-near="edit"]');
            if (next) {
                next.focus({ preventScroll: true });
            }
        }

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            if (typed()) {
                look({ q: typed() }, 'typed');
            } else if (!input.value.trim()) {
                input.focus();
            }
        });
        form.querySelector('[data-setup-locate]').addEventListener('click', function () {
            if (!navigator.geolocation) {
                say("Your browser can't share a location. Type a town instead.");
                return;
            }
            busy(true);
            // (About a mile: all we use, and all that leaves the browser.)
            navigator.geolocation.getCurrentPosition(function (position) {
                look({ lat: position.coords.latitude.toFixed(2), lon: position.coords.longitude.toFixed(2) }, 'device');
            }, function () {
                busy(false);
                say("We couldn't get your location. Type a town instead.");
                input.focus({ preventScroll: true });
            }, { maximumAge: 600000, timeout: 10000 });
        });
        far.addEventListener('change', function () {
            var drive = far.value.charAt(0) === 'h';
            var amount = parseInt(drive ? far.value.slice(1) : far.value, 10) || 0;
            kit.track('distance_saved', { radius: amount, unit: drive ? 'h' : 'mi' });
            // "Any distance" keeps the unit it was picked from, as on the pass card.
            kit.setDistance(drive ? 'h' : (amount ? 'mi' : kit.myUnit()), amount);
        });
        form.querySelector('[data-setup-done]').addEventListener('click', function () {
            // A place typed and not set yet is set first.
            if (typed()) {
                look({ q: typed() }, 'typed').then(function (ok) { if (ok && kit.myNear()) { close(); } });
            } else {
                say('');
                close();
            }
        });
        form.querySelector('[data-setup-forget]').addEventListener('click', function () {
            input.value = '';
            say('');
            kit.setNear(null);
            input.focus({ preventScroll: true });
        });
        card.querySelector('[data-setup-change]').addEventListener('click', function () {
            show(true);
            // (The form, not its first field: a phone's keyboard would cover the other two.)
            form.focus({ preventScroll: true });
        });
        ['ctms:near', 'ctms:pass', 'ctms:units'].forEach(function (name) { document.addEventListener(name, redraw); });
        outside = true;
        redraw();
        outside = false;
    }

    // ---- "Use Philadelphia as your starting point everywhere?" (partials/offer-near.htm) ----
    // The partial decides before paint whether to ask. No is remembered for that place (ctms.nearNo: the last ten).

    function initOffers() {
        document.querySelectorAll('[data-offer-near]').forEach(function (offer) {
            var place = { label: offer.getAttribute('data-label'), lat: Number(offer.getAttribute('data-lat')), lon: Number(offer.getAttribute('data-lon')) };
            offer.addEventListener('click', function (event) {
                var button = event.target.closest('[data-offer]');
                if (!button) {
                    return;
                }
                var yes = button.getAttribute('data-offer') === 'yes';
                var says = offer.querySelector('p');
                kit.track('offer_near', { answer: yes ? 'yes' : 'no' });
                if (yes) {
                    kit.setNear(place, kit.myNear() ? kit.myRadius() : kit.NEAR_DEFAULT);
                } else {
                    kit.store.set('ctms.nearNo', [[place.lat, place.lon]].concat(kit.store.get('ctms.nearNo', [])).slice(0, 10));
                }
                // The answer takes the question's place, so nothing under it moves.
                says.textContent = '';
                if (!yes) {
                    says.textContent = "OK, we won't ask about " + place.label + ' again.';
                } else if (!kit.myNear()) {
                    says.textContent = KEEPS_NOTHING;
                } else {
                    kit.track('location_saved', { method: 'offer' });
                    says.appendChild(el('strong', '', place.label));
                    says.appendChild(document.createTextNode(' is your starting point now. '));
                    says.appendChild(el('a', '', 'Change it on My resorts')).href = '/my-resorts#setup';
                }
                says.setAttribute('role', 'status');
                says.tabIndex = -1;
                offer.querySelector('.offer-near__answers').style.visibility = 'hidden';
                says.focus({ preventScroll: true });
            });
        });
    }

    // ---- Two tabs -----------------------------------------------------------------------
    // A starting point, distance or pass changed in another tab: this one follows.

    var outside = false; // the change being handled came from another tab
    function initTabs() {
        window.addEventListener('storage', function (event) {
            var key = event.key;
            outside = true;
            if (key === null || ['ctms.near', 'ctms.radius', 'ctms.radiusUnit', 'ctms.hours'].indexOf(key) !== -1) {
                document.dispatchEvent(new CustomEvent('ctms:near'));
            }
            if (key === null || key === 'ctms.passes') {
                var ids = kit.store.get('ctms.passes', []).filter(function (id) { return typeof id === 'string' && /^[a-z0-9-]{1,60}$/.test(id); });
                if (ids.length) {
                    document.documentElement.setAttribute('data-pass', ids.slice(0, 4).join(' '));
                } else {
                    document.documentElement.removeAttribute('data-pass');
                }
                kit.syncPassPickers();
                document.dispatchEvent(new CustomEvent('ctms:pass'));
            }
            outside = false;
        });
    }

    CTMS.ready(initSetup);
    CTMS.ready(initOffers);
    CTMS.ready(initTabs);
})();
