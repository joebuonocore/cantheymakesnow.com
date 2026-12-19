<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use Schema;
use October\Rain\Database\Schema\Blueprint;
use October\Rain\Database\Updates\Migration;

/**
 * Lift and terrain alerts (R6): a daily log of what each resort with a
 * status feed had open (resort_status_days, from ctms:refresh-status), and
 * the alert switch on subscriptions (off for everyone who signed up before).
 */
return new class extends Migration
{
    public function up()
    {
        Schema::create('albrightlabs_cantheymakesnow_resort_status_days', function(Blueprint $table) {
            $table->increments('id');
            $table->unsignedBigInteger('resort_id');
            $table->date('date');
            $table->text('open_lifts')->nullable();
            $table->mediumText('open_trails')->nullable();
            $table->unsignedSmallInteger('lifts_open_max')->default(0);
            $table->unsignedSmallInteger('trails_open_max')->default(0);
            $table->timestamps();
            $table->unique(['resort_id', 'date'], 'ctms_status_days_resort_date_unique');
        });
        Schema::table('albrightlabs_cantheymakesnow_subscriptions', function(Blueprint $table) {
            $table->boolean('lifts')->default(false)->after('powder_threshold_in');
            $table->date('last_lifts_sent_on')->nullable()->after('last_powder_sent_at');
        });
    }

    public function down()
    {
        Schema::table('albrightlabs_cantheymakesnow_subscriptions', function(Blueprint $table) {
            $table->dropColumn(['lifts', 'last_lifts_sent_on']);
        });
        Schema::dropIfExists('albrightlabs_cantheymakesnow_resort_status_days');
    }
};
