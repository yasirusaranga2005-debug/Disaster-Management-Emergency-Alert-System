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
            CREATE TABLE team_members (
                id {$id},
                team_id BIGINT UNSIGNED NOT NULL,
                user_id BIGINT UNSIGNED NOT NULL,
                joined_at DATETIME(6) NOT NULL,
                left_at DATETIME(6) NULL,
                current_slot TINYINT GENERATED ALWAYS AS (CASE WHEN left_at IS NULL THEN 1 ELSE NULL END) STORED,
                CONSTRAINT one_current_team_per_responder UNIQUE (user_id, current_slot),
                CONSTRAINT valid_membership_dates CHECK (left_at IS NULL OR left_at >= joined_at),
                CONSTRAINT team_members_team_id_fk FOREIGN KEY (team_id) REFERENCES response_teams(id)
                    ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT team_members_user_id_fk FOREIGN KEY (user_id) REFERENCES users(id)
                    ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT team_members_once UNIQUE (team_id, user_id, joined_at)
            ) {$options}
        SQL);
    }

    public function down(): void
    {
        if (DB::table('team_members')->exists()) {
            throw new RuntimeException('Rollback stopped to preserve team_members records.');
        }

        Schema::drop('team_members');
    }
};