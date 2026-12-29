<?php

use October\Rain\Database\Schema\Blueprint;
use October\Rain\Database\Updates\Migration;
use Illuminate\Support\Facades\Schema;

/** Each month's snow awards as they were settled (SeasonAwards). */
return new class extends Migration
{
    public function up()
    {
        if (Schema::hasTable('albrightlabs_cantheymakesnow_season_awards')) {
            return;
        }
        Schema::create('albrightlabs_cantheymakesnow_season_awards', function (Blueprint $table) {
            $table->id();
            $table->string('month', 7)->unique();
            $table->mediumText('data');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down()
    {
        Schema::dropIfExists('albrightlabs_cantheymakesnow_season_awards');
    }
};
