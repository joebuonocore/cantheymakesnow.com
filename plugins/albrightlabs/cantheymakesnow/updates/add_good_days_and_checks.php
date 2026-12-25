<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use Schema;
use October\Rain\Database\Schema\Blueprint;
use October\Rain\Database\Updates\Migration;

/**
 * "Should I go?" everywhere: snowmaking hours over the next 24 and 72 hours (the pass
 * card's windows, beside the 48-hour figure); good-day alerts on subscriptions (the days
 * of the week to watch, "sat,sun", and the date it last went out); and verdict_checks,
 * each resort's verdict for the day beside what its lift feed showed, to see how often
 * the ratings are right.
 */
return new class extends Migration
{
    public function up()
    {
        Schema::table('albrightlabs_cantheymakesnow_resorts', function(Blueprint $table) {
            $table->smallInteger('last_sm_hours_24')->nullable();
            $table->smallInteger('last_sm_hours_72')->nullable();
        });
        Schema::table('albrightlabs_cantheymakesnow_subscriptions', function(Blueprint $table) {
            $table->string('good_days', 40)->nullable();
            $table->date('good_sent_on')->nullable();
        });
        Schema::create('albrightlabs_cantheymakesnow_verdict_checks', function(Blueprint $table) {
            $table->increments('id');
            $table->integer('resort_id')->unsigned();
            $table->date('date');
            $table->string('rating', 10);
            $table->string('kinds', 120)->nullable();
            $table->smallInteger('lifts_total')->nullable();
            $table->smallInteger('lifts_open_11')->nullable();
            $table->smallInteger('holds_11')->nullable();
            $table->smallInteger('lifts_open_14')->nullable();
            $table->smallInteger('holds_14')->nullable();
            $table->timestamps();
            $table->unique(['resort_id', 'date'], 'ctms_verdict_checks_day');
        });
    }

    public function down()
    {
        Schema::dropIfExists('albrightlabs_cantheymakesnow_verdict_checks');
        Schema::table('albrightlabs_cantheymakesnow_subscriptions', function(Blueprint $table) {
            $table->dropColumn(['good_days', 'good_sent_on']);
        });
        Schema::table('albrightlabs_cantheymakesnow_resorts', function(Blueprint $table) {
            $table->dropColumn(['last_sm_hours_24', 'last_sm_hours_72']);
        });
    }
};
