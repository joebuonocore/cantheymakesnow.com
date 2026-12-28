<?php namespace AlbrightLabs\CanTheyMakeSnow\Updates;

use Schema;
use October\Rain\Database\Schema\Blueprint;
use October\Rain\Database\Updates\Migration;

/** Room for Europe's codes ("CH-VS", "FR-2A"): the state column was two letters wide. */
class WidenStateCodes extends Migration
{
    public function up()
    {
        Schema::table('albrightlabs_cantheymakesnow_resorts', function (Blueprint $table) {
            $table->string('state', 8)->change();
        });
    }

    public function down()
    {
        // Left wide: narrowing would cut Europe's codes.
    }
}
