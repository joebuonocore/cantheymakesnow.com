"""Check a resort-facts proposal, and (with --write) merge it into the data files.

Run: python3 -I docs/resort-facts/apply.py docs/resort-facts/2027-01-05 [--write]

Reads <dir>/proposed.json (shape in RUN.md) and checks every entry: known resort, valid times
and dates, a source link. Bad entries are listed and skipped, never written. Without --write
it only prints what would change; with --write it updates, in the plugin's data folder:
lift-hours.json (an entry replaces the old one), night-skiing.json (new or replaced entries;
"none" records resorts that publish no night skiing, so later runs skip them) and seasons.json
(opening and closing days; a null leaves the old value). Exit status 1 when the file is missing,
doesn't parse, or has no valid entries at all.
"""
import json, os, re, sys
from datetime import date

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..'))
DATA = os.path.join(ROOT, 'plugins', 'albrightlabs', 'cantheymakesnow', 'data')
DAYS = {'mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'}
TIME = re.compile(r'^([01]?\d|2[0-3]):[0-5]\d$')

class DATE:
    # A real day, as 2027-01-05.
    @staticmethod
    def match(s):
        try:
            return bool(re.match(r'^\d{4}-\d{2}-\d{2}$', s) and date.fromisoformat(s))
        except ValueError:
            return False


def mins(t):
    h, m = t.split(':')
    return int(h) * 60 + int(m)


def span(t):
    return isinstance(t, dict) and TIME.match(str(t.get('open'))) and TIME.match(str(t.get('close'))) and 5 * 60 <= mins(t['open']) < mins(t['close']) + (24 * 60 if mins(t['close']) < 5 * 60 else 0)  # 01:00 is the next day


def dates(d):
    return isinstance(d, dict) and DATE.match(str(d.get('from'))) and DATE.match(str(d.get('to'))) and d['from'] <= d['to']


def season(d):
    # A season may have only its first or its last night published.
    if dates(d):
        return True
    ends = [d.get('from'), d.get('to')] if isinstance(d, dict) else []
    return sum(1 for x in ends if x) == 1 and all(x is None or DATE.match(str(x)) for x in ends)


def load(name):
    with open(os.path.join(DATA, name), encoding='utf-8') as f:
        return json.load(f)


def save(name, data):
    data['resorts'] = dict(sorted(data['resorts'].items()))
    with open(os.path.join(DATA, name), 'w', encoding='utf-8') as f:
        json.dump(data, f, indent=1, ensure_ascii=False)


