<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddEntriesToSubscribeProtocolRule extends Migration
{
    public function up()
    {
        Schema::table('v2_subscribe_protocol_rule', function (Blueprint $table) {
            $table->json('entries')->nullable();
        });
    }

    public function down()
    {
        Schema::table('v2_subscribe_protocol_rule', function (Blueprint $table) {
            $table->dropColumn('entries');
        });
    }
}
