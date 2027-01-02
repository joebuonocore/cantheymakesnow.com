/**
 * Can They Make Snow? front-end.
 *
 * No build step, no dependencies beyond October's AJAX framework (`oc`).
 * Modules share state through window.CTMS and talk via DOM events:
 *   ctms:result  (detail: onLookup response data) after a lookup renders
 */
(function () {
    'use strict';

    var CTMS = window.CTMS = window.CTMS || {};

    // The visitor's analytics choice (see the layout); absent on the emailed links, which have none.
    var privacy = window.ctmsPrivacy || null;

    // Google Analytics event (see the layout). Never pass a typed address or coordinates.
    // Nothing is sent or kept for later while Analytics is off.
    function track(name, params) {
        if (privacy && privacy.on && typeof window.gtag === 'function') {
            window.gtag('event', name, params || {});
        }
    }

    var store = {
        get: function (key, fallback) {
            try {
                var value = localStorage.getItem(key);
                value = value === null ? fallback : JSON.parse(value);
                // Damaged: a list that isn't one.
                if (Array.isArray(fallback)) {
                    return Array.isArray(value) ? value.filter(function (v) { return v !== null; }) : fallback;
                }
                return value;
            } catch (e) {
                return fallback;
            }
        },
        set: function (key, value) {
            try {
                localStorage.setItem(key, JSON.stringify(value));
                return true;
            } catch (e) {
                return false;
            }
        }
    };
    CTMS.store = store;

    // Back can bring a page out of the browser's memory with the settings it had: load it again
    // when the visitor has since saved a resort or changed their passes, place, units or country.
    (function () {
        var keys = ['ctms.favorites', 'ctms.passes', 'ctms.near', 'ctms.radius', 'ctms.radiusUnit', 'ctms.hours', 'ctms.units', 'ctms.country', 'ctms.countryChosen', 'ctms.passPrompt', 'ctms.notMine'];
        var left = null;
        function settings() {
            try {
                // (And the hills they keep checking, which join "Your resorts": not every look, which would reload every Back.)
                return keys.map(function (key) { return localStorage.getItem(key); }).concat(oftenResorts().map(function (r) { return r.search; })).join('\n');
            } catch (e) {
                return '';
            }
        }
        window.addEventListener('pagehide', function () { left = settings(); });
        window.addEventListener('pageshow', function (event) {
            if (!event.persisted) {
                return;
            }
            if (left !== null && settings() !== left) {
                window.location.reload();
                return;
            }
            // Another place's answer, swapped in just before leaving for that resort's own page.
            var answer = document.querySelector('#result .hero-answer[data-share-url]');
            if (answer && /^\/resorts\//.test(new URL(answer.getAttribute('data-share-url'), window.location.href).pathname)
                && new URL(answer.getAttribute('data-share-url'), window.location.href).pathname !== window.location.pathname) {
                window.location.reload();
                return;
            }
            // The pickers that go to a new address: back to what this page shows.
            document.querySelectorAll('#comparePicker, #tripForm, [data-planner-form], [data-finder-form]').forEach(function (form) {
                form.reset();
                // Hidden fields keep what scripts gave them: the point the page came with, else the saved place.
                if (form.elements.lat && form.elements.near) {
                    form.elements.lat.value = form.getAttribute('data-lat') || '';
                    form.elements.lon.value = form.getAttribute('data-lon') || '';
                    prefillNear(form, 'near');
                }
            });
        });
    })();

    // A day marked "?": a holiday when the resort is usually shut, or no word that it has opened this season.
    var CHECK_OPEN = "May not be open that day: check first";

    // ---- Units ------------------------------------------------------------

    // A value in both unit systems into parent, as the server writes it (Plugin.php): the
    // header's °F/°C toggle shows one, and text readers get "28°F (−2°C)".
    function appendUnits(parent, f, c) {
        [['u-f', f], ['u-x', ' ('], ['u-c', c], ['u-x', ')']].forEach(function (part) {
            var span = document.createElement('span');
            span.className = part[0];
            span.textContent = part[1];
            parent.appendChild(span);
        });
        return parent;
    }

    // "Should I go?" as a bar (.rating-bar): taller and in its colour for a better day; paler for
    // the early look. The word goes to screen readers.
    function ratingBar(rating, early) {
        var bar = document.createElement('span');
        bar.className = 'rating-bar' + (early ? ' is-early' : '');
        bar.setAttribute('data-rating', rating);
        bar.setAttribute('aria-hidden', 'true');
        return bar;
    }
    // The key to the bars: a miniature of each kind of day cell, then its name.
    function ratingKey(early) {
        var key = document.createElement('ul');
        key.className = 'rating-key';
        key.setAttribute('aria-label', 'Key to the day bars');
        [['powder', 'Powder'], ['good', 'Good'], ['fair', 'Fair'], ['poor', 'Poor']].concat(early ? [['early', 'Early look']] : []).concat([['blacked', 'Not covered or closed']]).forEach(function (k) {
            var li = document.createElement('li');
            var cell = document.createElement('span');
            cell.className = 'rating-key__cell' + (k[0] === 'blacked' ? ' is-hatched' : '');
            cell.setAttribute('aria-hidden', 'true');
            if (k[0] !== 'blacked') {
                cell.appendChild(ratingBar(k[0] === 'early' ? 'good' : k[0], k[0] === 'early'));
            }
            li.appendChild(cell);
            li.appendChild(document.createTextNode(k[1]));
            key.appendChild(li);
        });
        return key;
    }
    CTMS.ratingBar = ratingBar;

    function units() {
        return document.documentElement.getAttribute('data-units') === 'c' ? 'c' : 'f';
    }

    function formatTemp(celsius, decimals) {
        var value = units() === 'f' ? celsius * 9 / 5 + 32 : celsius;
        var text = value.toFixed(decimals || 0);
        if (parseFloat(text) === 0) {
            text = text.replace('-', '');
        }
        return text.replace('-', '−') + (units() === 'f' ? '°F' : '°C');
    }
    CTMS.formatTemp = formatTemp;

    // Mirrors Units::snow(): tenths below 1″ (or 2 cm), whole numbers above.
    function formatSnow(inches) {
        if (units() === 'c') {
            var cm = inches * 2.54;
            return cm.toFixed(cm > 0 && cm < 2 ? 1 : 0) + ' cm';
        }
        return inches.toFixed(inches > 0 && inches < 1 ? 1 : 0) + '″';
    }

    function setUnits(next) {
        if (next === 'c') {
            document.documentElement.setAttribute('data-units', 'c');
        } else {
            document.documentElement.removeAttribute('data-units');
        }
        // Stored raw (not JSON) so the inline <head> script can read it cheaply.
        try { localStorage.setItem('ctms.units', next); } catch (e) {}
        syncUnitButtons();
        document.dispatchEvent(new CustomEvent('ctms:units'));
    }

    // ---- Country switch ----------------------------------------------------
    // CSS shows the chosen country from <html data-country> (rows: data-cc; versions per
    // choice: data-scope). No choice is North America. Pages arrive with the US and Canada;
    // another choice's lists come from the same page with ?cc=fr and go into [data-swap].
    // Resort, state and region pages are never filtered.

    var PROVINCES = ['AB', 'BC', 'MB', 'NB', 'NL', 'NS', 'ON', 'QC', 'SK', 'YT'];
    // Japanese prefectures: our two-letter codes and the names shown instead (Resort::PREFECTURE_NAMES).
    var PREFECTURES = { HK: 'Hokkaido', AO: 'Aomori', IW: 'Iwate', AT: 'Akita', YG: 'Yamagata', MG: 'Miyagi', FS: 'Fukushima', NI: 'Niigata', NA: 'Nagano', GM: 'Gunma', TG: 'Tochigi', GF: 'Gifu', TY: 'Toyama',
        HY: 'Hyogo', HS: 'Hiroshima', FU: 'Fukui', IS: 'Ishikawa', OY: 'Okayama', YN: 'Yamanashi', SH: 'Shiga', EH: 'Ehime', TT: 'Tottori', OI: 'Oita', AI: 'Aichi', SM: 'Shimane' };
    // Australian states (shown as NSW, VIC, TAS) and New Zealand regions (Resort::AU_STATE_LABELS, NZ_REGION_NAMES).
    var AU_STATES = { NW: 'NSW', VC: 'VIC', TS: 'TAS' };
    var NZ_REGIONS = { CB: 'Canterbury', OT: 'Otago', MW: 'Manawatū-Whanganui', ML: 'Marlborough', WK: 'Waikato', TK: 'Taranaki', TM: 'Tasman' };
    // Austrian states, Swiss cantons, French departments and Italian regions (Europe::ALL; a test compares them).
    var EUROPE = {
        'AT-7': 'Tyrol', 'AT-5': 'Salzburg', 'AT-6': 'Styria', 'AT-8': 'Vorarlberg', 'AT-2': 'Carinthia', 'AT-4': 'Upper Austria', 'AT-3': 'Lower Austria', 'CH-VS': 'Valais',
        'CH-BE': 'Bern', 'CH-GR': 'Graubünden', 'CH-VD': 'Vaud', 'CH-FR': 'Fribourg', 'CH-NE': 'Neuchâtel', 'CH-JU': 'Canton of Jura', 'CH-SO': 'Solothurn', 'CH-BL': 'Basel-Landschaft', 'CH-LU': 'Lucerne', 'CH-OW': 'Obwalden',
        'CH-NW': 'Nidwalden', 'CH-UR': 'Uri', 'CH-SZ': 'Schwyz', 'CH-ZG': 'Zug', 'CH-GL': 'Glarus', 'CH-SG': 'St. Gallen', 'CH-AR': 'Appenzell Ausserrhoden',
        'CH-AI': 'Appenzell Innerrhoden', 'CH-ZH': 'Zurich', 'CH-TI': 'Ticino', 'FR-73': 'Savoie', 'FR-74': 'Haute-Savoie', 'FR-05': 'Hautes-Alpes', 'FR-38': 'Isère',
        'FR-04': 'Alpes-de-Haute-Provence', 'FR-06': 'Alpes-Maritimes', 'FR-26': 'Drôme', 'FR-84': 'Vaucluse', 'FR-65': 'Hautes-Pyrénées', 'FR-09': 'Ariège', 'FR-66': 'Pyrénées-Orientales',
        'FR-31': 'Haute-Garonne', 'FR-64': 'Pyrénées-Atlantiques', 'FR-11': 'Aude', 'FR-25': 'Doubs', 'FR-39': 'Jura', 'FR-01': 'Ain', 'FR-88': 'Vosges', 'FR-68': 'Haut-Rhin',
        'FR-67': 'Bas-Rhin', 'FR-90': 'Territoire de Belfort', 'FR-70': 'Haute-Saône', 'FR-63': 'Puy-de-Dôme', 'FR-15': 'Cantal', 'FR-48': 'Lozère', 'FR-12': 'Aveyron',
        'FR-43': 'Haute-Loire', 'FR-42': 'Loire', 'FR-07': 'Ardèche', 'FR-30': 'Gard', 'FR-2B': 'Haute-Corse', 'IT-BZ': 'South Tyrol',
        'IT-TN': 'Trentino', 'IT-34': 'Veneto', 'IT-36': 'Friuli Venezia Giulia', 'IT-23': 'Aosta Valley', 'IT-21': 'Piedmont', 'IT-25': 'Lombardy', 'IT-42': 'Liguria',
        'IT-45': 'Emilia-Romagna', 'IT-52': 'Tuscany', 'IT-57': 'Marche', 'IT-62': 'Lazio', 'IT-65': 'Abruzzo', 'IT-67': 'Molise', 'IT-78': 'Calabria', 'IT-82': 'Sicily'
    };
    var EU = ['at', 'ch', 'fr', 'it'];
    var CHOICES = ['us', 'ca', 'eu', 'at', 'ch', 'fr', 'it', 'jp', 'anz'];

    function country() {
        var c = document.documentElement.getAttribute('data-country');
        return CHOICES.indexOf(c) !== -1 ? c : '';
    }
    CTMS.country = country;

    function countryOf(state) {
        var code = String(state || '').toUpperCase();
        if (/^(AT|CH|FR|IT)-/.test(code)) {
            return code.slice(0, 2).toLowerCase();
        }
        return PROVINCES.indexOf(code) !== -1 ? 'ca' : (PREFECTURES[code] ? 'jp' : (AU_STATES[code] ? 'au' : (NZ_REGIONS[code] ? 'nz' : 'us')));
    }
    // Whether a row of this country ("us", "fr") shows with the switch as it
    // is (no choice: North America), as the CSS rules on data-cc decide.
    function ccShown(cc) {
        var c = country();
        if (c === 'anz') {
            return cc === 'au' || cc === 'nz';
        }
        if (c === 'eu') {
            return EU.indexOf(cc) !== -1;
        }
        return c ? cc === c : cc === 'us' || cc === 'ca';
    }
    CTMS.ccShown = ccShown;
    // What's shown beside a resort's name: the code, a prefecture's or region's name, or NSW.
    function stateLabel(state) {
        var code = String(state || '').toUpperCase();
        return PREFECTURES[code] || AU_STATES[code] || NZ_REGIONS[code] || EUROPE[code] || String(state || '');
    }
    CTMS.stateLabel = stateLabel;

    function setCountry(next) {
        // (Changing the country hides the lists on the page: each keeps its height until the new ones are in.)
        document.querySelectorAll('[data-swap]').forEach(function (p) { p.style.minHeight = p.offsetHeight ? p.offsetHeight + 'px' : ''; });
        if (CHOICES.indexOf(next) !== -1) {
            document.documentElement.setAttribute('data-country', next);
        } else {
            document.documentElement.removeAttribute('data-country');
            next = '';
        }
        try {
            if (next) { localStorage.setItem('ctms.country', next); } else { localStorage.removeItem('ctms.country'); }
            // Once someone picks, the first-visit default (by time zone) no longer applies.
            localStorage.setItem('ctms.countryChosen', '1');
        } catch (e) {}
        syncCountryButtons();
        loadCountry();
        document.dispatchEvent(new CustomEvent('ctms:country'));
    }
    CTMS.setCountry = setCountry;

    // On those pages the chosen country's groups and jump links come first (Canada's before the US's, France's before Austria's).
    function ownCountryFirst() {
        document.querySelectorAll('.resort-list, .resort-list__jumps').forEach(function (box) {
            var groups = Array.prototype.filter.call(box.children, function (el) { return el.hasAttribute('data-group'); });
            if (groups.length < 2) {
                return;
            }
            // (Their own order, kept to go back to.)
            groups.forEach(function (el, i) { if (!el.hasAttribute('data-at')) { el.setAttribute('data-at', i); } });
            var c = country();
            var after = document.createComment('');
            box.insertBefore(after, groups[groups.length - 1].nextSibling);
            groups.sort(function (a, b) {
                return (b.getAttribute('data-group') === c) - (a.getAttribute('data-group') === c) || a.getAttribute('data-at') - b.getAttribute('data-at');
            }).forEach(function (el) { box.insertBefore(el, after); });
            after.remove();
        });
    }
    ownCountryFirst();
    document.addEventListener('ctms:country', ownCountryFirst);

    // A "which resorts" page has an address per part of the world: picking a country opens its own.
    document.addEventListener('ctms:country', function () {
        var c = country();
        var place = c === 'jp' ? 'JP' : (c === 'anz' ? 'ANZ' : (c === 'eu' || EU.indexOf(c) !== -1 ? 'EU' : 'NA'));
        var go = document.querySelector('[data-places] a[data-place="' + place + '"]');
        if (go) {
            window.location.assign(go.href);
        }
    });

    // The lists of a choice the page didn't arrive with: fetched once from the page's own
    // address (?cc=fr), kept, and put into the matching [data-swap] places.
    // (A page opened at such an address arrives with that choice's lists: data-arrived.)
    var swapped = { shown: document.documentElement.getAttribute('data-arrived') || 'home', kept: {} };
    function swapFailed(places) {
        var old = document.querySelector('[data-swap-note]');
        if (old) {
            old.remove();
        }
        document.documentElement.toggleAttribute('data-swap-failed', !!places);
        if (!places) {
            return;
        }
        var p = document.createElement('p');
        p.className = 'swap-note';
        p.setAttribute('data-swap-note', '');
        p.setAttribute('role', 'status');
        p.textContent = "We couldn't load those resorts just now. ";
        var again = document.createElement('button');
        again.type = 'button';
        again.textContent = 'Try again';
        again.addEventListener('click', loadCountry);
        p.appendChild(again);
        var menu = Array.prototype.filter.call(document.querySelectorAll('.country-filter'), function (e) { return e.offsetHeight; })[0];
        var first = places.filter(function (e) { return e.parentNode.offsetHeight; })[0] || places[0];
        if (menu) {
            menu.parentNode.insertBefore(p, menu.nextSibling);
        } else {
            first.parentNode.insertBefore(p, first);
        }
    }
    function loadCountry() {
        var places = Array.prototype.slice.call(document.querySelectorAll('[data-swap]'));
        var c = country();
        var want = !c || c === 'us' || c === 'ca' ? 'home' : c;
        swapped.want = want;
        swapFailed(null);
        // Said to the styles too: whether the lists on the page are the chosen country's (custom.css, space held).
        function settled(yes) {
            document.documentElement.toggleAttribute('data-lists-in', yes);
            if (yes) {
                places.forEach(function (p) { p.style.minHeight = ''; p.removeAttribute('aria-busy'); });
            }
        }
        if (!places.length || swapped.shown === want) {
            settled(true);
            return;
        }
        settled(false);
        if (!swapped.kept[swapped.shown]) {
            swapped.kept[swapped.shown] = {};
            places.forEach(function (p) { swapped.kept[swapped.shown][p.getAttribute('data-swap')] = p.innerHTML; });
        }
        // States picked by hand (/early-season?states=VT,NY) come along, whatever the choice covers.
        var states = document.querySelector('.watch-filter') ? new URLSearchParams(window.location.search).get('states') : null;
        function put(parts) {
            if (swapped.want !== want) {
                return; // another choice was made meanwhile
            }
            if (!states) {
                swapped.kept[want] = parts;
            }
            swapped.shown = want;
            swapFailed(null);
            places.forEach(function (p) {
                p.innerHTML = parts[p.getAttribute('data-swap')] || '';
            });
            settled(true);
            document.dispatchEvent(new CustomEvent('ctms:swapped'));
        }
        if (swapped.kept[want] && !states) {
            put(swapped.kept[want]);
            return;
        }
        places.forEach(function (p) { p.setAttribute('aria-busy', 'true'); });
        var address = new URL(window.location.pathname, window.location.href);
        if (want !== 'home') {
            address.searchParams.set('cc', want);
        }
        if (states) {
            address.searchParams.set('states', states);
        }
        fetch(address.href, { credentials: 'same-origin' }).then(function (response) {
            if (!response.ok) {
                throw new Error('status ' + response.status);
            }
            return response.text();
        }).then(function (html) {
            var page = new DOMParser().parseFromString(html, 'text/html');
            var parts = {};
            page.querySelectorAll('[data-swap]').forEach(function (p) { parts[p.getAttribute('data-swap')] = p.innerHTML; });
            put(parts);
        }).catch(function () {
            if (swapped.want === want) {
                settled(true);
                swapFailed(places);
            }
        });
    }

    // Whether the lists on the page aren't the chosen country's: still coming, or they didn't.
    function awaitingSwap() {
        return !!document.querySelector('[data-swap]') && swapped.want !== undefined && swapped.want !== swapped.shown;
    }

    function syncCountryButtons() {
        document.querySelectorAll('[data-country-select]').forEach(function (select) {
            select.value = country();
        });
    }

    function syncUnitButtons() {
        document.querySelectorAll('.units-toggle [data-units]').forEach(function (button) {
            button.setAttribute('aria-pressed', button.getAttribute('data-units') === units() ? 'true' : 'false');
        });
    }

    // ---- Notices ----------------------------------------------------------

    function notice(message) {
        var el = document.getElementById('formNotice');
        if (!el) {
            return;
        }
        el.textContent = message || '';
        el.hidden = !message;
    }
    CTMS.notice = notice;

    // ---- Lookup -----------------------------------------------------------

    var busy = false;
    var pending = null;

    function paramsFromSearch(search) {
        var query = new URLSearchParams(search);
        var params = {};
        ['address', 'lat', 'lon', 'resort'].forEach(function (key) {
            if (query.get(key)) {
                params[key] = query.get(key);
            }
        });
        return params;
    }

    function setBusy(state) {
        busy = state;
        var result = document.getElementById('result');
        var submit = document.getElementById('lookupSubmit');
        if (result) {
            result.classList.toggle('is-loading', state);
            result.setAttribute('aria-busy', state ? 'true' : 'false');
        }
        if (submit) {
            submit.disabled = state;
            submit.innerHTML = state
                ? '<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span><span class="visually-hidden">Checking</span>'
                : 'Check';
        }
    }

    /**
     * Run a lookup without reloading. params: {address} or {lat, lon}.
     * options.fromHistory skips pushing a new history entry.
     */
    function lookup(params, options) {
        options = options || {};
        // Coordinates typed (or put there for a shared spot) are a point, not an address: one place, saved once.
        var point = /^\s*(-?\d{1,2}(?:\.\d+)?)\s*,\s*(-?\d{1,3}(?:\.\d+)?)\s*$/.exec(params.address || '');
        if (point) {
            params = { lat: String(parseFloat(point[1])), lon: String(parseFloat(point[2])) };
        }
        // A resort always opens its own page (the same layout and map however you got there),
        // never an answer swapped into whatever page you were on.
        if (params.resort && /^[a-z0-9-]{1,80}$/.test(params.resort)) {
            var page = '/resorts/' + params.resort;
            if (window.location.pathname.replace(/\/$/, '') !== page) {
                track('lookup', { lookup_type: 'resort' });
                window.location[options.fromHistory ? 'replace' : 'assign'](page);
                return;
            }
        }
        if (busy && options.fromHistory) {
            pending = params; // Back again before the last answer came: that place next
        }
        // Page not found has the search box and nowhere to put an answer: the home page has.
        if (!document.getElementById('result')) {
            window.location.assign('/?' + new URLSearchParams(params));
            return;
        }
        if (busy || !window.oc) {
            return;
        }
        notice('');
        setBusy(true);

        // October 4 calls successFunc(el, context, data).
        oc.ajax('WeatherData::onLookup', {
            data: params,
            update: { result: '#result' },
            successFunc: function (el, context, data) {
                data = data || {};
                if (data.ok && !options.fromHistory) {
                    track('lookup', { lookup_type: params.resort ? 'resort' : (params.lat ? 'location' : 'place') });
                }
                afterLookup(data, options);
            },
            errorFunc: function () {
                notice("Something went wrong checking that location. Please try again.");
                return false;
            },
            completeFunc: function () {
                setBusy(false);
                if (pending) {
                    var next = pending;
                    pending = null;
                    lookup(next, { fromHistory: true });
                }
            }
        });
    }
    CTMS.lookup = lookup;

    // Google's script logs every address change with the full old and new address, and
    // ignores overrides. Once either names a place, switch it off until the next page load.
    function keepPlaceFromAnalytics(nextUrl) {
        if (/[?&](lat|lon|address|near)=/.test(window.location.href + ' ' + nextUrl)) {
            window['ga-disable-G-2QX58NHYF6'] = true;
            if (privacy) {
                privacy.place = true;
            }
        }
    }

    function afterLookup(data, options) {
        if (pending) {
            return; // Back was pressed meanwhile: this answer isn't for the place it went to
        }
        var answer = document.querySelector('#result .hero-answer');
        var input = document.getElementById('address');

        if (data.ok && answer && input) {
            input.value = answer.getAttribute('data-spot') || answer.getAttribute('data-place') || input.value;
        }
        // A typed name that turned out to be a resort: open the resort's own page.
        if (data.ok && data.shareUrl && !options.fromHistory) {
            var target = new URL(data.shareUrl, window.location.href);
            if (/^\/resorts\/[a-z0-9-]+\/?$/.test(target.pathname) && target.pathname !== window.location.pathname) {
                window.location.assign(target.pathname);
                return;
            }
        }
        if (options.title || data.pageTitle) {
            document.title = options.title || data.pageTitle; // back on the page's own address: its own title
        }
        if (!options.fromHistory && data.ok && data.shareUrl && data.shareUrl !== window.location.href) {
            keepPlaceFromAnalytics(data.shareUrl);
            history.pushState({ ctms: true }, '', data.shareUrl);
            shownPage = pageOf(window.location.href);
        }

        // The map sits away from the answer; bring the answer into view.
        if (options.fromMap) {
            var result = document.getElementById('result');
            if (result) {
                result.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
        }

        initForecast();
        document.dispatchEvent(new CustomEvent('ctms:result', { detail: data }));
    }

    function initLookupForm() {
        var form = document.getElementById('lookupForm');
        var input = document.getElementById('address');
        if (!form || !input) {
            return;
        }

        form.addEventListener('submit', function (event) {
            if (!window.oc) {
                return; // Fall back to the plain GET form.
            }
            event.preventDefault();
            var address = input.value.trim();
            if (address) {
                input.blur();
                lookup({ address: address });
            }
        });

        var locBtn = document.getElementById('useMyLocation');
        if (locBtn) {
            locBtn.addEventListener('click', function () {
                if (!navigator.geolocation) {
                    notice('Your browser does not support location lookup. Try typing a town instead.');
                    return;
                }
                var locIcon = locBtn.innerHTML;
                locBtn.disabled = true;
                locBtn.innerHTML = '<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span>';
                navigator.geolocation.getCurrentPosition(
                    function (position) {
                        locBtn.disabled = false;
                        locBtn.innerHTML = locIcon;
                        // About a mile: all the forecast uses, and all that leaves the browser.
                        lookup({ lat: position.coords.latitude.toFixed(2), lon: position.coords.longitude.toFixed(2) });
                    },
                    function () {
                        locBtn.disabled = false;
                        locBtn.innerHTML = locIcon;
                        notice("We couldn't get your location. Try typing a town instead.");
                    },
                    { maximumAge: 600000, timeout: 15000 }
                );
            });
        }

        history.replaceState({ ctms: true }, '', window.location.href);
        // The page's own title, to go back to after a lookup.
        // (An address can have a query of its own: ?states=NY,VT, or a newsletter's ?utm_source.)
        var looked = /[?&](address|lat|resort)=/;
        var ownTitle = looked.test(window.location.search) ? '' : document.title;
        var ownPage = pageOf(window.location.href);
        var ownResort = !!document.querySelector('#result .hero-answer[data-slug]');
        window.addEventListener('popstate', function () {
            // In-page links (#lifts, #seasonTitle) also fire popstate. Only the hash changed, and
            // the browser has already scrolled there: nothing to look up.
            var page = pageOf(window.location.href);
            if (page === shownPage) {
                return;
            }
            shownPage = page;
            // A page with no lookup in its address that isn't the one we loaded (the forecast list, after
            // a reload on a town): only the server has it.
            if (!looked.test(window.location.search) && (page !== ownPage || !ownTitle)) {
                window.location.reload();
                return;
            }
            if (ownTitle && !looked.test(window.location.search)) {
                document.title = ownTitle;
            }
            var params = paramsFromSearch(searchOf(window.location.href));
            if (params.resort && !ownResort) {
                params = {}; // /resorts/vermont is a state's page, not a resort's
            }
            lookup(params, { fromHistory: true, title: looked.test(window.location.search) ? '' : ownTitle });
        });
    }

    // ---- Forecast chart tooltip ---------------------------------------------

    function initForecast() {
        document.querySelectorAll('.forecast__chart').forEach(initChart);
    }

    // Hover/tap/arrow-key tooltip for a server-rendered chart. Hit rects carry
    // data-c (wet-bulb °C) or data-in (snowfall inches) plus a label.
    function initChart(chart) {
        if (chart.dataset.ready) {
            return;
        }
        chart.dataset.ready = '1';

        var svg = chart.querySelector('svg');
        var hits = Array.prototype.slice.call(chart.querySelectorAll('.forecast__hit'));
        var tooltip = chart.querySelector('.forecast__tooltip');
        var cursor = chart.querySelector('.forecast__cursor');
        var viewWidth = svg.viewBox.baseVal.width;
        var active = -1;

        function show(index) {
            var hit = hits[index];
            if (!hit) {
                return;
            }
            active = index;
            hits.forEach(function (h) { h.classList.toggle('is-active', h === hit); });

            var x = parseFloat(hit.getAttribute('x')) + parseFloat(hit.getAttribute('width')) / 2;
            cursor.setAttribute('x1', x);
            cursor.setAttribute('x2', x);
            cursor.hidden = false;

            tooltip.textContent = '';
            var value = document.createElement('strong');
            var snow = hit.hasAttribute('data-in');
            value.textContent = snow
                ? formatSnow(parseFloat(hit.getAttribute('data-in'))) + ' new snow'
                : formatTemp(parseFloat(hit.getAttribute('data-c')));
            var meta = document.createElement('span');
            meta.textContent = hit.getAttribute('data-label') + (snow ? '' : ' · ' + hit.getAttribute('data-tier-name'));
            tooltip.appendChild(value);
            tooltip.appendChild(meta);
            tooltip.hidden = false;

            var px = x / viewWidth * svg.clientWidth;
            var half = tooltip.offsetWidth / 2;
            tooltip.style.left = Math.max(half, Math.min(svg.clientWidth - half, px)) + 'px';
        }

        function hide() {
            active = -1;
            tooltip.hidden = true;
            cursor.hidden = true;
            hits.forEach(function (h) { h.classList.remove('is-active'); });
        }

        svg.addEventListener('pointermove', function (event) {
            var index = event.target.getAttribute && event.target.getAttribute('data-index');
            if (index !== null && index !== undefined) {
                show(parseInt(index, 10));
            }
        });
        svg.addEventListener('pointerdown', function (event) {
            var index = event.target.getAttribute && event.target.getAttribute('data-index');
            if (index !== null && index !== undefined) {
                show(parseInt(index, 10));
            }
        });
        svg.addEventListener('pointerleave', function (event) {
            if (event.pointerType === 'mouse') {
                hide();
            }
        });
        chart.addEventListener('keydown', function (event) {
            if (event.key === 'ArrowRight' || event.key === 'ArrowLeft') {
                event.preventDefault();
                var step = event.key === 'ArrowRight' ? 1 : -1;
                show(Math.max(0, Math.min(hits.length - 1, (active < 0 ? 0 : active + step))));
            } else if (event.key === 'Escape') {
                hide();
            }
        });
        chart.addEventListener('focus', function () { if (active < 0) { show(0); } });
        chart.addEventListener('blur', hide);
        document.addEventListener('ctms:units', function () { if (active >= 0) { show(active); } });
    }

    // ---- Google Maps loader -------------------------------------------------

    var mapsPromise = null;

    function meta(name) {
        var el = document.querySelector('meta[name="' + name + '"]');
        return el ? el.getAttribute('content') : '';
    }

    // The page (path and query, not the #hash) the result on screen belongs to.
    function pageOf(href) {
        var url = new URL(href, window.location.href);
        return url.pathname + url.search;
    }
    var shownPage = pageOf(window.location.href);

    /**
     * Load the Maps JS API once (async, with importLibrary support).
     * Resolves with google.maps; rejects if there is no key or it fails.
     */
    function loadMaps() {
        if (mapsPromise) {
            return mapsPromise;
        }
        mapsPromise = new Promise(function (resolve, reject) {
            var key = meta('ctms-maps-key');
            if (!key) {
                reject(new Error('No Google Maps browser key configured'));
                return;
            }
            window.__ctmsMapsReady = function () { resolve(window.google.maps); };
            var script = document.createElement('script');
            script.src = 'https://maps.googleapis.com/maps/api/js?' + new URLSearchParams({
                key: key,
                v: 'weekly',
                loading: 'async',
                callback: '__ctmsMapsReady'
            });
            script.async = true;
            script.onerror = function () { reject(new Error('Google Maps failed to load')); };
            document.head.appendChild(script);
        });
        return mapsPromise;
    }
    CTMS.loadMaps = loadMaps;

    /**
     * A map that would load by itself. In Europe it waits for a click (Google then gets the
     * visitor's IP address), remembered in this browser; everywhere else it just starts.
     */
    function whenMapAllowed(el, start) {
        if (!privacy || !privacy.europe || store.get('ctms.map', null) === 'yes') {
            start();
            return;
        }
        var ask = document.createElement('div');
        ask.className = 'map-ask';
        var text = document.createElement('p');
        text.textContent = 'The map comes from Google, which gets your IP address when it loads.';
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-primary';
        button.textContent = 'Show the map';
        // The whole map card, over the map's own buttons too, which can't be reached until it's answered.
        var box = el.closest('.screen__map') || el;
        var behind = Array.prototype.slice.call(box.children);
        behind.forEach(function (child) { child.inert = true; });
        button.addEventListener('click', function () {
            store.set('ctms.map', 'yes');
            ask.remove();
            behind.forEach(function (child) { child.inert = false; });
            if (!el.hasAttribute('tabindex')) {
                el.setAttribute('tabindex', '-1');
            }
            el.focus({ preventScroll: true });
            start();
        });
        ask.appendChild(text);
        ask.appendChild(button);
        box.appendChild(ask);
    }
    CTMS.meta = meta;

    function readJson(id) {
        var el = document.getElementById(id);
        if (!el) {
            return null;
        }
        try {
            return JSON.parse(el.textContent);
        } catch (e) {
            return null;
        }
    }
    CTMS.readJson = readJson;

    // ---- Search suggestions (resorts first, then Google places) -------------

    function initSearch() {
        var input = document.getElementById('address');
        var box = document.querySelector('.suggest');
        var list = document.getElementById('suggestions');
        if (!input || !box || !list) {
            return;
        }

        var attribution = box.querySelector('.suggest__attribution');
        // The resort list comes from /data/resorts.json the first time the box is used.
        var resorts = [];
        // How names are matched: "turoa" finds Tūroa, "mount baker" Mt. Baker, "st sauveur" Saint-Sauveur
        // (the server's matchResortName does the same).
        function plain(text) {
            return text.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f'\u2019]/g, '').replace(/\u00df/g, 'ss').replace(/sss/g, 'ss').replace(/-/g, ' ');
        }
        function fold(text) {
            return plain(text).replace(/\bmount\b|\bmt\b\.?/g, 'mt').replace(/\bsaint\b|\bsankt\b|\bst\b\.?/g, 'st').replace(/\bsainte\b|\bste\b\.?/g, 'ste');
        }
        var resortsLoading = null;
        function loadResorts() {
            if (!resortsLoading) {
                resortsLoading = fetch('/data/resorts.json')
                    .then(function (response) { return response.ok ? response.json() : []; })
                    .then(function (list) {
                        resorts = list.map(function (r) {
                            // ('also': its other names, "Flims" for LAAX, "Kitzbuehel" for Kitzbühel.)
                            var all = [r.name].concat(r.also || [], r.state, stateLabel(r.state)).join(' ');
                            return { type: 'resort', slug: r.slug, label: r.name, sub: r.state, plain: plain(all), hay: ' ' + fold(all) + ' ' };
                        });
                        if (input.value.trim() && document.activeElement === input) {
                            update();
                        }
                    })
                    .catch(function () { resortsLoading = null; });
            }
            return resortsLoading;
        }
        var items = [];
        var active = -1;
        var seq = 0;
        var timer = null;
        var places = null;
        var placesFailed = false;
        var sessionToken = null;
        var pressing = false; // A finger or mouse is down on the suggestion list.

        function ensurePlaces() {
            if (places || placesFailed) {
                return Promise.resolve(places);
            }
            return loadMaps()
                .then(function (maps) { return maps.importLibrary('places'); })
                .then(function (lib) { places = lib; return lib; })
                .catch(function (e) {
                    placesFailed = true;
                    console.info('Place suggestions unavailable:', e.message);
                    return null;
                });
        }

        function matchResorts(query) {
            var tokens = plain(query).split(/[\s,]+/).filter(Boolean);
            var q = fold(query).trim();
            if (!tokens.length) {
                return [];
            }
            return resorts
                .filter(function (r) {
                    // As typed anywhere in the name, or as a whole word once Mount is Mt and Saint is St.
                    return tokens.every(function (t) { return r.plain.indexOf(t) !== -1 || r.hay.indexOf(' ' + fold(t) + ' ') !== -1; });
                })
                .sort(function (a, b) {
                    var aStarts = a.hay.indexOf(' ' + q) === 0 ? 0 : 1;
                    var bStarts = b.hay.indexOf(' ' + q) === 0 ? 0 : 1;
                    // The country switch puts its country's resorts first (North America by default); none are hidden.
                    var aHome = ccShown(countryOf(a.sub)) ? 0 : 1;
                    var bHome = ccShown(countryOf(b.sub)) ? 0 : 1;
                    return aHome - bHome || aStarts - bStarts || a.label.localeCompare(b.label);
                })
                .slice(0, 5);
        }

        function render(fromPlaces) {
            list.textContent = '';
            items.forEach(function (item, i) {
                var li = document.createElement('li');
                li.id = 'suggestion-' + i;
                li.className = 'suggest__item';
                li.setAttribute('role', 'option');
                li.setAttribute('aria-selected', i === active ? 'true' : 'false');
                li.dataset.index = i;

                var icon = document.createElement('span');
                icon.className = 'suggest__icon';
                icon.setAttribute('aria-hidden', 'true');
                icon.innerHTML = '<svg class="icon"><use href="#place-' + (item.type === 'resort' ? 'resort' : 'town') + '"></use></svg>';
                var main = document.createElement('span');
                main.className = 'suggest__main';
                main.textContent = item.label;
                var sub = document.createElement('span');
                sub.className = 'suggest__sub';
                sub.textContent = item.type === 'resort' ? 'Ski resort · ' + stateLabel(item.sub) : (item.sub || '');

                li.appendChild(icon);
                li.appendChild(main);
                li.appendChild(sub);
                list.appendChild(li);
            });

            var open = items.length > 0;
            box.hidden = !open;
            input.setAttribute('aria-expanded', open ? 'true' : 'false');
            attribution.hidden = !fromPlaces;
            if (active >= 0) {
                input.setAttribute('aria-activedescendant', 'suggestion-' + active);
            } else {
                input.removeAttribute('aria-activedescendant');
            }
        }

        function close() {
            items = [];
            active = -1;
            render(false);
        }

        function update() {
            var query = input.value.trim();
            var mine = ++seq;
            active = -1;
            if (!query) {
                close();
                return;
            }

            items = matchResorts(query);
            render(false);

            if (query.length < 3) {
                return;
            }
            ensurePlaces().then(function (lib) {
                if (!lib || mine !== seq) {
                    return null;
                }
                sessionToken = sessionToken || new lib.AutocompleteSessionToken();
                return lib.AutocompleteSuggestion.fetchAutocompleteSuggestions({
                    input: query,
                    sessionToken: sessionToken,
                    includedRegionCodes: country() === 'anz' ? ['au', 'nz'] : (country() === 'eu' ? EU : (country() ? [country()] : ['us', 'ca', 'jp', 'au', 'nz'].concat(EU)))
                });
            }).then(function (response) {
                if (!response || mine !== seq) {
                    return;
                }
                var placeItems = (response.suggestions || [])
                    .map(function (s) { return s.placePrediction; })
                    .filter(Boolean)
                    .slice(0, 4)
                    .map(function (p) {
                        return {
                            type: 'place',
                            label: p.mainText ? p.mainText.toString() : p.text.toString(),
                            sub: p.secondaryText ? p.secondaryText.toString() : '',
                            query: p.text.toString()
                        };
                    });
                items = items.concat(placeItems);
                render(placeItems.length > 0);
            }).catch(function (e) {
                console.info('Place suggestions failed:', e.message);
            });
        }

        function choose(item) {
            close();
            sessionToken = null;
            input.blur(); // Dismiss the on-screen keyboard.
            if (item.type === 'resort') {
                input.value = item.label + ', ' + (item.type === 'resort' ? stateLabel(item.sub) : item.sub);
                lookup({ resort: item.slug });
            } else {
                input.value = item.query || item.label;
                lookup({ address: item.query || item.label });
            }
        }

        input.addEventListener('input', function () {
            loadResorts();
            clearTimeout(timer);
            timer = setTimeout(update, 150);
        });
        input.addEventListener('focus', function () {
            loadResorts();
            // In Europe, Google's place search loads once they type, not before.
            if (!privacy || !privacy.europe) {
                ensurePlaces();
            }
        });
        input.addEventListener('keydown', function (event) {
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                if (!items.length) {
                    return;
                }
                event.preventDefault();
                // Cycle through the items and back to the typed text (-1).
                var next = active + (event.key === 'ArrowDown' ? 1 : -1);
                if (next >= items.length) {
                    next = -1;
                } else if (next < -1) {
                    next = items.length - 1;
                }
                active = next;
                render(!attribution.hidden);
            } else if (event.key === 'Enter' && active >= 0 && items[active]) {
                event.preventDefault();
                choose(items[active]);
            } else if (event.key === 'Escape') {
                close();
            }
        });
        input.addEventListener('blur', function () {
            // Leave the list up while a tap on it is still in progress, so
            // a slow tap still lands on the suggestion.
            setTimeout(function () {
                if (!pressing) {
                    close();
                }
            }, 120);
        });
        // Choose on pointerup rather than click: iPhone WebKit drops the
        // click when the field loses focus mid-tap, so a slow tap would do
        // nothing. A press that moves (a scroll) doesn't choose.
        var press = null;
        function release() {
            setTimeout(function () {
                pressing = false;
                if (document.activeElement !== input) {
                    close();
                }
            }, 300);
        }
        list.addEventListener('pointerdown', function (event) {
            var li = event.target.closest('[data-index]');
            pressing = true;
            press = li ? { index: li.dataset.index, x: event.clientX, y: event.clientY } : null;
        });
        list.addEventListener('pointerup', function (event) {
            var li = event.target.closest('[data-index]');
            var start = press;
            press = null;
            var still = start && Math.abs(event.clientX - start.x) < 10 && Math.abs(event.clientY - start.y) < 10;
            if (still && li && li.dataset.index === start.index && items[start.index]) {
                choose(items[start.index]);
            }
            release();
        });
        list.addEventListener('pointercancel', function () {
            press = null;
            release();
        });
        list.addEventListener('mousedown', function (event) {
            event.preventDefault(); // Keep focus in the input.
        });
        // Fallback for clicks without pointer events (e.g. assistive tech);
        // after a pointerup choice the list is already empty.
        list.addEventListener('click', function (event) {
            var li = event.target.closest('[data-index]');
            if (li && items[li.dataset.index]) {
                choose(items[li.dataset.index]);
            }
        });
    }

    // ---- Saved places, favourite and share -------------------------------------

    var MAX_RECENTS = 5;
    var MAX_FAVORITES = 12;
    // A recent place also keeps how many different days it was opened on (days) and the last of them (last), so a hill
    // somebody keeps checking joins "Your resorts" without a Save.
    var OFTEN_DAYS = 2;
    var OFTEN_WITHIN = 30; // days: after a month away it starts over

    // Resorts they said not to suggest: a list of its own, so neither newer places nor "Clear recent" bring one back. Saving it does.
    var MAX_NOT_MINE = 50;

    function favorites() { return store.get('ctms.favorites', []); }
    function notMine() { return store.get('ctms.notMine', []); }
    function recents() { return store.get('ctms.recents', []); }
    function isFavorite(search) {
        return favorites().some(function (f) { return f.search === search; });
    }
    function resortOf(search) {
        var match = /[?&]resort=([a-z0-9-]+)/.exec(search || '');
        return match ? match[1] : null;
    }
    // Today here, as 2027-01-09.
    function localDay() {
        var d = new Date();
        var pad = function (n) { return (n < 10 ? '0' : '') + n; };
        return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
    }
    // How many days it was opened on, the last no more than a month ago.
    function daysOpened(r) {
        var ago = Math.round((new Date(localDay() + 'T12:00:00') - new Date(r.last + 'T12:00:00')) / 864e5);
        return ago <= OFTEN_WITHIN && r.days > 0 ? r.days : 0;
    }
    function isOften(r) {
        return daysOpened(r) >= OFTEN_DAYS && !isFavorite(r.search) && notMine().indexOf(resortOf(r.search)) === -1;
    }
    // The resorts they keep checking and haven't saved.
    function oftenResorts() {
        return recents().filter(function (r) { return resortOf(r.search) && isOften(r); });
    }
    function placesChanged() {
        document.dispatchEvent(new CustomEvent('ctms:places'));
    }
    // Saves a place, at the top of the list. Returns what went wrong, in words, or ''.
    function savePlace(place, from) {
        var list = favorites().filter(function (f) { return f.search !== place.search; });
        if (list.length >= MAX_FAVORITES) {
            return "You've saved " + MAX_FAVORITES + ' places, the most we keep. Remove one first.';
        }
        list.unshift({ label: place.label, search: place.search });
        if (!store.set('ctms.favorites', list)) {
            return "Your browser isn't letting this site save places.";
        }
        track('favorite_saved', Object.assign({ place_type: resortOf(place.search) ? 'resort' : 'place' }, from ? { from: from } : {}));
        suggest(place.search, true);
        placesChanged();
        return '';
    }
    function removePlace(search) {
        store.set('ctms.favorites', favorites().filter(function (f) { return f.search !== search; }));
        suggest(search, false); // (or it would come straight back as one they check often)
        placesChanged();
    }
    // Whether a resort may be suggested.
    function suggest(search, yes) {
        var slug = resortOf(search);
        if (slug) {
            var others = notMine().filter(function (s) { return s !== slug; });
            store.set('ctms.notMine', (yes ? others : [slug].concat(others)).slice(0, MAX_NOT_MINE));
        }
    }

    /** Saved places are {label, search}, where search is the share URL's query string. */
    // The lookup a URL stands for, as a query string: resort pages
    // (/resorts/slug) map to ?resort=slug so saved places and history
    // work the same for both URL styles.
    function searchOf(shareUrl) {
        try {
            var url = new URL(shareUrl, window.location.href);
            var resort = url.pathname.match(/^\/resorts\/([a-z0-9-]+)\/?$/);
            return resort ? '?resort=' + resort[1] : url.search;
        } catch (e) {
            return '';
        }
    }

    function currentAnswer() {
        var answer = document.querySelector('#result .hero-answer');
        if (!answer) {
            return null;
        }
        // A resort is saved by slug on every page, so it's never listed twice.
        var search = answer.dataset.slug ? '?resort=' + answer.dataset.slug : searchOf(answer.dataset.shareUrl);
        return { label: answer.dataset.place, search: search, url: answer.dataset.shareUrl };
    }

    function initSaved() {
        var container = document.getElementById('savedPlaces');
        var resultEl = document.getElementById('result');
        if (!container || !resultEl) {
            return;
        }

        function chip(place, starred) {
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'saved__chip';
            if (starred) {
                button.innerHTML = '<svg class="icon icon--star" aria-hidden="true"><use href="#icon-star"></use></svg>';
            }
            button.appendChild(document.createTextNode(place.label));
            button.addEventListener('click', function () {
                document.getElementById('address').value = place.label;
                lookup(paramsFromSearch(place.search));
            });
            return button;
        }

        function renderChips() {
            var favs = favorites();
            var recent = recents().filter(function (r) { return !isFavorite(r.search); });
            container.textContent = '';
            favs.forEach(function (f) { container.appendChild(chip(f, true)); });
            recent.forEach(function (r) { container.appendChild(chip(r, false)); });
            if (favs.some(function (f) { return resortOf(f.search); })) {
                var mine = document.createElement('a');
                mine.className = 'saved__clear';
                mine.href = '/my-resorts';
                mine.textContent = 'My resorts →';
                container.appendChild(mine);
            }
            if (recent.length) {
                var clear = document.createElement('button');
                clear.type = 'button';
                clear.className = 'saved__clear';
                clear.textContent = 'Clear recent';
                clear.addEventListener('click', function () {
                    store.set('ctms.recents', []);
                    placesChanged();
                });
                container.appendChild(clear);
            }
            container.hidden = !(favs.length || recent.length);
        }

        function syncFavoriteButton() {
            var button = resultEl.querySelector('[data-action="favorite"]');
            var place = currentAnswer();
            if (!button || !place) {
                return;
            }
            var saved = isFavorite(place.search);
            button.setAttribute('aria-pressed', saved ? 'true' : 'false');
            button.querySelector('span').textContent = saved ? 'Saved' : 'Save';
        }

        function rememberRecent() {
            var place = currentAnswer();
            if (!place || !place.search) {
                return;
            }
            var list = recents();
            var known = list.filter(function (r) { return r.search === place.search; })[0] || {};
            var today = localDay();
            // (Entries from before days were counted start at one.)
            var entry = { label: place.label, search: place.search, days: known.last === today ? known.days || 1 : daysOpened(known) + 1, last: today };
            list = [entry].concat(list.filter(function (r) { return r.search !== place.search; }));
            // Too many: the oldest goes, but not one they keep checking while there's another to drop.
            while (list.length > MAX_RECENTS) {
                var drop = list.length - 1;
                while (drop > 0 && isOften(list[drop])) {
                    drop--;
                }
                list.splice(drop || list.length - 1, 1);
            }
            store.set('ctms.recents', list);
        }

        resultEl.addEventListener('click', function (event) {
            var button = event.target.closest('[data-action]');
            var place = currentAnswer();
            if (!button || !place) {
                return;
            }

            if (button.dataset.action === 'favorite') {
                if (isFavorite(place.search)) {
                    removePlace(place.search);
                } else {
                    notice(savePlace(place));
                }
            } else if (button.dataset.action === 'share') {
                share(place, button);
            }
        });

        document.addEventListener('ctms:result', function (event) {
            if (event.detail && event.detail.ok) {
                rememberRecent();
            }
            syncFavoriteButton();
            renderChips();
        });
        document.addEventListener('ctms:places', function () {
            syncFavoriteButton();
            renderChips();
        });

        if (currentAnswer()) {
            rememberRecent();
        }
        syncFavoriteButton();
        renderChips();
    }

    function share(place, button) {
        var title = document.title;
        if (navigator.share) {
            navigator.share({ title: title, url: place.url }).catch(function () {});
            return;
        }
        var done = function () {
            var original = button.textContent;
            button.textContent = 'Link copied';
            setTimeout(function () { button.textContent = original; }, 2000);
        };
        var fallback = function () { notice('Copy this link to share: ' + place.url); };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(place.url).then(done, fallback);
        } else {
            fallback();
        }
    }

    // ---- Map ------------------------------------------------------------------

    var TIER_NAMES = {
        ideal: 'Ideal snowmaking', great: 'Great snowmaking', marginal: 'Marginal snowmaking',
        too_warm: 'Too warm', no_chance: 'Too warm'
    };
    var STALE_MS = 3 * 3600 * 1000;
    // Resort names show from about state-level zoom (state pages open there).
    var LABEL_ZOOM = 6.5;
    var TIER_RANK = { ideal: 4, great: 3, marginal: 2, too_warm: 1, no_chance: 0 };

    // Snow mode shades resorts by new snow in the next 48 hours, in steps
    // that match the powder alert thresholds (3, 6 and 12 inches).
    function snowLevel(inches) {
        if (!(inches >= 0.1)) {
            return 0;
        }
        return inches < 3 ? 1 : inches < 6 ? 2 : inches < 12 ? 3 : 4;
    }

    function initMap() {
        var el = document.getElementById('map');
        if (!el) {
            return;
        }

        // The key covers too much of a small map to start open.
        var key = document.querySelector('.map-key');
        var wide = window.matchMedia('(min-width: 992px)');
        function syncKey() { key.open = wide.matches; }
        syncKey();
        wide.addEventListener('change', syncKey);

        // The points come from /data/map-points.json when the map starts.
        var points = [];
        // Compare: the chosen resorts are labelled on the map and framed by it.
        var picked = (el.getAttribute('data-fit-slugs') || '').split(',').filter(Boolean);
        // Trip planner: every resort in range is highlighted; the top ones are labelled.
        var inRange = (el.getAttribute('data-in-range') || '').split(',').filter(Boolean);
        var numbered = el.hasAttribute('data-numbered');
        var started = false;
        var map = null;
        var libs = null;
        var markers = [];
        var current = null;
        var pendingPin = null;
        var currentPos = null;
        // The snow forecast page always opens in snow mode; elsewhere the
        // visitor's last choice is kept.
        var mode = el.getAttribute('data-mode') === 'snow' || store.get('ctms.mapMode', 'tiers') === 'snow' ? 'snow' : 'tiers';
        // Resort pages with runs and lifts (OpenSkiMap) open on them ("Runs & lifts").
        if (terrainSlug()) {
            mode = 'terrain';
        }

        /** The result's resort slug when it has a terrain map, else null. */
        function terrainSlug() {
            var answer = document.querySelector('#result .hero-answer');
            return answer && answer.hasAttribute('data-terrain') ? answer.getAttribute('data-slug') : null;
        }

        function round3(n) {
            return Math.round(n * 1000) / 1000;
        }

        function isStale(point) {
            return !point.checkedAt || Date.now() - Date.parse(point.checkedAt) > STALE_MS;
        }

        /** A resort's name on a tag, with a dot coloured by its snowmaking now. */
        function resortTag(name, tier) {
            var tag = document.createElement('div');
            tag.className = 'map-pick';
            var dot = document.createElement('i');
            dot.className = 'map-pin';
            if (tier) {
                dot.setAttribute('data-tier', tier);
            }
            tag.appendChild(dot);
            tag.appendChild(document.createTextNode(name));
            return tag;
        }

        function rankTag(n, point) {
            var tag = document.createElement('div');
            tag.className = 'map-pick map-pick--rank';
            tag.textContent = n;
            tag.title = n + '. ' + point.label;
            return tag;
        }

        function pinElement(point, isCurrent) {
            // Compare: each chosen resort is a labelled tag; the trip planner numbers them by rank.
            var rank = picked.indexOf(point.slug);
            if (rank !== -1) {
                return numbered ? rankTag(rank + 1, point) : resortTag(point.label.split(',')[0], point.tier);
            }
            var pin = document.createElement('div');
            pin.className = 'map-pin';
            if (point.type === 'resort') {
                pin.classList.add('map-pin--resort');
                if (inRange.indexOf(point.slug) !== -1) {
                    pin.classList.add('map-pin--in-range');
                }
            }
            if (isCurrent) {
                pin.classList.add('map-pin--current');
            }
            if (point.tier) {
                pin.setAttribute('data-tier', point.tier);
            } else {
                pin.classList.add('map-pin--unknown');
            }
            if (!isCurrent && isStale(point)) {
                pin.classList.add('map-pin--stale');
            }
            return pin;
        }

        /**
         * A resort marker with its name beside it. The label is positioned
         * absolutely, so the pin stays exactly on the resort; labels that
         * would overlap are hidden by layoutLabels(). Resorts Compare
         * already names on their tag get no second label.
         */
        function withLabel(point, content) {
            if (point.type !== 'resort' || (picked.indexOf(point.slug) !== -1 && !numbered)) {
                return content;
            }
            var wrap = document.createElement('div');
            wrap.className = 'map-marker';
            wrap.appendChild(content);
            var label = document.createElement('span');
            label.className = 'map-label';
            label.textContent = point.label.split(',')[0];
            wrap.appendChild(label);
            return wrap;
        }

        /** A resort in snow mode: a chip with the amount (both units; CSS shows one), or a small dot for none. */
        function snowElement(point) {
            var snow = point.snow48;
            var level = snow ? snowLevel(snow.in) : 0;
            var pin = document.createElement('div');
            if (level) {
                pin.className = 'map-chip';
                pin.setAttribute('data-snow', level);
                appendUnits(pin, snow.f, snow.c);
            } else {
                pin.className = 'map-pin map-pin--resort map-pin--dry';
            }
            if (isStale(point)) {
                pin.classList.add('map-pin--stale');
            }
            return pin;
        }

        function title(point) {
            var fresh = !isStale(point);
            if (mode === 'snow' && point.type === 'resort') {
                var snow = point.snow48;
                if (!snow) {
                    return point.label + ' · No snow amount yet'; // not checked yet, or on the backup forecast, which has none
                }
                return point.label + ' · ' + (snowLevel(snow.in) ? snow[units()] + ' new snow' : 'No new snow') + ' in the next 48 h' + (fresh ? '' : ' when last checked');
            }
            return point.label + (point.natural ? ' · No snowmaking' : point.tier ? ' · ' + TIER_NAMES[point.tier] + (fresh ? '' : ' when last checked') : '');
        }

        /**
         * Draw one marker for the current mode. In snow mode cities are
         * hidden, and where chips overlap the bigger total wins; the others
         * reappear as you zoom in (declutter()).
         */
        function render(m) {
            var snow = mode === 'snow';
            if (mode === 'terrain') {
                m.marker.map = null;
                return;
            }
            if (m.point.type !== 'resort') {
                m.marker.map = snow ? null : map;
                return;
            }
            m.marker.content = withLabel(m.point, snow ? snowElement(m.point) : pinElement(m.point, false));
            if (m.point.slug && m.point.slug === highlighted) {
                m.marker.content.classList.add('is-highlighted');
            }
            m.marker.title = title(m.point);
            m.marker.zIndex = picked.indexOf(m.point.slug) !== -1 ? 2000 : (snow && m.point.snow48 ? Math.round(m.point.snow48.in * 10) : null);
            if (!m.marker.map) {
                m.marker.map = map; // back from declutter(); it hides again if still crowded
            }
            applyCountry(m);
        }

        /**
         * Snow mode: where markers would overlap, the one with more new snow
         * stays (the one pointed at, or a Compare pick, always does) and the
         * others leave the map until you zoom in. Worked out from the map's
         * projection rather than Google's collision handling, which could
         * flip between two layouts many times a second on a map that wasn't
         * moving. Runs only when something changes: the map settles, the
         * mode, country or units switch, or a resort is pointed at.
         */
        var sizes = {};
        function declutter() {
            if (!map || !libs) {
                return;
            }
            var projection = map.getProjection();
            if (mode !== 'snow' || !projection) {
                return;
            }
            var scale = Math.pow(2, map.getZoom());
            var u = units();
            var items = [];
            markers.forEach(function (m) {
                var p = m.point;
                if (p.type !== 'resort') {
                    return;
                }
                if (!m.world) {
                    m.world = projection.fromLatLngToPoint(new google.maps.LatLng(p.lat, p.lng));
                }
                var level = p.snow48 ? snowLevel(p.snow48.in) : 0;
                var key = level ? u + p.snow48[u] : 'dry';
                // Sizes are read from any marker on the map, all reads before any change.
                var content = m.marker.content;
                var shape = m.marker.map && (content.classList.contains('map-marker') ? content.firstElementChild : content);
                if (!sizes[key] && shape && shape.offsetWidth) {
                    sizes[key] = { w: shape.offsetWidth, h: shape.offsetHeight };
                }
                var other = otherCountry(p);
                items.push({
                    m: m,
                    key: key,
                    level: level,
                    keep: p.slug === highlighted || picked.indexOf(p.slug) !== -1,
                    rank: (other ? 0 : 1e4) + (level ? p.snow48.in * 100 : 0),
                    x: m.world.x * scale,
                    y: m.world.y * scale
                });
            });
            items.sort(function (a, b) {
                return (b.keep - a.keep) || (b.rank - a.rank) || (a.m.point.slug < b.m.point.slug ? -1 : 1);
            });
            var kept = [];
            items.forEach(function (item) {
                // Not measured yet (none on the map): about what a chip or dot takes.
                var size = sizes[item.key] || (item.level ? { w: 14 + 6.5 * item.key.length, h: 21 } : { w: 10, h: 9 });
                // The marker's bottom centre sits on the resort.
                var r = { left: item.x - size.w / 2 - 1, right: item.x + size.w / 2 + 1, top: item.y - size.h - 1, bottom: item.y + 1 };
                var show = item.keep || !kept.some(function (k) {
                    return r.left < k.right && r.right > k.left && r.top < k.bottom && r.bottom > k.top;
                });
                if (show) {
                    kept.push(r);
                }
                if (!!item.m.marker.map !== show) {
                    item.m.marker.map = show ? map : null;
                }
            });
            el.classList.remove('map-settling');
        }

        function setMode(next, remember) {
            var was = mode;
            mode = next === 'snow' || (next === 'terrain' && terrainSlug()) ? next : 'tiers';
            if (remember && mode !== 'terrain') {
                store.set('ctms.mapMode', mode);
            }
            var terrainButton = document.querySelector('[data-map-mode="terrain"]');
            if (terrainButton) {
                terrainButton.hidden = !terrainSlug();
            }
            // One size for every mode on a resort with a trail map (custom.css).
            el.classList.toggle('has-terrain', !!terrainSlug());
            if (map) {
                if (mode === 'terrain') {
                    showTerrain();
                } else if (was === 'terrain') {
                    hideTerrain();
                }
            }
            document.querySelectorAll('[data-map-mode]').forEach(function (button) {
                button.setAttribute('aria-pressed', button.getAttribute('data-map-mode') === mode ? 'true' : 'false');
            });
            document.querySelectorAll('[data-legend]').forEach(function (legend) {
                legend.hidden = legend.getAttribute('data-legend') !== mode;
            });
            if (map) {
                markers.forEach(render);
                layoutLabels();
            }
        }

        /**
         * Show resort names when zoomed in far enough, hiding any that would
         * overlap a more important one (highlighted, chosen, more new snow in
         * snow mode, better snowmaking otherwise). Pins always stay visible.
         */
        var layoutQueued = false;
        // State pages: that state's resorts get their names first ("NY,VT" when several).
        var fitStates = (el.getAttribute('data-fit-state') || '').split(',').filter(Boolean);
        function layoutLabels() {
            declutter();
            if (!map || layoutQueued) {
                return;
            }
            layoutQueued = true;
            // Markers settle a moment after the map goes idle, so measure a little later.
            setTimeout(function () {
                layoutQueued = false;
                var on = map.getZoom() >= LABEL_ZOOM;
                el.classList.toggle('map-labels-off', !on);
                if (!on) {
                    return;
                }
                var box = el.getBoundingClientRect();
                var items = [];
                markers.forEach(function (m) {
                    var label = m.marker.map && m.marker.content.querySelector && m.marker.content.querySelector('.map-label');
                    if (!label) {
                        return;
                    }
                    label.classList.remove('is-hidden');
                    // The place just checked already has its name on the result tag.
                    if (currentPos && Math.abs(m.point.lat - currentPos.lat) < 0.01 && Math.abs(m.point.lng - currentPos.lng) < 0.01) {
                        label.classList.add('is-hidden');
                        return;
                    }
                    var r = label.getBoundingClientRect();
                    if (!r.width || r.right < box.left || r.left > box.right || r.bottom < box.top || r.top > box.bottom) {
                        return;
                    }
                    var p = m.point;
                    var rank = (p.slug === highlighted ? 1e6 : 0) + (picked.indexOf(p.slug) !== -1 || inRange.indexOf(p.slug) !== -1 || fitStates.indexOf(p.state) !== -1 ? 1e5 : 0)
                        + (mode === 'snow' ? (p.snow48 ? p.snow48.in * 100 : 0) : (TIER_RANK[p.tier] || 0) * 100);
                    items.push({ label: label, r: r, rank: rank, name: p.label });
                });
                items.sort(function (a, b) { return b.rank - a.rank || a.name.localeCompare(b.name); });
                var kept = [];
                items.forEach(function (item) {
                    var r = item.r;
                    var clash = kept.some(function (k) {
                        return r.left < k.right + 2 && r.right > k.left - 2 && r.top < k.bottom + 1 && r.bottom > k.top - 1;
                    });
                    if (clash) {
                        item.label.classList.add('is-hidden');
                    } else {
                        kept.push(r);
                    }
                });
            }, 150);
        }

        /**
         * Choosing a marker opens a small card instead of jumping straight to
         * the resort: its name, its conditions, and buttons to check it here
         * or open its page. Choosing the map elsewhere closes the card first.
         */
        var card = null;
        function closeCard() {
            if (card && card.isOpen) {
                card.close();
                return true;
            }
            return false;
        }
        function openCard(m) {
            var point = m.point;
            var resort = point.type === 'resort';
            var name = point.label.split(',')[0];
            var wrap = document.createElement('div');
            wrap.className = 'map-card';
            var heading = document.createElement('strong');
            heading.className = 'map-card__name';
            heading.textContent = resort ? name : point.label;
            wrap.appendChild(heading);
            var status = document.createElement('p');
            status.className = 'map-card__status';
            var fresh = !isStale(point);
            if (mode === 'snow' && resort) {
                var snow = point.snow48;
                status.textContent = !snow ? 'No snow amount yet' : (snowLevel(snow.in) ? snow[units()] + ' of new snow' : 'No new snow') + ' in the next 48 hours' + (fresh ? '' : ', when last checked');
            } else if (point.natural) {
                status.textContent = 'No snowmaking: natural snow only';
            } else if (point.tier) {
                var dot = document.createElement('i');
                dot.className = 'map-pin';
                dot.setAttribute('data-tier', point.tier);
                status.appendChild(dot);
                status.appendChild(document.createTextNode(TIER_NAMES[point.tier] + (fresh ? ' now' : ' when last checked')));
            } else {
                status.textContent = 'Not checked recently';
            }
            wrap.appendChild(status);
            var actions = document.createElement('div');
            actions.className = 'map-card__actions';
            if (document.getElementById('lookupForm')) {
                var check = document.createElement('button');
                check.type = 'button';
                check.className = 'map-card__check';
                check.textContent = resort ? 'Check ' + name : 'Check here';
                check.addEventListener('click', function () {
                    closeCard();
                    lookup(resort ? { resort: point.slug } : { lat: point.lat, lon: point.lng }, { fromMap: true });
                });
                actions.appendChild(check);
            }
            if (resort) {
                var link = document.createElement('a');
                link.href = '/resorts/' + point.slug;
                link.textContent = document.getElementById('lookupForm') ? 'Resort page →' : 'Open ' + name + ' →';
                actions.appendChild(link);
            }
            wrap.appendChild(actions);
            if (!card) {
                card = new libs.maps.InfoWindow({ headerDisabled: true, maxWidth: 260 });
                card.addListener('closeclick', function () { card.isOpen = false; });
            }
            card.setContent(wrap);
            card.open({ anchor: m.marker, map: map, shouldFocus: false });
            card.isOpen = true;
        }

        /**
         * Pointing at a resort link anywhere on the page (the state list,
         * the boards) highlights its pin and shows its name.
         */
        var highlighted = null;
        function highlight(slug) {
            if (slug === highlighted) {
                return;
            }
            highlighted = slug;
            markers.forEach(function (m) {
                if (m.point.type !== 'resort') {
                    return;
                }
                var on = m.point.slug === slug;
                if (m.marker.content.classList) {
                    m.marker.content.classList.toggle('is-highlighted', on);
                }
                m.marker.zIndex = on ? 5000 : (picked.indexOf(m.point.slug) !== -1 ? 2000 : (mode === 'snow' && m.point.snow48 ? Math.round(m.point.snow48.in * 10) : null));
            });
            layoutLabels();
        }
        function slugOf(link) {
            var match = /^\/resorts\/([a-z0-9-]+)\/?$/.exec(link.pathname || '');
            return match ? match[1] : null;
        }
        ['mouseover', 'focusin'].forEach(function (type) {
            document.addEventListener(type, function (event) {
                var link = event.target.closest && event.target.closest('a[href*="/resorts/"]');
                if (link && map && !el.contains(link)) {
                    var slug = slugOf(link);
                    if (slug && markers.some(function (m) { return m.point.slug === slug; })) {
                        highlight(slug);
                    }
                }
            });
        });
        ['mouseout', 'focusout'].forEach(function (type) {
            document.addEventListener(type, function (event) {
                var link = event.target.closest && event.target.closest('a[href*="/resorts/"]');
                if (link && map && highlighted && !link.contains(event.relatedTarget)) {
                    highlight(null);
                }
            });
        });

        function addPoint(point) {
            var marker = new libs.marker.AdvancedMarkerElement({
                map: map,
                position: { lat: point.lat, lng: point.lng },
                content: withLabel(point, pinElement(point, false)),
                title: title(point),
                zIndex: picked.indexOf(point.slug) !== -1 ? 2000 : null,
                gmpClickable: true
            });
            var m = { marker: marker, point: point };
            marker.addEventListener('gmp-click', function () { openCard(m); });
            markers.push(m);
            if (mode === 'snow') {
                render(m);
            }
            applyCountry(m);
        }

        // The country switch (browsing pages only): the other country's resorts fade
        // and stop taking clicks, so the border stays readable without getting in the way.
        var countryFilter = el.hasAttribute('data-country-filter');
        // Season pass pages: resorts not on the pass fade the same way.
        var onlySlugs = (el.getAttribute('data-only-slugs') || '').split(',').filter(Boolean);
        // And, on a pass page with a date picked, the resorts blacked out that day.
        var fadeSlugs = [];
        function otherCountry(point) {
            if (onlySlugs.length && point.type === 'resort' && onlySlugs.indexOf(point.slug) === -1) {
                return true;
            }
            if (fadeSlugs.length && point.type === 'resort' && fadeSlugs.indexOf(point.slug) !== -1) {
                return true;
            }
            return countryFilter && point.type === 'resort' && point.country && !ccShown(point.country.toLowerCase());
        }
        function applyCountry(m) {
            var faded = otherCountry(m.point);
            if (m.marker.content && m.marker.content.classList) {
                m.marker.content.classList.toggle('is-other-country', !!faded);
            }
            m.marker.gmpClickable = !faded;
        }
        /**
         * A pass page's map frames the pass's resorts in the country chosen (all of them when it
         * has none there: a Japanese pass seen with North America chosen). Null when they're
         * spread across a continent, which the default view shows better.
         */
        function passBounds() {
            var on = points.filter(function (p) { return p.type === 'resort' && onlySlugs.indexOf(p.slug) !== -1; });
            var here = on.filter(function (p) { return p.country && ccShown(p.country.toLowerCase()); });
            var use = here.length ? here : on;
            if (!use.length) {
                return null;
            }
            var lats = use.map(function (p) { return p.lat; });
            var lngs = use.map(function (p) { return p.lng; });
            var pad = 0.25; // so a pass for one resort isn't framed at street level
            var box = { north: Math.max.apply(null, lats) + pad, south: Math.min.apply(null, lats) - pad, east: Math.max.apply(null, lngs) + pad, west: Math.min.apply(null, lngs) - pad };
            return box.east - box.west > 40 ? null : box;
        }
        function defaultBounds() {
            var pass = onlySlugs.length ? passBounds() : null;
            if (pass) {
                return pass;
            }
            if (countryFilter && country() === 'us') {
                return { north: 49.5, south: 31, east: -67, west: -124.5 };
            }
            if (countryFilter && country() === 'ca') {
                return { north: 60, south: 42, east: -52, west: -140 };
            }
            if (countryFilter && country() === 'jp') {
                return { north: 45.6, south: 34.8, east: 145.6, west: 135.6 }; // Hokkaido to central Honshu
            }
            if (countryFilter && country() === 'anz') {
                return { north: -34, south: -46.5, east: 177, west: 143 }; // the Australian Alps and New Zealand
            }
            var europe = {
                eu: { north: 48.6, south: 42.4, east: 16.2, west: -0.6 }, // the Pyrenees to Styria
                at: { north: 48.6, south: 46.4, east: 16.2, west: 9.5 },
                ch: { north: 47.7, south: 45.8, east: 10.5, west: 6.0 },
                fr: { north: 48.4, south: 42.3, east: 7.8, west: -0.9 },
                it: { north: 47.1, south: 41.5, east: 14.5, west: 6.6 }
            };
            if (countryFilter && europe[country()]) {
                return europe[country()];
            }
            return { north: 52, south: 31, east: -60, west: -124.5 }; // lower 48 and southern Canada
        }
        document.addEventListener('ctms:map-fade', function (event) {
            fadeSlugs = (event.detail && event.detail.slugs) || [];
            if (map) {
                markers.forEach(applyCountry);
                layoutLabels();
            }
        });
        document.addEventListener('ctms:country', function () {
            if (!map || (!countryFilter && !onlySlugs.length)) {
                return;
            }
            markers.forEach(applyCountry);
            if (!currentPos && !el.hasAttribute('data-fit-state') && !el.hasAttribute('data-fit-slugs')) {
                map.fitBounds(defaultBounds(), 8);
            }
            layoutLabels();
        });

        /** Highlight the place just checked and refresh any matching pin's tier. */
        function showResult(pin) {
            if (!map) {
                pendingPin = pin;
                return;
            }
            var position = { lat: pin.lat, lng: pin.lng };
            currentPos = position;
            var point = { type: 'current', label: 'Checked here', tier: pin.tier, lat: pin.lat, lng: pin.lng };
            // A resort is labelled with its name; any other place keeps the round pin.
            var content = pin.resort ? resortTag(pin.resort, pin.tier) : pinElement(point, true);
            if (current) {
                current.position = position;
                current.content = content;
                current.title = pin.resort || 'Checked here';
            } else {
                current = new libs.marker.AdvancedMarkerElement({
                    map: map, position: position, content: content, title: pin.resort || 'Checked here', zIndex: 1000
                });
            }

            markers.forEach(function (m) {
                if (Math.abs(m.point.lat - pin.lat) < 0.01 && Math.abs(m.point.lng - pin.lng) < 0.01) {
                    m.point.tier = pin.tier;
                    m.point.checkedAt = new Date().toISOString();
                    render(m);
                }
            });

            map.panTo(position);
            if (map.getZoom() < 7) {
                map.setZoom(7);
            }
            layoutLabels();
        }

        /** State pages (one state or several) and Compare: frame those resorts (not too close for one or two). */
        function fitPoints() {
            var codes = (el.getAttribute('data-fit-state') || '').split(',').filter(Boolean);
            // Trip planner: the start point and the search radius, framed together.
            var centerLat = parseFloat(el.getAttribute('data-center-lat'));
            if (!isNaN(centerLat)) {
                var center = { lat: centerLat, lng: parseFloat(el.getAttribute('data-center-lng')) };
                var start = document.createElement('div');
                start.className = 'map-start';
                start.textContent = el.getAttribute('data-center-label') || 'Start';
                new libs.marker.AdvancedMarkerElement({ map: map, position: center, content: start, title: 'Starting point', zIndex: 3000 });
                var radiusMi = parseFloat(el.getAttribute('data-center-radius')) || 0;
                if (radiusMi > 0) {
                    var circle = new google.maps.Circle({
                        map: map, center: center, radius: radiusMi * 1609.34,
                        strokeColor: '#2a78d6', strokeOpacity: 0.8, strokeWeight: 2, fillColor: '#2a78d6', fillOpacity: 0.08, clickable: false
                    });
                    map.fitBounds(circle.getBounds(), 24);
                    return;
                }
                // A drive time (no circle to draw): the start and the resorts in range, framed together.
                var reach = new google.maps.LatLngBounds(center);
                markers.forEach(function (m) {
                    if (inRange.indexOf(m.point.slug) !== -1) {
                        reach.extend({ lat: m.point.lat, lng: m.point.lng });
                    }
                });
                map.fitBounds(reach, 24);
                return;
            }
            var inState = points.filter(function (p) {
                return p.type === 'resort' && (codes.length ? codes.indexOf(p.state) !== -1 : picked.indexOf(p.slug) !== -1);
            });
            if (!inState.length) {
                return;
            }
            var bounds = { north: -90, south: 90, east: -180, west: 180 };
            inState.forEach(function (p) {
                bounds.north = Math.max(bounds.north, p.lat);
                bounds.south = Math.min(bounds.south, p.lat);
                bounds.east = Math.max(bounds.east, p.lng);
                bounds.west = Math.min(bounds.west, p.lng);
            });
            map.fitBounds(bounds, 48);
            google.maps.event.addListenerOnce(map, 'idle', function () {
                if (map.getZoom() > 8) {
                    map.setZoom(8);
                }
            });
        }

        // ---- "Runs & lifts": the resort's runs and lifts over Google's terrain (or
        // satellite) map, from /resorts/{slug}/terrain.json (OpenSkiMap). Runs are
        // coloured by difficulty or, from the page's runSnowmaking profile, by how
        // much of tonight they're cold enough for snowmaking. Lifts are white
        // (yellow or grey with live status, liftStyle()).
        var terrain = { slug: null, lines: [], data: {}, colorBy: 'difficulty', base: 'terrain', view: null, info: null };
        CTMS.terrain = terrain;
        var RUN_COLOURS = { easy: '#21a038', intermediate: '#1f5fd6', advanced: '#111111', expert: '#111111', freeride: '#e5780b', park: '#e5780b',
            // The Alps: green, blue, red, black (Terrain::ALPINE_DIFFICULTY).
            green: '#21a038', blue: '#1f5fd6', red: '#d92626', black: '#111111' };
        var RUN_WORDS = { easy: 'Beginner (green)', intermediate: 'Intermediate (blue)', advanced: 'Advanced (black)', expert: 'Expert (double black)', freeride: 'Freeride', park: 'Terrain park',
            green: 'Beginner (green)', blue: 'Easy (blue)', red: 'Intermediate (red)', black: 'Difficult (black)' };

        function feet(m) {
            return m === null || m === undefined ? null : m * 3.28084;
        }
        function heightLabel(ft) {
            return units() === 'c' ? Math.round(ft / 3.28084).toLocaleString() + ' m' : Math.round(ft).toLocaleString() + ' ft';
        }
        // Top and bottom of a run or lift, in feet, from its points' elevations (m).
        function ends(lines) {
            var top = -Infinity;
            var bottom = Infinity;
            lines.forEach(function (line) {
                line.forEach(function (p) {
                    if (p[2] !== null && p[2] !== undefined) {
                        top = Math.max(top, p[2]);
                        bottom = Math.min(bottom, p[2]);
                    }
                });
            });
            return top === -Infinity ? null : { top: feet(top), bottom: feet(bottom) };
        }

        // Tonight at a height: the hours cold enough for snowmaking.
        function coldHours(ft) {
            var profile = readJson('runSnowmaking');
            if (!profile) {
                return null;
            }
            return profile.hours.filter(function (h) {
                var wb = h.low + (h.high - h.low) * (ft - profile.lowFt) / ((profile.highFt - profile.lowFt) || 1);
                return wb < profile.threshold;
            }).map(function (h) { return h.t; });
        }
        function snowmakingOf(run) {
            var e = ends(run.lines);
            var profile = readJson('runSnowmaking');
            if (!e || !profile) {
                return null;
            }
            var top = coldHours(e.top);
            var bottom = coldHours(e.bottom);
            var all = profile.hours.length;
            var level = top.length === all && bottom.length === all ? 'all' : (top.length || bottom.length ? 'part' : 'none');
            function span(hours) {
                return hours.length ? (hours.length === all ? 'all night' : hours[0] + '–' + hours[hours.length - 1]) : null;
            }
            return { level: level, top: span(top), bottom: span(bottom), ends: e };
        }

        function runStyle(run) {
            if (terrain.colorBy === 'snowmaking') {
                var sm = snowmakingOf(run);
                var colour = !sm ? '#9aa0a6' : sm.level === 'all' ? '#0b63f6' : (sm.level === 'part' ? '#7fb2ff' : '#9aa0a6');
                return { strokeColor: colour, strokeWeight: sm && sm.level !== 'none' ? 4 : 3, strokeOpacity: 0.95 };
            }
            return {
                strokeColor: RUN_COLOURS[run.d] || '#8a8f98',
                strokeWeight: run.d === 'expert' ? 5 : 3.5,
                strokeOpacity: run.d ? 0.95 : 0.7
            };
        }

        // Lifts look nothing like runs: a dark casing (runs have a light one), a station at each
        // end, and chairs along the cable. Open lifts are yellow, so they can't pass for green runs;
        // closed ones are grey and dashed; lifts without a status are white.
        var LIFT_CASING = '#0b0d10';
        function liftStyle(lift) {
            var colour = lift.open === true ? '#ffd43b' : (lift.open === false ? '#9aa0a6' : '#f1f3f5');
            var station = { path: google.maps.SymbolPath.CIRCLE, scale: 4, fillColor: colour, fillOpacity: 1, strokeColor: LIFT_CASING, strokeWeight: 2 };
            var icons = [{ icon: station, offset: '0%' }, { icon: station, offset: '100%' }];
            if (lift.open === false) {
                // Dashed: the line itself is hidden and drawn as dashes.
                icons.unshift({ icon: { path: 'M 0,-1 0,1', strokeColor: colour, strokeOpacity: 1, strokeWeight: 3, scale: 2 }, offset: '0', repeat: '9px' });
                return { strokeColor: colour, strokeOpacity: 0, strokeWeight: 3, zIndex: 20, icons: icons };
            }
            icons.unshift({ icon: { path: google.maps.SymbolPath.CIRCLE, scale: 1.4, fillColor: LIFT_CASING, fillOpacity: 1, strokeWeight: 0 }, offset: '7px', repeat: '14px' });
            return { strokeColor: colour, strokeOpacity: 1, strokeWeight: 3, zIndex: 20, icons: icons };
        }

        function openInfo(item, latLng) {
            var e = ends(item.lines);
            var rows = [];
            var title = item.name || (item.kind === 'lift' ? 'Lift' : 'Unnamed run');
            if (item.kind === 'lift') {
                rows.push((item.t || 'lift').replace(/_/g, ' ').replace(/^./, function (c) { return c.toUpperCase(); }));
                if (item.open !== undefined && item.open !== null) {
                    rows.push(item.open ? 'Open now' : 'Closed now');
                }
            } else {
                rows.push(RUN_WORDS[item.d] || 'Difficulty not mapped');
                if (item.s) {
                    rows.push('Snowmaking');
                }
            }
            if (e) {
                rows.push('Top ' + heightLabel(e.top) + ' · bottom ' + heightLabel(e.bottom) + ' · ' + heightLabel(e.top - e.bottom) + ' vertical');
            }
            if (item.kind === 'run') {
                var sm = snowmakingOf(item);
                if (sm) {
                    rows.push(sm.top && sm.bottom && sm.top === sm.bottom
                        ? 'Cold enough for snowmaking ' + sm.top + ' tonight'
                        : sm.top || sm.bottom
                            ? 'Cold enough for snowmaking ' + (sm.top ? sm.top + ' at the top' : '') + (sm.top && sm.bottom ? ' and ' : '') + (sm.bottom ? sm.bottom + ' at the bottom' : '') + (!sm.bottom ? '; too warm at the bottom' : (!sm.top ? '; too warm at the top' : '')) + ' tonight'
                            : 'Too warm for snowmaking tonight');
                }
            }
            var box = document.createElement('div');
            box.className = 'terrain-info';
            rows.forEach(function (row) {
                var line = document.createElement('span');
                line.textContent = row;
                box.appendChild(line);
            });
            // The name sits in Google's header row, beside the close button, so the row
            // isn't empty space above it.
            var head = document.createElement('strong');
            head.className = 'terrain-info__title';
            head.textContent = title;
            if (!terrain.info) {
                terrain.info = new libs.maps.InfoWindow();
            }
            terrain.info.setHeaderContent(head);
            terrain.info.setContent(box);
            terrain.info.setPosition(latLng);
            // Opening from a click on the map: don't move focus (and its ring) to the close button.
            terrain.info.open({ map: map, shouldFocus: false });
        }

        function drawTerrain(data) {
            clearTerrain();
            var bounds = new google.maps.LatLngBounds();
            function path(line) {
                return line.map(function (p) {
                    var ll = { lat: p[1], lng: p[0] };
                    bounds.extend(ll);
                    return ll;
                });
            }
            var key = document.querySelector('.map-legend--terrain');
            if (key) {
                key.setAttribute('data-runs', data.runs.some(function (r) { return ['green', 'blue', 'red', 'black'].indexOf(r.d) !== -1; }) ? 'alpine' : 'american');
            }
            var statusByName = liftStatusByName();
            // An edge under every line, so black runs show on the dark map and on satellite: thin and
            // light for runs, dark for lifts. Plus a wide invisible line on top that takes
            // the clicks, since the lines themselves are too thin to hit, above all on phones.
            function halo(linePath, weight, zIndex, item, colour) {
                var outline = new libs.maps.Polyline({ map: map, path: linePath, strokeColor: colour || '#ffffff', strokeOpacity: colour ? 0.9 : 0.7, strokeWeight: weight + (colour ? 4 : 2.5), zIndex: zIndex, clickable: false });
                var target = new libs.maps.Polyline({ map: map, path: linePath, strokeColor: '#000000', strokeOpacity: 0.01, strokeWeight: weight + 12, zIndex: zIndex + 30 });
                target.addListener('click', function (event) { openInfo(item, event.latLng); });
                terrain.lines.push({ halo: true, shape: outline }, { halo: true, shape: target });
                return outline;
            }
            data.runs.forEach(function (r) {
                var run = { kind: 'run', name: r.n, d: r.d, s: r.s, lines: r.l || (r.a ? [r.a] : []) };
                var style = runStyle(run);
                (r.l || []).forEach(function (line) {
                    var linePath = path(line);
                    halo(linePath, style.strokeWeight, 9, run);
                    var poly = new libs.maps.Polyline(Object.assign({ map: map, path: linePath, zIndex: 10 }, style));
                    poly.addListener('click', function (event) { openInfo(run, event.latLng); });
                    terrain.lines.push({ item: run, shape: poly });
                });
                if (r.a) {
                    var area = new libs.maps.Polygon({ map: map, paths: path(r.a), strokeColor: style.strokeColor, strokeWeight: 1, fillColor: style.strokeColor, fillOpacity: 0.25, zIndex: 5 });
                    area.addListener('click', function (event) { openInfo(run, event.latLng); });
                    terrain.lines.push({ item: run, shape: area, isArea: true });
                }
            });
            data.lifts.forEach(function (l) {
                var lift = { kind: 'lift', name: l.n, t: l.t, lines: [l.l], open: l.n ? statusByName.get(l.n) : undefined };
                var liftPath = path(l.l);
                halo(liftPath, 3, 19, lift, LIFT_CASING);
                var poly = new libs.maps.Polyline(Object.assign({ map: map, path: liftPath }, liftStyle(lift)));
                poly.addListener('click', function (event) { openInfo(lift, event.latLng); });
                terrain.lines.push({ item: lift, shape: poly });
            });
            if (!bounds.isEmpty()) {
                map.fitBounds(bounds, 24);
            }
            syncTerrainControls();
        }

        function restyleTerrain() {
            terrain.lines.forEach(function (entry) {
                if (entry.halo) {
                    return;
                }
                if (entry.item.kind === 'lift') {
                    entry.shape.setOptions(liftStyle(entry.item));
                } else {
                    var style = runStyle(entry.item);
                    entry.shape.setOptions(entry.isArea ? { strokeColor: style.strokeColor, fillColor: style.strokeColor } : style);
                }
            });
            syncTerrainControls();
        }

        function clearTerrain() {
            terrain.lines.forEach(function (entry) { entry.shape.setMap(null); });
            terrain.lines = [];
            if (terrain.info) {
                terrain.info.close();
            }
        }

        function showTerrain() {
            var slug = terrainSlug();
            if (!slug || !map) {
                return;
            }
            if (!terrain.view) {
                terrain.view = { center: map.getCenter(), zoom: map.getZoom() };
            }
            map.setMapTypeId(terrain.base);
            if (current) {
                current.map = null;
            }
            if (terrain.slug === slug && terrain.lines.length) {
                return;
            }
            terrain.slug = slug;
            terrain.data[slug] = terrain.data[slug] || fetch('/resorts/' + slug + '/terrain.json')
                .then(function (r) { return r.ok ? r.json() : null; })
                .catch(function () { return null; });
            terrain.data[slug].then(function (data) {
                if (data && mode === 'terrain' && terrain.slug === slug) {
                    drawTerrain(data);
                }
            });
        }

        function hideTerrain() {
            clearTerrain();
            terrain.slug = null;
            map.setMapTypeId('roadmap');
            if (current) {
                current.map = map;
            }
            if (currentPos) {
                map.panTo(currentPos);
                map.setZoom(Math.max(7, terrain.view ? Math.min(terrain.view.zoom, 9) : 7));
            }
            terrain.view = null;
            syncTerrainControls();
        }

        function syncTerrainControls() {
            var on = mode === 'terrain';
            el.classList.toggle('is-terrain', on);
            var hasProfile = !!readJson('runSnowmaking');
            document.querySelectorAll('[data-terrain-colour]').forEach(function (b) {
                b.setAttribute('aria-pressed', b.getAttribute('data-terrain-colour') === terrain.colorBy ? 'true' : 'false');
                if (b.getAttribute('data-terrain-colour') === 'snowmaking') {
                    b.hidden = !hasProfile;
                }
            });
            document.querySelectorAll('[data-terrain-base]').forEach(function (b) {
                b.setAttribute('aria-pressed', b.getAttribute('data-terrain-base') === terrain.base ? 'true' : 'false');
            });
            document.querySelectorAll('[data-terrain-controls]').forEach(function (c) { c.hidden = !on; });
            document.querySelectorAll('[data-legend="terrain"]').forEach(function (legend) {
                legend.hidden = !on;
                legend.setAttribute('data-colour', terrain.colorBy);
                legend.toggleAttribute('data-status', !!readJson('liftStatus'));
            });
        }

        document.addEventListener('click', function (event) {
            var colour = event.target.closest ? event.target.closest('[data-terrain-colour]') : null;
            var base = event.target.closest ? event.target.closest('[data-terrain-base]') : null;
            if (colour) {
                terrain.colorBy = colour.getAttribute('data-terrain-colour');
                restyleTerrain();
            } else if (base && map) {
                terrain.base = base.getAttribute('data-terrain-base');
                map.setMapTypeId(terrain.base);
                syncTerrainControls();
            }
        });

        // Live lift status on the page (#liftStatus: name => open), matched by name.
        function normalName(name) {
            return String(name).toLowerCase().replace(/\b(the|lift|chair|chairlift|quad|triple|double|express|high-speed|detachable|six|6-pack|gondola)\b/g, '').replace(/[^a-z0-9]+/g, '');
        }
        // Matched on the whole name first, then without numbers ("Schoolyard Express 17" is
        // "Schoolyard Express" on the map) unless that makes two lifts look alike ("Chair 12", "Chair 13").
        function liftStatusByName() {
            var status = readJson('liftStatus') || {};
            var out = {};
            var loose = {};
            Object.keys(status).forEach(function (name) {
                out[normalName(name)] = status[name];
                var key = normalName(name).replace(/[0-9]+/g, '');
                if (key) {
                    loose[key] = key in loose ? null : status[name];
                }
            });
            return { get: function (name) {
                var full = normalName(name);
                if (full in out) {
                    return out[full];
                }
                var key = full.replace(/[0-9]+/g, '');
                return key && loose[key] !== undefined && loose[key] !== null ? loose[key] : undefined;
            } };
        }

        function build() {
            map = new libs.maps.Map(el, {
                center: { lat: 39.5, lng: -98.35 },
                zoom: 3,
                gestureHandling: 'cooperative', // swiping or scrolling over the map moves the page, not the map
                isFractionalZoomEnabled: true, // so fitBounds fills the card
                mapId: meta('ctms-map-id') || 'DEMO_MAP_ID',
                colorScheme: 'FOLLOW_SYSTEM',
                clickableIcons: false,
                streetViewControl: false,
                mapTypeControl: false,
                fullscreenControl: true
            });

            CTMS.map = map;
            // Snow chips wait for declutter() once the map has settled, so they never show piled up.
            el.classList.toggle('map-settling', mode === 'snow');
            var answer = document.querySelector('#result .hero-answer');
            var pin = pendingPin || (answer && answer.dataset.pinLat
                ? { lat: parseFloat(answer.dataset.pinLat), lng: parseFloat(answer.dataset.pinLng), tier: answer.dataset.tier, resort: answer.dataset.resort || null }
                : null);
            points.forEach(addPoint);
            // Without a result, frame the lower 48 whatever the card's size; fitPoints() narrows
            // it where it applies. (fitBounds finishes late, so it would undo a result's zoom.)
            if (!pin) {
                map.fitBounds(defaultBounds(), 8); // lower 48 and southern Canada, or the country chosen
                fitPoints();
            }

            map.addListener('click', function (event) {
                // The first click away from an open card just closes it.
                if (closeCard()) {
                    return;
                }
                // Exploring runs and lifts: a click beside them only closes their card.
                if (mode === 'terrain') {
                    if (terrain.info) {
                        terrain.info.close();
                    }
                    return;
                }
                if (event.latLng && document.getElementById('lookupForm')) {
                    lookup({ lat: round3(event.latLng.lat()), lon: round3(event.latLng.lng()) }, { fromMap: true });
                }
            });

            if (pin) {
                showResult(pin);
            }
            map.addListener('idle', layoutLabels);
            if (mode === 'terrain') {
                showTerrain();
            }
        }

        function start() {
            if (started) {
                return;
            }
            started = true;
            var pointsReady = fetch('/data/map-points.json')
                .then(function (response) { return response.ok ? response.json() : []; })
                .catch(function () { return []; });
            loadMaps()
                .then(function (maps) { return Promise.all([maps.importLibrary('maps'), maps.importLibrary('marker'), pointsReady]); })
                .then(function (loaded) {
                    libs = { maps: loaded[0], marker: loaded[1] };
                    points = loaded[2] || [];
                    build();
                })
                .catch(function (e) {
                    el.classList.add('is-unavailable');
                    el.textContent = 'The map is unavailable right now.';
                    console.info(e.message);
                });
        }

        // Load only once the map is on screen, the page has painted and the browser
        // is idle, so the map never delays the answer.
        var idle = window.requestIdleCallback || function (cb) { return setTimeout(cb, 1200); };
        function afterPaint(cb) {
            function go() {
                requestAnimationFrame(function () { requestAnimationFrame(function () { idle(cb, { timeout: 3000 }); }); });
            }
            if (document.readyState === 'complete') {
                go();
            } else {
                window.addEventListener('load', go, { once: true });
            }
        }
        if ('IntersectionObserver' in window) {
            var observer = new IntersectionObserver(function (entries) {
                if (entries.some(function (e) { return e.isIntersecting; })) {
                    observer.disconnect();
                    whenMapAllowed(el, function () { afterPaint(start); });
                }
            });
            observer.observe(el);
        } else {
            whenMapAllowed(el, function () { afterPaint(start); });
        }

        document.addEventListener('ctms:result', function (event) {
            if (event.detail && event.detail.pin) {
                showResult(event.detail.pin);
            }
            // A new result: open on its runs and lifts if it has them; leave them if it doesn't.
            if (terrainSlug()) {
                setMode('terrain', false);
            } else if (mode === 'terrain') {
                setMode(store.get('ctms.mapMode', 'tiers'), false);
            } else {
                setMode(mode, false);
            }
        });

        document.querySelectorAll('[data-map-mode]').forEach(function (button) {
            button.addEventListener('click', function () { setMode(button.getAttribute('data-map-mode'), true); });
        });
        setMode(mode, false);
        // Snow-mode titles name the amount in the visitor's units.
        document.addEventListener('ctms:units', function () {
            if (map && mode === 'snow') {
                markers.forEach(function (m) { m.marker.title = title(m.point); });
                layoutLabels(); // chips change width with the units
            }
        });
    }

    // ---- Boot ---------------------------------------------------------------

    // ---- Base / summit tabs ------------------------------------------------------
    // Delegated, because the result is re-rendered by lookups.

    function initZones() {
        function select(tab, focus) {
            var tabs = tab.parentNode.querySelectorAll('[role="tab"]');
            tabs.forEach(function (t) {
                var on = t === tab;
                t.setAttribute('aria-selected', on ? 'true' : 'false');
                t.setAttribute('tabindex', on ? '0' : '-1');
                var panel = document.getElementById(t.getAttribute('aria-controls'));
                if (panel) {
                    panel.hidden = !on;
                }
            });
            if (focus) {
                tab.focus();
            }
        }

        document.addEventListener('click', function (event) {
            var tab = event.target.closest && event.target.closest('.zones [role="tab"]');
            if (tab) {
                select(tab, false);
            }
        });
        document.addEventListener('keydown', function (event) {
            var tab = event.target.closest && event.target.closest('.zones [role="tab"]');
            if (!tab || (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight')) {
                return;
            }
            event.preventDefault();
            var tabs = Array.prototype.slice.call(tab.parentNode.querySelectorAll('[role="tab"]'));
            var next = tabs[(tabs.indexOf(tab) + (event.key === 'ArrowRight' ? 1 : tabs.length - 1)) % tabs.length];
            select(next, true);
        });
    }

    // ---- Email alerts signup ---------------------------------------------------
    // Delegated, because the result (and its form) is re-rendered by lookups.

    function initAlerts() {
        // With saved passes, a form offers to use them: an area's, only resorts on them; a resort's good days, not
        // the days they're blacked out there.
        function words(names, word) {
            return names.length > 1 ? names.slice(0, -1).join(', ') + ' ' + word + ' ' + names[names.length - 1] : (names[0] || '');
        }
        function offerPasses() {
            var ids = myPasses();
            document.querySelectorAll('.alerts-area-form').forEach(function (form) {
                var box = form.querySelector('.alerts-area-form__passes');
                if (!box) {
                    return;
                }
                var names = {};
                try {
                    JSON.parse(form.querySelector('[data-pass-names]').textContent).forEach(function (p) { names[p[0]] = p[1]; });
                } catch (e) { /* the page's pass picker has them, or the generic label stays */ }
                var list = ids.map(function (id) { return names[id] || passName(id); }).filter(Boolean);
                box.querySelector('[data-area-pass-names]').textContent = words(list, 'or') || 'passes';
                box.hidden = !ids.length;
            });
            document.querySelectorAll('.alerts-resort-form').forEach(function (form) {
                var data = form.querySelector('[data-alert-access]');
                if (!data) {
                    return;
                }
                var access = JSON.parse(data.textContent);
                var on = ids.filter(function (id) { return access[id]; });
                // One that's never blacked out there is enough to go, so there'd be nothing to skip: the line under the answer says so.
                var box = form.querySelector('.alerts-resort-form__passes');
                box.hidden = !on.length || !on.every(function (id) { return access[id].out; });
                box.querySelector('[data-alert-passes]').textContent = words(on.map(function (id) { return access[id].name; }), 'and')
                    + (on.length > 1 ? (on.length > 2 ? ' are all' : ' are both') : ' is') + ' blacked out';
                form.querySelector('.alerts-resort-form__not').hidden = !ids.length || on.length > 0;
                form.querySelector('[data-alert-not-on]').textContent = words(ids.map(passName).filter(Boolean), 'or') || 'passes';
            });
        }
        offerPasses();
        document.addEventListener('ctms:pass', offerPasses);
        document.addEventListener('ctms:result', offerPasses);
        initWeekendPicks();
        // Area alerts start from the visitor's saved starting point, if they've set one.
        document.querySelectorAll('.alerts-area-form').forEach(function (form) { prefillNear(form, 'place'); });
        // Changed or forgotten on this page since: a form still showing the old one follows. A town typed in stays.
        document.addEventListener('ctms:near', function () {
            document.querySelectorAll('.alerts-area-form').forEach(function (form) {
                var el = form.elements;
                if (el.place.value && !(form.hasAttribute('data-filled') && el.place.value === form.getAttribute('data-point'))) {
                    return;
                }
                var near = myNear();
                if (near && el.place.value === near.label && el.lat.value === near.lat.toFixed(2) && el.lon.value === near.lon.toFixed(2)) {
                    return; // (only the distance changed, and this form has its own)
                }
                var distance = form.hasAttribute('data-distance') ? el.radius.value : '';
                el.place.value = el.lat.value = el.lon.value = '';
                form.removeAttribute('data-point');
                form.removeAttribute('data-filled');
                prefillNear(form, 'place');
                if (distance) {
                    el.radius.value = distance; // the visitor's own choice
                }
            });
        });
        document.addEventListener('change', function (event) {
            var form = event.target.name === 'radius' && event.target.form;
            if (form && form.classList.contains('alerts-area-form')) {
                form.setAttribute('data-distance', '');
            }
        });
        // Area alerts: the location button fills in the visitor's location, rounded to about a
        // kilometre before it leaves the browser; typing a place clears it.
        document.addEventListener('click', function (event) {
            var locate = event.target.closest && event.target.closest('[data-area-locate]');
            if (!locate || !navigator.geolocation) {
                return;
            }
            var form = locate.closest('form');
            navigator.geolocation.getCurrentPosition(function (position) {
                form.elements.lat.value = position.coords.latitude.toFixed(2);
                form.elements.lon.value = position.coords.longitude.toFixed(2);
                form.elements.place.value = 'My location';
                form.setAttribute('data-point', 'My location');
                form.removeAttribute('data-filled');
            }, function () {
                form.elements.place.focus();
            }, { maximumAge: 600000, timeout: 10000 });
        });
        document.addEventListener('input', function (event) {
            var form = event.target.name === 'place' && event.target.closest('.alerts-area-form');
            if (form) {
                form.elements.lat.value = '';
                form.elements.lon.value = '';
            }
        });

        document.addEventListener('click', function (event) {
            var button = event.target.closest && event.target.closest('[data-action="alerts"]');
            if (!button) {
                return;
            }
            var form = document.getElementById('alertsForm');
            if (!form) {
                return;
            }
            form.hidden = !form.hidden;
            button.setAttribute('aria-expanded', form.hidden ? 'false' : 'true');
            if (!form.hidden) {
                form.querySelector('input[type="email"]').focus();
            }
        });

        document.addEventListener('submit', function (event) {
            var form = event.target;
            if (!form.classList || !form.classList.contains('alerts-form')) {
                return;
            }
            event.preventDefault();
            if (!window.oc) {
                return;
            }

            var message = form.querySelector('.alerts-form__message');
            var submit = form.querySelector('[type="submit"]');
            var show = function (text, ok) {
                message.textContent = text;
                message.hidden = false;
                message.classList.toggle('is-error', !ok);
            };

            var email = form.elements.email.value.trim();
            if (!form.elements.email.checkValidity() || !email) {
                show('Please enter a valid email address.', false);
                form.elements.email.focus();
                return;
            }

            // Pass sale alerts: their own handler and fields.
            if (form.classList.contains('pass-news-form')) {
                var picked = Array.prototype.slice.call(form.querySelectorAll('input[name="pass_news"]:checked')).filter(function (box) {
                    return box.offsetParent; // not one the country switch has since hidden
                }).map(function (box) { return box.value; });
                if (!picked.length) {
                    show('Pick at least one pass.', false);
                    return;
                }
                submit.disabled = true;
                oc.ajax('Alerts::onSubscribePassNews', {
                    data: { email: email, passes: picked.join(','), website: form.elements.website ? form.elements.website.value : '', units: units() },
                    successFunc: function (el, context, data) {
                        data = data || {};
                        show(data.message || 'Check your inbox to confirm.', !!data.ok);
                        if (data.ok) {
                            track('alert_signup', { alert_type: 'pass_news' });
                            form.elements.email.value = '';
                        }
                    },
                    errorFunc: function () {
                        show('Something went wrong. Please try again.', false);
                        return false;
                    },
                    completeFunc: function () {
                        submit.disabled = false;
                    }
                });
                return;
            }

            var area = form.classList.contains('alerts-area-form');
            // The form under "Should I go?" has good days only: weekends or any day.
            var onlyGood = form.elements.good_when;
            // Good-day alerts: the picked days of the week, when the box is ticked.
            var goodDays = onlyGood ? onlyGood.value : form.elements.good && form.elements.good.checked
                ? Array.prototype.map.call(form.querySelectorAll('input[name="good_days[]"]:checked'), function (b) { return b.value; }).join(',')
                : '';
            if (form.elements.good && form.elements.good.checked && !goodDays) {
                show('Pick at least one day for good-day alerts.', false);
                return;
            }
            // The hidden point counts only for the name it came with: Back can bring a typed town back beside
            // the page's own point. A name goes along for the email's wording; one that isn't a town's doesn't.
            var place = area ? form.elements.place.value.trim() : '';
            var point = area && form.elements.lat.value && (!place || place === form.getAttribute('data-point'));
            var unnamed = /^(my location|your |a spot |the spot )/i.test(place);
            if (area && !point && (!place || unnamed)) {
                show('Enter a town or use your location.', false);
                form.elements.place.focus();
                return;
            }
            if (area && form.elements.powder && !form.elements.powder.checked && !form.elements.weekend.checked && !goodDays) {
                show('Tick at least one: powder alerts, good ski days or the weekend email.', false);
                return;
            }

            // (A box this form doesn't have isn't ticked.)
            function ticked(name) {
                return !!(form.elements[name] && form.elements[name].checked);
            }
            submit.disabled = true;
            oc.ajax(area ? 'Alerts::onSubscribeArea' : 'Alerts::onSubscribe', {
                data: area ? {
                    email: email,
                    place: unnamed ? '' : place,
                    lat: point ? form.elements.lat.value : '',
                    lon: point ? form.elements.lon.value : '',
                    radius: form.elements.radius.value,
                    powder_threshold_in: form.elements.powder_threshold_in.value,
                    powder: !form.elements.powder || form.elements.powder.checked ? 1 : 0,
                    weekend: form.elements.weekend && form.elements.weekend.checked ? 1 : 0,
                    good_days: goodDays,
                    passes: ticked('on_passes') ? myPasses().join(',') : '',
                    website: form.elements.website ? form.elements.website.value : '',
                    units: units()
                } : {
                    resort: form.getAttribute('data-resort'),
                    email: email,
                    // Not offered where there are no snow guns, and not in the good-day form.
                    snowmaking: ticked('snowmaking') ? 1 : 0,
                    snowmaking_min_tier: form.elements.snowmaking_min_tier ? form.elements.snowmaking_min_tier.value : '',
                    powder: ticked('powder') ? 1 : 0,
                    powder_threshold_in: form.elements.powder_threshold_in ? form.elements.powder_threshold_in.value : 6,
                    lifts: ticked('lifts') ? 1 : 0,
                    good_days: goodDays,
                    only_good: onlyGood ? 1 : 0,
                    // (Offered only where a saved pass is blacked out on some day.)
                    passes: goodDays && ticked('off_blackouts') && !form.elements.off_blackouts.closest('[hidden]') ? myPasses().join(',') : '',
                    website: form.elements.website ? form.elements.website.value : '',
                    units: units()
                },
                successFunc: function (el, context, data) {
                    data = data || {};
                    show(data.message || 'Check your inbox to confirm.', !!data.ok);
                    if (data.ok) {
                        track('alert_signup', { alert_type: area ? (form.elements.weekend && form.elements.weekend.checked ? (form.elements.powder.checked ? 'area_weekend' : 'weekend') : 'area') : (onlyGood ? 'good_day' : 'resort'), good_day: goodDays ? 1 : 0, placement: form.getAttribute('data-placement') || 'form' });
                        form.elements.email.value = '';
                    }
                },
                errorFunc: function () {
                    show('Something went wrong. Please try again.', false);
                    return false;
                },
                completeFunc: function () {
                    submit.disabled = false;
                }
            });
        });
    }

    // The weekend email's card shows a real pick near a big town. Where the page is about a place (a trip's),
    // or the visitor has a saved starting point, the one near there instead (posted, so the place stays out
    // of the server's logs).
    function initWeekendPicks() {
        var cards = Array.prototype.slice.call(document.querySelectorAll('.weekend-signup'));
        cards.forEach(function (card) {
            var form = card.querySelector('form');
            // (As the page came: a saved starting point is filled in after this.)
            card.weekendPlace = form.elements.lat.value ? { label: form.elements.place.value, lat: parseFloat(form.elements.lat.value), lon: parseFloat(form.elements.lon.value) } : null;
        });
        // The big town's line again, for a visitor without a place or one we got no answer for.
        function clear(card) {
            card.querySelector('[data-pick="near"]').textContent = '';
            card.classList.remove('is-finding', 'has-near');
        }
        function resortLink(resort) {
            var link = document.createElement('a');
            link.href = resort.url;
            link.textContent = resort.name;
            return link;
        }
        // The preview, as partials/weekend-table.htm draws it.
        function table(where, rows, satOver) {
            var box = document.createElement('table');
            box.className = 'weekend-table';
            box.createCaption().textContent = where;
            var head = box.createTHead().insertRow();
            [where, 'Sat', 'Sun'].forEach(function (label) {
                var th = document.createElement('th');
                th.scope = 'col';
                th.appendChild(document.createElement('span')).textContent = label;
                head.appendChild(th);
            });
            var body = box.createTBody();
            rows.forEach(function (row) {
                var tr = body.insertRow();
                var th = document.createElement('th');
                th.scope = 'row';
                th.appendChild(resortLink(row));
                var state = document.createElement('span');
                state.textContent = row.state;
                th.appendChild(document.createTextNode(' '));
                th.appendChild(state);
                tr.appendChild(th);
                [row.sat, row.sun].forEach(function (rating, i) {
                    var cell = tr.insertCell();
                    var off = i === 0 ? row.satOff : row.sunOff; // a day their passes don't work there
                    if (off) {
                        var word = document.createElement('span');
                        word.className = 'weekend-table__off';
                        word.textContent = off;
                        cell.appendChild(word);
                        return;
                    }
                    if (!rating) {
                        cell.innerHTML = '<span aria-hidden="true">–</span><span class="visually-hidden">' + (satOver && i === 0 ? 'over' : 'no forecast yet') + '</span>';
                        return;
                    }
                    var pill = document.createElement('span');
                    pill.className = 'verdict-pill verdict-pill--sm';
                    pill.setAttribute('data-rating', rating);
                    var swatch = document.createElement('span');
                    swatch.className = 'rating-key__cell';
                    swatch.setAttribute('aria-hidden', 'true');
                    swatch.appendChild(ratingBar(rating, false));
                    pill.appendChild(swatch);
                    pill.appendChild(document.createTextNode(rating.charAt(0).toUpperCase() + rating.slice(1)));
                    cell.appendChild(pill);
                });
            });
            return box;
        }
        // The big town whose picks a visitor without a place sees (custom.css shows the one for their part of the world), for the same on their passes.
        function bigTown(card) {
            var part = { '': 'us', us: 'us', ca: 'us', jp: 'jp', anz: 'none' }[country()] || 'eu';
            var pick = card.querySelector('[data-pick="' + part + '"][data-lat]');
            return pick ? { label: pick.getAttribute('data-town'), lat: Number(pick.getAttribute('data-lat')), lon: Number(pick.getAttribute('data-lon')), example: true } : null;
        }
        // "Only resorts on my passes", as the form has it.
        function passesFor(card) {
            var box = card.querySelector('form').elements.on_passes;
            return box && box.checked ? myPasses() : [];
        }
        function fill(card, near) {
            var passes = passesFor(card);
            var ask = card.weekendAsk = (card.weekendAsk || 0) + 1; // only the newest question's answer counts
            card.classList.add('is-finding');
            var late = setTimeout(function () { answer(null); }, 5000);
            function answer(data) {
                clearTimeout(late);
                if (ask !== card.weekendAsk) {
                    return;
                }
                card.weekendAsk++;
                clear(card);
                if (!data || (near.example && !data.pick)) {
                    return;
                }
                card.classList.add('has-near');
                var spot = card.querySelector('[data-pick="near"]');
                var you = /^(my location|your )/i.test(near.label) ? 'you' : near.label;
                if (data.none) {
                    // Nothing on their passes in reach, this weekend or any other.
                    var none = document.createElement('p');
                    none.className = 'weekend-pick__none';
                    none.textContent = 'No resort on your ' + card.querySelector('[data-area-pass-names]').textContent + ' is within ' + radiusText(data.none) + ' of ' + you
                        + '. Untick the pass box to see every resort.';
                    spot.appendChild(none);
                    return;
                }
                if (!data.pick) {
                    return;
                }
                var where = data.pick.when + ' near ' + you;
                spot.appendChild(table(where, data.pick.rows, data.pick.satOver));
            }
            fetch('/weekend/picks.json', { method: 'POST', body: new URLSearchParams({ lat: near.lat.toFixed(1), lon: near.lon.toFixed(1), passes: passes.join(',') }) })
                .then(function (r) { return r.ok ? r.json() : null; })
                .catch(function () { return null; })
                .then(answer);
        }
        function update() {
            cards.forEach(function (card) {
                var near = card.weekendPlace || myNear() || (passesFor(card).length ? bigTown(card) : null);
                if (near) {
                    fill(card, near);
                } else {
                    card.weekendAsk = (card.weekendAsk || 0) + 1;
                    clear(card);
                }
            });
        }
        update();
        document.addEventListener('ctms:near', update);
        document.addEventListener('ctms:pass', update);
        document.addEventListener('ctms:country', function () {
            if (!myNear()) {
                update(); // (another part of the world, another big town)
            }
        });
        document.addEventListener('change', function (event) {
            if (event.target.name === 'on_passes' && event.target.closest('.weekend-signup')) {
                update();
            }
        });
    }

    // ---- Snow forecast page: 24/48/72-hour switch ------------------------------
    // Every resort with snow in any window is in the list; this re-sorts it by
    // the chosen window and hides the ones with only a trace there.

    function initSnowBoard() {
        // Only the new-snow board has the window switch (the snowmaking and state boards share its styles).
        var button = document.querySelector('.snow-board button[data-hours]');
        var board = button && button.closest('.snow-board');
        var list = board && board.querySelector('.snow-board__list');
        var empty = board && board.querySelector('.snow-board__empty');
        if (!list || !empty) {
            return;
        }
        function amount(row, hours) {
            return parseFloat(row.getAttribute('data-in-' + hours)) || 0;
        }

        function show(hours) {
            var rows = Array.prototype.slice.call(list.children);
            rows.sort(function (a, b) {
                return amount(b, hours) - amount(a, hours) || a.getAttribute('data-name').localeCompare(b.getAttribute('data-name'));
            });
            var visible = 0;
            rows.forEach(function (row) {
                row.hidden = amount(row, hours) < 0.1;
                // The country switch hides other-country rows with CSS; count only the ones shown.
                visible += row.hidden || !ccShown(row.getAttribute('data-cc')) ? 0 : 1;
                row.querySelectorAll('[data-window]').forEach(function (value) {
                    value.hidden = value.getAttribute('data-window') !== String(hours);
                });
                list.appendChild(row);
            });
            empty.hidden = visible > 0 || awaitingSwap();
            board.querySelectorAll('[data-hours-label]').forEach(function (label) { label.textContent = hours; });
            board.querySelectorAll('[data-hours]').forEach(function (button) {
                button.setAttribute('aria-pressed', button.getAttribute('data-hours') === String(hours) ? 'true' : 'false');
            });
        }

        board.querySelectorAll('button[data-hours]').forEach(function (button) {
            button.addEventListener('click', function () { show(parseInt(button.getAttribute('data-hours'), 10)); });
        });
        function current() {
            var pressed = board.querySelector('button[data-hours][aria-pressed="true"]');
            return pressed ? parseInt(pressed.getAttribute('data-hours'), 10) : 48;
        }
        // Recount the empty note for the chosen country, and again when another one's rows arrive.
        show(current());
        document.addEventListener('ctms:country', function () { show(current()); });
        document.addEventListener('ctms:swapped', function () { show(current()); });
    }

    // ---- Measurement: outbound resort links and "Should I go?" seen -------------------
    // Webcam and official-site links (the resort glance card) and the verdict band coming
    // into view (once per resort per page view; lookups re-render the result).
    function initMeasure() {
        document.addEventListener('click', function (event) {
            var link = event.target.closest && event.target.closest('a[data-track-out]');
            if (link) {
                track(link.getAttribute('data-track-out'), { link_domain: link.hostname });
            }
        });
        var seen = {};
        function watch() {
            var band = document.getElementById('should-i-go');
            var key = band ? window.location.pathname : null;
            if (!band || seen[key] || !('IntersectionObserver' in window)) {
                return;
            }
            var observer = new IntersectionObserver(function (entries) {
                if (entries.some(function (e) { return e.isIntersecting; }) && !seen[key]) {
                    seen[key] = true;
                    observer.disconnect();
                    track('verdict_seen', { rating: band.getAttribute('data-verdict') });
                }
            }, { threshold: 0.5 });
            observer.observe(band);
        }
        watch();
        document.addEventListener('ctms:result', watch);
    }

    // ---- Lift names (resort pages): "+ 9 more" shows the rest in the same line ------------
    document.addEventListener('click', function (event) {
        var button = event.target.closest && event.target.closest('[data-more-names]');
        var extra = button && document.getElementById(button.getAttribute('aria-controls'));
        if (!extra) {
            return;
        }
        extra.hidden = false;
        button.setAttribute('aria-expanded', 'true');
        button.hidden = true;
    });

    // ---- Pass planner (/passes/planner) -------------------------------------------------
    // Picking a resort adds it at once; a visitor with saved resorts can start from them;
    // a checked plan is counted (pass_plan), never with its resorts.
    function initPlanner() {
        var form = document.querySelector('[data-planner-form]');
        if (!form) {
            return;
        }
        var add = form.querySelector('[data-planner-add]');
        if (add) {
            add.addEventListener('change', function () {
                if (add.value) {
                    form.submit();
                }
            });
        }
        var saved = form.querySelector('[data-planner-saved]');
        var slugs = store.get('ctms.favorites', []).map(function (f) {
            var match = /[?&]resort=([a-z0-9-]+)/.exec(f.search || '');
            return match ? match[1] : null;
        }).filter(Boolean).slice(0, 8);
        if (saved && slugs.length && !form.querySelector('input[name="r[]"]')) {
            saved.hidden = false;
            saved.querySelector('a').addEventListener('click', function (event) {
                event.preventDefault();
                window.location.href = form.getAttribute('action') + '?plan=' + slugs.map(function (s) { return s + ':2'; }).join(',') + '#results';
            });
        }
        var results = document.querySelector('[data-plan-resorts]');
        if (results) {
            track('pass_plan', { resort_count: parseInt(results.getAttribute('data-plan-resorts'), 10), covered: results.getAttribute('data-plan-covered') });
        }
    }

    // ---- Sorting saved resorts (home "Your resorts" and My resorts) ---------------------
    // One choice for both places, kept in this browser (ctms.resortSort). Rows are each
    // resort's /embed/{slug}.json, with _order (where it was saved).

    var RESORT_SORTS = [['saved', 'Your order'], ['best', 'Best conditions'], ['near', 'Nearest'], ['snow', 'Most new snow'], ['az', 'A to Z']];

    function resortSort() {
        var s = store.get('ctms.resortSort', 'saved');
        if (s === 'near' && !myNear()) {
            return 'saved';
        }
        return RESORT_SORTS.some(function (x) { return x[0] === s; }) ? s : 'saved';
    }

    // Drive minutes by slug from the saved starting point, when it's in hours (else null).
    var driveCache = null;
    function driveMinutes() {
        var near = myNear();
        if (!near || myUnit() !== 'h') {
            return Promise.resolve(null);
        }
        var key = near.lat.toFixed(2) + ',' + near.lon.toFixed(2);
        if (!driveCache || driveCache.key !== key) {
            var asked = driveCache = { key: key, none: false, promise: fetch('/data/drive.json', { method: 'POST', body: new URLSearchParams({ lat: near.lat.toFixed(2), lon: near.lon.toFixed(2) }) })
                .then(function (r) { return r.ok ? r.json() : null; })
                .then(function (d) {
                    asked.none = !!d && d.minutes === null;
                    return d && d.minutes ? d.minutes : null;
                })
                .catch(function () { return null; }) };
        }
        return driveCache.promise;
    }
    // Whether the last answer was that we have no drive times there (a failed request says nothing).
    function noDriveTimes() {
        return myUnit() === 'h' && !!driveCache && !!driveCache.none;
    }

    // How far a resort is from the starting point: drive minutes (hours mode, within 6 hours) or miles.
    function resortDistance(d, drive) {
        var near = myNear();
        if (!near || d.lat === null || d.lat === undefined) {
            return null;
        }
        if (drive && typeof drive[d.slug] === 'number') {
            return { minutes: drive[d.slug], sort: drive[d.slug] };
        }
        var miles = Math.round(milesBetween(near.lat, near.lon, d.lat, d.lon));
        return { miles: miles, sort: drive ? 100000 + miles : miles };
    }
    function distanceLabel(dist) {
        if (!dist) {
            return '';
        }
        return (typeof dist.minutes === 'number' ? driveText(dist.minutes) + ' drive' : distanceText(dist.miles)).replace(/ /g, '\u00a0');
    }
    function milesBetween(lat1, lon1, lat2, lon2) {
        var rad = Math.PI / 180;
        var a = Math.pow(Math.sin((lat2 - lat1) * rad / 2), 2) + Math.cos(lat1 * rad) * Math.cos(lat2 * rad) * Math.pow(Math.sin((lon2 - lon1) * rad / 2), 2);
        return 3958.8 * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
    }

    // The next three days' "Should I go?" scores added up (-1 without a rating).
    function conditionScore(d) {
        var days = d.verdict && d.verdict.days ? d.verdict.days.slice(0, 3) : [];
        return days.length ? days.reduce(function (sum, day) { return sum + (day.score || 0); }, 0) : -1;
    }

    function sortResorts(rows, mode, drive) {
        var byName = function (a, b) { return a.name.localeCompare(b.name); };
        var sorted = rows.slice();
        sorted.sort(function (a, b) {
            if (mode === 'best') {
                return (conditionScore(b) - conditionScore(a)) || ((b.snow48In || 0) - (a.snow48In || 0)) || byName(a, b);
            }
            if (mode === 'snow') {
                return ((b.snow48In || 0) - (a.snow48In || 0)) || (conditionScore(b) - conditionScore(a)) || byName(a, b);
            }
            if (mode === 'near') {
                var da = resortDistance(a, drive), db = resortDistance(b, drive);
                return ((da ? da.sort : Infinity) - (db ? db.sort : Infinity)) || byName(a, b);
            }
            if (mode === 'az') {
                return byName(a, b);
            }
            return a._order - b._order;
        });
        return sorted;
    }

    // The menu: "Sort by [Your order]". Nearest only once a starting point is set.
    function sortMenu(onChange) {
        var label = document.createElement('label');
        label.className = 'resort-sort';
        label.appendChild(document.createTextNode('Sort by '));
        var select = document.createElement('select');
        select.className = 'form-select form-select-sm';
        function options() {
            select.textContent = '';
            RESORT_SORTS.forEach(function (s) {
                if (s[0] === 'near' && !myNear()) {
                    return;
                }
                var option = document.createElement('option');
                option.value = s[0];
                option.textContent = s[1];
                select.appendChild(option);
            });
            select.value = resortSort();
        }
        options();
        // Setting or clearing a starting point adds or removes Nearest.
        document.addEventListener('ctms:near', options);
        select.addEventListener('change', function () {
            store.set('ctms.resortSort', select.value);
            track('resort_sort', { sort: select.value });
            onChange(select.value);
        });
        label.appendChild(select);
        return label;
    }

    // A resort's data for the cards below: null when there's no such resort any more, {failed: true} when it couldn't be loaded.
    function fetchResort(place) {
        return fetch('/embed/' + resortOf(place.search) + '.json').then(function (r) {
            return r.ok ? r.json() : (r.status === 404 ? null : { failed: true });
        }).catch(function () { return { failed: true }; }).then(function (d) {
            return d && d.failed ? Object.assign(d, nameOf(place)) : d;
        });
    }
    // What we know of a saved place before its data is in: "Camelback Resort, PA".
    function nameOf(place) {
        var m = /^(.*), ([^,]+)$/.exec(place.label || '') || [null, place.label || resortOf(place.search), ''];
        return { slug: resortOf(place.search), name: m[1], state: m[2], url: '/resorts/' + resortOf(place.search) };
    }

    // ---- Your resorts (home page) ------------------------------------------------------
    // A visitor's own resorts come first: the saved ones, then the ones they keep checking (with Save and "Not this
    // one"). Each with its next days' "Should I go?" ratings and the first reason, new snow in the next 48 hours and
    // the snowmaking answer now. home-guide.htm keeps room for them before paint.
    function initMyHome() {
        var card = document.querySelector('[data-my-home]');
        if (!card) {
            return;
        }
        var list = card.querySelector('[data-my-home-list]');
        var says = card.querySelector('[data-my-home-says]');
        // Every one of them (up to MAX_FAVORITES saved), sorted, then the top SHOWN.
        var SHOWN = 6;
        function places() {
            return favorites().filter(function (f) { return resortOf(f.search); }).slice(0, MAX_FAVORITES)
                .concat(oftenResorts().map(function (r) { return { label: r.label, search: r.search, often: true }; }));
        }
        var first = places();
        if (!first.length) {
            card.hidden = true;
            return;
        }
        var el = CTMS.kit.el;
        function both(value, className) {
            return appendUnits(el('span', className || ''), value.f, value.c);
        }
        function nameCell(d, drive) {
            var name = el('span', 'my-home__name');
            var link = el('a', '', d.name);
            link.href = d.url;
            name.appendChild(link);
            var dist = distanceLabel(resortDistance(d, drive));
            name.appendChild(el('span', 'top-list__state', ' ' + stateLabel(d.state) + (dist ? '\u00a0·\u00a0' + dist : '')));
            return name;
        }
        // The head: the title, then "Sort by" (with more than one resort).
        var render = function () {}; // (nothing to draw until the data is in)
        var focusAt = -1; // the row to carry on from, after one of its buttons went
        if (first.length > 1) {
            var title = card.querySelector('.section-title');
            var head = el('div', 'my-home__head');
            title.parentNode.insertBefore(head, title);
            head.appendChild(title);
            head.appendChild(sortMenu(function () { render(); }));
        }
        // Their names straight away, in the room kept for them.
        first.slice(0, SHOWN).forEach(function (place) {
            var li = el('li', 'my-home__row');
            li.appendChild(nameCell(nameOf(place), null));
            li.appendChild(el('span', 'my-home__verdict')).appendChild(el('span', 'my-home__why my-home__why--only', 'Checking the forecast'));
            list.appendChild(li);
        });
        card.hidden = false;

        Promise.all(first.map(fetchResort)).then(function (fetched) {
            var rows = fetched.map(function (d, i) { return d ? Object.assign(d, { _order: i, _place: first[i] }) : null; }).filter(Boolean);
            track('your_resorts', { saved: first.filter(function (p) { return !p.often; }).length, often: first.filter(function (p) { return p.often; }).length });
            render = function () {
                // Only the ones still theirs: one they've said no to, or cleared, goes.
                var now = places();
                rows = rows.filter(function (d) {
                    var place = now.filter(function (p) { return p.search === d._place.search; })[0];
                    d._often = !!(place && place.often);
                    return !!place;
                });
                card.hidden = !rows.length;
                driveMinutes().then(function (drive) {
                    draw(sortResorts(rows, resortSort(), drive).slice(0, SHOWN), drive);
                    var row = focusAt < 0 ? null : list.children[Math.min(focusAt, list.children.length - 1)];
                    focusAt = -1;
                    if (row) {
                        row.querySelector('a').focus({ preventScroll: true });
                    }
                });
            };
            render();
            ['ctms:near', 'ctms:units', 'ctms:places'].forEach(function (name) { document.addEventListener(name, render); });
            // Save and "Not this one", on a hill they keep checking.
            list.addEventListener('click', function (event) {
                var button = event.target.closest('[data-often]');
                if (!button) {
                    return;
                }
                var li = button.closest('li');
                var d = rows.filter(function (r) { return r.slug === button.getAttribute('data-slug'); })[0];
                focusAt = Array.prototype.indexOf.call(list.children, li);
                if (button.getAttribute('data-often') === 'save') {
                    var wrong = savePlace({ label: d._place.label, search: d._place.search }, 'often');
                    if (wrong) {
                        focusAt = -1;
                        li.querySelector('.my-home__often').textContent = wrong;
                    }
                    says.textContent = wrong || d.name + ' is saved.';
                } else {
                    suggest(d._place.search, false);
                    track('often_dismissed');
                    says.textContent = "We won't suggest " + d.name + ' again.';
                    placesChanged();
                }
            });
        });
        function draw(rows, drive) {
            list.textContent = '';
            // (The room kept before paint was for these: from here the rows make their own.)
            card.style.removeProperty('--rows');
            card.style.removeProperty('--often');
            rows.forEach(function (d) {
                var li = el('li', 'my-home__row');
                li.appendChild(nameCell(d, drive));

                var verdict = el('span', 'my-home__verdict');
                if (d.verdict) {
                    // The next three days ("Sat Good"), each with the key's swatch (the pass card's
                    // bar in miniature: its colour and height), then the first day's reason.
                    (d.verdict.days || [{ short: '', rating: d.verdict.rating, ratingLabel: d.verdict.ratingLabel }]).slice(0, 3).forEach(function (day) {
                        var pill = el('span', 'verdict-pill verdict-pill--sm my-home__pill');
                        pill.setAttribute('data-rating', day.rating);
                        var swatch = el('span', 'rating-key__cell');
                        swatch.setAttribute('aria-hidden', 'true');
                        swatch.appendChild(ratingBar(day.rating, day.early));
                        pill.appendChild(swatch);
                        pill.appendChild(document.createTextNode((day.short ? day.short + ' ' : '') + (day.rating === 'powder' ? 'Powder' : day.ratingLabel) + (day.check ? '?' : '')));
                        if (day.check) {
                            pill.title = CHECK_OPEN;
                        }
                        verdict.appendChild(pill);
                    });
                    var why = el('span', 'my-home__why');
                    why.appendChild(el('span', 'my-home__day', d.verdict.name + ': '));
                    if (d.verdict.reason) {
                        why.appendChild(both(d.verdict.reason));
                    }
                    verdict.appendChild(why);
                } else {
                    verdict.appendChild(el('span', 'my-home__why my-home__why--only', d.failed ? "We couldn't load this one just now. Try again in a minute." : (d.fresh ? 'No rating yet' : 'Forecast updating')));
                }
                li.appendChild(verdict);

                // The answer and the 48-hour snow as two columns, so both line up down the list.
                var facts = el('span', 'my-home__facts');
                var snow = el('span', 'my-home__snow');
                if (d.fresh) {
                    var answer = el('strong', 'state-table__answer', d.answer.toUpperCase());
                    answer.setAttribute('data-answer', d.answer);
                    answer.title = d.natural ? 'No snowmaking here: natural snow only' : (d.answer === 'yes' ? 'Cold enough to make snow now' : 'Too warm to make snow now');
                    facts.appendChild(answer);
                    if (d.snow48) {
                        snow.appendChild(both(d.snow48));
                        snow.appendChild(document.createTextNode(' in 48 h'));
                    }
                }
                facts.appendChild(snow);
                li.appendChild(facts);

                if (d._often) {
                    var often = el('span', 'my-home__often', 'You check this often');
                    [['save', 'Save', 'Save ' + d.name], ['no', 'Not this one', 'Not this one: stop suggesting ' + d.name]].forEach(function (b) {
                        var button = el('button', 'text-button', b[1]);
                        button.type = 'button';
                        button.setAttribute('data-often', b[0]);
                        button.setAttribute('data-slug', d.slug);
                        button.setAttribute('aria-label', b[2]);
                        often.appendChild(button);
                    });
                    li.appendChild(often);
                }
                list.appendChild(li);
            });
        }
    }

    // ---- My resorts (/my-resorts) -------------------------------------------------------
    // Saved and recent resorts from this browser, each drawn from the widget's data
    // (/embed/{slug}.json): the answer now, whether it's open, the visitor's own pass, 48 hours and 7 days.

    function initMyResorts() {
        var root = document.getElementById('myResorts');
        if (!root) {
            return;
        }
        var el = CTMS.kit.el;
        var isResort = function (p) { return resortOf(p.search); };
        var saved = favorites().filter(isResort);
        var recent = recents().filter(function (r) { return isResort(r) && !isFavorite(r.search); });
        var drawn = {}; // each resort's data, by slug

        // Both unit systems, so the header's °F/°C toggle applies.
        function both(value) {
            return appendUnits(el('span'), value.f, value.c);
        }
        // Dates in the next seven days by name: "Sat", "Sat and Sun", "Sat to Tue".
        function dayNames(dates) {
            var at = function (d) { return new Date(d + 'T12:00:00'); };
            var names = dates.map(function (d) { return at(d).toLocaleDateString('en-US', { weekday: 'short' }); });
            var run = dates.length > 2 && Math.round((at(dates[dates.length - 1]) - at(dates[0])) / 864e5) === dates.length - 1;
            return run ? names[0] + ' to ' + names[names.length - 1] : (names.length > 1 ? names.slice(0, -1).join(', ') + ' and ' : '') + names[names.length - 1];
        }
        // The visitor's own passes here, and the days none of them works. Worked out in the browser: nothing is sent.
        function passesAt(d) {
            var mine = myPasses().filter(function (id) { return d.passes && d.passes[id]; }).map(function (id) { return d.passes[id]; });
            return {
                mine: mine,
                out: function (date) { return mine.length > 0 && mine.every(function (p) { return p.blackedOut.concat(p.notValid).indexOf(date) !== -1; }); }
            };
        }
        function fact(facts, name) {
            facts.appendChild(el('dt', '', name));
            return facts.appendChild(el('dd'));
        }
        function dash(node, words) {
            node.appendChild(el('span', '', '–')).setAttribute('aria-hidden', 'true');
            node.appendChild(el('span', 'visually-hidden', words));
        }

        function fill(article, d, isSaved, drive) {
            var title = el('h3', 'my-card__name');
            var link = el('a', '', d.name);
            link.href = d.url;
            title.appendChild(link);
            var dist = distanceLabel(resortDistance(d, drive));
            title.appendChild(el('span', 'top-list__state', ' ' + stateLabel(d.state) + (dist ? '\u00a0·\u00a0' + dist : '')));
            article.appendChild(title);

            var answer = el('p', 'my-card__answer');
            if (d.fresh) {
                answer.appendChild(el('strong', 'state-table__answer', d.answer.toUpperCase())).setAttribute('data-answer', d.answer);
                if (d.wetBulb) {
                    answer.appendChild(document.createTextNode(' '));
                    answer.appendChild(both(d.wetBulb));
                    answer.appendChild(document.createTextNode(' wet-bulb now'));
                }
            } else {
                answer.textContent = d.failed ? "We couldn't load this one just now. Try again in a minute." : 'Forecast updating, check back soon';
            }
            article.appendChild(answer);

            if (!d.failed) {
                var stats = el('p', 'my-card__stats');
                if (d.snow48) {
                    stats.appendChild(both(d.snow48));
                    stats.appendChild(document.createTextNode(' new snow · '));
                }
                stats.appendChild(document.createTextNode(d.natural ? 'natural snow only' : (d.snowmakingHours48 === null ? 'n/a' : d.snowmakingHours48 + ' h') + ' snowmaking'));
                if (!d.natural || d.snow48) {
                    stats.appendChild(el('span', 'my-card__when', 'in the next 48 hours'));
                }
                article.appendChild(stats);

                // Open today, in the words of the lists (partials/open-word.htm), and the lifts' hours.
                var facts = el('dl', 'my-card__facts');
                var open = fact(facts, 'Open today');
                var word = d.today && d.today.word;
                if (word) {
                    open.appendChild(el('span', 'open-word', word.replace('Should be', 'Should\u00a0be')))
                        .setAttribute('data-open', ['running', 'open'].indexOf(d.today.kind) !== -1 ? 'yes' : (['idle', 'maybe', 'shut', 'unsure'].indexOf(d.today.kind) !== -1 ? 'maybe' : 'no'));
                    if (d.lifts && d.lifts.open && !/ lifts$/.test(word)) {
                        open.appendChild(document.createTextNode(' · ' + d.lifts.open + ' of ' + d.lifts.total + ' lifts open now'));
                    }
                } else {
                    dash(open, 'not known');
                }
                var hours = fact(facts, 'Lifts today');
                if (d.today && d.today.hours) {
                    hours.textContent = d.today.hours.replace(/ (AM|PM)/g, '\u00a0$1');
                } else {
                    dash(hours, d.today && ['shut', 'not-yet', 'closed'].indexOf(d.today.kind) !== -1 ? 'not running' : 'not known');
                }
                // Their pass here, and the days this week it doesn't work.
                var passes = passesAt(d);
                if (myPasses().length && d.passes) {
                    var pass = fact(facts, myPasses().length > 1 ? 'Your passes' : 'Your pass');
                    passes.mine.forEach(function (p) {
                        var line = el('span', 'my-card__pass');
                        line.appendChild(el('strong', '', shortPass(p.name)));
                        var off = [p.blackedOut.length ? 'blacked out ' + dayNames(p.blackedOut) : '', p.notValid.length ? 'not valid ' + dayNames(p.notValid) : ''].filter(Boolean).join(', ');
                        line.appendChild(document.createTextNode((p.days ? ', ' + p.days.toLowerCase().replace(/^((?:up to )?\d+) (days?)$/, '$1\u00a0$2 a season') : '') + ': '
                            + (off || (p.unstated ? 'blackout dates not stated' : 'no blackout dates this week'))));
                        pass.appendChild(line);
                    });
                    if (!passes.mine.length) {
                        var names = myPasses().map(function (id) { return shortPass(passName(id) || 'pass'); });
                        pass.textContent = 'Not on your ' + (names.length > 1 ? names.slice(0, -1).join(', ') + ' or ' : '') + names[names.length - 1];
                    }
                }
                article.appendChild(facts);

                if (d.daily && d.daily.length) {
                    var days = el('ol', 'my-card__days');
                    // Each day's "Should I go?" rating, where the resort has one.
                    var ratings = {};
                    ((d.verdict && d.verdict.days) || []).forEach(function (v) { ratings[v.date] = v; });
                    d.daily.forEach(function (day) {
                        var li = el('li');
                        li.appendChild(el('span', 'my-card__day', day.label));
                        var rated = ratings[day.date];
                        var out = passes.out(day.date);
                        if (rated || out) {
                            var dayBar = el('span', 'day-bar');
                            dayBar.appendChild(out ? ratingBar('closed') : ratingBar(rated.rating, rated.early));
                            li.appendChild(dayBar);
                            var words = (rated ? rated.ratingLabel + (rated.early ? ' (early look)' : '') + (rated.check ? '. ' + CHECK_OPEN : '') : '');
                            words = out ? (passes.mine.length > 1 ? 'Not covered by any pass you have' : 'Not covered by your pass') : words;
                            li.appendChild(el('span', 'visually-hidden', words));
                            li.title = (rated ? rated.name : day.label) + ': ' + words;
                            if (rated && rated.check && !out) {
                                li.firstChild.textContent += '?';
                            }
                        }
                        li.appendChild(day.snow ? both(day.snow) : el('span', 'my-card__none', '–'));
                        li.appendChild(el('span', 'my-card__sm', day.smHours + ' h'));
                        li.className = out ? 'is-blacked' : (day.snowIn >= 0.1 ? 'is-snowy' : '');
                        days.appendChild(li);
                    });
                    article.appendChild(days);
                }
            }

            var foot = el('p', 'my-card__foot');
            if (!d.failed) {
                var email = el('a', '', 'Email me before good days');
                email.href = d.url + '#alerts-good';
                email.setAttribute('aria-label', 'Email me before good days at ' + d.name);
                foot.appendChild(email);
            }
            var button = el('button', 'text-button', isSaved ? 'Remove' : 'Save');
            button.type = 'button';
            button.setAttribute('data-card', isSaved ? 'remove' : 'save');
            button.setAttribute('aria-label', (isSaved ? 'Remove ' : 'Save ') + d.name);
            foot.appendChild(button);
            article.appendChild(foot);
        }

        var groups = ['saved', 'recent'].map(function (name) {
            var section = root.querySelector('[data-group="' + name + '"]');
            return { name: name, section: section, cards: section.querySelector('.my-resorts__cards') };
        });
        function article(container, slug) {
            var node = el('article', 'my-card');
            node.setAttribute('data-slug', slug);
            container.appendChild(node);
            return node;
        }
        // Once each resort's data is in: the saved ones in the chosen order (the same sort as the home card), then the recent ones.
        function render() {
            driveMinutes().then(function (drive) {
                groups.forEach(function (g) {
                    var mine = g.name === 'saved' ? saved : recent;
                    var rows = mine.map(function (p, i) {
                        var d = drawn[resortOf(p.search)];
                        return d ? Object.assign(d, { _order: i }) : null;
                    }).filter(Boolean);
                    g.cards.textContent = '';
                    (g.name === 'saved' ? sortResorts(rows, resortSort(), drive) : rows).forEach(function (d) {
                        fill(article(g.cards, d.slug), d, g.name === 'saved', drive);
                    });
                });
                tidy();
                var next = focusOn && root.querySelector('.my-card[data-slug="' + focusOn + '"] [data-card]');
                focusOn = '';
                if (next) {
                    next.focus();
                }
            });
        }
        var focusOn = ''; // the card a keyboard carries on from, after one goes
        // The empty note and the Compare link, now and after a resort is saved or removed.
        function tidy() {
            groups[0].section.hidden = !saved.length;
            groups[1].section.hidden = !recent.length;
            root.querySelector('.my-resorts__empty').hidden = !!(saved.length || recent.length);
            var all = saved.concat(recent).map(function (p) { return resortOf(p.search); }).slice(0, 4);
            var compare = root.querySelector('.my-resorts__compare');
            compare.hidden = all.length < 2;
            if (all.length > 1) {
                compare.querySelector('a').href = root.getAttribute('data-compare') + '?r=' + all.join(',');
            }
            var menu = root.querySelector('.resort-sort');
            if (menu) {
                menu.hidden = saved.length < 2;
            }
        }
        tidy();
        if (!saved.length && !recent.length) {
            return;
        }

        // Their names straight away, each card as tall as it will be.
        groups.forEach(function (g) {
            g.cards.textContent = ''; // (the page kept the room)
            (g.name === 'saved' ? saved : recent).forEach(function (p) {
                var d = nameOf(p);
                var node = article(g.cards, d.slug);
                node.classList.add('is-waiting');
                var title = el('h3', 'my-card__name');
                title.appendChild(el('a', '', d.name)).href = d.url;
                title.appendChild(el('span', 'top-list__state', ' ' + d.state));
                node.appendChild(title);
                node.appendChild(el('p', 'my-card__answer', 'Checking the forecast'));
            });
        });
        var heading = groups[0].section.querySelector('.section-title');
        var head = el('div', 'my-resorts__head');
        heading.parentNode.insertBefore(head, heading);
        head.appendChild(heading);
        head.appendChild(sortMenu(render));
        tidy();

        Promise.all(saved.concat(recent).map(fetchResort)).then(function (fetched) {
            var gone = function (p) { return drawn[resortOf(p.search)]; };
            fetched.filter(Boolean).forEach(function (d) { drawn[d.slug] = d; });
            // (One that's no longer on the site stays saved, and isn't shown.)
            saved = saved.filter(gone);
            recent = recent.filter(gone);
            render();
            ['ctms:units', 'ctms:near', 'ctms:pass'].forEach(function (name) {
                document.addEventListener(name, render);
            });
        });

        root.addEventListener('click', function (event) {
            var button = event.target.closest('[data-card]');
            if (!button) {
                return;
            }
            var node = button.closest('.my-card');
            var slug = node.getAttribute('data-slug');
            var place = saved.concat(recent).filter(function (p) { return resortOf(p.search) === slug; })[0];
            var others = function (p) { return p !== place; };
            if (button.getAttribute('data-card') === 'save') {
                var wrong = savePlace({ label: place.label, search: place.search }, 'recent');
                if (wrong) {
                    var said = node.querySelector('.my-card__wrong') || node.appendChild(el('p', 'my-card__wrong'));
                    said.setAttribute('role', 'alert');
                    said.textContent = wrong;
                    return;
                }
                recent = recent.filter(others);
                saved.unshift(place);
                focusOn = slug; // to where it went
            } else {
                var next = node.nextElementSibling || node.previousElementSibling;
                focusOn = next ? next.getAttribute('data-slug') : '';
                removePlace(place.search);
                saved = saved.filter(others);
            }
            render();
        });
    }

    // ---- Trip planner (/trip-planner) ----------------------------------------------
    // The location button fills in the visitor's location (rounded to about a kilometre);
    // typing a place or picking a state clears it.

    // A list of days (Today, Tomorrow, Tue 29…) moved to start from the visitor's own today:
    // before a place is picked, the server only knows the date in New York.
    function startFromToday(select) {
        Array.prototype.forEach.call(select.options, function (option, i) {
            var d = new Date();
            d.setHours(12, 0, 0, 0);
            d.setDate(d.getDate() + i);
            var pad = function (n) { return (n < 10 ? '0' : '') + n; };
            option.value = d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
            option.textContent = i === 0 ? 'Today' : (i === 1 ? 'Tomorrow' : d.toLocaleDateString('en-US', { weekday: 'short' }) + ' ' + d.getDate());
        });
    }

    function initTripPlanner() {
        var form = document.getElementById('tripForm');
        if (!form) {
            return;
        }
        // (Days in the address stay, also when its town wasn't found.)
        if (form.hasAttribute('data-own-days') && !/[?&]from=/.test(window.location.search)) {
            [form.elements.from, form.elements.to].forEach(startFromToday);
            // From 3 PM the lifts are about done, so the days start tomorrow (as on the server, by this clock).
            var first = new Date().getHours() >= 15 ? 1 : 0;
            [[form.elements.from, first], [form.elements.to, first + 2]].forEach(function (pair) {
                // (Not one the visitor picked, which Back brings back.)
                if (pair[0].options[pair[0].selectedIndex].defaultSelected) { pair[0].selectedIndex = pair[1]; }
            });
        }
        // The results follow the country switch, unless that would leave none: a first visit from
        // Sydney planning around Vancouver still sees Vancouver's resorts.
        var found = Array.prototype.slice.call(document.querySelectorAll('.trip-results > li[data-cc]'));
        var kept = found.filter(function (li) { return li.hasAttribute('data-cc-keep'); });
        function showFound() {
            var any = kept.length > 0 || found.some(function (li) { return ccShown(li.getAttribute('data-cc')); });
            found.forEach(function (li) {
                if (kept.indexOf(li) === -1) {
                    li.toggleAttribute('data-cc-keep', !any);
                }
            });
            // "Showing resorts in Japan" only when the switch is keeping some off the list.
            var hiding = found.some(function (li) { return !li.hasAttribute('data-cc-keep') && !ccShown(li.getAttribute('data-cc')); });
            document.querySelectorAll('.trip-page .country-note').forEach(function (note) { note.hidden = !hiding; });
        }
        if (found.length) {
            showFound();
            document.addEventListener('ctms:country', showFound);
        }
        var clearPoint = function () { form.elements.lat.value = ''; form.elements.lon.value = ''; };
        form.querySelector('[data-trip-locate]').addEventListener('click', function () {
            if (!navigator.geolocation) {
                return;
            }
            navigator.geolocation.getCurrentPosition(function (position) {
                form.elements.lat.value = position.coords.latitude.toFixed(2);
                form.elements.lon.value = position.coords.longitude.toFixed(2);
                form.elements.near.value = 'My location';
            }, function () { form.elements.near.focus(); }, { maximumAge: 600000, timeout: 10000 });
        });
        prefillNear(form, 'near');
        form.elements.near.addEventListener('input', function () { clearPoint(); form.elements.near.required = true; });
        // Near a place, or a whole state: only the one that's showing is asked for.
        var byState = form.querySelector('[name="trip_by"][value="state"]');
        var switches = form.querySelectorAll('[name="trip_by"]');
        var by = function () {
            var state = form.elements.state;
            state.required = byState.checked;
            if (!byState.checked) {
                var picked = state.value;
                state.value = ''; // (a state still picked behind the switch doesn't stop the saved place filling in)
                prefillNear(form, 'near');
                state.value = picked;
            }
            form.elements.near.required = !byState.checked && !form.elements.lat.value;
        };
        switches.forEach(function (radio) { radio.addEventListener('change', by); });
        // Back: the switch isn't the form's own (so it stays out of the address), so it goes back with it here.
        form.addEventListener('reset', function () {
            switches.forEach(function (radio) { radio.checked = radio.defaultChecked; });
            setTimeout(by, 0);
        });
        by();
        // "My location" isn't a place name to look up; the coordinates carry it.
        form.addEventListener('submit', function () {
            var near = form.elements.near;
            var typed = near.value;
            var fields = [form.elements.lat, form.elements.lon, near, form.elements.state, form.elements.pass, form.elements.vert];
            if (form.elements.lat.value) { near.value = ''; }
            var other = byState.checked ? fields.slice(0, 3) : [form.elements.state];
            fields.forEach(function (f) { f.disabled = !f.value || other.indexOf(f) !== -1; });
            // Usable again once the address is made: Back can bring this page out of memory as it is.
            setTimeout(function () {
                fields.forEach(function (f) { f.disabled = false; });
                near.value = typed;
            }, 0);
        });
    }

    // ---- Your season passes ---------------------------------------------------------
    // Up to MAX_PASSES pass products (ikon-base, indy-base) kept in this browser as
    // ctms.passes and set on <html data-pass="ikon-base indy-base"> before paint
    // (layout, which also moves an older single ctms.pass over). Pickers show the
    // saved passes as chips with an x, and an "Add a pass" list ([data-pass-choice]);
    // both are handled on the document, so pickers in a result a lookup re-rendered
    // work too.

    // ---- Your starting point ----------------------------------------------------------
    // Where the visitor travels from, for "Best on your passes" and to fill in the other
    // tools: ctms.near = {label, lat, lon} (rounded to about a mile) and ctms.radius (miles,
    // 0 for any distance), kept in this browser only. A typed place is looked up on our
    // server (data/place.json, posted, nothing kept).

    var NEAR_RADII = [50, 100, 150, 200, 300, 500];
    var NEAR_DEFAULT = 200;

    function myNear() {
        var near = store.get('ctms.near', null);
        return near && typeof near.lat === 'number' && typeof near.lon === 'number' && near.label ? near : null;
    }
    CTMS.myNear = myNear;

    function myRadius() {
        var radius = store.get('ctms.radius', null);
        return radius === 0 || NEAR_RADII.indexOf(radius) !== -1 ? radius : NEAR_DEFAULT;
    }

    // Drive time instead of miles: ctms.radiusUnit 'h', with ctms.hours (1 to 6; 0 for any).
    function myUnit() {
        return store.get('ctms.radiusUnit', 'mi') === 'h' ? 'h' : 'mi';
    }
    function myHours() {
        var h = store.get('ctms.hours', 3);
        return [0, 1, 2, 3, 4, 5, 6].indexOf(h) !== -1 ? h : 3;
    }
    function hoursText(h) {
        return h === 1 ? "an hour's drive" : h + " hours' drive";
    }
    // "2 h 40 min", "45 min".
    function driveText(minutes) {
        var h = Math.floor(minutes / 60);
        var m = minutes % 60;
        return h ? h + ' h' + (m ? ' ' + m + ' min' : '') : m + ' min';
    }
    // Is there a limit (not "any distance"), and the limit in words: "200 miles", "3 hours' drive".
    function hasLimit() {
        return myUnit() === 'h' ? myHours() > 0 : myRadius() > 0;
    }
    function limitText() {
        return myUnit() === 'h' ? hoursText(myHours()) : radiusText(myRadius());
    }
    function setDistance(unit, value) {
        store.set('ctms.radiusUnit', unit);
        store.set(unit === 'h' ? 'ctms.hours' : 'ctms.radius', value);
        document.dispatchEvent(new CustomEvent('ctms:near'));
    }

    function setNear(near, radius) {
        store.set('ctms.near', near ? {
            label: String(near.label).slice(0, 120),
            lat: Math.round(near.lat * 100) / 100,
            lon: Math.round(near.lon * 100) / 100
        } : null);
        if (radius !== undefined) {
            store.set('ctms.radius', radius);
        }
        document.dispatchEvent(new CustomEvent('ctms:near'));
    }

    // A distance in the visitor's units: "124 mi" or "200 km".
    function distanceText(miles) {
        return Math.round(units() === 'c' ? miles * 1.609344 : miles).toLocaleString('en-US') + (units() === 'c' ? ' km' : ' mi');
    }
    // A radius choice: "200 miles" or "320 km" (rounded to tens).
    function radiusText(miles) {
        return units() === 'c' ? Math.round(miles * 0.1609344) * 10 + ' km' : miles + ' miles';
    }

    // Distance choices in lists (<option data-mi="100">) in the visitor's units.
    function initDistanceOptions() {
        var show = function () {
            document.querySelectorAll('option[data-mi]').forEach(function (option) { option.textContent = radiusText(Number(option.getAttribute('data-mi'))); });
        };
        show();
        if (!initDistanceOptions.bound) {
            initDistanceOptions.bound = true;
            document.addEventListener('ctms:units', show);
        }
    }

    // Look up a typed place, or name the point from the browser's location. Resolves to
    // {label, lat, lon} or {error}.
    function findPlace(params) {
        return fetch('/data/place.json', { method: 'POST', body: new URLSearchParams(params) })
            .then(function (r) { return r.json(); })
            .catch(function () { return { error: "Something went wrong finding that place. Please try again." }; });
    }

    // Fill a tool's place (and its hidden lat/lon, and its distance) from the saved starting
    // point, when the visitor hasn't filled anything in. Never changes the saved one.
    // True when it filled them.
    function prefillNear(form, field) {
        var near = myNear();
        var input = form && form.elements[field];
        var el = form && form.elements;
        if (el && el.lat && !form.hasAttribute('data-lat')) {
            form.setAttribute('data-lat', el.lat.value); // as the page came, for Back
            form.setAttribute('data-lon', el.lon.value);
        }
        if (!near || !input || input.value || (el.lat && el.lat.value) || (el.state && el.state.value)) {
            return false;
        }
        input.value = near.label;
        if (el.lat && el.lon) {
            el.lat.value = near.lat.toFixed(2);
            el.lon.value = near.lon.toFixed(2);
        }
        form.setAttribute('data-point', near.label); // the name the point goes with
        form.setAttribute('data-filled', '');
        var select = el.radius && el.radius.options ? el.radius : null; // (the weekend email's card has no distance to pick)
        var radius = myRadius();
        if (select && myUnit() === 'h' && myHours() && select.querySelector('option[value="h' + myHours() + '"]')) {
            select.value = 'h' + myHours();
        } else if (select && radius) {
            var values = Array.prototype.map.call(select.options, function (o) { return parseInt(o.value, 10); }).filter(function (v) { return !isNaN(v); });
            var fits = values.filter(function (v) { return v <= radius; });
            select.value = String(fits.length ? fits[fits.length - 1] : values[0]);
        }
        return true;
    }

    var MAX_PASSES = 4;

    function myPasses() {
        var attr = document.documentElement.getAttribute('data-pass') || '';
        return attr ? attr.split(' ').filter(Boolean) : [];
    }
    CTMS.myPasses = myPasses;

    function myPass() {
        return myPasses()[0] || '';
    }
    CTMS.myPass = myPass;

    function passName(id) {
        var option = id ? document.querySelector('[data-pass-choice] option[value="' + id + '"], [data-trip-pass] option[value="' + id + '"]') : null;
        return option ? option.textContent : '';
    }

    // "Ikon Base Pass or Indy Base Pass", "A, B or C".
    function passList(ids, word) {
        var names = ids.map(function (id) { return passName(id) || 'pass'; });
        return names.length > 1 ? names.slice(0, -1).join(', ') + ' ' + (word || 'or') + ' ' + names[names.length - 1] : (names[0] || '');
    }

    function syncPassPickers() {
        var ids = myPasses();
        document.querySelectorAll('[data-pass-choice]').forEach(function (select) {
            var first = select.options[0];
            Array.prototype.forEach.call(select.options, function (option) {
                if (option.value) {
                    var saved = ids.indexOf(option.value) !== -1;
                    option.hidden = saved;
                    option.disabled = saved;
                }
            });
            select.value = '';
            select.disabled = ids.length >= MAX_PASSES;
            first.textContent = ids.length >= MAX_PASSES ? 'Up to ' + MAX_PASSES + ' passes' : (ids.length ? 'Add a pass' : 'Choose your pass');
            var picker = select.closest('.pass-picker');
            var chips = picker ? picker.querySelector('[data-pass-chips]') : null;
            if (!chips) {
                return;
            }
            chips.textContent = '';
            ids.forEach(function (id) {
                var chip = document.createElement('span');
                chip.className = 'pass-chip is-mine pass-chip--removable';
                chip.textContent = passName(id) || id;
                var remove = document.createElement('button');
                remove.type = 'button';
                remove.className = 'pass-chip__remove';
                remove.setAttribute('data-pass-remove', id);
                remove.setAttribute('aria-label', 'Remove ' + (passName(id) || id));
                remove.textContent = '×';
                chip.appendChild(remove);
                chips.appendChild(chip);
            });
            chips.hidden = !ids.length;
        });
    }

    function setPasses(ids) {
        var clean = [];
        (ids || []).forEach(function (id) {
            if (/^[a-z0-9-]{1,60}$/.test(id || '') && clean.indexOf(id) === -1 && clean.length < MAX_PASSES) {
                clean.push(id);
            }
        });
        // Each pass the visitor adds (the head script restores saved passes without coming here).
        var before = myPasses();
        clean.forEach(function (id) {
            if (before.indexOf(id) === -1) {
                track('pass_saved', { pass_id: id, pass_count: clean.length });
            }
        });
        if (clean.length) {
            document.documentElement.setAttribute('data-pass', clean.join(' '));
        } else {
            document.documentElement.removeAttribute('data-pass');
        }
        try {
            if (clean.length) { localStorage.setItem('ctms.passes', JSON.stringify(clean)); } else { localStorage.removeItem('ctms.passes'); }
            localStorage.removeItem('ctms.pass');
        } catch (e) {}
        syncPassPickers();
        document.dispatchEvent(new CustomEvent('ctms:pass'));
    }
    CTMS.setPasses = setPasses;

    // "Epic" for the Epic Pass; the Snow Pass keeps its whole name ("Snow" reads as the weather).
    function shortPass(name) {
        return name === 'Snow Pass' ? name : name.replace(/ Pass$/, '');
    }

    // The saved list, which another tab may have added to since this page loaded.
    function savedPasses() {
        try {
            var ids = JSON.parse(localStorage.getItem('ctms.passes'));
            return Array.isArray(ids) ? ids : [];
        } catch (e) {
            return myPasses();
        }
    }

    function addPass(id) {
        setPasses(savedPasses().concat([id]));
    }

    function removePass(id) {
        setPasses(savedPasses().filter(function (p) { return p !== id; }));
    }

    // Older callers: one pass replaces the list.
    CTMS.setPass = function (id) {
        setPasses(id ? [id] : []);
    };

    // A season strip (the same markup as partials/pass-strip.htm) from Passes::strip data.
    function buildStrip(strip) {
        var root = document.createElement('span');
        root.className = 'pass-strip';
        root.setAttribute('role', 'img');
        root.setAttribute('aria-label', strip.label);
        if (strip.from) {
            root.setAttribute('data-strip-from', strip.from);
            root.setAttribute('data-strip-days', strip.days);
        }
        if (strip.today !== null) {
            root.setAttribute('data-strip-today', strip.today);
        }
        var track = document.createElement('span');
        track.className = 'pass-strip__track';
        strip.segments.forEach(function (seg) {
            var s = document.createElement('span');
            s.className = 'pass-strip__seg' + (seg.past ? ' is-past' : '');
            s.style.left = seg.left + '%';
            s.style.width = seg.width + '%';
            s.setAttribute('data-label', seg.label);
            if (seg.note) {
                s.setAttribute('data-note', seg.note);
            }
            if (seg.past) {
                s.setAttribute('data-past', '');
            }
            track.appendChild(s);
        });
        if (strip.today !== null) {
            var t = document.createElement('span');
            t.className = 'pass-strip__today';
            t.style.left = strip.today + '%';
            track.appendChild(t);
        }
        root.appendChild(track);
        var months = document.createElement('span');
        months.className = 'pass-strip__months';
        months.setAttribute('aria-hidden', 'true');
        strip.months.forEach(function (m) {
            var label = document.createElement('span');
            label.style.left = m.left + '%';
            label.textContent = m.label;
            months.appendChild(label);
        });
        root.appendChild(months);
        return root;
    }

    // Season strips: hovering (or tapping) one shows what's under the pointer in a small
    // floating tip: a blackout run ("Blacked out Dec 26–30, at 39 of 50 resorts"), today,
    // or the plain date ("Jan 12, no blackout dates"), with a hairline marking the spot.
    // Segments are a few pixels wide, so the nearest one within 4px counts.

    function initStripTips() {
        var tip = null;
        var line = null;
        var current = null;
        function dayLabel(from, offset) {
            var p = from.split('-');
            return new Date(Date.UTC(+p[0], +p[1] - 1, +p[2] + offset))
                .toLocaleDateString('en-US', { month: 'short', day: 'numeric', timeZone: 'UTC' });
        }
        function hide() {
            if (tip) {
                tip.hidden = true;
            }
            if (line && line.parentNode) {
                line.parentNode.removeChild(line);
            }
            current = null;
        }
        function show(strip, clientX) {
            var track = strip.querySelector('.pass-strip__track');
            var rect = track ? track.getBoundingClientRect() : null;
            if (!rect || !rect.width) {
                return;
            }
            var pct = Math.max(0, Math.min(100, (clientX - rect.left) / rect.width * 100));
            var near = 4 / rect.width * 100;
            var from = strip.getAttribute('data-strip-from');
            var days = +strip.getAttribute('data-strip-days') || 0;
            var today = strip.getAttribute('data-strip-today');
            var best = null;
            var bestGap = Infinity;
            strip.querySelectorAll('.pass-strip__seg').forEach(function (seg) {
                var left = parseFloat(seg.style.left);
                var right = left + parseFloat(seg.style.width);
                var gap = pct < left ? left - pct : (pct > right ? pct - right : 0);
                if (gap <= near && gap < bestGap) {
                    best = seg;
                    bestGap = gap;
                }
            });
            var head;
            var detail;
            if (best) {
                head = 'Blacked out ' + best.getAttribute('data-label');
                detail = [best.getAttribute('data-note'), best.hasAttribute('data-past') ? 'already past' : null].filter(Boolean).join(', ');
            } else if (today !== null && Math.abs(pct - parseFloat(today)) <= near) {
                head = 'Today';
                detail = from ? dayLabel(from, Math.round(parseFloat(today) / 100 * days)) : '';
            } else if (from && days) {
                head = dayLabel(from, Math.min(days - 1, Math.floor(pct / 100 * days)));
                detail = 'No blackout dates';
            } else {
                hide();
                return;
            }
            if (!tip) {
                tip = document.createElement('div');
                tip.className = 'strip-tip';
                tip.setAttribute('aria-hidden', 'true');
                tip.innerHTML = '<strong></strong><span></span>';
                document.body.appendChild(tip);
                line = document.createElement('span');
                line.className = 'pass-strip__cursor';
            }
            tip.firstChild.textContent = head;
            tip.lastChild.textContent = detail;
            tip.lastChild.hidden = !detail;
            tip.hidden = false;
            var half = tip.offsetWidth / 2;
            tip.style.left = Math.max(8 + half, Math.min(window.innerWidth - 8 - half, clientX)) + 'px';
            tip.style.top = rect.top + 'px';
            line.style.left = pct + '%';
            if (line.parentNode !== track) {
                track.appendChild(line);
            }
            current = strip;
        }
        document.addEventListener('pointermove', function (e) {
            var strip = e.target.closest ? e.target.closest('.pass-strip') : null;
            if (strip) {
                show(strip, e.clientX);
            } else if (current) {
                hide();
            }
        });
        document.addEventListener('pointerdown', function (e) {
            var strip = e.target.closest ? e.target.closest('.pass-strip') : null;
            if (strip) {
                show(strip, e.clientX);
            } else if (current) {
                hide();
            }
        });
        window.addEventListener('scroll', function () {
            if (current) {
                hide();
            }
        }, { passive: true, capture: true });
    }

    // Resort pages: the visitor's passes in lines under the answer and in the passes
    // section, from the result's passAccess JSON (product id => days, blackout dates):
    // a line for each saved pass that covers the resort, then one for those that don't.
    function renderPassLines() {
        var ids = myPasses();
        var data = readJson('passAccess') || {};
        var on = ids.filter(function (id) { return data[id]; });
        var off = ids.filter(function (id) { return !data[id]; });
        document.querySelectorAll('[data-pass-chip]').forEach(function (chip) {
            chip.classList.toggle('is-mine', ids.indexOf(chip.getAttribute('data-pass-chip')) !== -1);
        });
        document.querySelectorAll('[data-pass-strip]').forEach(function (holder) {
            holder.textContent = '';
            var withDates = on.filter(function (id) { return data[id].strip && data[id].strip.segments.length; });
            withDates.forEach(function (id) {
                var item = document.createElement('span');
                item.className = 'pass-mine__strip-item';
                if (on.length > 1) {
                    var caption = document.createElement('span');
                    caption.className = 'pass-mine__strip-name';
                    caption.textContent = data[id].name;
                    item.appendChild(caption);
                }
                item.appendChild(buildStrip(data[id].strip));
                holder.appendChild(item);
            });
            holder.hidden = !withDates.length;
        });
        document.querySelectorAll('[data-pass-line]').forEach(function (line) {
            line.textContent = '';
            line.hidden = !ids.length;
            line.classList.toggle('is-off', ids.length > 0 && !on.length);
            on.forEach(function (id) {
                var a = data[id];
                var item = document.createElement('span');
                item.className = 'pass-line';
                var lead = document.createElement('strong');
                lead.textContent = 'On your ' + a.name;
                item.appendChild(lead);
                var bits = [a.days || 'Included'];
                bits.push(a.blackouts ? 'Blacked out ' + a.blackouts : (a.hadBlackouts ? 'No blackout dates left' : (a.unstated ? 'Blackout dates not stated' : 'No blackout dates')));
                if (a.notes) {
                    bits.push(a.notes.replace(/\.$/, ''));
                }
                item.appendChild(document.createTextNode(' · ' + bits.join(' · ')));
                line.appendChild(item);
            });
            if (off.length) {
                var rest = document.createElement('span');
                rest.className = 'pass-line' + (on.length ? ' pass-line--off' : '');
                var text = 'Not on your ' + passList(off) + '.';
                if (on.length) {
                    rest.textContent = text;
                } else {
                    var strong = document.createElement('strong');
                    strong.textContent = text;
                    rest.appendChild(strong);
                }
                line.appendChild(rest);
            }
        });
        // Why a day is out on some passes: blacked out, or not valid (a midweek pass at the weekend).
        function whyOut(ids, date) {
            var off = ids.filter(function (id) {
                return (data[id].ranges || []).every(function (r) { return date < r[0] || date > r[1] || r[2]; });
            });
            return (off.length === ids.length ? 'Not valid on your ' : (off.length ? 'Not covered by your ' : 'Blacked out on your ')) + passList(ids);
        }
        // "Should I go?": the days every saved pass that covers the resort is blacked out.
        document.querySelectorAll('[data-verdict-pass]').forEach(function (line) {
            var tile = line.closest('.verdict-day');
            var date = tile ? tile.getAttribute('data-date') : '';
            var out = on.filter(function (id) {
                return (data[id].ranges || []).some(function (r) { return date >= r[0] && date <= r[1]; });
            });
            var fine = on.filter(function (id) { return out.indexOf(id) === -1; });
            tile.classList.toggle('is-blacked-out', out.length > 0 && !fine.length);
            line.hidden = !out.length;
            line.textContent = !out.length ? '' : whyOut(out, date) + (fine.length ? '; fine on your ' + passList(fine) : '');
        });
        // The line that names the best day says so too.
        var best = document.querySelector('.verdict__summary[data-date]');
        if (best) {
            var tile = document.querySelector('.verdict-day.is-blacked-out[data-date="' + best.getAttribute('data-date') + '"]');
            var word = best.querySelector('.verdict__summary-pass');
            if (tile && !word) {
                word = document.createElement('span');
                word.className = 'verdict__summary-pass';
                best.appendChild(word);
            }
            if (word) {
                word.textContent = tile ? ' (not on your pass that day)' : '';
            }
        }
        // The early-look days: hatched when every saved pass that covers the resort is blacked out.
        document.querySelectorAll('[data-verdict-later] li[data-date]').forEach(function (cell) {
            var date = cell.getAttribute('data-date');
            var out = on.filter(function (id) {
                return (data[id].ranges || []).some(function (r) { return date >= r[0] && date <= r[1]; });
            });
            var blacked = out.length > 0 && out.length === on.length;
            cell.classList.toggle('is-hatched', blacked);
            cell.title = cell.title.replace(/ · (Blacked out|Not valid|Not covered) .*$/, '') + (blacked ? ' · ' + whyOut(out, date) : '');
            // In words too: phones have no hover, and screen readers may skip it.
            var words = cell.querySelector('.verdict__later-pass');
            if (blacked && !words) {
                words = document.createElement('span');
                words.className = 'verdict__later-why verdict__later-pass';
                (cell.querySelector('.verdict__later-text') || cell).appendChild(words);
            }
            if (words) {
                words.textContent = blacked ? whyOut(out, date) : '';
                words.hidden = !blacked;
            }
        });
    }

    // "Best on your pass" (home and forecast boards): the pass's resorts with the most
    // new snow, then snowmaking (passes/best.json), after the country switch.
    function initPassBest() {
        var cards = Array.prototype.slice.call(document.querySelectorAll('[data-pass-best]'));
        if (!cards.length) {
            return;
        }
        var requests = {};
        var editing = false;
        // Up to SHOW_MAX resorts; one row of tiles shows (three in a list) until "View more".
        var SHOW_MAX = 12;
        var expanded = false;
        // How many show folded: the tiles in one row of the grid, or three in a list.
        function foldedCount(list) {
            var style = getComputedStyle(list);
            return style.display === 'grid' ? Math.max(1, style.gridTemplateColumns.split(' ').filter(Boolean).length) : 3;
        }
        function applyMore(card) {
            var list = card.querySelector('[data-pass-best-list]');
            var items = Array.prototype.slice.call(list.children);
            var n = foldedCount(list);
            var more = card.querySelector('.pass-best__more');
            if (!more) {
                more = el('button', 'pass-best__more');
                more.type = 'button';
                list.id = list.id || 'passBestList';
                more.setAttribute('aria-controls', list.id);
                list.insertAdjacentElement('afterend', more);
            }
            items.forEach(function (li, i) { li.hidden = !expanded && i >= n; });
            more.hidden = items.length <= n;
            more.setAttribute('aria-expanded', expanded ? 'true' : 'false');
            more.textContent = expanded ? 'View less' : 'View more (' + (items.length - n) + ')';
        }
        document.addEventListener('click', function (event) {
            var button = event.target.closest && event.target.closest('.pass-best__more');
            if (!button) {
                return;
            }
            expanded = !expanded;
            track('pass_best_more', { expanded: expanded ? 1 : 0 });
            cards.forEach(applyMore);
            // Folding up: keep the card in view.
            if (!expanded) {
                button.closest('.pass-best').scrollIntoView({ block: 'nearest' });
            }
        });
        // The tiles in a row change with the width.
        var resizeTimer = null;
        window.addEventListener('resize', function () {
            clearTimeout(resizeTimer);
            resizeTimer = setTimeout(function () { cards.forEach(applyMore); }, 150);
        });
        // The window, in hours (168: the next 7 days), kept in this browser.
        var WINDOWS = [[24, '24 h', 'next 24 hours'], [48, '48 h', 'next 48 hours'], [72, '72 h', 'next 72 hours'], [168, '7 days', 'next 7 days']];
        function myWindow() {
            var w = store.get('ctms.window', 48);
            return [24, 48, 72, 168].indexOf(w) !== -1 ? w : 48;
        }
        // The window, starting point and distance as best.json takes them.
        function currentWhere() {
            var near = myNear();
            return '&window=' + myWindow() + (near ? '&lat=' + near.lat.toFixed(2) + '&lon=' + near.lon.toFixed(2) + '&radius=' + myRadius() + (myUnit() === 'h' ? '&unit=h&hours=' + myHours() : '') : '');
        }
        function windowSwitch() {
            var group = el('div', 'seg-toggle pass-best__window');
            group.setAttribute('role', 'group');
            group.setAttribute('aria-label', 'How far ahead');
            WINDOWS.forEach(function (w) {
                var button = el('button', '', w[1]);
                button.type = 'button';
                button.setAttribute('data-pass-window', String(w[0]));
                button.setAttribute('aria-pressed', w[0] === myWindow() ? 'true' : 'false');
                group.appendChild(button);
            });
            return group;
        }
        // A resort's days in the window: pills ("Sat Good") up to three days, a line for the week.
        function dayStrip(days, blackouts) {
            if (!days || !days.length) {
                return null;
            }
            var blackedTitle = 'Blacked out on your pass' + (blackouts && blackouts.length ? ': ' + blackouts.join(', ') : '');
            // A bar a day across the card, the same for every window (1, 2, 3 or 7 days): taller for a
            // better day (Poor, Fair, Good, Powder) in the rating's colour, paler for the early look,
            // hatched when the visitor's passes are blacked out; the day under each.
            var bars = el('ol', 'pass-best__week pass-best__strip');
            bars.style.gridTemplateColumns = 'repeat(' + days.length + ', minmax(0, 1fr))';
            bars.setAttribute('aria-label', 'Day ratings');
            days.forEach(function (d) {
                var li = el('li', d.blackedOut ? 'is-hatched' : '');
                li.title = d.name + ': ' + (d.blackedOut ? (d.notValid ? 'Not valid on your pass that day' : blackedTitle) : d.ratingLabel + (d.early ? ' (early look)' : '') + (d.check ? '. ' + CHECK_OPEN : ''));
                li.appendChild(d.blackedOut ? el('span') : ratingBar(d.rating, d.early));
                li.appendChild(el('span', 'pass-best__wd', d.short + (d.check && !d.blackedOut ? '?' : '')));
                li.appendChild(el('span', 'visually-hidden', d.blackedOut ? (d.notValid ? 'not valid on your pass' : 'blacked out') : d.ratingLabel + (d.early ? ', early look' : '') + (d.check ? '. ' + CHECK_OPEN : '')));
                bars.appendChild(li);
            });
            return bars;
        }
        var LOCATE_ICON = '<svg class="icon icon--locate" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="6.5"/><circle cx="12" cy="12" r="1.5"/><path d="M12 2v3.5M12 18.5V22M2 12h3.5M18.5 12H22"/></svg>';
        cards.forEach(function (card) {
            var empty = card.querySelector('[data-pass-best-empty]');
            empty.setAttribute('data-default', empty.textContent);
        });

        function el(tag, className, text) {
            var node = document.createElement(tag);
            if (className) {
                node.className = className;
            }
            if (text) {
                node.textContent = text;
            }
            return node;
        }
        function linkButton(text, action) {
            var button = el('button', 'pass-best__link', text);
            button.type = 'button';
            button.setAttribute('data-near', action);
            return button;
        }

        // The line under the title: where from and how far, or the form to set it.
        function nearLine(card) {
            var line = card.querySelector('.pass-best__near');
            if (!line) {
                line = el('div', 'pass-best__near');
                card.querySelector('.pass-best__head').insertAdjacentElement('afterend', line);
            }
            line.textContent = '';
            var near = myNear();
            if (!editing) {
                line.appendChild(windowSwitch());
            }
            if (editing) {
                var form = el('form', 'pass-best__place');
                form.setAttribute('novalidate', '');
                var group = el('div', 'input-group input-group-sm');
                var locate = el('button', 'btn btn-outline-secondary');
                locate.type = 'button';
                locate.title = 'Use my location';
                locate.setAttribute('aria-label', 'Use my location');
                locate.setAttribute('data-near', 'locate');
                locate.innerHTML = LOCATE_ICON;
                var input = el('input', 'form-control');
                input.type = 'text';
                input.name = 'q';
                input.maxLength = 120;
                input.placeholder = 'Town, zip code or ski resort';
                input.setAttribute('aria-label', 'Where you start from: town, zip code or ski resort');
                // A place, not an account field: keep password managers' pop-ups off it.
                input.autocomplete = 'off';
                input.setAttribute('data-1p-ignore', '');
                input.setAttribute('data-lpignore', 'true');
                input.setAttribute('data-bwignore', '');
                var set = el('button', 'btn btn-primary', 'Set');
                set.type = 'submit';
                group.appendChild(locate);
                group.appendChild(input);
                group.appendChild(set);
                form.appendChild(group);
                form.appendChild(linkButton('Cancel', 'cancel'));
                if (near) {
                    form.appendChild(linkButton('Forget it', 'clear'));
                }
                var error = el('p', 'pass-best__place-error');
                error.setAttribute('role', 'alert');
                error.hidden = true;
                form.appendChild(error);
                line.appendChild(form);
                return;
            }
            // "· Change" stays together when the line wraps.
            function then(text) {
                var tail = el('span', 'pass-best__then', '· ');
                tail.appendChild(linkButton(text, 'edit'));
                return tail;
            }
            if (!near) {
                var anywhere = el('span', '', 'Anywhere ');
                anywhere.appendChild(then('Set where you start from'));
                line.appendChild(anywhere);
                return;
            }
            // One menu: distances in miles (km for °C), or drive times.
            var select = el('select', 'form-select form-select-sm');
            select.setAttribute('aria-label', 'How far you will travel');
            select.setAttribute('data-near-radius', '');
            var byMiles = document.createElement('optgroup');
            byMiles.label = units() === 'c' ? 'Distance' : 'Miles';
            NEAR_RADII.forEach(function (miles) {
                var option = el('option', '', 'Within ' + radiusText(miles));
                option.value = String(miles);
                byMiles.appendChild(option);
            });
            var byDrive = document.createElement('optgroup');
            byDrive.label = 'Drive time';
            [1, 2, 3, 4, 5, 6].forEach(function (h) {
                var option = el('option', '', 'Within ' + hoursText(h));
                option.value = 'h' + h;
                byDrive.appendChild(option);
            });
            var any = el('option', '', 'Any distance');
            any.value = '0';
            select.appendChild(byMiles);
            select.appendChild(byDrive);
            select.appendChild(any);
            select.value = !hasLimit() ? '0' : (myUnit() === 'h' ? 'h' + myHours() : String(myRadius()));
            line.appendChild(select);
            var from = el('span', '', hasLimit() ? 'of ' : 'from ');
            from.appendChild(el('strong', '', near.label));
            from.appendChild(document.createTextNode(' '));
            from.appendChild(then('Change'));
            line.appendChild(from);
        }

        function save(place, method) {
            if (place.error) {
                cards.forEach(function (card) {
                    var error = card.querySelector('.pass-best__place-error');
                    if (error) {
                        error.textContent = place.error;
                        error.hidden = false;
                    }
                });
                return;
            }
            editing = false;
            track('location_saved', { method: method });
            setNear(place, myNear() ? myRadius() : NEAR_DEFAULT);
        }
        function busy(form, state) {
            Array.prototype.forEach.call(form.querySelectorAll('button, input'), function (f) { f.disabled = state; });
        }
        document.addEventListener('submit', function (event) {
            var form = event.target.closest && event.target.closest('.pass-best__place');
            if (!form) {
                return;
            }
            event.preventDefault();
            var q = form.elements.q.value.trim();
            if (!q) {
                form.elements.q.focus();
                return;
            }
            busy(form, true);
            findPlace({ q: q }).then(function (place) { busy(form, false); save(place, 'typed'); });
        });
        document.addEventListener('click', function (event) {
            var button = event.target.closest && event.target.closest('.pass-best [data-near]');
            if (!button) {
                return;
            }
            var action = button.getAttribute('data-near');
            if (action === 'edit' || action === 'cancel') {
                var card = button.closest('.pass-best');
                editing = action === 'edit';
                render();
                var focus = card.querySelector(editing ? '.pass-best__place input[name="q"]' : '.pass-best__near [data-near="edit"]');
                if (focus) {
                    focus.focus();
                }
            } else if (action === 'clear') {
                editing = false;
                setNear(null);
            } else if (action === 'locate' && navigator.geolocation) {
                var form = button.closest('form');
                busy(form, true);
                navigator.geolocation.getCurrentPosition(function (position) {
                    findPlace({ lat: position.coords.latitude.toFixed(2), lon: position.coords.longitude.toFixed(2) })
                        .then(function (place) { busy(form, false); save(place, 'device'); });
                }, function () {
                    busy(form, false);
                    form.elements.q.focus();
                }, { maximumAge: 600000, timeout: 10000 });
            } else if (action === 'wider') {
                var next = parseInt(button.getAttribute('data-radius'), 10);
                track('pass_best_distance', { radius: next, unit: myUnit() });
                setDistance(myUnit(), next);
            }
        });
        document.addEventListener('click', function (event) {
            var button = event.target.closest && event.target.closest('.pass-best [data-pass-window]');
            if (!button) {
                return;
            }
            var w = parseInt(button.getAttribute('data-pass-window'), 10);
            store.set('ctms.window', w);
            track('pass_best_window', { window: w });
            render();
        });
        document.addEventListener('change', function (event) {
            if (event.target.matches && event.target.matches('.pass-best [data-near-radius]')) {
                var value = event.target.value;
                var drive = value.charAt(0) === 'h';
                var amount = parseInt(drive ? value.slice(1) : value, 10) || 0;
                track('pass_best_distance', { radius: amount, unit: drive ? 'h' : 'mi' });
                // "Any distance" keeps the unit it was picked from.
                setDistance(drive ? 'h' : (amount ? 'mi' : myUnit()), amount);
            }
        });

        function snowSpan(label) {
            var outer = document.createElement('span');
            outer.className = 't';
            return appendUnits(outer, label.f, label.c);
        }
        var moveTo = null;
        function fill(data) {
            var c = country();
            var rows = data && data.rows ? data.rows.filter(function (r) { return ccShown(r.country); }).slice(0, SHOW_MAX) : [];
            var near = myNear();
            var radius = myRadius();
            var word = myPasses().length > 1 ? 'passes' : 'pass';
            cards.forEach(function (card) {
                var list = card.querySelector('[data-pass-best-list]');
                list.textContent = '';
                rows.forEach(function (r) {
                    var li = document.createElement('li');
                    var left = document.createElement('span');
                    var link = document.createElement('a');
                    link.href = r.url;
                    link.textContent = r.name;
                    left.appendChild(link);
                    var st = document.createElement('span');
                    // On its own line under the name, the same in every card.
                    st.className = 'top-list__state pass-best__where';
                    // A drive time stays on one line ("1 h 34 min drive").
                    // State, dot and distance stay together ("PA · 1 h 50 min drive").
                    st.textContent = (stateLabel(r.state) + (typeof r.driveMinutes === 'number' ? ' · ' + driveText(r.driveMinutes) + ' drive'
                        : (typeof r.distanceMi === 'number' ? ' · ' + distanceText(r.distanceMi) : ''))).replace(/ /g, '\u00a0');
                    left.appendChild(st);
                    var detail = document.createElement('span');
                    detail.className = 'top-list__detail';
                    // Live lifts first, where the resort publishes them.
                    var liftsOpen = r.lifts ? r.lifts.open + ' of ' + r.lifts.total + ' lifts open · ' : '';
                    // Blackouts show in the day boxes (hatched), not as a line of their own.
                    if (r.smHours) {
                        detail.textContent = liftsOpen + r.smHours + ' h of snowmaking';
                    } else {
                        detail.textContent = liftsOpen + (r.natural ? 'Natural snow only' : (r.canMakeSnow ? 'Can make snow now' : 'Too warm to make snow'));
                    }
                    // With more than one pass, which of them gets you in.
                    if (myPasses().length > 1 && r.on && r.on.length) {
                        var on = document.createElement('span');
                        on.className = 'pass-best__on';
                        on.textContent = 'On ' + r.on.map(shortPass).join(' or ');
                        detail.insertBefore(on, detail.firstChild);
                    }
                    left.appendChild(detail);
                    var strip = dayStrip(r.days, r.blackedOutSoon);
                    var amount = document.createElement('strong');
                    amount.className = 'pass-best__amount';
                    if (r.snowLabel) {
                        // "~": the week's snow includes the weather models' outlook after day 3.
                        if (r.rough) {
                            amount.appendChild(document.createTextNode('~'));
                        }
                        amount.appendChild(snowSpan(r.snowLabel));
                        // "+": NOAA's amounts stop before 72 hours; the total so far.
                        if (r.partial) {
                            amount.appendChild(document.createTextNode('+'));
                        }
                    } else {
                        amount.textContent = '–';
                    }
                    // What the number is, as on the trip planner.
                    amount.appendChild(el('small', '', 'new snow'));
                    li.appendChild(left);
                    li.appendChild(amount);
                    // The days run under both, across the card.
                    if (strip) {
                        li.appendChild(strip);
                    }
                    list.appendChild(li);
                });
                var empty = card.querySelector('[data-pass-best-empty]');
                empty.textContent = empty.getAttribute('data-default');
                var reach = near && hasLimit() ? ' within ' + limitText() + ' of ' + near.label : '';
                if (data && (reach || data.closedCount) && !data.rows.length) {
                    // Closed (for the season, in Australia's and New Zealand's summer): say so.
                    empty.textContent = data.closedCount
                        ? (data.closedCount < data.closedOf ? data.closedCount + ' of the ' + data.closedOf + ' resorts' : (data.closedCount === 1 ? 'The one resort' : (data.closedCount === 2 ? 'Both' : 'All ' + data.closedCount) + ' resorts')) + ' on your ' + word + reach + (data.closedCount === 1 ? ' is' : ' are') + (data.closedSouth ? ' closed for the season. ' : ' closed on those days. ') + (data.closedSouth ? "Australia's and New Zealand's resorts ski from about June to early October. " : '')
                        : data.withinCount
                        ? 'None of the ' + data.withinCount + ' resorts on your ' + word + ' within ' + limitText() + ' of ' + near.label + ' has a current forecast right now. '
                        : 'None of the resorts on your ' + word + ' is within ' + limitText() + ' of ' + near.label + '. ';
                    // Nothing within the distance: offer the next one out.
                    if (reach) {
                        var steps = myUnit() === 'h' ? [1, 2, 3, 4, 5, 6] : NEAR_RADII;
                        var now = myUnit() === 'h' ? myHours() : radius;
                        var wider = steps.filter(function (m) { return m > now; })[0] || 0;
                        var more = linkButton(wider ? 'Show within ' + (myUnit() === 'h' ? hoursText(wider) : radiusText(wider)) : 'Show any distance', 'wider');
                        more.setAttribute('data-radius', String(wider));
                        empty.appendChild(more);
                    }
                } else if (data && data.rows.length && !rows.length) {
                    // Resorts found, but none in the country the switch shows.
                    var names = { us: 'the US', ca: 'Canada', eu: 'Europe', at: 'Austria', ch: 'Switzerland', fr: 'France', it: 'Italy', jp: 'Japan', anz: 'Australia and New Zealand' };
                    var here = names[country()] || 'North America';
                    var within = near && hasLimit() ? ' within ' + limitText() + ' of ' + near.label : '';
                    empty.textContent = (data.notIn || []).some(ccShown)
                        ? "Forecasts for the resorts on your " + word + ' in ' + here + " aren't in yet. Check back within the hour. "
                        : (data.rows.length === 1 ? 'The one open resort on your ' + word + within + ' is outside ' : 'The open resorts on your ' + word + within + ' are all outside ') + here + '. ';
                    // One tap to where the best of them is.
                    var there = data.rows[0].country;
                    there = there === 'au' || there === 'nz' ? 'anz' : there;
                    if (names[there]) {
                        var go = el('button', 'pass-best__link', 'Show ' + names[there]);
                        go.type = 'button';
                        go.addEventListener('click', function () { moveTo = card; setCountry(there); });
                        empty.appendChild(go);
                    }
                }
                if (!data) {
                    empty.textContent = "We couldn't load your " + word + " just now. Try again in a minute.";
                }
                empty.hidden = rows.length > 0;
                // The button that brought these is gone: the keyboard goes on from the first resort.
                if (moveTo === card && rows.length) {
                    list.querySelector('a').focus();
                    moveTo = null;
                }
                // The week: say where its snow and later ratings come from.
                var note = card.querySelector('.pass-best__note');
                if (!note) {
                    note = el('p', 'pass-best__note', "After the third day, snow adds the weather models' outlook (marked ~), and the day ratings are an early look.");
                    list.insertAdjacentElement('afterend', note);
                }
                var notes = [];
                if (myWindow() === 168) {
                    notes.push("After the third day, snow adds the weather models' outlook (marked ~).");
                } else if (rows.some(function (r) { return r.partial; })) {
                    notes.push("Marked +: NOAA's snow amounts stop before 72 hours there, so that's the total so far.");
                }
                if (near && myUnit() === 'h' && data) {
                    notes.push(data.driveUnavailable
                        ? "Drive times aren't available this far from a town, so this is by miles."
                        : 'Drive times assume no traffic or snow, from OpenStreetMap road data.');
                }
                note.textContent = '';
                if (rows.some(function (r) { return r.days && r.days.length; })) {
                    note.appendChild(ratingKey(myWindow() === 168));
                }
                if (notes.length) {
                    note.appendChild(el('span', 'pass-best__notes', notes.join(' ')));
                }
                note.hidden = !rows.length || !note.childNodes.length;
                applyMore(card);
            });
        }
        function render() {
            var ids = myPasses();
            var key = ids.join(',');
            var near = myNear();
            var radius = myRadius();
            var where = currentWhere();
            var span = WINDOWS.filter(function (w) { return w[0] === myWindow(); })[0][2];
            cards.forEach(function (card) {
                nearLine(card);
                card.querySelectorAll('[data-pass-best-window]').forEach(function (t) { t.textContent = span; });
                var trip = card.querySelector('[data-pass-best-trip]');
                // The trip planner starts from the same place, when there's a distance to keep to.
                var tripWhere = near && hasLimit() ? '&near=' + encodeURIComponent(near.label) + '&lat=' + near.lat.toFixed(2) + '&lon=' + near.lon.toFixed(2) + '&radius=' + (myUnit() === 'h' ? 'h' + myHours() : radius) : '';
                trip.href = trip.href.split('?')[0] + (key ? '?pass=' + encodeURIComponent(key) + tripWhere : '');
                trip.textContent = 'Plan a trip on your ' + (ids.length > 1 ? 'passes' : 'pass') + ' →';
                card.querySelectorAll('[data-pass-best-name]').forEach(function (n) {
                    n.textContent = ids.length > 1 ? 'passes' : (passName(ids[0]) || 'pass');
                });
            });
            if (!key) {
                return;
            }
            // Posted, so the passes and the starting point stay out of the server's request logs.
            var url = 'product=' + encodeURIComponent(key) + where;
            requests[url] = requests[url] || fetch('/passes/best.json', { method: 'POST', body: new URLSearchParams(url) })
                .then(function (r) { return r.ok ? r.json() : null; })
                .catch(function () { return null; });
            requests[url].then(function (data) {
                if (!data) {
                    delete requests[url]; // so the next choice asks again
                }
                if (myPasses().join(',') === key && where === currentWhere()) {
                    fill(data);
                }
            });
        }
        render();
        document.addEventListener('ctms:pass', render);
        document.addEventListener('ctms:country', render);
        document.addEventListener('ctms:near', render);
        document.addEventListener('ctms:units', render);
    }

    // /passes: "Yours" on the visitor's own products (the comparison rows and the finder's
    // columns), and how many of the finder's resorts their passes cover.
    function renderYours() {
        var ids = myPasses();
        document.querySelectorAll('[data-yours]').forEach(function (tag) {
            var holder = tag.closest('[data-product]');
            tag.hidden = !holder || ids.indexOf(holder.getAttribute('data-product')) === -1;
        });
        var mine = document.querySelector('[data-finder-mine]');
        if (!mine) {
            return;
        }
        var rows = document.querySelectorAll('.pass-finder__grid tr[data-products]');
        mine.hidden = !ids.length || !rows.length;
        if (mine.hidden) {
            return;
        }
        var covered = 0;
        rows.forEach(function (row) {
            var products = row.getAttribute('data-products').split(' ');
            if (ids.some(function (id) { return products.indexOf(id) !== -1; })) {
                covered++;
            }
        });
        mine.textContent = (ids.length > 1 ? 'Your passes cover ' : 'Your ' + (passName(ids[0]) || 'pass') + ' covers ')
            + (covered ? covered + ' of these ' + rows.length + ' resorts.' : 'none of these resorts.');
    }

    function initPasses() {
        // A saved pass that's no longer one of ours (last season's): forgotten.
        var held = myPasses();
        var known = held.filter(passName);
        if (known.length !== held.length && document.querySelector('[data-pass-choice] option[value]:not([value=""])')) {
            setPasses(known);
        }
        syncPassPickers();
        renderPassLines();
        renderYours();
        document.addEventListener('ctms:pass', renderYours);
        document.addEventListener('change', function (event) {
            var select = event.target;
            if (select.matches && select.matches('[data-pass-choice]') && select.value) {
                addPass(select.value);
            }
            // The trip planner's own select (it has "Any resort"): with no pass saved yet,
            // one chosen there is saved; it never replaces passes already saved.
            if (select.matches && select.matches('[data-trip-pass]') && select.value && !myPasses().length && select.value.indexOf(',') === -1) {
                setPasses([select.value]);
            }
        });
        document.addEventListener('click', function (event) {
            var remove = event.target.closest ? event.target.closest('[data-pass-remove]') : null;
            if (remove) {
                removePass(remove.getAttribute('data-pass-remove'));
                return;
            }
            if (event.target.closest && event.target.closest('[data-pass-prompt-hide]')) {
                document.documentElement.setAttribute('data-pass-prompt', 'hidden');
                try { localStorage.setItem('ctms.passPrompt', 'hidden'); } catch (e) {}
            }
        });
        document.addEventListener('ctms:pass', renderPassLines);
        document.addEventListener('ctms:result', function () {
            syncPassPickers();
            renderPassLines();
        });
        // The trip planner's form: with more than one saved pass, a choice with
        // all of them; the form starts on the saved passes (not once a search has run).
        var trip = document.querySelector('[data-trip-pass]');
        var params = new URLSearchParams(window.location.search);
        var ids = myPasses().filter(function (id) { return trip && trip.querySelector('option[value="' + id + '"]'); });
        if (trip && ids.length > 1 && !trip.querySelector('[data-trip-mine]')) {
            var mine = document.createElement('option');
            mine.value = ids.join(',');
            mine.setAttribute('data-trip-mine', '');
            mine.textContent = ids.map(passName).map(shortPass).join(' + ');
            trip.options[0].insertAdjacentElement('afterend', mine);
        }
        if (trip && ids.length && !params.has('pass') && !params.has('near') && !params.has('state') && !params.has('lat')) {
            trip.value = ids.join(',');
            if (trip.selectedOptions[0]) {
                trip.selectedOptions[0].defaultSelected = true; // what the form goes back to
            }
        }
        initPassBest();
    }

    // ---- "Suggest a correction" on resort pages (Locations::onSuggestCorrection) ----
    // On the document, so the form in a result a lookup re-rendered works too.

    /**
     * Lost ski areas (R10): a map of closed areas (grey dots; those with a page link to it),
     * and on an area's page its old runs and lifts in muted colours.
     */
    function initLostMap() {
        var el = document.querySelector('[data-lost-map]');
        var pinsEl = document.querySelector('[data-lost-pins]');
        if (!el || !pinsEl) {
            return;
        }
        var pins = [];
        var terrainData = null;
        try {
            pins = JSON.parse(pinsEl.textContent);
            var t = document.querySelector('[data-lost-terrain]');
            terrainData = t ? JSON.parse(t.textContent) : null;
        } catch (e) {
            return;
        }
        function dot(withPage) {
            var d = document.createElement('span');
            d.className = 'lost-dot' + (withPage ? ' has-page' : '');
            return d;
        }
        var observer = new IntersectionObserver(function (entries) {
            if (!entries[0].isIntersecting) {
                return;
            }
            observer.disconnect();
            whenMapAllowed(el, draw);
        });
        function draw() {
            loadMaps()
                .then(function (maps) { return Promise.all([maps.importLibrary('maps'), maps.importLibrary('marker')]); })
                .then(function (libs) {
                    var map = new libs[0].Map(el, {
                        center: { lat: pins[0] ? pins[0].lat : 45, lng: pins[0] ? pins[0].lon : -95 },
                        zoom: terrainData ? 14 : 6,
                        mapId: meta('ctms-map-id') || 'DEMO_MAP_ID',
                        colorScheme: 'FOLLOW_SYSTEM',
                        mapTypeId: terrainData ? 'terrain' : 'roadmap',
                        gestureHandling: 'cooperative',
                        clickableIcons: false,
                        streetViewControl: false,
                        mapTypeControl: false,
                        fullscreenControl: true
                    });
                    var bounds = new google.maps.LatLngBounds();
                    // The page for every country (its pins say theirs) frames the one chosen in the switch.
                    var shown = function () { return pins.filter(function (p) { return p.c && ccShown(p.c); }); };
                    var here = shown();
                    (here.length ? here : pins).forEach(function (p) { bounds.extend({ lat: p.lat, lng: p.lon }); });
                    document.addEventListener('ctms:country', function () {
                        var chosen = shown();
                        if (chosen.length) {
                            var box = new google.maps.LatLngBounds();
                            chosen.forEach(function (p) { box.extend({ lat: p.lat, lng: p.lon }); });
                            map.fitBounds(box, 24);
                        }
                    });
                    pins.forEach(function (p) {
                        var position = { lat: p.lat, lng: p.lon };
                        if (terrainData) {
                            return;
                        }
                        var marker = new libs[1].AdvancedMarkerElement({ map: map, position: position, content: dot(!!p.u), title: p.n, gmpClickable: !!p.u });
                        if (p.u) {
                            marker.addListener('gmp-click', function () { window.location.href = p.u; });
                        }
                    });
                    if (terrainData) {
                        var line = function (points, style) {
                            var path = points.map(function (q) { var ll = { lat: q[1], lng: q[0] }; bounds.extend(ll); return ll; });
                            new libs[0].Polyline(Object.assign({ map: map, path: path, clickable: false }, style));
                        };
                        (terrainData.runs || []).forEach(function (r) {
                            (r.l || []).forEach(function (l) { line(l, { strokeColor: '#ffffff', strokeOpacity: 0.85, strokeWeight: 3 }); });
                        });
                        (terrainData.lifts || []).forEach(function (l) {
                            line(l.l, { strokeColor: '#0b0d10', strokeOpacity: 0, strokeWeight: 3, icons: [{ icon: { path: 'M 0,-1 0,1', strokeColor: '#c9cdd2', strokeOpacity: 1, strokeWeight: 3, scale: 2 }, offset: '0', repeat: '9px' }] });
                        });
                    }
                    if (pins.length > 1 || terrainData) {
                        map.fitBounds(bounds, 24);
                        // A single short run shouldn't fill the map: stop at about street level.
                        google.maps.event.addListenerOnce(map, 'idle', function () {
                            if (map.getZoom() > 15) {
                                map.setZoom(15);
                            }
                        });
                    }
                })
                .catch(function (e) {
                    el.classList.add('is-unavailable');
                    el.textContent = 'The map is unavailable right now.';
                    console.info(e.message);
                });
        }
        observer.observe(el);
    }

    // The analytics choice: the card (partials/privacy-choice.htm), "Privacy choices" in the footer
    // and the same two buttons on /privacy. The rules and the start and stop are in the layout.
    function initPrivacy() {
        var card = document.querySelector('[data-privacy-card]');
        if (!privacy || !card) {
            return;
        }
        var root = document.documentElement;
        var opener = null;
        function sync() {
            var on = privacy.allowed();
            var set = privacy.choice || !privacy.ask;
            document.querySelectorAll('[data-privacy-choice]').forEach(function (button) {
                button.setAttribute('aria-pressed', set && (button.getAttribute('data-privacy-choice') === 'yes') === on ? 'true' : 'false');
            });
            document.querySelectorAll('[data-privacy-now]').forEach(function (line) {
                line.textContent = 'Analytics is ' + (on ? 'on' : 'off') + ' in this browser now.';
                line.hidden = false;
            });
        }
        function close() {
            root.removeAttribute('data-privacy-ask');
            if (opener) {
                opener.focus();
                opener = null;
            }
        }
        document.addEventListener('click', function (event) {
            var target = event.target.closest ? event.target : null;
            var open = target && target.closest('[data-privacy-open]');
            var choice = target && target.closest('[data-privacy-choice]');
            if (open) {
                event.preventDefault();
                opener = open;
                sync();
                root.setAttribute('data-privacy-ask', '');
                card.focus();
            } else if (choice) {
                privacy.choice = choice.getAttribute('data-privacy-choice');
                privacy.ask = false;
                store.set('ctms.analytics', { v: privacy.choice, at: Date.now() });
                privacy.choice === 'yes' ? privacy.start() : privacy.stop();
                sync();
                close();
            }
        });
        document.addEventListener('keydown', function (event) {
            // Escape closes it only when they opened it: a first question stays until it's answered.
            if (event.key === 'Escape' && opener) {
                close();
            }
        });
        if (document.querySelector('.privacy-switch')) {
            sync();
            card.querySelector('[data-privacy-now]').hidden = privacy.ask;
        }
        // Answered in another tab, or on a later page before coming Back to this one: follow that answer.
        function reread() {
            var choice = privacy.read();
            if (choice && choice !== privacy.choice) {
                privacy.choice = choice;
                privacy.ask = false;
                choice === 'yes' ? privacy.start() : privacy.stop();
                sync();
                close();
            }
        }
        window.addEventListener('pageshow', function (event) {
            if (event.persisted) {
                reread();
                // Again in a moment: an answer given just before Back may still be on its way here.
                setTimeout(reread, 1000);
            }
        });
        window.addEventListener('storage', function (event) {
            if (event.key === 'ctms.analytics') {
                reread();
            }
        });
    }

    function initCorrections() {
        // "Something changed? Tell us": opens the form further up, on the right subject.
        document.addEventListener('click', function (event) {
            var link = event.target.closest && event.target.closest('[data-correct]');
            var box = link && document.getElementById('correction');
            if (!box) {
                return;
            }
            event.preventDefault();
            box.open = true;
            var form = box.querySelector('form');
            form.elements.field.value = link.getAttribute('data-correct');
            box.scrollIntoView({ block: 'center' });
            form.elements.message.focus({ preventScroll: true });
        });
        document.addEventListener('submit', function (event) {
            var form = event.target;
            if (!form.classList || !form.classList.contains('correction-form')) {
                return;
            }
            event.preventDefault();
            var message = form.querySelector('.correction-form__message');
            var show = function (text, ok) {
                message.textContent = text;
                message.hidden = false;
                message.classList.toggle('is-error', !ok);
            };
            var text = form.elements.message.value.trim();
            if (text.length < 5) {
                show("Please say what's wrong.", false);
                form.elements.message.focus();
                return;
            }
            if (!window.oc) {
                return;
            }
            var submit = form.querySelector('[type="submit"]');
            submit.disabled = true;
            oc.ajax('Locations::onSuggestCorrection', {
                data: {
                    resort: form.getAttribute('data-resort'),
                    field: form.elements.field.value,
                    message: text,
                    email: form.elements.email.value.trim(),
                    website: form.elements.website.value
                },
                successFunc: function (el, context, data) {
                    data = data || {};
                    show(data.message || 'Thanks!', !!data.ok);
                    if (data.ok) {
                        form.elements.message.value = '';
                        track('correction_suggested', { field: form.elements.field.value });
                    }
                },
                errorFunc: function () {
                    show('Something went wrong. Please try again.', false);
                    return false;
                },
                completeFunc: function () {
                    submit.disabled = false;
                }
            });
        });
    }

    // ---- Info tips (ⓘ) ----------------------------------------------------------
    // One open at a time, placed under its icon but kept inside the window;
    // a tap elsewhere, Escape or scrolling closes it. Handled on the document,
    // so tips in a result that a lookup re-rendered work too (bound to each
    // tip, those opened unplaced in the window's top-left corner).

    function initInfoTips() {
        function closeAll(except) {
            document.querySelectorAll('.info-tip[open]').forEach(function (tip) { if (tip !== except) { tip.open = false; } });
        }
        // toggle doesn't bubble, so it's caught on its way down.
        document.addEventListener('toggle', function (event) {
            var tip = event.target;
            if (!tip.classList || !tip.classList.contains('info-tip') || !tip.open) {
                return;
            }
            closeAll(tip);
            var icon = tip.querySelector('summary').getBoundingClientRect();
            var body = tip.querySelector('.info-tip__body');
            var width = body.offsetWidth;
            var left = Math.min(Math.max(icon.left + icon.width / 2 - width / 2, 8), window.innerWidth - width - 8);
            body.style.left = left + 'px';
            body.style.top = (icon.bottom + 6) + 'px';
        }, true);
        document.addEventListener('click', function (event) {
            if (!event.target.closest || !event.target.closest('.info-tip')) {
                closeAll(null);
            }
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                closeAll(null);
            }
        });
        // Fixed placement doesn't follow scrolling, so scrolling closes it.
        document.addEventListener('scroll', function () { closeAll(null); }, true);
        window.addEventListener('resize', function () { closeAll(null); });
    }

    // ---- Season pass page (/passes/ikon): product switch ---------------------------
    // The table holds every product's days and blackout dates; the buttons show one
    // product's (the links work without the script, as ?product=).

    function initPassProducts() {
        var table = document.querySelector('[data-pass-table]');
        var links = document.querySelectorAll('[data-pass-product]');
        var select = document.querySelector('[data-pass-select]');
        if (!table || (!links.length && !select)) {
            return;
        }
        function show(id) {
            table.setAttribute('data-product', id);
            links.forEach(function (link) {
                if (link.getAttribute('data-pass-product') === id) {
                    link.setAttribute('aria-current', 'page');
                } else {
                    link.removeAttribute('aria-current');
                }
            });
            table.querySelectorAll('tr[data-products]').forEach(function (row) {
                row.hidden = row.getAttribute('data-products').split(' ').indexOf(id) === -1;
            });
            table.querySelectorAll('[data-group-products]').forEach(function (row) {
                row.hidden = row.getAttribute('data-group-products').split(' ').indexOf(id) === -1;
            });
            table.querySelectorAll('[data-product]').forEach(function (cell) {
                if (cell !== table) {
                    cell.hidden = cell.getAttribute('data-product') !== id;
                }
            });
            document.dispatchEvent(new CustomEvent('ctms:pass-product', { detail: { id: id } }));
        }
        function choose(id) {
            show(id);
            var url = new URL(window.location.href);
            url.searchParams.set('product', id);
            url.hash = '';
            history.replaceState(history.state, '', url.pathname + url.search);
            shownPage = pageOf(window.location.href);
        }
        links.forEach(function (link) {
            link.addEventListener('click', function (event) {
                event.preventDefault();
                choose(link.getAttribute('data-pass-product'));
            });
        });
        if (select) {
            select.addEventListener('change', function () { choose(select.value); });
        }
        // With no product in the address, open on the visitor's own product from this pass.
        if (!new URLSearchParams(window.location.search).has('product')) {
            var mine = myPasses().filter(function (id) {
                return document.querySelector('[data-pass-product="' + id + '"]') || (select && select.querySelector('option[value="' + id + '"]'));
            })[0];
            if (mine && mine !== table.getAttribute('data-product')) {
                show(mine);
                if (select) {
                    select.value = mine;
                }
            }
        }
    }

    // ---- Pass finder (/passes): add resorts, near me, start from saved ---------------
    // The page does the work (?r=slug,slug); this submits on choosing a resort, fills in
    // the visitor's location (rounded to about a mile), offers their saved resorts, and
    // tidies the address to ?r= so it can be shared.

    function initPassFinder() {
        var root = document.querySelector('[data-pass-finder]');
        if (!root) {
            return;
        }
        var form = root.querySelector('[data-finder-form]');
        var add = root.querySelector('[data-finder-add]');
        // Near: the saved starting point, until they type another place. Picking a resort
        // to add doesn't also add the ones near it, unless they asked for those.
        var prefilled = prefillNear(form, 'near');
        form.elements.near.addEventListener('input', function () {
            prefilled = false;
            form.elements.lat.value = '';
            form.elements.lon.value = '';
        });
        if (add) {
            add.addEventListener('change', function () {
                if (add.value) {
                    if (form.elements.lat.value) {
                        form.elements.near.value = form.elements.lat.value = form.elements.lon.value = '';
                    }
                    form.submit();
                }
            });
        }
        var locate = root.querySelector('[data-finder-locate]');
        if (locate && navigator.geolocation) {
            locate.addEventListener('click', function () {
                navigator.geolocation.getCurrentPosition(function (position) {
                    form.elements.lat.value = position.coords.latitude.toFixed(2);
                    form.elements.lon.value = position.coords.longitude.toFixed(2);
                    form.elements.near.value = '';
                    form.submit();
                }, function () {
                    form.elements.near.focus();
                }, { maximumAge: 600000, timeout: 10000 });
            });
        }
        // The visitor's saved resorts (My resorts), when there are any and none are chosen yet.
        var saved = (store.get('ctms.favorites', []) || []).map(function (f) {
            var match = /[?&]resort=([a-z0-9-]+)/.exec(f.search || '');
            return match ? match[1] : null;
        }).filter(Boolean);
        var savedLink = root.querySelector('[data-finder-saved]');
        if (savedLink && saved.length && !root.getAttribute('data-slugs')) {
            savedLink.querySelector('a').href = '/passes?r=' + saved.slice(0, 10).join(',') + '#finder';
            savedLink.hidden = false;
        }
        // Share-friendly address once the page has worked out the resorts.
        var slugs = root.getAttribute('data-slugs');
        var params = new URLSearchParams(window.location.search);
        if (slugs && (params.has('add') || params.has('near') || params.has('lat'))) {
            keepPlaceFromAnalytics('');
            history.replaceState(history.state, '', '/passes?r=' + slugs + '#finder');
            shownPage = pageOf(window.location.href);
        }
    }

    // ---- Season pass page: "blacked out on" a date, and sorting --------------------
    // A date fades the resorts the chosen product is blacked out at that day (rows and
    // map pins, via ctms:map-fade); sorting moves the rows out of their state groups.

    function initPassTools() {
        var table = document.querySelector('[data-pass-table]');
        var dateInput = document.querySelector('[data-pass-date]');
        var sortSelect = document.querySelector('[data-pass-sort]');
        var summary = document.querySelector('[data-pass-date-summary]');
        if (!table || !dateInput || !sortSelect) {
            return;
        }
        var map = readJson('passBlackouts') || {};
        // Resorts whose dates the pass's website doesn't state, and weekdays a product leaves out, by product.
        var rules = readJson('passDateRules') || {};
        var rows = Array.prototype.slice.call(table.querySelectorAll('tr[data-products]'));
        var homes = rows.map(function (row) { return { row: row, parent: row.parentNode }; });
        var sorted = null;

        function product() {
            return table.getAttribute('data-product');
        }
        function applyDate() {
            // Another year's date (typed by hand): we have no blackouts for it, so say which dates we do.
            var typed = dateInput.value;
            // (A year half typed comes as 0202: not a date to answer yet.)
            if (typed && typed < '1900') {
                typed = '';
            }
            var outside = !!typed && (typed < dateInput.min || typed > dateInput.max);
            var date = outside ? '' : typed;
            var ranges = map[product()] || {};
            var off = (rules.off || {})[product()] || {};
            var beyond = (rules.out || {})[product()] || {}; // dates it isn't valid there
            var within = function (list) { return (list || []).some(function (r) { return r[0] <= date && date <= r[1]; }); };
            var invalid = 0;
            var unstated = (rules.unstated || {})[product()] || [];
            var weekday = date ? ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'][new Date(date + 'T12:00:00').getDay()] : '';
            var out = [];
            var shown = 0;
            var unsaid = 0;
            rows.forEach(function (row) {
                var slug = row.getAttribute('data-slug');
                var not = !!date && ((off[slug] || []).indexOf(weekday) !== -1 || within(beyond[slug]));
                var hit = not || (!!date && within(ranges[slug]));
                row.classList.toggle('is-blacked', hit);
                row.querySelector('.pass-flag').hidden = !hit;
                row.querySelector('.pass-flag').textContent = not ? 'Not valid that day' : 'Blacked out that day';
                if (!row.hidden) {
                    shown++;
                    if (hit) {
                        invalid += not ? 1 : 0;
                        out.push(slug);
                    } else if (unstated.indexOf(slug) !== -1) {
                        unsaid++;
                    }
                }
            });
            if (summary) {
                summary.hidden = !typed;
                if (outside) {
                    var day = function (s) { return new Date(s + 'T12:00:00').toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' }); };
                    summary.textContent = 'Pick a date from ' + day(dateInput.min) + ' to ' + day(dateInput.max) + '.';
                }
                if (date) {
                    var d = new Date(date + 'T12:00:00');
                    var label = d.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' });
                    var name = table.getAttribute('data-pass-name');
                    var current = document.querySelector('[data-pass-product="' + product() + '"]') || document.querySelector('[data-pass-select] option[value="' + product() + '"]');
                    var productName = current ? current.textContent.replace(/\s*\(\d+\)$/, '') : name;
                    var site = "it isn't clear from its website whether it has blackout dates";
                    summary.textContent = label + ': ' + (out.length
                        ? 'the ' + productName + (invalid === out.length ? " isn't valid at " : (invalid ? ' is blacked out or not valid at ' : ' is blacked out at ')) + (shown === 1 ? 'its one resort' : (out.length === shown ? (invalid === shown ? 'any of its ' : 'all ' + shown + ' of its ') + (invalid === shown ? shown + ' ' : '') : out.length + ' of its ' + shown + ' ') + 'resorts') + ' (faded below and on the map).' + (unsaid ? ' For ' + unsaid + ' more, ' + site + '.' : '')
                        : (unsaid === shown
                            ? "it isn't clear from the " + productName + "'s website whether it has blackout dates, so check before you go."
                            : 'no blackout dates on the ' + productName + ' at ' + (shown === 1 ? 'its one resort' : (unsaid ? shown - unsaid + ' of its ' + shown : 'any of its ' + shown) + ' resorts') + '.' + (unsaid ? ' For the rest, ' + site + '.' : '')));
                }
            }
            document.dispatchEvent(new CustomEvent('ctms:map-fade', { detail: { slugs: out } }));
        }
        function applySort() {
            var key = sortSelect.value;
            table.classList.toggle('is-sorted', key !== 'state');
            if (key === 'state') {
                if (sorted) {
                    homes.forEach(function (h) { h.parent.appendChild(h.row); });
                    sorted.remove();
                    sorted = null;
                }
                return;
            }
            if (!sorted) {
                sorted = document.createElement('tbody');
                sorted.className = 'pass-table__sorted';
                table.appendChild(sorted);
            }
            var num = function (row, attr) { return parseFloat(row.getAttribute(attr)); };
            rows.slice().sort(function (a, b) {
                var byKey = key === 'yes'
                    ? (num(b, 'data-yes') - num(a, 'data-yes')) || (num(b, 'data-snow') - num(a, 'data-snow'))
                    : (num(b, 'data-snow') - num(a, 'data-snow')) || (num(b, 'data-yes') - num(a, 'data-yes'));
                return byKey || a.getAttribute('data-name').localeCompare(b.getAttribute('data-name'));
            }).forEach(function (row) { sorted.appendChild(row); });
        }
        dateInput.addEventListener('change', applyDate);
        sortSelect.addEventListener('change', applySort);
        document.addEventListener('ctms:pass-product', applyDate);
        if (dateInput.value) {
            applyDate();
        }
    }

    // ---- Early-season watch (/early-season): state filter --------------------------

    // State chips combine (NY + VT); the choice lives in ?states=NY,VT so it can be
    // shared. replaceState, not pushState: picking chips adds no back-button entries.
    function initSeasonWatch() {
        var chips, all, stateChips, known;
        // The chips on the page now: another country's come with its rows.
        function collect() {
            chips = Array.prototype.slice.call(document.querySelectorAll('.watch-filter [data-state]'));
            all = chips.filter(function (c) { return !c.getAttribute('data-state'); })[0];
            stateChips = chips.filter(function (c) { return c !== all; });
            known = stateChips.map(function (c) { return c.getAttribute('data-state'); });
        }
        collect();
        if (!chips.length) {
            return;
        }
        var picked = (new URLSearchParams(window.location.search).get('states') || '').toUpperCase().split(',')
            .filter(function (code, i, list) { return known.indexOf(code) !== -1 && list.indexOf(code) === i; });

        function apply(updateUrl) {
            stateChips.forEach(function (c) { c.setAttribute('aria-pressed', picked.indexOf(c.getAttribute('data-state')) !== -1 ? 'true' : 'false'); });
            if (all) {
                all.setAttribute('aria-pressed', picked.length ? 'false' : 'true');
            }
            var status = document.querySelector('[data-watch-count]');
            var n = 0;
            // States picked by hand (or in a shared ?states= link) show whatever the country switch says.
            stateChips.forEach(function (c) { c.toggleAttribute('data-cc-keep', picked.indexOf(c.getAttribute('data-state')) !== -1); });
            document.querySelectorAll('.watch-table tbody tr').forEach(function (row) {
                var state = row.getAttribute('data-state');
                row.hidden = picked.length > 0 && picked.indexOf(state) === -1;
                row.toggleAttribute('data-cc-keep', picked.indexOf(state) !== -1);
                var shown = !row.hidden && (picked.length > 0 || ccShown(row.getAttribute('data-cc')));
                if (shown) {
                    row.querySelector('.watch-table__rank').textContent = ++n;
                }
            });
            if (status) {
                status.textContent = picked.length
                    ? 'Showing ' + n + ' resort' + (n === 1 ? '' : 's') + ' in ' + picked.map(stateLabel).join(', ').replace(/, ([^,]*)$/, ' and $1') + '.'
                    : '';
            }
            if (updateUrl && window.history.replaceState) {
                var params = new URLSearchParams(window.location.search);
                if (picked.length) {
                    params.set('states', picked.join(','));
                } else {
                    params.delete('states');
                }
                var query = params.toString().replace(/%2C/g, ',');
                window.history.replaceState(window.history.state, '', window.location.pathname + (query ? '?' + query : '') + window.location.hash);
                shownPage = pageOf(window.location.href);
            }
        }

        document.addEventListener('click', function (event) {
            var chip = event.target.closest ? event.target.closest('.watch-filter [data-state]') : null;
            if (!chip) {
                return;
            }
            var code = chip.getAttribute('data-state');
            if (!code) {
                picked = [];
            } else if (picked.indexOf(code) === -1) {
                picked.push(code);
                picked.sort();
            } else {
                picked.splice(picked.indexOf(code), 1);
            }
            apply(true);
        });
        apply(false);
        document.addEventListener('ctms:country', function () { apply(false); });
        document.addEventListener('ctms:swapped', function () {
            collect();
            var before = picked.length;
            picked = picked.filter(function (code) { return known.indexOf(code) !== -1; });
            apply(picked.length !== before); // the address never names a state the list lost
        });
    }

    // ---- Combine states (/resorts?states=NY,VT) ---------------------------------------
    // The form would send states[]=NY&states[]=VT; a short comma list is nicer to share.
    function initStatesPicker() {
        document.querySelectorAll('[data-states-picker]').forEach(function (form) {
            form.addEventListener('submit', function (event) {
                var codes = Array.prototype.map.call(form.querySelectorAll('input[name="states[]"]:checked'), function (box) { return box.value; });
                if (!codes.length) {
                    return;
                }
                event.preventDefault();
                window.location.href = form.getAttribute('action') + '?states=' + codes.join(',');
            });
        });
    }

    // ---- History timeline (/snowmaking-history): category filter ----------------------

    function initHistoryFilter() {
        var chips = document.querySelectorAll('.history-filter [data-category]');
        if (!chips.length) {
            return;
        }
        var items = document.querySelectorAll('.timeline__item');
        var status = document.querySelector('[data-history-count]');
        chips.forEach(function (chip) {
            chip.addEventListener('click', function () {
                var category = chip.getAttribute('data-category');
                chips.forEach(function (c) { c.setAttribute('aria-pressed', c === chip ? 'true' : 'false'); });
                var shown = 0;
                items.forEach(function (item) {
                    item.hidden = !!category && item.getAttribute('data-category') !== category;
                    shown += item.hidden ? 0 : 1;
                });
                // An era with nothing left to show hides too.
                document.querySelectorAll('.history-era').forEach(function (era) {
                    era.hidden = !era.querySelector('.timeline__item:not([hidden])');
                });
                if (status) {
                    status.textContent = category ? 'Showing ' + shown + ' of ' + items.length + ' events' : 'Showing all ' + items.length + ' events';
                }
            });
        });
    }

    // ---- Compare picker (/compare) ---------------------------------------------------
    // Choosing a resort reloads the page as /compare?r=slug,slug so the
    // comparison can be shared.

    function initComparePicker() {
        var form = document.getElementById('comparePicker');
        if (!form) {
            return;
        }
        var compared = /[?&]r=([^&]+)/.exec(window.location.search);
        var count = compared ? decodeURIComponent(compared[1]).split(',').filter(Boolean).length : 0;
        if (count >= 2) {
            track('compare_resorts', { resort_count: count });
        }
        // The page lists every resort once: the other menus get a copy, each keeping its own pick
        // (and that pick's group showing, whatever country is chosen).
        var list = form.querySelector('select[data-compare-list]');
        form.querySelectorAll('select').forEach(function (select) {
            if (!list || select === list) {
                return;
            }
            var pick = select.value;
            var copy = document.createDocumentFragment();
            Array.prototype.forEach.call(list.children, function (child) { copy.appendChild(child.cloneNode(true)); });
            copy.querySelectorAll('optgroup').forEach(function (group) {
                group.toggleAttribute('data-cc-keep', Array.prototype.some.call(group.children, function (o) { return o.value === pick; }));
            });
            select.replaceChildren(copy);
            select.value = pick;
            // (form.reset(), when Back brings this page out of memory, goes to the option marked as the page's own.)
            Array.prototype.forEach.call(select.options, function (o) { o.defaultSelected = o.value === pick; });
        });
        form.addEventListener('change', function () {
            var slugs = [];
            form.querySelectorAll('select').forEach(function (select) {
                if (select.value && slugs.indexOf(select.value) === -1) {
                    slugs.push(select.value);
                }
            });
            window.location.href = form.getAttribute('action') + (slugs.length ? '?r=' + slugs.join(',') : '');
        });
    }

    // ---- Header menu (phones and tablets) ----------------------------------------
    // Below 992px the main pages fold behind a Menu button; it closes on a
    // second tap, Escape, a tap outside the header or choosing a page.

    function initMenu() {
        var header = document.querySelector('.site-header');
        var button = header && header.querySelector('.site-header__menu');
        if (!button) {
            return;
        }
        function set(open) {
            header.classList.toggle('is-open', open);
            button.setAttribute('aria-expanded', open ? 'true' : 'false');
        }
        button.addEventListener('click', function (event) {
            set(!header.classList.contains('is-open'));
            // Opened from the keyboard: into the links, which come before the button.
            if (event.detail === 0 && header.classList.contains('is-open')) {
                var first = header.querySelector('nav a');
                if (first) {
                    first.focus();
                }
            }
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && header.classList.contains('is-open')) {
                set(false);
                button.focus();
            }
        });
        document.addEventListener('click', function (event) {
            if (header.classList.contains('is-open') && !header.contains(event.target)) {
                set(false);
            }
        });
        header.querySelectorAll('.site-header__nav a').forEach(function (link) {
            link.addEventListener('click', function () { set(false); });
        });
    }

    // ---- Widget builder (/embed) ---------------------------------------------------

    function initEmbedBuilder() {
        var form = document.getElementById('embedBuilder');
        if (!form) {
            return;
        }
        var preview = document.getElementById('embedPreview');
        var code = document.getElementById('embedCode');
        var copied = document.getElementById('embedCopied');
        var escape = function (text) {
            return text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
        };

        // /embed?resort=slug (linked from resort pages) preselects that resort.
        var wanted = new URLSearchParams(window.location.search).get('resort');
        if (wanted && /^[a-z0-9-]+$/.test(wanted) && form.elements.resort.querySelector('option[value="' + wanted + '"]')) {
            form.elements.resort.value = wanted;
        }

        function update() {
            var option = form.elements.resort.selectedOptions[0];
            var slug = option.value;
            var label = 'Can they make snow at ' + option.getAttribute('data-name') + '?';
            var theme = form.elements.theme.value;
            var unit = form.elements.units.value;
            var attrs = (theme !== 'auto' ? ' data-theme="' + theme + '"' : '') + (unit === 'c' ? ' data-units="c"' : '');

            code.value = '<a class="ctms-widget" href="https://cantheymakesnow.com/resorts/' + slug + '"' + attrs + '>' + escape(label) + '</a>\n'
                + '<script async src="https://cantheymakesnow.com/embed.js"></' + 'script>';

            var link = document.createElement('a');
            link.className = 'ctms-widget';
            link.href = window.location.origin + '/resorts/' + slug;
            if (theme !== 'auto') {
                link.setAttribute('data-theme', theme);
            }
            if (unit === 'c') {
                link.setAttribute('data-units', 'c');
            }
            link.textContent = label;
            preview.textContent = '';
            preview.appendChild(link);
            if (window.ctmsWidget) {
                window.ctmsWidget.refresh();
            }
            copied.textContent = '';
        }

        form.addEventListener('change', update);
        document.getElementById('embedCopy').addEventListener('click', function () {
            var done = function () {
                copied.textContent = 'Copied.';
                track('embed_copy');
            };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(code.value).then(done, function () { code.select(); });
            } else {
                code.select();
                document.execCommand('copy');
                done();
            }
        });
        update();
    }

    // "Copy the code" (the awards' badges): data-copy names the field it copies.
    function initCopyButtons() {
        document.addEventListener('click', function (event) {
            var button = event.target.closest && event.target.closest('[data-copy]');
            var field = button && document.getElementById(button.getAttribute('data-copy'));
            if (!field) {
                return;
            }
            var status = button.parentElement.querySelector('[role="status"]');
            var say = function (text) { if (status) { status.textContent = text; } };
            var done = function () { say('Copied.'); track('badge_copy'); };
            var byHand = function () { field.focus(); field.select(); say('Selected: copy it with your keyboard.'); };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(field.value).then(done, byHand);
            } else {
                byHand();
            }
        });
    }

    function boot() {
        initCopyButtons();
        syncUnitButtons();
        document.querySelectorAll('.units-toggle [data-units]').forEach(function (button) {
            button.addEventListener('click', function () { setUnits(button.getAttribute('data-units')); });
        });
        syncCountryButtons();
        document.addEventListener('change', function (event) {
            if (event.target.matches && event.target.matches('[data-country-select]')) {
                setCountry(event.target.value);
            }
        });
        loadCountry();
        document.addEventListener('click', function (event) {
            var all = event.target.closest && event.target.closest('[data-country-all]');
            if (all) {
                event.preventDefault();
                setCountry('');
            }
        });
        // Each part starts by itself: one that fails can't keep the others from starting (its error still reaches the console).
        [initLookupForm, initSearch, initForecast, initSaved, initZones, initAlerts, initMenu, initComparePicker,
            initMyResorts, initMyHome, initMeasure, initPlanner, initTripPlanner, initDistanceOptions, initSeasonWatch,
            initHistoryFilter, initStatesPicker, initInfoTips, initPasses, initPassProducts, initPassTools, initPassFinder,
            initStripTips, initPrivacy, initCorrections, initLostMap, initSnowBoard, initEmbedBuilder, initMap].forEach(function (init) {
            try {
                init();
            } catch (e) {
                setTimeout(function () { throw e; });
            }
        });
    }

    // ---- For the parts in assets/js/parts ------------------------------------------------
    // Helpers they share with this file, and a start that one failing part can't keep from the others.
    CTMS.kit = {
        store: store, track: track, notice: notice, readJson: readJson,
        el: function (tag, className, text) {
            var node = document.createElement(tag);
            if (className) { node.className = className; }
            if (text !== undefined && text !== null) { node.textContent = text; }
            return node;
        },
        units: units, appendUnits: appendUnits, stateLabel: stateLabel, ccShown: ccShown, country: country,
        ratingBar: ratingBar, ratingKey: ratingKey, CHECK_OPEN: CHECK_OPEN,
        // Where they start from and how far they'll go.
        myNear: myNear, setNear: setNear, findPlace: findPlace, prefillNear: prefillNear, NEAR_RADII: NEAR_RADII, NEAR_DEFAULT: NEAR_DEFAULT,
        myRadius: myRadius, myUnit: myUnit, myHours: myHours, hasLimit: hasLimit, limitText: limitText, setDistance: setDistance,
        driveMinutes: driveMinutes, noDriveTimes: noDriveTimes, driveText: driveText, milesBetween: milesBetween, distanceText: distanceText, radiusText: radiusText,
        // Their passes.
        myPasses: myPasses, setPasses: setPasses, addPass: addPass, removePass: removePass, passName: passName, passList: passList, shortPass: shortPass, syncPassPickers: syncPassPickers,
        // Saved and recent resorts.
        sortResorts: sortResorts, resortDistance: resortDistance, distanceLabel: distanceLabel, MAX_FAVORITES: MAX_FAVORITES, currentAnswer: currentAnswer
    };
    var booted = false;
    var waiting = [];
    function start(part) {
        try {
            part();
        } catch (e) {
            setTimeout(function () { throw e; });
        }
    }
    CTMS.ready = function (part) { booted ? start(part) : waiting.push(part); };
    document.addEventListener('ctms:booted', function () { booted = true; waiting.splice(0).forEach(start); });
    function go() {
        boot();
        document.dispatchEvent(new CustomEvent('ctms:booted'));
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', go);
    } else {
        go();
    }
})();
