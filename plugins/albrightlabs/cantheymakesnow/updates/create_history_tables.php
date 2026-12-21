<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use Schema;
use October\Rain\Database\Schema\Blueprint;
use October\Rain\Database\Updates\Migration;

/**
 * More history: the nearest station's readings, the first 7-day forecast
 * of each day, daily page views per resort, and a daily rollup of the
 * hourly log (ctms:rollup) for the season stats and leaderboards.
 */
return new class extends Migration
{
    public function up()
    {
        Schema::create('albrightlabs_cantheymakesnow_resort_observations', function(Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('resort_id');
            // MySQL caps identifiers at 64 characters, so the foreign key gets a short name.
            $table->foreign('resort_id', 'ctms_resort_obs_resort_fk')->references('id')->on('albrightlabs_cantheymakesnow_resorts')->cascadeOnDelete();
            $table->timestamp('observed_at');
            $table->string('station_id', 16)->nullable();
            $table->string('station_name')->nullable();
            $table->decimal('temp_c', 5, 2)->nullable();
            $table->decimal('rh', 5, 2)->nullable();
            $table->smallInteger('wind_mph')->unsigned()->nullable();
            $table->smallInteger('gust_mph')->unsigned()->nullable();
            $table->string('text')->nullable();
            $table->timestamps();
            $table->unique(['resort_id', 'observed_at'], 'ctms_resort_obs_resort_time_unique');
        });

        Schema::create('albrightlabs_cantheymakesnow_forecast_snapshots', function(Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('resort_id');
            // MySQL caps identifiers at 64 characters, so the foreign key gets a short name.
            $table->foreign('resort_id', 'ctms_snapshots_resort_fk')->references('id')->on('albrightlabs_cantheymakesnow_resorts')->cascadeOnDelete();
            $table->date('issued_on');
            $table->date('target_date');
            $table->tinyInteger('sm_hours')->unsigned()->default(0);
            $table->tinyInteger('great_hours')->unsigned()->default(0);
            $table->decimal('coldest_wb', 5, 2)->nullable();
            $table->decimal('snow_in', 5, 2)->nullable();
            $table->decimal('high_c', 5, 2)->nullable();
            $table->decimal('low_c', 5, 2)->nullable();
            $table->tinyInteger('hours_covered')->unsigned()->default(0);
            $table->timestamp('created_at')->nullable();
            $table->unique(['resort_id', 'issued_on', 'target_date'], 'ctms_snapshots_resort_issued_target_unique');
        });

        Schema::create('albrightlabs_cantheymakesnow_resort_lookup_days', function(Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('resort_id');
            // MySQL caps identifiers at 64 characters, so the foreign key gets a short name.
            $table->foreign('resort_id', 'ctms_lookup_days_resort_fk')->references('id')->on('albrightlabs_cantheymakesnow_resorts')->cascadeOnDelete();
            $table->date('date');
            $table->integer('lookups')->unsigned()->default(0);
            $table->unique(['resort_id', 'date'], 'ctms_lookup_days_resort_date_unique');
        });

        Schema::create('albrightlabs_cantheymakesnow_resort_days', function(Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('resort_id');
            // MySQL caps identifiers at 64 characters, so the foreign key gets a short name.
            $table->foreign('resort_id', 'ctms_resort_days_resort_fk')->references('id')->on('albrightlabs_cantheymakesnow_resorts')->cascadeOnDelete();
            $table->date('date');
            $table->tinyInteger('sm_hours')->unsigned()->default(0);
            $table->tinyInteger('great_hours')->unsigned()->default(0);
            $table->decimal('coldest_wb', 5, 2)->nullable();
            $table->decimal('snow_in', 5, 2)->default(0);
            $table->tinyInteger('hours_logged')->unsigned()->default(0);
            $table->timestamps();
            $table->unique(['resort_id', 'date'], 'ctms_resort_days_resort_date_unique');
            $table->index('date');
        });
    }

    public function down()
    {
        Schema::dropIfExists('albrightlabs_cantheymakesnow_resort_days');
        Schema::dropIfExists('albrightlabs_cantheymakesnow_resort_lookup_days');
        Schema::dropIfExists('albrightlabs_cantheymakesnow_forecast_snapshots');
        Schema::dropIfExists('albrightlabs_cantheymakesnow_resort_observations');
    }
};
