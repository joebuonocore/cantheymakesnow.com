#!/bin/bash
# Step 2 of the drive-time build: build the OSRM route graph (car profile, MLD) from the
# filtered roads. Uses Homebrew's OSRM (brew install osrm-backend), which can use all of the
# Mac's memory; Docker's VM was too small for North America at 8 GB.
# The stock car profile drives at 80% of posted limits (speed_reduction = 0.8), which made
# trips about 20% longer than typical no-traffic times; ours uses the posted limits.
set -euo pipefail
WORK="${WORK:-$HOME/osrm-drive-times}"
cd "$WORK"
rm -rf profiles && cp -R "$(brew --prefix osrm-backend)/share/osrm/profiles" profiles && chmod -R u+w profiles
sed -i '' 's/speed_reduction           = 0.8,/speed_reduction           = 1.0,/' profiles/car.lua
grep -q "speed_reduction           = 1.0," profiles/car.lua
rm -f na-roads.osrm*
echo "$(date +%T) extract"
osrm-extract -p profiles/car.lua -t 8 na-roads.osm.pbf
echo "$(date +%T) partition"
osrm-partition -t 8 na-roads.osrm
echo "$(date +%T) customize"
osrm-customize -t 8 na-roads.osrm
echo "$(date +%T) done"
