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
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY';
        $options = $sqlite ? '' : 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        $indexes = $sqlite ? '' : ', INDEX mon_27_0 (recorded_at), INDEX mon_27_1 (category, recorded_at)';
        DB::statement(<<<SQL
            CREATE TABLE system_error_logs (
                id {$id},
                category VARCHAR(30) NOT NULL,
                area VARCHAR(32) NOT NULL,
                recorded_at DATETIME(6) NOT NULL{$indexes}
            ) {$options}
        SQL);

        // SQLite has no MySQL-style table grants. Protect normal writes in the test database too.
        if ($sqlite) {
            DB::statement('CREATE INDEX mon_27_0 ON system_error_logs (recorded_at)');
            DB::statement('CREATE INDEX mon_27_1 ON system_error_logs (category, recorded_at)');
            foreach (['UPDATE','DELETE'] as $verb) {
                DB::statement("CREATE TRIGGER mon_27_block_{$verb} BEFORE {$verb} ON system_error_logs
                    BEGIN SELECT RAISE(ABORT, 'Append-only records'); END");
            }
        }
    }

    public function down(): void
    {
        if (DB::table('system_error_logs')->exists()) {
            throw new RuntimeException('Rollback stopped to preserve system_error_logs.');
        }
        Schema::drop('system_error_logs');
    }
};
