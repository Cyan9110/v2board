<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddDeletedAtToRiskBans extends Migration
{
    public function up()
    {
        if (Schema::hasColumn('v2_risk_ban', 'deleted_at')) {
            return;
        }
        Schema::table('v2_risk_ban', function (Blueprint $table) {
            $table->unsignedBigInteger('deleted_at')->nullable();
        });
    }

    public function down()
    {
        Schema::table('v2_risk_ban', function (Blueprint $table) {
            $table->dropColumn('deleted_at');
        });
    }
}
