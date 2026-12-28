#!/bin/bash
# The Alps' drive-time graph: Austria, Switzerland, France and Italy, with Bavaria and
# Baden-Württemberg for the drives from southern Germany. Same build as country.sh, but from
# several Geofabrik extracts (about 10.3 GB in all), fetched one at a time and deleted once
# their drivable roads are out, then merged into one graph.
#
# Run: bash alps.sh
set -euo pipefail
WORK="${WORK:-$HOME/osrm-drive-times}/alps"
BASE="https://download.geofabrik.de/europe"
REGIONS="switzerland austria germany/baden-wuerttemberg germany/bayern italy france"
mkdir -p "$WORK" && cd "$WORK"
for r in $REGIONS; do
  n="${r##*/}"
  if [ -f "roads-$n.osm.pbf" ]; then echo "have roads-$n"; continue; fi
  echo "$(date +%T) downloading $n"
  curl -sS -f -L -A "Mozilla/5.0 (Macintosh)" -o "$n.osm.pbf" "$BASE/$r-latest.osm.pbf"
  ls -la "$n.osm.pbf" | awk '{print "  " $5/1e9 " GB"}'
  osmium tags-filter "$n.osm.pbf" \
    w/highway=motorway,motorway_link,trunk,trunk_link,primary,primary_link,secondary,secondary_link,tertiary,tertiary_link,unclassified \
    -o "part-$n.osm.pbf" --overwrite
  mv "part-$n.osm.pbf" "roads-$n.osm.pbf"
  rm -f "$n.osm.pbf"
  ls -la "roads-$n.osm.pbf" | awk '{print "  roads " $5/1e9 " GB"}'
done
echo "$(date +%T) merging"
[ -f alps-roads.osm.pbf ] || osmium merge roads-*.osm.pbf -o alps-roads.osm.pbf
rm -rf profiles && cp -R "$(brew --prefix osrm-backend)/share/osrm/profiles" profiles && chmod -R u+w profiles
# At the posted limits (1.0, as in North America) 13 well-known drives came out 14% short on
# average (Lyon to Val Thorens 2 h 10 for 2 h 30, Geneva to Chamonix 51 min for 1 h 10): mountain
# roads aren't driven at the limit. 0.9 brings them to 5% short, with no traffic.
sed -i '' 's/speed_reduction           = 0.8,/speed_reduction           = 0.9,/' profiles/car.lua
grep -q "speed_reduction           = 0.9," profiles/car.lua
rm -f alps-roads.osrm*
echo "$(date +%T) extract"
osrm-extract -p profiles/car.lua -t 6 alps-roads.osm.pbf
echo "$(date +%T) partition"
osrm-partition -t 6 alps-roads.osrm
echo "$(date +%T) customize"
osrm-customize -t 6 alps-roads.osrm
echo "$(date +%T) done"
