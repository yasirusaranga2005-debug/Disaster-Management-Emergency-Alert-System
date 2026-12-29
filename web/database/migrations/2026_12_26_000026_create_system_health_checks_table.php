<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        if (!$sqlite && DB::getDriverName() !== 'mysql') {
            throw new RuntimeException('Use MySQL or SQLite.');
        }
        $options = $sqlite ? '' : 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        DB::statement(<<<SQL
            CREATE TABLE system_health_checks (
                sample_minute BIGINT NOT NULL PRIMARY KEY,
                recorded_at DATETIME(6) NOT NULL,
                web_state VARCHAR(16) NOT NULL,
                http_ms INT UNSIGNED NULL,
                db_ok BOOLEAN NOT NULL,
                db_ms INT UNSIGNED NULL,
                CONSTRAINT sh_web CHECK (web_state IN ('online','unreachable','unexpected','unconfigured'))
            ) {$options}
        SQL);

        // SQLite has no MySQL-style table grants. Protect normal writes in the test database too.
        if ($sqlite) {
            foreach (['UPDATE','DELETE'] as $verb) {
                DB::statement("CREATE TRIGGER mon_26_block_{$verb} BEFORE {$verb} ON system_health_checks
                    BEGIN SELECT RAISE(ABORT, 'Append-only records'); END");
            }
        }
    }

    public function down(): void
    {
        if (DB::table('system_health_checks')->exists()) {
            throw new RuntimeException('Rollback stopped to preserve system_health_checks.');
        }
        Schema::drop('system_health_checks');
    }
};
