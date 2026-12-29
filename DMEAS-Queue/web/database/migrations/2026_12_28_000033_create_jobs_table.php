<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $mysql = match (DB::getDriverName()) {
            'mysql' => true, 'sqlite' => false,
            default => throw new RuntimeException('Expected MySQL or SQLite.'),
        };
        $pk = $mysql ? 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $index = $mysql ? ', INDEX dmeas_queue_33 (queue)' : '';
        $engine = $mysql ? 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';

        DB::statement(<<<SQL
            CREATE TABLE jobs (
                id {$pk},
                queue VARCHAR(255) NOT NULL,
                payload LONGTEXT NOT NULL,
                attempts SMALLINT UNSIGNED NOT NULL,
                reserved_at INT UNSIGNED NULL,
                available_at INT UNSIGNED NOT NULL,
                created_at INT UNSIGNED NOT NULL
                {$index}
            ) {$engine}
        SQL);
        if (!$mysql) DB::statement('CREATE INDEX dmeas_queue_33 ON jobs (queue)');
    }

    public function down(): void
    {
        if (DB::table('jobs')->exists()) {
            throw new RuntimeException('Preserve the jobs records. Review them before rollback.');
        }
        Schema::drop('jobs');
    }
};
