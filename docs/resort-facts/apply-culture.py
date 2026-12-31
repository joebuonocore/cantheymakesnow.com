"""Prepare, check and merge a ski culture run (RUN-CULTURE.md).

Run from the project root: python3 -I docs/resort-facts/apply-culture.py docs/resort-facts/FOLDER [step]
  --prepare  slim worklist.json to what the run needs, and mark sites whose robots.txt bars Claude
  (none)     check proposed.json: every problem is listed, and a bad fact is dropped, never repaired
  --claims   write claims.json for the second read, from the facts that pass
  --write    merge what the second read confirmed (verdicts.json) into data/ski-culture.json. Where the two
             reads disagree, settled.json decides: {"id": {corrected fields}} after someone read the page,
             or null to drop it. Without that, the fact is left out.
             An id that was dropped or never proposed can be added this way too, once someone read the page
Exit status 1 when a file is missing or doesn't parse, or nothing in it is valid.
"""
import json, os, re, subprocess, sys
from datetime import date
from urllib.parse import urlparse

HERE = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.abspath(os.path.join(HERE, '..', '..'))
OUT = os.path.join(ROOT, 'plugins', 'albrightlabs', 'cantheymakesnow', 'data', 'ski-culture.json')
FACTS = ('overnight', 'camp', 'parking', 'uphill', 'dogs', 'lunch', 'grills', 'skim', 'stays')
LISTS = {'camp': 2, 'stays': 3}
WHO = ('rv', 'car', 'tent')
YESNO = {'vanOnly', 'paused', 'booking', 'toilets', 'showers', 'hookups', 'pass', 'winter', *WHO}
FIELDS = {
    'overnight': {'lot', *WHO, 'vanOnly', 'booking', 'cost', 'costSeason', 'nights', 'toilets', 'showers', 'hookups', 'detail'},
    'camp': {'name', 'by', 'miles', 'winter', *WHO, 'vanOnly', 'booking', 'cost', 'costSeason', 'toilets', 'showers', 'hookups', 'detail'},
    'parking': {'cost', 'costSeason', 'reserve', 'detail'},
    'uphill': {'allowed', 'only', 'paused', 'pass', 'cost', 'costSeason', 'when', 'detail', 'status'},
    'dogs': {'allowed', 'detail'}, 'lunch': {'allowed', 'detail'}, 'grills': {'allowed', 'detail'},
    'skim': {'name', 'date', 'ends', 'usual', 'detail'},
    'stays': {'name', 'kind', 'by', 'miles', 'winter', 'cost', 'costSeason', 'detail'},
}
ONE_OF = {('overnight', 'lot'): {'yes', 'no', 'ask', 'park'}, ('uphill', 'only'): {'season', 'uphill', None}, ('camp', 'by'): {'resort', 'near'}, ('parking', 'reserve'): {'always', 'some', 'none', None},
          ('uphill', 'allowed'): {'yes', 'limited', 'no', 'ask'}, ('dogs', 'allowed'): {'yes', 'limited', 'no'}, ('lunch', 'allowed'): {'yes', 'limited', 'no'},
          ('grills', 'allowed'): {'yes', 'limited', 'no'}, ('stays', 'kind'): {'hostel', 'bunkhouse', 'dorm', 'lodge'}, ('stays', 'by'): {'resort', 'own'}}
SEASON = re.compile(r'^20\d\d-\d\d$')
# Never a source: anyone can write there, or it only repeats others.
NOT_OFFICIAL = re.compile(r'(^|\.)(reddit|facebook|instagram|tripadvisor|yelp|booking|hostelworld|expedia|airbnb|vrbo|hipcamp|campendium|ioverlander|freecampsites|thedyrt|onthesnow|snow-forecast|skimag|powder|wikipedia|youtube|google|bing)\.(com|net|org|ca)$')


def read(folder, name):
    with open(os.path.join(folder, name), encoding='utf-8') as f:
        return json.load(f)


def put(path, data):
    with open(path, 'w', encoding='utf-8') as f:
        json.dump(data, f, indent=1, ensure_ascii=False)
        f.write('\n')


def barred(hosts):
    """The hosts whose robots.txt bars Claude, by check-sources.py."""
    hosts = sorted({h.lower() for h in hosts if h})
    if not hosts:
        return set()
    out = subprocess.run([sys.executable, '-I', os.path.join(HERE, 'check-sources.py'), *hosts], cwd=ROOT, capture_output=True, text=True, check=True).stdout
    return {m.group(1) for m in re.finditer(r'^BARS CLAUDE \(never read or cite\): +(\S+)', out, re.M)}


def real_day(s):
    try:
        return bool(re.match(r'^\d{4}-\d\d-\d\d$', str(s)) and date.fromisoformat(s))
    except ValueError:
        return False


