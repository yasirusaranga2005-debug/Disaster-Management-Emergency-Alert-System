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
            CREATE TABLE officer_authorities (
                id {$id},
                user_id BIGINT UNSIGNED NOT NULL,
                authority_id BIGINT UNSIGNED NOT NULL,
                active BOOLEAN NOT NULL DEFAULT 1,
                CONSTRAINT officer_authorities_user_id_fk FOREIGN KEY (user_id) REFERENCES users(id)
                    ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT officer_authorities_authority_id_fk FOREIGN KEY (authority_id) REFERENCES authorities(id)
                    ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT officer_authorities_once UNIQUE (user_id, authority_id)
            ) {$options}
        SQL);
    }

    public function down(): void
    {
        if (DB::table('officer_authorities')->exists()) {
            throw new RuntimeException('Rollback stopped to preserve officer_authorities records.');
        }

        Schema::drop('officer_authorities');
    }
};
