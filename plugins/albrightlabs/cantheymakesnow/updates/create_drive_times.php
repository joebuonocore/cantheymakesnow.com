<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use Schema;
use October\Rain\Database\Schema\Blueprint;
use October\Rain\Database\Updates\Migration;

/**
 * Drive times: no-traffic drive times from US ZIP areas and Canadian postal areas
 * (drive_origins) to each resort within 6 hours (drive_times), computed from OpenStreetMap
 * with OSRM (docs/drive-times). Filled by seed_drive_times.php and ctms:import-drive-times.
 */
return new class extends Migration
{
    public function up()
    {
        Schema::create('albrightlabs_cantheymakesnow_drive_origins', function(Blueprint $table) {
            $table->integer('id')->unsigned()->primary();
            $table->string('code', 10);
            $table->char('country', 2);
            $table->decimal('lat', 8, 4);
            $table->decimal('lon', 9, 4);
            $table->index(['lat', 'lon'], 'ctms_drive_origins_point');
        });
        Schema::create('albrightlabs_cantheymakesnow_drive_times', function(Blueprint $table) {
            $table->integer('origin_id')->unsigned();
            $table->integer('resort_id')->unsigned();
            $table->smallInteger('minutes')->unsigned();
            $table->primary(['origin_id', 'resort_id'], 'ctms_drive_times_pair');
        });
    }

    public function down()
    {
        Schema::dropIfExists('albrightlabs_cantheymakesnow_drive_times');
        Schema::dropIfExists('albrightlabs_cantheymakesnow_drive_origins');
    }
};