def problem(kind, f, bars):
    """What's wrong with a fact, or None."""
    if not isinstance(f, dict):
        return 'not an object'
    extra = set(f) - FIELDS[kind] - {'page', 'source', 'where'}
    if extra:
        return f'unknown fields {sorted(extra)}'
    src = urlparse(str(f.get('source') or ''))
    if src.scheme not in ('http', 'https') or not src.netloc:
        return 'no source'
    host = src.netloc.lower()
    if NOT_OFFICIAL.search(host):
        return f'{host} is not an official source'
    if host in bars:
        return f'{host} bars Claude'
    if f.get('page') is not None and not SEASON.match(str(f['page'])):
        return f"page {f['page']!r} is not a season"
    if f.get('page') and int(f['page'][:4]) < date.today().year - (date.today().month < 8) - 1:
        return f"from its {f['page']} page: too old"
    for k in YESNO & FIELDS[kind]:
        if f.get(k) not in (True, False, None) or isinstance(f.get(k), int) and not isinstance(f.get(k), bool):
            return f'{k} is not true, false or null'
    for (a, k), allowed in ONE_OF.items():
        if a == kind and f.get(k) not in allowed:
            return f'{k} is {f.get(k)!r}'
    for k in ('detail', 'when', 'cost', 'name', 'usual'):
        v = f.get(k)
        if v is not None and (not isinstance(v, str) or not v.strip() or '\u2014' in v or '<' in v or len(v) > (190 if k == 'detail' else 130 if k == 'when' else 90)):
            return f'{k} is empty, too long or has a dash or tag'
    if f.get('cost') and f['cost'] != 'free' and not re.search(r'C?\$\d', f['cost']):
        return f"cost {f['cost']!r} has no price"
    if f.get('cost') and not SEASON.match(str(f.get('costSeason'))) and f['cost'] != 'free':
        return 'a price without its season'
    if f.get('miles') is not None and (isinstance(f['miles'], bool) or not isinstance(f['miles'], (int, float)) or not 0 <= f['miles'] <= 40):
        return 'miles out of range'
    if kind == 'overnight':
        if f['lot'] == 'yes' and not any(f.get(k) is True for k in WHO):
            return "a yes that doesn't say who it's for"
        if f['lot'] == 'no' and any(f.get(k) is True for k in WHO):
            return 'a no that lets someone stay'
        if f.get('nights') is not None and (isinstance(f['nights'], bool) or not isinstance(f['nights'], int) or not 1 <= f['nights'] <= 200):
            return 'nights out of range'
    if kind in LISTS and (not f.get('name') or f.get('winter') is not True):
        return "no name, or not said to be open in winter"
    if kind == 'uphill':
        if re.search(r'\b(is|are|now|currently) open\b|\bopen (today|now|daily)\b|^opens?\b|\b(trails?|routes?|uphill|access|track) opens?\b', ' '.join(str(f.get(k) or '') for k in ('detail', 'when')), re.I):
            return 'says uphill is open'
        if f.get('status') and not re.match(r'^https?://|^[\d\-\(\) .+]{7,20}$', str(f['status'])):
            return 'status is neither a link nor a number'
    if kind == 'parking' and not (f.get('cost') or f.get('reserve') or f.get('detail')):
        return 'says nothing'
    if kind == 'skim':
        if not f.get('name') or not (f.get('date') or f.get('usual')):
            return 'no name or date'
        if f.get('date') and not real_day(f['date']):
            return 'not a real date'
        if f.get('ends') and not (f.get('date') and real_day(f['ends']) and f['ends'] > f['date']):
            return 'ends before it starts'
    return None


def valid(folder):
    p = read(folder, 'proposed.json')
    known = {r['slug'] for r in read(folder, 'worklist.json')['resorts']}
    each = [(r, k, f) for r in p.get('resorts') or [] for k in FACTS if r.get(k) for f in (r[k] if k in LISTS and isinstance(r[k], list) else [r[k]])]
    bars = barred(urlparse(str(f.get('source') or '')).netloc for _, _, f in each if isinstance(f, dict))
    good, bad, count, raw = [], [], {}, {}
    for r in p.get('resorts') or []:
        if r.get('slug') not in known:
            bad.append(f"{r.get('slug')}: not in the worklist")
        for k in set(r) - set(FACTS) - {'slug'}:
            bad.append(f"{r.get('slug')}: unknown fact {k}")
    for r, k, f in each:
        if r.get('slug') not in known:
            continue
        n = count[(r['slug'], k)] = count.get((r['slug'], k), 0) + 1
        raw[f"{r['slug']}/{k}/{n}"] = f
        why = problem(k, f, bars) or (f'more than {LISTS[k]}' if k in LISTS and n > LISTS[k] else None)
        if why:
            bad.append(f"{r['slug']} {k}: {why}")
        else:
            good.append({'id': f"{r['slug']}/{k}/{n}", 'slug': r['slug'], 'fact': k, 'says': f})
    return p, known, good, bad, raw


