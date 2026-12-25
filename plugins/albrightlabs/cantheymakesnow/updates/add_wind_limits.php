<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use Schema;
use October\Rain\Database\Schema\Blueprint;
use October\Rain\Database\Updates\Migration;

/**
 * Each mountain's wind limit: the day's forecast lift-hour gust beside the lift holds in
 * verdict_checks, and the limit learned from them on each resort (ctms:learn-wind-limits),
 * which "Should I go?" uses in place of the shared thresholds.
 */
return new class extends Migration
{
    public function up()
    {
        Schema::table('albrightlabs_cantheymakesnow_verdict_checks', function(Blueprint $table) {
            $table->smallInteger('gust_mph')->nullable();
        });
        Schema::table('albrightlabs_cantheymakesnow_resorts', function(Blueprint $table) {
            $table->smallInteger('wind_limit_mph')->nullable();
        });
    }

    public function down()
    {
        Schema::table('albrightlabs_cantheymakesnow_verdict_checks', function(Blueprint $table) {
            $table->dropColumn('gust_mph');
        });
        Schema::table('albrightlabs_cantheymakesnow_resorts', function(Blueprint $table) {
            $table->dropColumn('wind_limit_mph');
        });
    }
};
