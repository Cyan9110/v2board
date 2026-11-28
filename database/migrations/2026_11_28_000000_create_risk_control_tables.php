<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateRiskControlTables extends Migration
{
    public function up()
    {
        Schema::create('v2_risk_ban', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('type', 8);
            $table->string('target', 64);
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('source', 12);
            $table->string('reason', 255);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('released_by')->nullable();
            $table->unsignedBigInteger('created_at');
            $table->unsignedBigInteger('expires_at')->index();
            $table->unsignedBigInteger('released_at')->nullable();
            $table->index(['type', 'target', 'released_at'], 'v2_risk_ban_lookup');
        });
        Schema::create('v2_risk_settings', function (Blueprint $table) {
            $table->string('key', 40)->primary();
            $table->longText('value');
        });
        Schema::create('v2_risk_rule_audit', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('user_id');
            $table->text('rules');
            $table->unsignedBigInteger('created_at');
        });
    }

    public function down()
    {
        Schema::dropIfExists('v2_risk_rule_audit');
        Schema::dropIfExists('v2_risk_settings');
        Schema::dropIfExists('v2_risk_ban');
    }
}
