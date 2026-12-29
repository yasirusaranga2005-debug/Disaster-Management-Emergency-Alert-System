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
            CREATE TABLE assignment_releases (
                id {$id},
                assignment_id BIGINT UNSIGNED NOT NULL,
                released_by BIGINT UNSIGNED NOT NULL,
                released_at DATETIME(6) NOT NULL,
                CONSTRAINT assignment_releases_assignment_id_fk FOREIGN KEY (assignment_id) REFERENCES assignments(id)
                    ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT assignment_releases_released_by_fk FOREIGN KEY (released_by) REFERENCES users(id)
                    ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT assignment_releases_once UNIQUE (assignment_id)
            ) {$options}
        SQL);
    }

    public function down(): void
    {
        if (DB::table('assignment_releases')->exists()) {
            throw new RuntimeException('Rollback stopped to preserve assignment_releases records.');
        }

        Schema::drop('assignment_releases');
    }
};