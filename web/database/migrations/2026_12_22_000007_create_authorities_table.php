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
            CREATE TABLE authorities (
                id {$id},
                district_id BIGINT UNSIGNED NOT NULL,
                name VARCHAR(150) NOT NULL,
                type VARCHAR(50) NOT NULL,
                phone VARCHAR(25) NULL,
                active BOOLEAN NOT NULL DEFAULT 1,
                version INT UNSIGNED NOT NULL DEFAULT 1,
                CONSTRAINT authorities_district_id_fk FOREIGN KEY (district_id) REFERENCES districts(id)
                    ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT authorities_once UNIQUE (district_id, name)
            ) {$options}
        SQL);
    }

    public function down(): void
    {
        if (DB::table('authorities')->exists()) {
            throw new RuntimeException('Rollback stopped to preserve authorities records.');
        }

        Schema::drop('authorities');
    }
};
