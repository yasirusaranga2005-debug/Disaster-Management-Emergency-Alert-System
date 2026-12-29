<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One CREATE statement per migration keeps keys and constraints together.
        [$id, $options] = match (DB::getDriverName()) {
            'mysql' => ['BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY',
                'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'],
            'sqlite' => ['INTEGER PRIMARY KEY AUTOINCREMENT', ''],
            default => throw new RuntimeException('Unsupported database driver.'),
        };

        DB::statement(<<<SQL
            CREATE TABLE response_versions (
                incident_id BIGINT UNSIGNED PRIMARY KEY,
                version BIGINT UNSIGNED NOT NULL DEFAULT 0,
                CONSTRAINT response_versions_incident_fk FOREIGN KEY (incident_id) REFERENCES incidents(id)
                    ON DELETE RESTRICT ON UPDATE RESTRICT
            ) {$options}
        SQL);
    }

    public function down(): void
    {
        if (DB::table('response_versions')->exists()) {
            throw new RuntimeException('Rollback stopped to preserve response_versions records.');
        }

        Schema::drop('response_versions');
    }
};