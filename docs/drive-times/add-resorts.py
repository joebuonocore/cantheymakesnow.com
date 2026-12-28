"""Drive times for new resorts only, without recomputing the rest: from each resort to the start
points already in the plugin's data/drive-times/origins.csv.gz (US ZIP and Canadian postal areas
together, or one country's towns), within 450 miles in a straight line, on a local OSRM server
running that graph. Keeps trips of 6 hours or less and adds them to times.csv.gz, replacing the
rows of the resorts it found trips for; every other resort's rows stay.

Run: python3 -I add-resorts.py NA <plugin data/drive-times dir> <resorts.json> [port]
Countries: NA (US and Canada, na-roads.osrm), JP, AU or NZ (their own graphs). The JSON is a seed
file: a list of {slug, state, lat, lon}; only that country's resorts are used, told apart by "cc"
when it's there (US, CA, JP, AU, NZ).
"""
import csv, gzip, json, math, os, sys, time, urllib.request

AREA = sys.argv[1].upper()
OUT = sys.argv[2]
PORT = int(sys.argv[4]) if len(sys.argv) > 4 else 5000
COUNTRIES = {'NA': ('US', 'CA')}.get(AREA, (AREA,))
RESORTS = [r for r in json.load(open(sys.argv[3], encoding='utf-8')) if r.get('cc', COUNTRIES[0]) in COUNTRIES]
MAX_MILES = 450
MAX_MINUTES = 360
CHUNK = 250


def miles(lat1, lon1, lat2, lon2):
    p = math.pi / 180
    a = math.sin((lat2 - lat1) * p / 2) ** 2 + math.cos(lat1 * p) * math.cos(lat2 * p) * math.sin((lon2 - lon1) * p / 2) ** 2
    return 3958.8 * 2 * math.atan2(math.sqrt(a), math.sqrt(1 - a))


def read(name):
    with gzip.open(os.path.join(OUT, name), 'rt', newline='') as f:
        return list(csv.reader(f))


origins = [(r[0], float(r[3]), float(r[4])) for r in read('origins.csv.gz')[1:] if r[2] in COUNTRIES]
times = read('times.csv.gz')
header, times = times[0], times[1:]
print(f'{len(RESORTS)} resorts, {len(origins)} start points', flush=True)

started = time.time()
added = []
for r in RESORTS:
    lat, lon = float(r['lat']), float(r['lon'])
    near = [o for o in origins if miles(lat, lon, o[1], o[2]) <= MAX_MILES]
    before = len(added)
    for start in range(0, len(near), CHUNK):
        part = near[start:start + CHUNK]
        coords = ';'.join([f'{lon:.5f},{lat:.5f}'] + [f'{o[2]:.5f},{o[1]:.5f}' for o in part])
        url = f'http://127.0.0.1:{PORT}/table/v1/driving/{coords}?sources=0&annotations=duration'
        with urllib.request.urlopen(url, timeout=300) as resp:
            durations = json.load(resp)['durations'][0][1:]
        added += [[r['slug'], o[0], round(s / 60)] for o, s in zip(part, durations) if s is not None and s / 60 <= MAX_MINUTES]
    if len(added) == before:
        print(f"no trips: {r['slug']}", flush=True)

# Only resorts with new trips lose their old rows: a seed that lists other countries' too is safe.
found = {r[0] for r in added}
times = [r for r in times if r[0] not in found]

# Written whole to a new file first, so a failure never leaves half a table.
tmp = os.path.join(OUT, 'times.csv.gz.tmp')
with gzip.open(tmp, 'wt', newline='') as f:
    w = csv.writer(f)
    w.writerow(header)
    w.writerows(times)
    w.writerows(added)
os.replace(tmp, os.path.join(OUT, 'times.csv.gz'))
print(f'{len(added)} trips added, {len(times) + len(added)} in all, {time.time() - started:.0f}s', flush=True)
