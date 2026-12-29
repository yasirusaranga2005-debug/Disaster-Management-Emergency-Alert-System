<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        [$key,$suffix] = match (DB::getDriverName()) {
            'mysql' => ['BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY','ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'],
            'sqlite' => ['INTEGER PRIMARY KEY AUTOINCREMENT',''],
            default => throw new RuntimeException('Expected MySQL or SQLite.'),
        };

        DB::statement(<<<SQL
            CREATE TABLE catalogue_changes (
                id {$key},
                district_id BIGINT UNSIGNED NULL,
                category_id BIGINT UNSIGNED NULL,
                actor_id BIGINT UNSIGNED NOT NULL,
                revision INT UNSIGNED NOT NULL,
                operation VARCHAR(16) NOT NULL,
                old_name VARCHAR(100) NULL,
                new_name VARCHAR(100) NOT NULL,
                reason VARCHAR(500) NOT NULL,
                recorded_at DATETIME(6) NOT NULL,
                CONSTRAINT cc_district FOREIGN KEY (district_id) REFERENCES districts(id) ON DELETE RESTRICT,
                CONSTRAINT cc_category FOREIGN KEY (category_id) REFERENCES disaster_categories(id) ON DELETE RESTRICT,
                CONSTRAINT cc_actor FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE RESTRICT,
                CONSTRAINT cc_one_target CHECK ((district_id IS NULL) <> (category_id IS NULL)),
                CONSTRAINT cc_revision CHECK (revision > 0),
                CONSTRAINT cc_operation CHECK (operation IN ('Added','Renamed','Deactivated','Reactivated')),
                CONSTRAINT cc_text CHECK (LENGTH(TRIM(new_name)) > 0 AND LENGTH(TRIM(reason)) > 0),
                CONSTRAINT cc_d_version UNIQUE (district_id,revision),
                CONSTRAINT cc_c_version UNIQUE (category_id,revision)
            ) {$suffix}
        SQL);
        if (DB::getDriverName()==='sqlite') {
            foreach (['UPDATE','DELETE'] as $op) {
                DB::statement("CREATE TRIGGER cc_guard_$op BEFORE $op ON catalogue_changes
                    BEGIN SELECT RAISE(ABORT, 'Catalogue history is append only'); END");
            }
        }
    }

    public function down(): void
    {
        if (DB::table('catalogue_changes')->exists()) {
            throw new RuntimeException('Rollback stopped to protect the catalogue history.');
        }
        Schema::drop('catalogue_changes');
    }
};
