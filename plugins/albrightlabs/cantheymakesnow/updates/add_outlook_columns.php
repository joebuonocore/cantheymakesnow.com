<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use Schema;
use October\Rain\Database\Schema\Blueprint;
use October\Rain\Database\Updates\Migration;

/**
 * The model snow outlook (SnowOutlook) stored per resort, refreshed every
 * few hours, and the models' median beside NOAA's snow in each day's
 * forecast snapshot, so the two can be compared later.
 */
return new class extends Migration
{
    public function up()
    {
        Schema::table('albrightlabs_cantheymakesnow_resorts', function(Blueprint $table) {
            $table->text('last_outlook')->nullable()->after('last_daily');
            $table->timestamp('last_outlook_at')->nullable()->after('last_outlook');
        });
        Schema::table('albrightlabs_cantheymakesnow_forecast_snapshots', function(Blueprint $table) {
            $table->decimal('model_snow_in', 5, 2)->nullable()->after('snow_in');
        });
    }

    public function down()
    {
        Schema::table('albrightlabs_cantheymakesnow_resorts', function(Blueprint $table) {
            $table->dropColumn(['last_outlook', 'last_outlook_at']);
        });
        Schema::table('albrightlabs_cantheymakesnow_forecast_snapshots', function(Blueprint $table) {
            $table->dropColumn('model_snow_in');
        });
    }
};
