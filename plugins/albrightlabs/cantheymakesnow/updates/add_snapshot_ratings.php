<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use Schema;
use October\Rain\Database\Schema\Blueprint;
use October\Rain\Database\Updates\Migration;

/**
 * Each day's "Should I go?" rating beside its forecast snapshot, as first given that day: what
 * changed since yesterday, and how often a rating moves. It can't be worked out afterwards.
 */
return new class extends Migration
{
    public function up()
    {
        Schema::table('albrightlabs_cantheymakesnow_forecast_snapshots', function(Blueprint $table) {
            $table->string('rating', 10)->nullable()->after('hours_covered');
            $table->tinyInteger('score')->nullable()->after('rating');
        });
    }

    public function down()
    {
        Schema::table('albrightlabs_cantheymakesnow_forecast_snapshots', function(Blueprint $table) {
            $table->dropColumn(['rating', 'score']);
        });
    }
};
