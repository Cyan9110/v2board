<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateSubscribeProtocolRuleTable extends Migration
{
    public function up()
    {
        Schema::create('v2_subscribe_protocol_rule', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name', 128);
            $table->text('ua_regex');
            $table->json('protocols');
            $table->boolean('fallback')->default(true);
            $table->unsignedInteger('sort')->default(0);
            $table->boolean('enable')->default(true);
            $table->unsignedInteger('created_at');
            $table->unsignedInteger('updated_at');
            $table->index(['enable', 'sort', 'id'], 'subscribe_protocol_rule_order');
        });
    }

    public function down()
    {
        Schema::dropIfExists('v2_subscribe_protocol_rule');
    }
}
