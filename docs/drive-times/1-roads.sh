#!/bin/bash
# Step 1 of the drive-time build (see README.md here): download each Geofabrik extract
# in turn, keep only drivable through-roads, delete the extract, then merge.
# Work happens in ~/osrm-drive-times, outside the repository (the files are large).
set -euo pipefail
WORK="${WORK:-$HOME/osrm-drive-times}"
UA="cantheymakesnow.com (support@albrightlabs.com)"
REGIONS="us-northeast us-midwest us-south us-west us-pacific canada"
mkdir -p "$WORK" && cd "$WORK"
for r in $REGIONS; do
  if [ -f "roads-$r.osm.pbf" ]; then echo "have roads-$r"; continue; fi
  echo "$(date +%T) downloading $r"
  curl -sS -f -L -A "$UA" -o "$r.osm.pbf" "https://download.geofabrik.de/north-america/$r-latest.osm.pbf"
  ls -la "$r.osm.pbf" | awk '{print "  " $5/1e9 " GB"}'
  echo "$(date +%T) filtering $r"
  osmium tags-filter "$r.osm.pbf" \
    w/highway=motorway,motorway_link,trunk,trunk_link,primary,primary_link,secondary,secondary_link,tertiary,tertiary_link,unclassified \
    -o "roads-$r.osm.pbf" --overwrite
  rm -f "$r.osm.pbf"
  ls -la "roads-$r.osm.pbf" | awk '{print "  roads " $5/1e9 " GB"}'
done
echo "$(date +%T) merging"
osmium merge roads-*.osm.pbf -o na-roads.osm.pbf --overwrite
ls -la na-roads.osm.pbf | awk '{print "merged " $5/1e9 " GB"}'
echo "$(date +%T) done"
