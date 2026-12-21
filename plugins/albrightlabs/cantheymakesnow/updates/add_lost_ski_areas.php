<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use Schema;
use October\Rain\Database\Schema\Blueprint;
use October\Rain\Database\Updates\Migration;

/**
 * Lost ski areas (R10): closed US and Canadian ski areas from OpenSkiMap
 * (from Skimap.org's list), with any mapped runs and lifts and a short
 * history; and area powder alerts limited to the subscriber's passes.
 */
return new class extends Migration
{
    public function up()
    {
        Schema::create('albrightlabs_cantheymakesnow_lost_ski_areas', function(Blueprint $table) {
            $table->increments('id');
            $table->string('slug', 120)->unique();
            $table->string('name');
            $table->string('state', 8)->index();
            $table->string('locality')->nullable();
            $table->decimal('lat', 9, 6);
            $table->decimal('lon', 9, 6);
            $table->string('openskimap_id', 64)->unique();
            $table->string('skimap_id', 32)->nullable();
            $table->text('websites')->nullable();
            $table->unsignedSmallInteger('lift_count')->default(0);
            $table->unsignedSmallInteger('run_count')->default(0);
            $table->mediumText('terrain')->nullable();
            $table->text('history')->nullable();
            $table->timestamps();
        });
        Schema::table('albrightlabs_cantheymakesnow_subscriptions', function(Blueprint $table) {
            $table->string('passes', 255)->nullable()->after('area_radius_mi');
        });
    }

    public function down()
    {
        Schema::table('albrightlabs_cantheymakesnow_subscriptions', function(Blueprint $table) {
            $table->dropColumn('passes');
        });
        Schema::dropIfExists('albrightlabs_cantheymakesnow_lost_ski_areas');
    }
};
