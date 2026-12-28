<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use Db;
use October\Rain\Database\Updates\Seeder;

/**
 * Six Japanese resorts on a border were filed under the neighbouring prefecture: their own
 * addresses say Shiga (two), Nagano (three) and Shimane.
 */
class CorrectPrefectures extends Seeder
{
    public function run()
    {
        foreach (['gransnow-okuibuki' => 'SH', 'yunomaru' => 'NA', 'mizuho-highland' => 'SM', 'karuizawa-prince-hotel' => 'NA', 'ohana-resort' => 'SH',
            'takamine-mountain-park' => 'NA'] as $slug => $state) {
            Db::table('albrightlabs_cantheymakesnow_resorts')->where('slug', $slug)->update(['state' => $state, 'updated_at' => now()]);
        }
    }
}
