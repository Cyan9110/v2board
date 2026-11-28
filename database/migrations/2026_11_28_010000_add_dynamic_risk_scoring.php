<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddDynamicRiskScoring extends Migration
{
    public function up()
    {
        Schema::create('v2_risk_ip_score', function (Blueprint $table) {
            $table->string('ip', 45)->primary();
            $table->smallInteger('score');
            $table->string('last_reason', 100)->nullable();
            $table->unsignedBigInteger('last_violation_at')->nullable();
            $table->unsignedBigInteger('next_recovery_at')->nullable()->index();
            $table->unsignedBigInteger('expires_at')->nullable()->index();
        });

        Schema::table('v2_risk_ban', function (Blueprint $table) {
            $table->boolean('dynamic')->default(false);
            $table->text('metadata')->nullable();
        });
    }

    public function down()
    {
        Schema::table('v2_risk_ban', function (Blueprint $table) {
            $table->dropColumn('dynamic', 'metadata');
        });
        Schema::dropIfExists('v2_risk_ip_score');
    }
}
