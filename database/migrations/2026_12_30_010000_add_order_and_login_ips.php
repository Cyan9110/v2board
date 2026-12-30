<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AddOrderAndLoginIps extends Migration
{
    public function up()
    {
        if (!Schema::hasColumn('v2_order', 'order_ip')) {
            DB::statement('ALTER TABLE v2_order ADD order_ip VARCHAR(45) NULL');
        }
        if (!Schema::hasColumn('v2_user', 'last_login_ip')) {
            DB::statement('ALTER TABLE v2_user ADD last_login_ip VARCHAR(45) NULL');
            return;
        }

        $column = DB::selectOne("SHOW COLUMNS FROM v2_user WHERE Field = 'last_login_ip'");
        if (strtolower($column->Type) !== 'varchar(45)') {
            DB::statement('ALTER TABLE v2_user MODIFY last_login_ip VARCHAR(45) NULL');
        }
        // Retain legacy signed and unsigned IPv4 values. Already formatted addresses are untouched.
        DB::statement("UPDATE v2_user SET last_login_ip = CASE
            WHEN last_login_ip = '0' THEN NULL
            WHEN CAST(last_login_ip AS SIGNED) < 0 THEN INET_NTOA(CAST(last_login_ip AS SIGNED) + 4294967296)
            ELSE INET_NTOA(CAST(last_login_ip AS SIGNED)) END
            WHERE last_login_ip REGEXP '^-?[0-9]{1,10}$'
            AND CAST(last_login_ip AS SIGNED) BETWEEN -2147483648 AND 4294967295");
    }

    public function down()
    {
        // Keep historical addresses: IPv6 cannot be converted back to the legacy integer column.
    }
}
