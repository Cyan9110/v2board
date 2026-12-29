<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CreateUserIpLogTable extends Migration
{
    public function up()
    {
        if (Schema::hasTable('v2_user_ip_log')) {
            return;
        }

        // Create all indexes in the same MySQL statement so retries cannot leave a table without its unique key.
        DB::statement(<<<'SQL'
CREATE TABLE IF NOT EXISTS `v2_user_ip_log` (
    `id` bigint unsigned NOT NULL AUTO_INCREMENT,
    `record_date` date NOT NULL,
    `user_id` bigint unsigned NOT NULL,
    `node_type` varchar(24) NOT NULL,
    `node_id` bigint unsigned NOT NULL,
    `ip` varchar(45) NOT NULL,
    `first_seen_at` int unsigned NOT NULL,
    `last_seen_at` int unsigned NOT NULL,
    `report_count` int unsigned NOT NULL,
    `last_batch` char(32) NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `user_day_node_ip` (`user_id`, `record_date`, `node_type`, `node_id`, `ip`),
    KEY `ip_day` (`ip`, `record_date`),
    KEY `day` (`record_date`)
) ENGINE=InnoDB DEFAULT CHARSET=ascii
SQL
        );
    }

    public function down()
    {
        // The installer or an earlier update may own this table. Preserve its history on rollback.
    }
}
