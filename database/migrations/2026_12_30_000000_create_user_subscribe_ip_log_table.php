<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CreateUserSubscribeIpLogTable extends Migration
{
    public function up()
    {
        if (Schema::hasTable('v2_user_subscribe_ip_log')) return;

        DB::statement(<<<'SQL'
CREATE TABLE IF NOT EXISTS `v2_user_subscribe_ip_log` (
    `id` bigint unsigned NOT NULL AUTO_INCREMENT,
    `record_date` date NOT NULL,
    `user_id` bigint unsigned NOT NULL,
    `ip` varchar(45) NOT NULL,
    `protocol` varchar(64) NOT NULL,
    `user_agent` varchar(255) CHARACTER SET utf8mb4 NOT NULL,
    `ua_hash` char(64) NOT NULL,
    `first_seen_at` int unsigned NOT NULL,
    `last_seen_at` int unsigned NOT NULL,
    `request_count` bigint unsigned NOT NULL,
    `last_batch` char(32) NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `user_day_ip_protocol_ua` (`user_id`, `record_date`, `ip`, `protocol`, `ua_hash`),
    KEY `ip_day` (`ip`, `record_date`),
    KEY `day` (`record_date`)
) ENGINE=InnoDB DEFAULT CHARSET=ascii
SQL
        );
    }

    public function down()
    {
        // Preserve subscription history on rollback, as with the connection IP table.
    }
}
