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
            CREATE TABLE assignments (
                id {$id},
                referral_id BIGINT UNSIGNED NOT NULL,
                team_id BIGINT UNSIGNED NOT NULL,
                officer_id BIGINT UNSIGNED NOT NULL,
                team_version INT UNSIGNED NOT NULL,
                assigned_at DATETIME(6) NOT NULL,
                CONSTRAINT assignments_referral_id_fk FOREIGN KEY (referral_id) REFERENCES referrals(id)
                    ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT assignments_team_id_fk FOREIGN KEY (team_id) REFERENCES response_teams(id)
                    ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT assignments_officer_id_fk FOREIGN KEY (officer_id) REFERENCES users(id)
                    ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT assignments_once UNIQUE (team_id, team_version)
            ) {$options}
        SQL);
    }

    public function down(): void
    {
        if (DB::table('assignments')->exists()) {
            throw new RuntimeException('Rollback stopped to preserve assignments records.');
        }

        Schema::drop('assignments');
    }
};