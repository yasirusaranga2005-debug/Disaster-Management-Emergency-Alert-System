<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        [$key,$suffix] = match (DB::getDriverName()) {
            'mysql' => ['BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY','ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'],
            'sqlite' => ['INTEGER PRIMARY KEY AUTOINCREMENT',''],
            default => throw new RuntimeException('Expected MySQL or SQLite.'),
        };

        // Keep the constraints and MySQL indexes in the original CREATE, with no ALTER grant.
        $extra = DB::getDriverName()==='mysql' ? ', INDEX push_devices_0 (user_id), INDEX push_devices_1 (expires_at)' : '';
        DB::statement(<<<SQL
            CREATE TABLE push_devices (
                id {$key},
                user_id BIGINT UNSIGNED NOT NULL,
                browser_hash CHAR(64) NOT NULL UNIQUE,
                endpoint_hash CHAR(64) NOT NULL UNIQUE,
                key_hash CHAR(64) NOT NULL,
                subscription TEXT NOT NULL,
                enabled_at DATETIME(6) NOT NULL,
                expires_at DATETIME(6) NOT NULL,
                CONSTRAINT pd_owner FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
                CONSTRAINT pd_ttl CHECK (expires_at > enabled_at)
                {$extra}
            ) {$suffix}
        SQL);
        if (DB::getDriverName()==='sqlite') {
            DB::statement("CREATE INDEX push_devices_0 ON push_devices (user_id)");
            DB::statement("CREATE INDEX push_devices_1 ON push_devices (expires_at)");
        }
    }

    public function down(): void
    {
        if (DB::table('push_devices')->exists()) {
            throw new RuntimeException('Revoke subscriptions before rollback.');
        }
        Schema::drop('push_devices');
    }
};
