<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AddDeliveryToSubscribeIpLog extends Migration
{
    public function up()
    {
        if (Schema::hasColumn('v2_user_subscribe_ip_log', 'delivery_hash')) return;

        DB::statement(<<<'SQL'
ALTER TABLE `v2_user_subscribe_ip_log`
    ADD COLUMN `delivery` TEXT CHARACTER SET utf8mb4 NULL,
    ADD COLUMN `delivery_hash` CHAR(64) CHARACTER SET ascii NOT NULL DEFAULT '',
    DROP INDEX `user_day_ip_protocol_ua`,
    ADD UNIQUE KEY `user_day_ip_protocol_ua_delivery`
        (`user_id`, `record_date`, `ip`, `protocol`, `ua_hash`, `delivery_hash`)
SQL
        );
    }

    public function down()
    {
        // Retain snapshots: restoring the former unique key would merge distinct histories.
    }
}
