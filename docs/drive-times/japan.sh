#!/bin/bash
# Japan's drive times (2026-12): the same build as steps 1 and 2 for North America, from
# Geofabrik's Japan extract, in its own folder so the North American graph stays as it is.
# Then run japan-matrix.py (origins: Japan's towns, GeoNames' populated places of 500 or more).
set -euo pipefail
WORK="${WORK:-$HOME/osrm-drive-times}/japan"
UA="cantheymakesnow.com (support@albrightlabs.com)"
mkdir -p "$WORK" && cd "$WORK"
if [ ! -f roads-japan.osm.pbf ]; then
  echo "$(date +%T) downloading japan"
  curl -sS -f -L -A "$UA" -o japan.osm.pbf "https://download.geofabrik.de/asia/japan-latest.osm.pbf"
  ls -la japan.osm.pbf | awk '{print "  " $5/1e9 " GB"}'
  echo "$(date +%T) filtering"
  osmium tags-filter japan.osm.pbf \
    w/highway=motorway,motorway_link,trunk,trunk_link,primary,primary_link,secondary,secondary_link,tertiary,tertiary_link,unclassified \
    -o roads-japan.osm.pbf --overwrite
  rm -f japan.osm.pbf
fi
rm -rf profiles && cp -R "$(brew --prefix osrm-backend)/share/osrm/profiles" profiles && chmod -R u+w profiles
sed -i '' 's/speed_reduction           = 0.8,/speed_reduction           = 1.0,/' profiles/car.lua
grep -q "speed_reduction           = 1.0," profiles/car.lua
# Japan's ordinary roads are much slower than the profile's defaults (85 km/h on trunk roads;
# Japan's usual limit off the expressways is 50 to 60 km/h, often less on mountain roads), so
# ways without a posted limit get these speeds. Calibrated against typical no-traffic times
# (Sapporo to Niseko about 2 h, Nagano to Hakuba about 1 h, Tokyo to Gala Yuzawa about 2 h 20 min).
sed -i '' -e 's/        trunk           = 85,/        trunk           = 50,/' \
          -e 's/        primary         = 65,/        primary         = 45,/' \
          -e 's/        secondary       = 55,/        secondary       = 40,/' \
          -e 's/        tertiary        = 40,/        tertiary        = 32,/' \
          -e 's/        trunk_link      = 40,/        trunk_link      = 35,/' profiles/car.lua
grep -q "        trunk           = 50," profiles/car.lua
rm -f roads-japan.osrm*
echo "$(date +%T) extract"
osrm-extract -p profiles/car.lua -t 8 roads-japan.osm.pbf
echo "$(date +%T) partition"
osrm-partition -t 8 roads-japan.osrm
echo "$(date +%T) customize"
osrm-customize -t 8 roads-japan.osrm
if [ ! -f origins/cities500.txt ]; then
  mkdir -p origins
  curl -sS -f -L -A "$UA" -o origins/cities500.zip "https://download.geonames.org/export/dump/cities500.zip"
  (cd origins && unzip -o -q cities500.zip cities500.txt)
fi
echo "$(date +%T) done"
