# Add finished batches to the local site. bash add.sh  (every batch with a places.json)
set -e
S=~/ctms-alps; cd 
B=$(cat $S/alps/done.txt) # only batches whose research has been handed in
python3 -I $S/alps/check.py $B
python3 -I $S/alps/dups.py; python3 -I $S/alps/seeds.py $B; python3 -I $S/alps/borders.py; python3 -I $S/alps/load.py $B; python3 -I $S/alps/passes.py
python3 -I $S/alps/prune.py --clear; python3 -I docs/resort-facts/apply.py docs/resort-facts/2026-12-28-europe --write | grep -E "changes|skip|not |Not|bad" | tail -8; python3 -I $S/alps/prune.py; python3 -I $S/alps/barredfix.py; rm -r docs/resort-facts/__pycache__ 2>/dev/null || true
cat > ctms-eu-tmp.php <<'P'
<?php
require 'vendor/autoload.php'; $a = require 'bootstrap/app.php'; $a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB; $t = 'albrightlabs_cantheymakesnow_resorts'; $seen = [];
foreach (json_decode(file_get_contents('plugins/albrightlabs/cantheymakesnow/updates/seeds/resorts-europe.json'), true) as $r) { DB::table($t)->updateOrInsert(['slug' => $r['slug']], $r + ['is_enabled' => true, 'updated_at' => now(), 'created_at' => now()]); $seen[] = $r['slug']; }
$gone = DB::table($t)->where('state', 'like', '__-%')->whereNotIn('slug', $seen)->delete();
echo count($seen), " in Europe, $gone renamed or dropped, ", DB::table($t)->where('is_enabled', 1)->count(), " listed\n";
P
php ctms-eu-tmp.php; rm ctms-eu-tmp.php; php artisan cache:clear | tail -1
