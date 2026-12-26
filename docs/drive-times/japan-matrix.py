"""Japan's drive times (after japan.sh): no-traffic drive times from every Japanese resort to
each of Japan's towns (GeoNames' populated places of 500 people or more; its Japanese postal
codes share coarse points, so they aren't used) within 450 miles in a straight line, from a local OSRM
server on Japan's graph (osrm-routed --algorithm mld -p 5001 roads-japan.osrm). Keeps trips
of 6 hours or less, then appends both to the plugin's data/drive-times files (origin ids
continue after the last one; rerunning replaces the Japanese rows).

Run: python3 -I japan-matrix.py ~/osrm-drive-times/japan <plugin data/drive-times dir> <resorts-japan.json>
"""
import csv, gzip, io, json, math, os, sys, time, urllib.request
from collections import defaultdict

WORK = os.path.expanduser(sys.argv[1])
OUT = sys.argv[2]
RESORTS = json.load(open(sys.argv[3]))
MAX_MILES = 450
MAX_MINUTES = 360
CHUNK = 250
PORT = 5001


def miles(lat1, lon1, lat2, lon2):
    p = math.pi / 180
    a = math.sin((lat2 - lat1) * p / 2) ** 2 + math.cos(lat1 * p) * math.cos(lat2 * p) * math.sin((lon2 - lon1) * p / 2) ** 2
    return 3958.8 * 2 * math.atan2(math.sqrt(a), math.sqrt(1 - a))


# Japan's towns: GeoNames' populated places (500 people or more), coded J and the GeoNames id (the column is 10 wide).
areas = []
with open(os.path.join(WORK, 'origins', 'cities500.txt'), encoding='utf-8') as f:
    for cols in csv.reader(f, delimiter='\t', quoting=csv.QUOTE_NONE):
        if cols[8] == 'JP' and cols[6] == 'P':
            areas.append((f'J{cols[0]}', float(cols[4]), float(cols[5])))
areas.sort()

# The shipped files, without any Japanese rows from an earlier run.
def read(name):
    with gzip.open(os.path.join(OUT, name), 'rt', newline='') as f:
        return list(csv.reader(f))

origins = read('origins.csv.gz')
header_o, origins = origins[0], [r for r in origins[1:] if r[2] != 'JP']
times = read('times.csv.gz')
slugs = {r['slug'] for r in RESORTS}
header_t, times = times[0], [r for r in times[1:] if r[0] not in slugs]
next_id = max(int(r[0]) for r in origins) + 1
jp = [(next_id + i, code, lat, lon) for i, (code, lat, lon) in enumerate(areas)]
print(f'{len(jp)} Japanese towns, {len(RESORTS)} resorts', flush=True)

added = 0
started = time.time()
for n, r in enumerate(RESORTS, 1):
    lat, lon = float(r['lat']), float(r['lon'])
    near = [o for o in jp if miles(lat, lon, o[2], o[3]) <= MAX_MILES]
    for start in range(0, len(near), CHUNK):
        part = near[start:start + CHUNK]
        coords = ';'.join([f'{lon:.5f},{lat:.5f}'] + [f'{o[3]:.5f},{o[2]:.5f}' for o in part])
        url = f'http://127.0.0.1:{PORT}/table/v1/driving/{coords}?sources=0&annotations=duration'
        with urllib.request.urlopen(urllib.request.Request(url), timeout=300) as resp:
            durations = json.load(resp)['durations'][0][1:]
        for o, seconds in zip(part, durations):
            if seconds is not None and seconds / 60 <= MAX_MINUTES:
                times.append([r['slug'], str(o[0]), str(round(seconds / 60))])
                added += 1
    if n % 10 == 0:
        print(f'{n}/{len(RESORTS)} resorts, {added} trips, {time.time() - started:.0f}s', flush=True)

for name, header, rows in (('origins.csv.gz', header_o, origins + [[str(i), c, 'JP', str(round(la, 4)), str(round(lo, 4))] for i, c, la, lo in jp]),
                           ('times.csv.gz', header_t, times)):
    with gzip.open(os.path.join(OUT, name), 'wt', newline='') as f:
        w = csv.writer(f)
        w.writerow(header)
        w.writerows(rows)
print(f'done: {added} Japanese trips; {len(origins) + len(jp)} origins in all', flush=True)
