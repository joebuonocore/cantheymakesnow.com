<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use Schema;
use October\Rain\Database\Schema\Blueprint;
use October\Rain\Database\Updates\Migration;

/**
 * Trip watch: a subscription for a trip's dates (trip_from to trip_to, days at the resorts), at up to
 * four resorts (trip_slugs, "a,b") or at whatever is near a place (area_label, area_lat and area_lon,
 * with trip_within: miles, or "h3" for three hours' drive; trip_pass_only for only the resorts on
 * "passes"). trip_zone is where its days and evenings are counted. trip_state is what it was last
 * told (TripWatch::next).
 */
return new class extends Migration
{
    public function up()
    {
        Schema::table('albrightlabs_cantheymakesnow_subscriptions', function(Blueprint $table) {
            $table->date('trip_from')->nullable();
            $table->date('trip_to')->nullable()->index('ctms_subscriptions_trip_to');
            $table->text('trip_slugs')->nullable();
            $table->string('trip_within', 8)->nullable();
            $table->string('trip_zone', 64)->nullable();
            $table->boolean('trip_pass_only')->default(false);
            $table->text('trip_state')->nullable();
        });
    }

    public function down()
    {
        Schema::table('albrightlabs_cantheymakesnow_subscriptions', function(Blueprint $table) {
            $table->dropIndex('ctms_subscriptions_trip_to');
        });
        Schema::table('albrightlabs_cantheymakesnow_subscriptions', function(Blueprint $table) {
            $table->dropColumn(['trip_from', 'trip_to', 'trip_slugs', 'trip_within', 'trip_zone', 'trip_pass_only', 'trip_state']);
        });
    }
};
