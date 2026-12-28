"""Europe's drive times (after alps.sh): no-traffic drive times to every resort in Austria,
Switzerland, France and Italy from their towns, and from those of Liechtenstein, Bavaria and
Baden-Württemberg (GeoNames' places of 5,000 people or more; a visitor's point is matched to the
nearest). Within 450 miles in a straight line; keeps trips of 6 hours or less. Origin codes are
E + GeoNames id, and ids continue after the last one. Rerunning replaces all of Europe's rows, so
pass every European resort.

The router: osrm-routed --algorithm mld --max-table-size 8000 -i 127.0.0.1 -p 5003 alps-roads.osrm
Run: python3 -I europe-matrix.py <cities500.txt> <plugin data/drive-times dir> <resorts-europe.json> [<out dir>]
"""
import csv, gzip, json, math, os, sys, time, urllib.request
from concurrent.futures import ThreadPoolExecutor

TOWNS, SRC = os.path.expanduser(sys.argv[1]), sys.argv[2]
RESORTS = json.load(open(sys.argv[3], encoding='utf-8')); OUT = sys.argv[4] if len(sys.argv) > 4 else SRC
EUROPE = ('AT', 'CH', 'FR', 'IT', 'LI', 'DE')  # by country: New Brunswick's postal codes start with E too
MIN_PEOPLE, MAX_MILES, MAX_MINUTES, CHUNK, PORT = 5000, 450, 360, 3000, 5003


def miles(lat1, lon1, lat2, lon2):
    p = math.pi / 180
    a = math.sin((lat2 - lat1) * p / 2) ** 2 + math.cos(lat1 * p) * math.cos(lat2 * p) * math.sin((lon2 - lon1) * p / 2) ** 2
    return 3958.8 * 2 * math.atan2(math.sqrt(a), math.sqrt(1 - a))


def read(name):
    with gzip.open(os.path.join(SRC, name), 'rt', newline='') as f:
        return list(csv.reader(f))


towns = []
with open(TOWNS, encoding='utf-8') as f:
    for c in csv.reader(f, delimiter='\t', quoting=csv.QUOTE_NONE):
        if c[6] == 'P' and int(c[14] or 0) >= MIN_PEOPLE and (c[8] in ('AT', 'CH', 'FR', 'IT', 'LI') or (c[8] == 'DE' and c[10] in ('01', '02'))):
            towns.append((f'E{c[0]}', c[8], round(float(c[4]), 4), round(float(c[5]), 4)))
towns.sort()
origins = read('origins.csv.gz'); head_o, origins = origins[0], [r for r in origins[1:] if r[2] not in EUROPE]
slugs = {r['slug'] for r in RESORTS}; times = read('times.csv.gz'); head_t, times = times[0], times[1:]
first = max(int(r[0]) for r in origins) + 1
old = {r[0] for r in read('origins.csv.gz')[1:] if r[2] in EUROPE}
times = [r for r in times if r[1] not in old and r[0] not in slugs]
start_points = [(first + i, *t) for i, t in enumerate(towns)]


def trips(r):
    lat, lon = float(r['lat']), float(r['lon']); near = [o for o in start_points if miles(lat, lon, o[3], o[4]) <= MAX_MILES]; out = []
    for i in range(0, len(near), CHUNK):
        part = near[i:i + CHUNK]; coords = ';'.join([f'{lon:.5f},{lat:.5f}'] + [f'{o[4]:.5f},{o[3]:.5f}' for o in part])
        with urllib.request.urlopen(f'http://127.0.0.1:{PORT}/table/v1/driving/{coords}?sources=0&annotations=duration', timeout=300) as resp:
            out += [[r['slug'], o[0], round(s / 60)] for o, s in zip(part, json.load(resp)['durations'][0][1:]) if s is not None and s / 60 <= MAX_MINUTES]
    return r['slug'], out


began = time.time(); new = []; none = []
with ThreadPoolExecutor(6) as pool:
    for slug, out in pool.map(trips, RESORTS):
        new += out
        if not out:
            none.append(slug)
for name, head, rows in (('origins.csv.gz', head_o, origins + [list(o) for o in start_points]), ('times.csv.gz', head_t, times + new)):
    tmp = os.path.join(OUT, name + '.tmp')
    with gzip.open(tmp, 'wt', newline='') as f:
        w = csv.writer(f); w.writerow(head); w.writerows(rows)
    os.replace(tmp, os.path.join(OUT, name))
print(f'{len(RESORTS)} resorts, {len(start_points)} towns, {len(new)} trips, {len(times) + len(new)} in all, {time.time() - began:.0f}s; no trips: {none}')
