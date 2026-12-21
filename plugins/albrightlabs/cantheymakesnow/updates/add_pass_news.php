<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use Schema;
use October\Rain\Database\Schema\Blueprint;
use October\Rain\Database\Updates\Migration;

/**
 * Pass sale alerts: a subscription for news about season passes (pass_news: pass ids such
 * as "epic,ikon"), and the events it has already been sent (pass_news_sent: JSON keys).
 */
return new class extends Migration
{
    public function up()
    {
        Schema::table('albrightlabs_cantheymakesnow_subscriptions', function(Blueprint $table) {
            $table->string('pass_news', 120)->nullable();
            $table->text('pass_news_sent')->nullable();
        });
    }

    public function down()
    {
        Schema::table('albrightlabs_cantheymakesnow_subscriptions', function(Blueprint $table) {
            $table->dropColumn(['pass_news', 'pass_news_sent']);
        });
    }
};