def main(folder, write):
    path = os.path.join(folder, 'proposed.json')
    try:
        p = json.load(open(path, encoding='utf-8'))
    except (OSError, ValueError) as e:
        print(f'Not usable: {path} ({e})')
        return 1
    worklist = os.path.join(folder, 'worklist.json')
    known = {r['slug'] for r in json.load(open(worklist))['resorts']} if os.path.exists(worklist) else None
    made = p.get('made') if DATE.match(str(p.get('made'))) else date.today().isoformat()
    hours, night, seasons = load('lift-hours.json'), load('night-skiing.json'), load('seasons.json')
    night.setdefault('none', {})
    bad, changes = [], []

    def ok(e, kind):
        s = e.get('slug')
        if not isinstance(s, str) or (known is not None and s not in known):
            bad.append((s, kind, 'not in this run\'s worklist'))
            return False
        if not str(e.get('source', '')).startswith('http'):
            bad.append((s, kind, 'no source link'))
            return False
        return True

    for e in p.get('hours', []):
        if not ok(e, 'hours'):
            continue
        periods = [x for x in (e.get('periods') or []) if dates(x) and (span(x.get('weekday')) or span(x.get('weekend')) or x.get('byDay') or x.get('days'))]
        weekday = e.get('weekday') if span(e.get('weekday')) else None
        weekend = e.get('weekend') if span(e.get('weekend')) else None
        if any(x.get(k) and not span(x.get(k)) for x in [e] + (e.get('periods') or []) for k in ('weekday', 'weekend')):
            bad.append((e['slug'], 'hours', 'weekday and weekend need an open and a later close, HH:MM'))
            continue
        if not weekday and not weekend and not periods and not e.get('byDay') and not e.get('days'):
            bad.append((e['slug'], 'hours', 'no usable times'))
            continue
        entry = {'weekday': weekday, 'weekend': weekend if weekend != weekday else None, 'season': e.get('season') if season(e.get('season')) else None,
                 'source': e['source'], 'note': e.get('note') or None, 'checked': made}
        run = lambda v: [d for d in ('mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun') if d in (v or [])]
        lost = len(e.get('periods') or []) - len(periods)
        if lost:
            bad.append((e['slug'], 'hours', f'{lost} period(s) without usable dates, times or days'))
            continue
        given = [v for v in [e.get('days')] + [x.get('days') for x in periods] if v]
        pairs = e.get('also') or []
        if any(not isinstance(v, list) or not set(map(str, v)) <= DAYS for v in given):
            bad.append((e['slug'], 'hours', 'days must be a list of mon, tue, wed, thu, fri, sat, sun'))
            continue
        if not isinstance(pairs, list) or any(not (isinstance(x, list) and len(x) == 2 and all(DATE.match(str(d)) for d in x) and x[0] <= x[1]) for x in pairs):
            bad.append((e['slug'], 'hours', 'also must be a list of [from, to] dates'))
            continue
        by = [x['byDay'] for x in [e] + periods if x.get('byDay')]
        if any(not isinstance(v, dict) or not set(v) <= DAYS or not all(span(t) for t in v.values()) for v in by):
            bad.append((e['slug'], 'hours', 'byDay must be {"mon": {"open", "close"}, ...}'))
            continue
        shut = e.get('except') or []
        if not isinstance(shut, list) or any(not DATE.match(str(d)) for d in shut):
            bad.append((e['slug'], 'hours', 'except must be a list of dates'))
            continue
        if run(e.get('days')) and any(not x.get('days') and x['from'] != x['to'] for x in periods):
            print(f"note     hours    {e['slug']}: a period without days means open daily in it")
        if 0 < len(run(e.get('days'))) < 7:
            entry['days'] = run(e['days'])
        if e.get('byDay'):
            entry['byDay'] = e['byDay']
        # A private club's lines stay until a run says otherwise.
        before = hours['resorts'].get(e['slug'], {})
        for k in ('access', 'members'):
            if e.get(k, before.get(k)):
                entry[k] = e.get(k, before.get(k))
                if k not in e:
                    print(f"note     hours    {e['slug']}: kept {k} from the old entry")
        if pairs:
            entry['also'] = pairs
        if shut:
            entry['except'] = sorted(shut)
        if periods:
            entry['periods'] = [{**({'days': run(x['days'])} if run(x.get('days')) else {}), **({'byDay': x['byDay']} if x.get('byDay') else {}), 'from': x['from'], 'to': x['to'], 'weekday': x.get('weekday') if span(x.get('weekday')) else None,
                                 'weekend': x.get('weekend') if span(x.get('weekend')) else None} for x in periods]
        old = hours['resorts'].get(e['slug'])
        changes.append(('hours', e['slug'], 'new' if not old else 'changed', entry))
        hours['resorts'][e['slug']] = entry

    for e in p.get('night', []):
        if not ok(e, 'night'):
            continue
        sched = [x for x in (e.get('schedule') or []) if isinstance(x, dict) and x.get('days') and set(x['days']) <= DAYS and TIME.match(str(x.get('close')))]
        extra = [x for x in (e.get('extra') or []) if isinstance(x, dict) and dates(x) and set(x.get('days') or []) <= DAYS and TIME.match(str(x.get('close')))]
        if len(sched) < len(e.get('schedule') or []) or len(extra) < len(e.get('extra') or []):
            bad.append((e['slug'], 'night', 'a night with unusable days, dates or times'))
            continue
        if not sched and not extra:
            bad.append((e['slug'], 'night', 'no usable nights'))
            continue
        old = night['resorts'].get(e['slug'])
        off = e.get('except') or []
        if not isinstance(off, list) or any(not DATE.match(str(d)) for d in off):
            bad.append((e['slug'], 'night', 'except must be a list of dates'))
            continue
        entry = {'schedule': sched, 'extra': extra, **({'except': off} if off else {}), **({'partial': True} if e.get('partial') is True and not sched else {}), **({k: e[k] for k in ('waiting', 'off') if DATE.match(str(e.get(k)))}), 'season': e.get('season') if season(e.get('season')) else None,
                 'source': e['source'], 'note': e.get('note') or None, 'checked': made}
        changes.append(('night', e['slug'], 'new' if not old else 'changed', entry))
        night['resorts'][e['slug']] = entry
        night['none'].pop(e['slug'], None)

    for e in p.get('noNight', []):
        if ok(e, 'noNight'):
            had = night['resorts'].pop(e['slug'], None)  # it has stopped
            night['none'][e['slug']] = {'source': e['source'], 'checked': made}
            changes.append(('noNight', e['slug'], 'stopped' if had else 'new', None))

    for e in p.get('seasons', []):
        if not ok(e, 'season'):
            continue
        opens = e.get('opens') if DATE.match(str(e.get('opens'))) else None
        closes = e.get('closes') if DATE.match(str(e.get('closes'))) else None
        waiting = e.get('waiting') if DATE.match(str(e.get('waiting'))) and (not opens or opens <= e['waiting']) else None
        off = e.get('off') is True  # not running this season
        # A day its own site showed it open, without saying since when (never a day to come).
        seen = e.get('open') if DATE.match(str(e.get('open'))) and str(e.get('open')) <= made and not waiting else None
        if not opens and not closes and not waiting and not seen and not off:
            bad.append((e['slug'], 'season', 'no dates'))
            continue
        old = seasons['resorts'].get(e['slug'], {})
        # Waiting for snow with no date: any opening day we had is off. It stays waiting until there's a day.
        if not opens and not waiting and not seen and not off:
            waiting = old.get('waiting')
        where = e.get('openSource') if str(e.get('openSource') or '').startswith('http') else None
        # (A day still to come, opening or opening again: that it was open before is over.)
        if not seen and not waiting and not off and old.get('open') and not (opens and opens > made):
            seen = old['open']
            where = where or old.get('openSource') or old.get('source')  # the page that showed it open, not this one
        # A new season's opening day: last season's closing day is over.
        if opens and not closes and (old.get('closes') or '') < opens:
            old = {**old, 'closes': None}
        said = waiting and e.get('waiting')  # its new word is that it's waiting: any day we had is off, unless it gives the day it opened
        entry = {'opens': opens if said or off else opens or old.get('opens'), 'closes': closes or old.get('closes'), 'source': e['source'],
                 'note': e.get('note') or None, 'checked': made, **({'waiting': waiting} if waiting else {}), **({'open': seen} if seen else {}),
                 **({'openSource': where} if seen and where and where != e['source'] else {}), **({'off': made} if off else {})}
        # A day the page calls tentative; an old day that's kept keeps its word.
        loose = [k for k, new in (('opens', opens), ('closes', closes)) if entry[k] and k in ((e.get('tentative') or []) if new else (old.get('tentative') or []))]
        if loose:
            entry['tentative'] = loose
        if entry['closes'] and max(entry['opens'] or '', seen or '') > entry['closes']:
            bad.append((e['slug'], 'season', 'opens, or was seen open, after it closes'))
            continue
        changes.append(('season', e['slug'], 'new' if not old else 'changed', entry))
        seasons['resorts'][e['slug']] = entry

    for kind, slug, how, entry in changes:
        print(f'{how:8} {kind:8} {slug}' + (f'  {json.dumps(entry, ensure_ascii=False)[:160]}' if entry else ''))
    for slug, kind, why in bad:
        print(f'skipped  {kind:8} {slug}: {why}')
    print(f'{len(changes)} changes, {len(bad)} skipped, {len(p.get("unknown", []))} unknown.')
    if write and changes:
        for name, data in (('lift-hours.json', hours), ('night-skiing.json', night), ('seasons.json', seasons)):
            data['checked'] = made
            save(name, data)
        print('Written to the data files. Run the tests, look at the preview, then commit.')
    return 0 if changes or not (p.get('hours') or p.get('night') or p.get('seasons') or p.get('noNight')) else 1


if __name__ == '__main__':
    args = [a for a in sys.argv[1:] if not a.startswith('--')]
    if not args:
        print(__doc__)
        sys.exit(1)
    sys.exit(main(args[0], '--write' in sys.argv))