def main(folder, step):
    try:
        if step == '--prepare':
            w = read(folder, 'worklist.json')
            hosts = {r['slug']: urlparse(r.get('website') or '').netloc.lower() for r in w['resorts']}
            bars = barred(hosts.values())
            w['resorts'] = [{k: r.get(k) for k in ('slug', 'name', 'where', 'country', 'website')} | ({'barred': True} if hosts[r['slug']] in bars else {}) for r in w['resorts']]
            put(os.path.join(folder, 'worklist.json'), w)
            print(len(w['resorts']), 'resorts;', 'barred:', ', '.join(s for s, h in hosts.items() if h in bars) or 'none')
            return 0
        p, known, good, bad, raw = valid(folder)
    except (OSError, ValueError, KeyError, AttributeError, TypeError) as e:
        print(f'Not usable: {folder} ({e!r})')
        return 1
    print(f"{len(good)} facts pass for {len({g['slug'] for g in good})} of {len(known)} resorts; {len(bad)} dropped")
    print(' ', ', '.join(f"{k} {len({g['slug'] for g in good if g['fact'] == k})}" for k in FACTS))
    for b in bad:
        print('  dropped', b)
    if not good:
        return 1
    if step == '--claims':
        put(os.path.join(folder, 'claims.json'), good)
    if step == '--write':
        try:
            verdicts = {v['id']: v for v in read(folder, 'verdicts.json')['verdicts']}
            settled = read(folder, 'settled.json') if os.path.exists(os.path.join(folder, 'settled.json')) else {}
            data = json.load(open(OUT, encoding='utf-8')) if os.path.exists(OUT) else {'resorts': {}}
        except (OSError, ValueError, KeyError) as e:
            print(f'No usable second read ({e!r}): nothing written')
            return 1
        for k, f in settled.items():
            slug, kind = k.split('/')[:2]
            f = f and {**raw.get(k, {}), **f}  # (one the check dropped, corrected)
            if f and k not in {g['id'] for g in good}:
                why = problem(kind, f, barred([urlparse(f.get('source') or '').netloc]))
                if slug not in known or why:
                    print(f"{k}: can't be added ({why or 'not in the worklist'})")
                    return 1
                good.append({'id': k, 'slug': slug, 'fact': kind, 'says': f})
        made = p['made'] if real_day(p.get('made')) else date.today().isoformat()
        kept, left = {}, []
        for g in good:
            v = verdicts.get(g['id'], {}).get('verdict')
            if g['id'] in settled:
                g['says'] = {**g['says'], **(settled[g['id']] or {})}
                moved = barred([urlparse(settled[g['id']]['source']).netloc]) if (settled[g['id']] or {}).get('source') else set()
                v = 'dropped by hand' if settled[g['id']] is None else problem(g['fact'], g['says'], moved) or 'confirmed'
            if v == 'confirmed':
                f = {k: x for k, x in g['says'].items() if x is not None and k != 'where'} | {'checked': made}
                kept.setdefault(g['slug'], {}).setdefault(g['fact'], []).append(f)
            else:
                left.append(f"{g['id']}: {v or 'no verdict'}")
        for slug, facts in kept.items():
            data['resorts'].setdefault(slug, {}).update({k: v if k in LISTS else v[0] for k, v in facts.items()})
        # A fact the second read found wrong or gone, or that was dropped by hand, doesn't stay from an earlier year.
        for g in good:
            v = verdicts.get(g['id'], {}).get('verdict')
            if (settled[g['id']] is None if g['id'] in settled else v in ('wrong', 'missing')) and g['fact'] not in kept.get(g['slug'], {}) and data['resorts'].get(g['slug'], {}).pop(g['fact'], None):
                print('  removed the old', g['slug'], g['fact'])
        for k, f in settled.items():
            slug, kind = k.split('/')[:2]
            if f is None and kind not in kept.get(slug, {}) and data['resorts'].get(slug, {}).pop(kind, None):
                print('  removed the old', slug, kind)
        for s in sorted(known):
            old = [k for k, f in data['resorts'].get(s, {}).items() if k not in kept.get(s, {})]
            if old:
                print('  not found again, still from an earlier read:', s, ', '.join(old))
        data.pop('looked', None)
        data['resorts'] = {s: f for s, f in data['resorts'].items() if f}
        data['resorts'] = dict(sorted(data['resorts'].items()))
        put(OUT, data)
        print(f'written: {sum(len(v) for f in kept.values() for v in f.values())} facts for {len(kept)} resorts; left out {len(left)}')
        for x in left:
            print('  left out', x)
    return 0


if __name__ == '__main__':
    args = [a for a in sys.argv[1:] if not a.startswith('--')]
    steps = [a for a in sys.argv[1:] if a.startswith('--')]
    if len(args) != 1 or len(steps) > 1 or steps and steps[0] not in ('--prepare', '--claims', '--write'):
        print(__doc__)
        sys.exit(2)
    sys.exit(main(args[0], steps[0] if steps else ''))
