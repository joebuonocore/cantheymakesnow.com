<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use Schema;
use October\Rain\Database\Schema\Blueprint;
use October\Rain\Database\Updates\Migration;

/**
 * "Should I go?": each resort keeps its first day's rating (for the home page and the
 * embed JSON). The Thursday "where to ski this weekend" email: an opt-in on area
 * subscriptions, and the date it last went out.
 */
return new class extends Migration
{
    public function up()
    {
        Schema::table('albrightlabs_cantheymakesnow_resorts', function(Blueprint $table) {
            $table->text('last_verdict')->nullable();
        });
        Schema::table('albrightlabs_cantheymakesnow_subscriptions', function(Blueprint $table) {
            $table->boolean('weekend')->default(false);
            $table->date('last_weekend_sent_on')->nullable();
        });
    }

    public function down()
    {
        Schema::table('albrightlabs_cantheymakesnow_subscriptions', function(Blueprint $table) {
            $table->dropColumn(['weekend', 'last_weekend_sent_on']);
        });
        Schema::table('albrightlabs_cantheymakesnow_resorts', function(Blueprint $table) {
            $table->dropColumn('last_verdict');
        });
    }
};
