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
        $indexes = $sqlite ? '' : ', INDEX mon_25_0 (recorded_at), INDEX mon_25_1 (action, recorded_at), INDEX mon_25_2 (actor_id, recorded_at)';
        DB::statement(<<<SQL
            CREATE TABLE audit_logs (
                id {$id},
                actor_id BIGINT UNSIGNED NULL,
                action VARCHAR(48) NOT NULL,
                subject_id BIGINT UNSIGNED NULL,
                recorded_at DATETIME(6) NOT NULL{$indexes}
            ) {$options}
        SQL);

        // SQLite has no MySQL-style table grants. Protect normal writes in the test database too.
        if ($sqlite) {
            DB::statement('CREATE INDEX mon_25_0 ON audit_logs (recorded_at)');
            DB::statement('CREATE INDEX mon_25_1 ON audit_logs (action, recorded_at)');
            DB::statement('CREATE INDEX mon_25_2 ON audit_logs (actor_id, recorded_at)');
            foreach (['UPDATE','DELETE'] as $verb) {
                DB::statement("CREATE TRIGGER mon_25_block_{$verb} BEFORE {$verb} ON audit_logs
                    BEGIN SELECT RAISE(ABORT, 'Append-only records'); END");
            }
        }
    }

    public function down(): void
    {
        if (DB::table('audit_logs')->exists()) {
            throw new RuntimeException('Rollback stopped to preserve audit_logs.');
        }
        Schema::drop('audit_logs');
    }
};
