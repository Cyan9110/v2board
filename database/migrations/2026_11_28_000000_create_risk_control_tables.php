<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateRiskControlTables extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('v2_risk_ban')) {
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
        } else {
            $this->completeBanIndexes();
        }
        if (!Schema::hasTable('v2_risk_settings')) {
            Schema::create('v2_risk_settings', function (Blueprint $table) {
                $table->string('key', 40)->primary();
                $table->longText('value');
            });
        } else {
            $this->completeSettingsPrimaryKey();
        }
        if (!Schema::hasTable('v2_risk_rule_audit')) {
            Schema::create('v2_risk_rule_audit', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('user_id');
                $table->text('rules');
                $table->unsignedBigInteger('created_at');
            });
        }
    }

    private function completeBanIndexes(): void
    {
        $connection = Schema::getConnection();
        $table = $connection->getQueryGrammar()->wrapTable('v2_risk_ban');
        $indexes = [];
        if ($connection->getDriverName() === 'mysql') {
            $indexes = array_column($connection->selectFromWriteConnection("SHOW INDEX FROM {$table}"), 'Key_name');
        } elseif ($connection->getDriverName() === 'sqlite') {
            $indexes = array_column($connection->selectFromWriteConnection("PRAGMA index_list({$table})"), 'name');
        } else {
            return;
        }

        $prefix = $connection->getConfig('prefix_indexes') ? $connection->getTablePrefix() : '';
        $required = [
            $prefix . 'v2_risk_ban_user_id_index' => ['user_id'],
            $prefix . 'v2_risk_ban_expires_at_index' => ['expires_at'],
            'v2_risk_ban_lookup' => ['type', 'target', 'released_at'],
        ];
        $missing = array_diff_key($required, array_flip($indexes));
        if ($missing) {
            Schema::table('v2_risk_ban', function (Blueprint $table) use ($missing) {
                foreach ($missing as $name => $columns) {
                    $table->index($columns, $name);
                }
            });
        }
    }

    private function completeSettingsPrimaryKey(): void
    {
        $connection = Schema::getConnection();
        if ($connection->getDriverName() !== 'mysql') {
            return;
        }
        $table = $connection->getQueryGrammar()->wrapTable('v2_risk_settings');
        $indexes = $connection->selectFromWriteConnection("SHOW INDEX FROM {$table}");
        if (!in_array('PRIMARY', array_column($indexes, 'Key_name'), true)) {
            Schema::table('v2_risk_settings', function (Blueprint $table) {
                $table->primary('key');
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('v2_risk_rule_audit');
        Schema::dropIfExists('v2_risk_settings');
        Schema::dropIfExists('v2_risk_ban');
    }
}
