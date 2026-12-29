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
        $index = $mysql ? ', INDEX dmeas_queue_34 (connection, queue, failed_at)' : '';
        $engine = $mysql ? 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';

        DB::statement(<<<SQL
            CREATE TABLE failed_jobs (
                id {$pk},
                uuid VARCHAR(255) NOT NULL UNIQUE,
                connection VARCHAR(255) NOT NULL,
                queue VARCHAR(255) NOT NULL,
                payload LONGTEXT NOT NULL,
                exception LONGTEXT NOT NULL,
                failed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP NOT NULL
                {$index}
            ) {$engine}
        SQL);
        if (!$mysql) DB::statement('CREATE INDEX dmeas_queue_34 ON failed_jobs (connection, queue, failed_at)');
    }

    public function down(): void
    {
        if (DB::table('failed_jobs')->exists()) {
            throw new RuntimeException('Preserve the failed_jobs records. Review them before rollback.');
        }
        Schema::drop('failed_jobs');
    }
};
