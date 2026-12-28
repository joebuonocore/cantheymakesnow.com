<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use Schema;
use October\Rain\Database\Schema\Blueprint;
use October\Rain\Database\Updates\Migration;

/**
 * Pass sale alerts can follow every pass we compare: with the regional passes, their ids together
 * no longer fit pass_news' 120 characters.
 */
return new class extends Migration
{
    public function up()
    {
        Schema::table('albrightlabs_cantheymakesnow_subscriptions', function(Blueprint $table) {
            $table->text('pass_news')->nullable()->change();
        });
    }

    public function down()
    {
        // Left wide: narrowing it could cut someone's passes short.
    }
};
