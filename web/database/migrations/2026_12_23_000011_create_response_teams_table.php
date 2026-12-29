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
            CREATE TABLE response_teams (
                id {$id},
                authority_id BIGINT UNSIGNED NOT NULL,
                name VARCHAR(120) NOT NULL,
                active BOOLEAN NOT NULL DEFAULT 1,
                version INT UNSIGNED NOT NULL DEFAULT 1,
                CONSTRAINT response_teams_authority_id_fk FOREIGN KEY (authority_id) REFERENCES authorities(id)
                    ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT response_teams_once UNIQUE (authority_id, name)
            ) {$options}
        SQL);
    }

    public function down(): void
    {
        if (DB::table('response_teams')->exists()) {
            throw new RuntimeException('Rollback stopped to preserve response_teams records.');
        }

        Schema::drop('response_teams');
    }
};