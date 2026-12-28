# Drive times

No-traffic drive times from every US ZIP area, Canadian postal area and town in Japan, Australia and New Zealand to each resort within 6 hours (and from the larger towns around the Alps, below), for "drive time" instead of miles on the pass card and the trip planner. Computed once on a Mac from OpenStreetMap with OSRM, shipped in `plugins/albrightlabs/cantheymakesnow/data/drive-times/`, and loaded on deploy (`updates/seed_drive_times.php`, or `php artisan ctms:import-drive-times`). Read by `classes/DriveTimes.php`.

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

## Adding a few resorts

No need to run everything again: start the router on the country's graph and run `python3 -I add-resorts.py NA <data/drive-times> <seed.json>` (or `JP`, `AU`, `NZ`, with port 5001). It uses the start points already in the files and adds only the new resorts' rows (a resort it finds no trips for keeps its old ones, so a seed listing several countries is safe, but give each resort a `cc` to skip the wrong ones faster). Then a migration step reloads the files (`seed_drive_times_2027.php`).

## Japan, Australia and New Zealand (added 2026-12)

Each country has its own graph, so the North American one stays as it is, and its rows are appended to the same files:

1. `bash country.sh japan` (or `australia`, `new-zealand`): downloads the country's Geofabrik extract (Japan about 2.4 GB), keeps the drivable roads, builds the graph in `~/osrm-drive-times/<country>` (Japan with lower speeds for its ordinary roads, calibrated against typical times), and fetches GeoNames' populated places (`cities500.zip`, CC BY 4.0).
2. Start the router on that graph: `osrm-routed --algorithm mld --max-table-size 1000 -i 127.0.0.1 -p 5001 ~/osrm-drive-times/japan/roads-japan.osrm`
3. `python3 -I country-matrix.py JP ~/osrm-drive-times/japan plugins/albrightlabs/cantheymakesnow/data/drive-times plugins/albrightlabs/cantheymakesnow/updates/seeds/resorts-japan.json plugins/albrightlabs/cantheymakesnow/updates/seeds/resorts-japan-2.json` (AU and NZ the same with their own seeds): start points are the country's towns of 500 people or more (Japan about 2,200; GeoNames' Japanese postal codes share coarse points, so towns are used); it replaces that country's rows from an earlier run and appends the new ones (origin ids continue after the last). Pass every seed file for the country.
4. A migration step loads them (`seed_drive_times_japan.php` in v1.23.0, rerun in v1.24.0 with the Australian and New Zealand rows). Re-run these after a North American re-run, since that rewrites the files.

## What the numbers mean

- Driving at OSRM's car-profile road speeds with no traffic and no snow. Real trips on a storm day take longer; the site says so wherever it shows a drive time.
- A visitor's point (rounded to about a mile) is matched to the nearest ZIP area, postal area or (in Japan, Australia and New Zealand) town within 25 miles. The gap is added at 35 mph with roads 1.3 times longer than a straight line. Farther than 25 miles from any area, there's no drive time and the site uses miles.
- Small roads (residential, service) were left out to keep the graph small, so a few minutes of the trip at each end may be missing.

## Licences

- **Road data:** © OpenStreetMap contributors, under the Open Database License (ODbL). The drive-time table is a derived database: How it works credits OpenStreetMap and offers the table, and this folder is the means to recreate it.
- **ZIP areas:** US Census Bureau, public domain.
- **Canadian postal areas, and towns in Japan, Australia and New Zealand:** GeoNames (CC BY 4.0), credited on How it works.

## Europe

`alps.sh` builds one graph from Austria, Switzerland, France, Italy, Bavaria and Baden-Württemberg, at 0.9 of posted speeds: at full speed, 13 known drives came out 14% short, at 0.9 they come out 5% short with no traffic. Then `europe-matrix.py` works out every resort from towns of 5,000 people or more in those countries, Liechtenstein and southern Germany (about 5,800; origin codes start with E). About 40 minutes for 800 resorts. It replaces all of Europe's rows, so pass the whole of `updates/seeds/resorts-europe.json`.

