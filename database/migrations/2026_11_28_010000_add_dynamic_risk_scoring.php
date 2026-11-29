<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddDynamicRiskScoring extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('v2_risk_ip_score')) {
            Schema::create('v2_risk_ip_score', function (Blueprint $table) {
                $table->string('ip', 45)->primary();
                $table->smallInteger('score');
                $table->string('last_reason', 100)->nullable();
                $table->unsignedBigInteger('last_violation_at')->nullable();
                $table->unsignedBigInteger('next_recovery_at')->nullable()->index();
                $table->unsignedBigInteger('expires_at')->nullable()->index();
            });
        } else {
            $this->completeMySqlIndexes();
        }

        $needsDynamic = !Schema::hasColumn('v2_risk_ban', 'dynamic');
        $needsMetadata = !Schema::hasColumn('v2_risk_ban', 'metadata');
        if ($needsDynamic || $needsMetadata) {
            Schema::table('v2_risk_ban', function (Blueprint $table) use ($needsDynamic, $needsMetadata) {
                if ($needsDynamic) {
                    $table->boolean('dynamic')->default(false);
                }
                if ($needsMetadata) {
                    $table->text('metadata')->nullable();
                }
            });
        }
    }

    private function completeMySqlIndexes(): void
    {
        $connection = Schema::getConnection();
        if ($connection->getDriverName() !== 'mysql') {
            return;
        }

        // MySQL creates the table and its indexes in separate statements.
        $tableName = $connection->getQueryGrammar()->wrapTable('v2_risk_ip_score');
        $indexes = $connection->selectFromWriteConnection("SHOW INDEX FROM {$tableName}");
        $hasPrimary = in_array('PRIMARY', array_column($indexes, 'Key_name'), true);
        $indexedColumns = [];
        foreach ($indexes as $index) {
            if ((int)$index->Seq_in_index === 1) {
                $indexedColumns[] = $index->Column_name;
            }
        }
        $missingIndexes = array_diff(['next_recovery_at', 'expires_at'], $indexedColumns);
        if ($hasPrimary && !$missingIndexes) {
            return;
        }

        Schema::table('v2_risk_ip_score', function (Blueprint $table) use ($hasPrimary, $missingIndexes) {
            if (!$hasPrimary) {
                $table->primary('ip');
            }
            foreach ($missingIndexes as $column) {
                $table->index($column);
            }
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
