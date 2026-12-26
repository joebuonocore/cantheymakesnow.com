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
TIME = re.compile(r'^\d{1,2}:\d{2}$')
DATE = re.compile(r'^\d{4}-\d{2}-\d{2}$')


def mins(t):
    h, m = t.split(':')
    return int(h) * 60 + int(m)


def span(t):
    return isinstance(t, dict) and TIME.match(str(t.get('open'))) and TIME.match(str(t.get('close'))) and 5 * 60 <= mins(t['open']) < mins(t['close'])


def dates(d):
    return isinstance(d, dict) and DATE.match(str(d.get('from'))) and DATE.match(str(d.get('to'))) and d['from'] <= d['to']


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
        periods = [x for x in (e.get('periods') or []) if dates(x) and (span(x.get('weekday')) or span(x.get('weekend')))]
        weekday = e.get('weekday') if span(e.get('weekday')) else None
        weekend = e.get('weekend') if span(e.get('weekend')) else None
        if not weekday and not periods:
            bad.append((e['slug'], 'hours', 'no usable times'))
            continue
        entry = {'weekday': weekday, 'weekend': weekend if weekend != weekday else None, 'season': e.get('season') if dates(e.get('season')) else None,
                 'source': e['source'], 'note': e.get('note') or None, 'checked': made}
        if periods:
            entry['periods'] = [{'from': x['from'], 'to': x['to'], 'weekday': x.get('weekday') if span(x.get('weekday')) else None,
                                 'weekend': x.get('weekend') if span(x.get('weekend')) else None} for x in periods]
        old = hours['resorts'].get(e['slug'])
        changes.append(('hours', e['slug'], 'new' if not old else 'changed', entry))
        hours['resorts'][e['slug']] = entry

    for e in p.get('night', []):
        if not ok(e, 'night'):
            continue
        sched = [x for x in (e.get('schedule') or []) if isinstance(x, dict) and x.get('days') and set(x['days']) <= DAYS and TIME.match(str(x.get('close')))]
        extra = [x for x in (e.get('extra') or []) if isinstance(x, dict) and dates(x) and TIME.match(str(x.get('close')))]
        if not sched and not extra:
            bad.append((e['slug'], 'night', 'no usable nights'))
            continue
        old = night['resorts'].get(e['slug'])
        entry = {'schedule': sched, 'extra': extra, 'season': e.get('season') if dates(e.get('season')) else None,
                 'source': e['source'], 'note': e.get('note') or None, 'checked': made}
        changes.append(('night', e['slug'], 'new' if not old else 'changed', entry))
        night['resorts'][e['slug']] = entry
        night['none'].pop(e['slug'], None)

    for e in p.get('noNight', []):
        if ok(e, 'noNight') and e['slug'] not in night['resorts']:
            night['none'][e['slug']] = {'source': e['source'], 'checked': made}
            changes.append(('noNight', e['slug'], 'new', None))

    for e in p.get('seasons', []):
        if not ok(e, 'season'):
            continue
        opens = e.get('opens') if DATE.match(str(e.get('opens'))) else None
        closes = e.get('closes') if DATE.match(str(e.get('closes'))) else None
        if not opens and not closes:
            bad.append((e['slug'], 'season', 'no dates'))
            continue
        old = seasons['resorts'].get(e['slug'], {})
        entry = {'opens': opens or old.get('opens'), 'closes': closes or old.get('closes'), 'source': e['source'],
                 'note': e.get('note') or None, 'checked': made}
        if entry['opens'] and entry['closes'] and entry['opens'] > entry['closes']:
            bad.append((e['slug'], 'season', 'opens after it closes'))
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
