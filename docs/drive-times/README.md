# Drive times

No-traffic drive times from every US ZIP area, Canadian postal area and Japanese town to each resort within 6 hours, for "drive time" instead of miles on the pass card and the trip planner. Computed once on a Mac from OpenStreetMap with OSRM, shipped in `plugins/albrightlabs/cantheymakesnow/data/drive-times/`, and loaded on deploy (`updates/seed_drive_times.php`, or `php artisan ctms:import-drive-times`). Read by `classes/DriveTimes.php`.

## Re-running (yearly, or when resorts are added)

Needs Homebrew, about 10 GB of free disk while it runs, and an hour or so. Work files go in `~/osrm-drive-times`, outside the repository.

1. `brew install osmium-tool osrm-backend`
2. `./1-roads.sh`: downloads each Geofabrik extract (US regions and Canada, about 18 GB in all, one at a time), keeps only drivable through-roads (motorway to unclassified, plus links), deletes the extract, and merges what's left (about 0.9 GB).
3. `./2-osrm.sh`: builds the OSRM graph (car profile, MLD). The extract step needs more than 8 GB of memory, so run it natively, not in Docker's default VM.
4. Start points, in `~/osrm-drive-times/origins/`:
   - the Census 2020 ZCTA gazetteer (`2020_Gaz_zcta_national.zip`, public domain);
   - GeoNames' Canadian postal areas (`CA.zip`, CC BY 4.0).
5. Export the resorts: `slug,lat,lon` for every enabled resort, to `~/osrm-drive-times/resorts.csv`.
6. Start the router: `osrm-routed --algorithm mld --max-table-size 1000 -i 127.0.0.1 -p 5000 ~/osrm-drive-times/na-roads.osrm`
7. `python3 -I 3-matrix.py ~/osrm-drive-times plugins/albrightlabs/cantheymakesnow/data/drive-times`: writes `origins.csv.gz` (id, code, country, lat, lon) and `times.csv.gz` (resort slug, origin id, minutes; trips of 6 hours or less, from start points within 450 miles in a straight line).
8. Add a migration version that runs `seed_drive_times.php` again, so the new files load on deploy.

## Japan (added 2026-12)

Japan has its own graph, so the North American one stays as it is, and its rows are appended to the same files:

1. `./japan.sh`: downloads Geofabrik's Japan extract (about 2.4 GB), keeps the drivable roads, builds the graph in `~/osrm-drive-times/japan` (with lower speeds for Japan's ordinary roads, calibrated against typical times), and fetches GeoNames' populated places (`cities500.zip`, CC BY 4.0).
2. Start the router on Japan's graph: `osrm-routed --algorithm mld --max-table-size 1000 -i 127.0.0.1 -p 5001 ~/osrm-drive-times/japan/roads-japan.osrm`
3. `python3 -I japan-matrix.py ~/osrm-drive-times/japan plugins/albrightlabs/cantheymakesnow/data/drive-times plugins/albrightlabs/cantheymakesnow/updates/seeds/resorts-japan.json`: start points are Japan's towns of 500 people or more (about 2,200; GeoNames' Japanese postal codes share coarse points, so they aren't used); it replaces any Japanese rows from an earlier run and appends the new ones (origin ids continue after the last).
4. The same migration step loads them (Japan's is `seed_drive_times_japan.php` in v1.23.0). Re-run this after a North American re-run, since that rewrites the files.

## What the numbers mean

- Driving at OSRM's car-profile road speeds with no traffic and no snow. Real trips on a storm day take longer; the site says so wherever it shows a drive time.
- A visitor's point (rounded to about a mile) is matched to the nearest ZIP or postal area centre within 25 miles. The gap is added at 35 mph with roads 1.3 times longer than a straight line. Farther than 25 miles from any area, there's no drive time and the site uses miles.
- Small roads (residential, service) were left out to keep the graph small, so a few minutes of the trip at each end may be missing.

## Licences

- **Road data:** © OpenStreetMap contributors, under the Open Database License (ODbL). The drive-time table is a derived database: How it works credits OpenStreetMap and offers the table, and this folder is the means to recreate it.
- **ZIP areas:** US Census Bureau, public domain.
- **Canadian postal areas and Japanese towns:** GeoNames (CC BY 4.0), credited on How it works.
