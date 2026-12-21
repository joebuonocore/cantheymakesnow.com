<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use Schema;
use October\Rain\Database\Schema\Blueprint;
use October\Rain\Database\Updates\Migration;

/**
 * The weekly check of the pass websites (ctms:check-passes, PassCheck): per
 * season and pass, a fingerprint of the published data we use, the one our
 * data file matches (verified), when it last matched (shown on the site as
 * the checked date) and when it changed.
 */
return new class extends Migration
{
    public function up()
    {
        Schema::create('albrightlabs_cantheymakesnow_pass_checks', function(Blueprint $table) {
            $table->increments('id');
            $table->string('season', 9);
            $table->string('pass_id', 40);
            $table->string('fingerprint', 40)->nullable();
            $table->mediumText('snapshot')->nullable();
            $table->string('verified_fingerprint', 40)->nullable();
            $table->mediumText('verified_snapshot')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('changed_at')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->unsignedSmallInteger('failures')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamps();
            $table->unique(['season', 'pass_id']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('albrightlabs_cantheymakesnow_pass_checks');
    }
};
