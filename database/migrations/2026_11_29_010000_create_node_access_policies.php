<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateNodeAccessPolicies extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('v2_server_access_policy')) {
            Schema::create('v2_server_access_policy', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->bigIncrements('id');
                $table->string('node_type', 16);
                $table->unsignedBigInteger('node_id');
                $table->unique(['node_type', 'node_id'], 'v2_node_access_target');
            });
        }
        if (!Schema::hasTable('v2_server_access_user')) {
            Schema::create('v2_server_access_user', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->unsignedBigInteger('policy_id');
                $table->unsignedBigInteger('user_id');
                $table->primary(['policy_id', 'user_id']);
                $table->foreign('policy_id')->references('id')->on('v2_server_access_policy')->onDelete('cascade');
            });
        }

        $this->completeConstraints();
    }

    private function completeConstraints(): void
    {
        $connection = Schema::getConnection();
        $grammar = $connection->getQueryGrammar();
        $policy = $grammar->wrapTable('v2_server_access_policy');
        $driver = $connection->getDriverName();
        if ($driver === 'mysql') {
            // MySQL can commit CREATE TABLE before its indexes or foreign keys are added.
            $policyIndexes = array_column($connection->selectFromWriteConnection("SHOW INDEX FROM {$policy}"), 'Key_name');
        } elseif ($driver === 'sqlite') {
            $policyIndexes = array_column($connection->selectFromWriteConnection("PRAGMA index_list({$policy})"), 'name');
        } else {
            return;
        }
        if (!in_array('v2_node_access_target', $policyIndexes, true)) {
            Schema::table('v2_server_access_policy', function (Blueprint $table) {
                $table->unique(['node_type', 'node_id'], 'v2_node_access_target');
            });
        }

        if ($driver !== 'mysql') {
            return; // SQLite declares the grant primary key and foreign key inside CREATE TABLE.
        }
        $grants = $grammar->wrapTable('v2_server_access_user');
        $grantIndexes = $connection->selectFromWriteConnection("SHOW INDEX FROM {$grants}");
        if (!in_array('PRIMARY', array_column($grantIndexes, 'Key_name'), true)) {
            Schema::table('v2_server_access_user', function (Blueprint $table) {
                $table->primary(['policy_id', 'user_id']);
            });
        }

        $prefix = $connection->getTablePrefix();
        $foreignKeys = $connection->selectFromWriteConnection(
            'SELECT 1 FROM information_schema.KEY_COLUMN_USAGE
             WHERE CONSTRAINT_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?
             AND REFERENCED_TABLE_SCHEMA = ? AND REFERENCED_TABLE_NAME = ? AND REFERENCED_COLUMN_NAME = ?',
            [$connection->getDatabaseName(), $prefix . 'v2_server_access_user', 'policy_id',
                $connection->getDatabaseName(), $prefix . 'v2_server_access_policy', 'id']
        );
        if (!$foreignKeys) {
            Schema::table('v2_server_access_user', function (Blueprint $table) {
                $table->foreign('policy_id')->references('id')->on('v2_server_access_policy')->onDelete('cascade');
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('v2_server_access_user');
        Schema::dropIfExists('v2_server_access_policy');
    }
}
