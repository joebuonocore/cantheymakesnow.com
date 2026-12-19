<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use Schema;
use October\Rain\Database\Schema\Blueprint;
use October\Rain\Database\Updates\Migration;

/**
 * The resort hub (docs/resort-hub/plan.md, R2 to R5): each resort's IDs in
 * outside sources and its profile facts; its runs and lifts (OpenSkiMap);
 * live lift and trail status with the season's opening days; and the
 * corrections visitors suggest.
 */
return new class extends Migration
{
    public function up()
    {
        Schema::table('albrightlabs_cantheymakesnow_resorts', function(Blueprint $table) {
            $table->text('ids')->nullable();
            $table->mediumText('profile')->nullable();
        });
        Schema::create('albrightlabs_cantheymakesnow_resort_terrain', function(Blueprint $table) {
            $table->increments('id');
            $table->unsignedBigInteger('resort_id')->unique();
            $table->longText('runs')->nullable();
            $table->longText('lifts')->nullable();
            $table->text('stats')->nullable();
            $table->date('source_date')->nullable();
            $table->timestamp('imported_at')->nullable();
            $table->timestamps();
        });
        Schema::create('albrightlabs_cantheymakesnow_resort_status', function(Blueprint $table) {
            $table->increments('id');
            $table->unsignedBigInteger('resort_id')->unique();
            $table->string('source', 40);
            $table->mediumText('lifts')->nullable();
            $table->mediumText('trails')->nullable();
            $table->unsignedSmallInteger('lifts_open')->nullable();
            $table->unsignedSmallInteger('lifts_total')->nullable();
            $table->unsignedSmallInteger('trails_open')->nullable();
            $table->unsignedSmallInteger('trails_total')->nullable();
            $table->timestamp('reported_at')->nullable();
            $table->timestamp('fetched_at')->nullable();
            $table->unsignedSmallInteger('failures')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamps();
        });
        Schema::create('albrightlabs_cantheymakesnow_resort_openings', function(Blueprint $table) {
            $table->increments('id');
            $table->unsignedBigInteger('resort_id');
            $table->string('season', 9);
            $table->date('opened_on');
            $table->timestamps();
            $table->unique(['resort_id', 'season'], 'ctms_openings_resort_season_unique');
        });
        Schema::create('albrightlabs_cantheymakesnow_corrections', function(Blueprint $table) {
            $table->increments('id');
            $table->unsignedBigInteger('resort_id')->nullable()->index();
            $table->string('field', 40);
            $table->text('message');
            $table->string('email')->nullable();
            $table->string('ip_hash', 64)->nullable();
            $table->timestamps();
        });
    }

    public function down()
    {
        Schema::dropIfExists('albrightlabs_cantheymakesnow_corrections');
        Schema::dropIfExists('albrightlabs_cantheymakesnow_resort_openings');
        Schema::dropIfExists('albrightlabs_cantheymakesnow_resort_status');
        Schema::dropIfExists('albrightlabs_cantheymakesnow_resort_terrain');
        Schema::table('albrightlabs_cantheymakesnow_resorts', function(Blueprint $table) {
            $table->dropColumn(['ids', 'profile']);
        });
    }
};
