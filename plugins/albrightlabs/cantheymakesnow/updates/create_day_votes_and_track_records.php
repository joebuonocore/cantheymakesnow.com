<?php

use October\Rain\Database\Schema\Blueprint;
use October\Rain\Database\Updates\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

/**
 * Show our work: how many gave each answer to "Were you there?" (DayVotes: a count for a resort, a day and an answer,
 * so neither who nor in what order), and each day's How we did figures (TrackRecord), worked out once here so the page has them at once.
 */
return new class extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('albrightlabs_cantheymakesnow_day_votes')) {
            Schema::create('albrightlabs_cantheymakesnow_day_votes', function (Blueprint $table) {
                // Counts, not answers one by one: a row each, even without a time, would keep their order, and beside
                // our server's logs that could tie one to an address.
                $table->unsignedBigInteger('resort_id');
                // MySQL caps identifiers at 64 characters, so the foreign key gets a short name.
                $table->foreign('resort_id', 'ctms_day_votes_resort_fk')->references('id')->on('albrightlabs_cantheymakesnow_resorts')->cascadeOnDelete();
                $table->date('date');
                $table->string('answer', 5);
                $table->unsignedInteger('n')->default(0);
                $table->primary(['resort_id', 'date', 'answer'], 'ctms_day_votes_pk');
            });
        }
        if (!Schema::hasTable('albrightlabs_cantheymakesnow_track_records')) {
            Schema::create('albrightlabs_cantheymakesnow_track_records', function (Blueprint $table) {
                $table->id();
                $table->date('date')->unique();
                $table->mediumText('data');
                $table->timestamp('created_at')->nullable();
            });
        }
        if (!app()->runningUnitTests()) {
            try {
                Artisan::call('ctms:track-record');
            } catch (\Throwable $e) {
                report($e); // the nightly run tries again: no reason to stop a release
            }
        }
    }

    public function down()
    {
        Schema::dropIfExists('albrightlabs_cantheymakesnow_track_records');
        Schema::dropIfExists('albrightlabs_cantheymakesnow_day_votes');
    }
};
