<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use Db;
use October\Rain\Database\Updates\Migration;

/**
 * Four Japanese resorts had a base or summit taken from a lift that has closed (Kusatsu's
 * ropeway to 2,020 m, marked abandoned on the map). Their lowest and highest working lifts
 * instead, from OpenSkiMap, 2026-12-28.
 */
class CorrectPointsOfClosedLifts extends Migration
{
    const TABLE = 'albrightlabs_cantheymakesnow_resorts';

    const POINTS = [
        'appi-kogen' => ['lat' => 40.00171, 'lon' => 140.96979, 'base_elev_ft' => 2061, 'summit_lat' => 39.97816, 'summit_lon' => 140.96028, 'summit_elev_ft' => 4163],
        'kusatsu-onsen' => ['summit_lat' => 36.63017, 'summit_lon' => 138.56211, 'summit_elev_ft' => 5317],
        'shizukuishi' => ['summit_lat' => 39.78615, 'summit_lon' => 140.90431, 'summit_elev_ft' => 3718],
        'tomamu' => ['lat' => 43.065, 'lon' => 142.62326, 'base_elev_ft' => 1924],
    ];

    public function up()
    {
        foreach (self::POINTS as $slug => $point) {
            Db::table(self::TABLE)->where('slug', $slug)->update($point + ['updated_at' => now()]);
        }
    }

    public function down()
    {
        // The old points were wrong; nothing to go back to.
    }
}
