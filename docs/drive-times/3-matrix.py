"""Step 3 of the drive-time build: no-traffic drive times from every resort to every US ZIP
area (Census 2020 ZCTA gazetteer) and Canadian postal area (GeoNames CA, FSA level) within
450 miles in a straight line, from a local OSRM server (osrm-routed on port 5000). Keeps
trips of 6 hours or less. Writes origins.csv (id, code, country, lat, lon) and times.csv
(resort slug, origin id, minutes), then gzips both into the plugin's data/drive-times/.

Run: python3 -I 3-matrix.py ~/osrm-drive-times <output dir>
"""
import csv, gzip, json, math, os, sys, time, urllib.request

WORK = os.path.expanduser(sys.argv[1])
OUT = sys.argv[2]
MAX_MILES = 450
MAX_MINUTES = 360
CHUNK = 250


def miles(lat1, lon1, lat2, lon2):
    p = math.pi / 180
    a = math.sin((lat2 - lat1) * p / 2) ** 2 + math.cos(lat1 * p) * math.cos(lat2 * p) * math.sin((lon2 - lon1) * p / 2) ** 2
    return 3958.8 * 2 * math.atan2(math.sqrt(a), math.sqrt(1 - a))


origins = []
with open(os.path.join(WORK, 'origins', '2020_Gaz_zcta_national.txt')) as f:
    for row in csv.DictReader(f, delimiter='\t'):
        row = {k.strip(): v.strip() for k, v in row.items()}
        origins.append((row['GEOID'], 'US', float(row['INTPTLAT']), float(row['INTPTLONG'])))
with open(os.path.join(WORK, 'origins', 'CA.txt')) as f:
    for cols in csv.reader(f, delimiter='\t'):
        origins.append((cols[1], 'CA', float(cols[9]), float(cols[10])))
resorts = list(csv.DictReader(open(os.path.join(WORK, 'resorts.csv'))))
print(f'{len(origins)} origins, {len(resorts)} resorts', flush=True)

os.makedirs(OUT, exist_ok=True)
with gzip.open(os.path.join(OUT, 'origins.csv.gz'), 'wt', newline='') as f:
    w = csv.writer(f)
    w.writerow(['id', 'code', 'country', 'lat', 'lon'])
    for i, (code, country, lat, lon) in enumerate(origins, 1):
        w.writerow([i, code, country, round(lat, 4), round(lon, 4)])

rows = 0
started = time.time()
with gzip.open(os.path.join(OUT, 'times.csv.gz'), 'wt', newline='') as f:
    w = csv.writer(f)
    w.writerow(['resort', 'origin', 'minutes'])
    for n, r in enumerate(resorts, 1):
        lat, lon = float(r['lat']), float(r['lon'])
        near = [(i, o) for i, o in enumerate(origins, 1) if miles(lat, lon, o[2], o[3]) <= MAX_MILES]
        for start in range(0, len(near), CHUNK):
            part = near[start:start + CHUNK]
            coords = ';'.join([f'{lon:.5f},{lat:.5f}'] + [f'{o[3]:.5f},{o[2]:.5f}' for _, o in part])
            url = f'http://127.0.0.1:5000/table/v1/driving/{coords}?sources=0&annotations=duration'
            req = urllib.request.Request(url, method='GET')
            with urllib.request.urlopen(req, timeout=300) as resp:
                durations = json.load(resp)['durations'][0][1:]
            for (i, _), seconds in zip(part, durations):
                if seconds is not None and seconds / 60 <= MAX_MINUTES:
                    w.writerow([r['slug'], i, round(seconds / 60)])
                    rows += 1
        if n % 25 == 0:
            print(f'{n}/{len(resorts)} resorts, {rows} trips, {time.time() - started:.0f}s', flush=True)
print(f'done: {rows} trips in {time.time() - started:.0f}s', flush=True)
