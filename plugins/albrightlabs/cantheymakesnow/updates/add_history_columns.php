<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use Schema;
use October\Rain\Database\Schema\Blueprint;
use October\Rain\Database\Updates\Migration;

/**
 * The hourly log keeps the conditions behind each wet-bulb (so history can
 * be recalculated later) plus wind and chance of precipitation; resorts get
 * their precomputed season bests (ctms:rollup).
 */
return new class extends Migration
{
    public function up()
    {
        Schema::table('albrightlabs_cantheymakesnow_resort_hours', function(Blueprint $table) {
            $table->decimal('base_temp_c', 5, 2)->nullable()->after('summit_wet_bulb');
            $table->decimal('base_rh', 5, 2)->nullable()->after('base_temp_c');
            $table->decimal('summit_temp_c', 5, 2)->nullable()->after('base_rh');
            $table->decimal('summit_rh', 5, 2)->nullable()->after('summit_temp_c');
            $table->smallInteger('wind_mph')->unsigned()->nullable()->after('summit_rh');
            $table->smallInteger('gust_mph')->unsigned()->nullable()->after('wind_mph');
            $table->tinyInteger('precip_pct')->unsigned()->nullable()->after('gust_mph');
        });
        Schema::table('albrightlabs_cantheymakesnow_resorts', function(Blueprint $table) {
            $table->text('season_stats')->nullable()->after('last_daily');
        });
    }

    public function down()
    {
        Schema::table('albrightlabs_cantheymakesnow_resort_hours', function(Blueprint $table) {
            $table->dropColumn(['base_temp_c', 'base_rh', 'summit_temp_c', 'summit_rh', 'wind_mph', 'gust_mph', 'precip_pct']);
        });
        Schema::table('albrightlabs_cantheymakesnow_resorts', function(Blueprint $table) {
            $table->dropColumn('season_stats');
        });
    }
};
