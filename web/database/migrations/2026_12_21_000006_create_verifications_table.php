<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // MySQL for the project, SQLite for the in-memory tests.
        [$id, $options] = match (DB::getDriverName()) {
            'mysql' => [
                'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY',
                'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            ],
            'sqlite' => ['INTEGER PRIMARY KEY AUTOINCREMENT', ''],
            default => throw new RuntimeException('Unsupported database driver.'),
        };

        DB::statement(<<<SQL
            CREATE TABLE verifications (
                id {$id},
                incident_id BIGINT UNSIGNED NOT NULL,
                officer_id BIGINT UNSIGNED NOT NULL,
                revision INT UNSIGNED NOT NULL DEFAULT 1,
                decision VARCHAR(16) NOT NULL,
                reason TEXT NULL,
                confirmed_severity VARCHAR(16) NULL,
                radius_m INT UNSIGNED NULL,
                decided_at DATETIME(6) NOT NULL,

                CONSTRAINT verifications_incident_fk FOREIGN KEY (incident_id)
                    REFERENCES incidents(id) ON DELETE RESTRICT ON UPDATE RESTRICT,

                CONSTRAINT verifications_officer_fk FOREIGN KEY (officer_id)
                    REFERENCES users(id) ON DELETE RESTRICT ON UPDATE RESTRICT,

                CONSTRAINT verifications_once UNIQUE (incident_id, revision),

                CONSTRAINT verifications_revision CHECK (revision >= 1),

                CONSTRAINT verifications_decision CHECK (
                    (decision = 'Verified'
                        AND confirmed_severity IS NOT NULL
                        AND confirmed_severity IN ('Low', 'Medium', 'High', 'Critical')
                        AND radius_m IS NOT NULL AND radius_m > 0)
                    OR
                    (decision = 'Rejected'
                        AND reason IS NOT NULL AND LENGTH(TRIM(reason)) > 0
                        AND confirmed_severity IS NULL AND radius_m IS NULL)
                )
            ) {$options}
        SQL);
    }

    public function down(): void
    {
        if (DB::table('verifications')->exists()) {
            throw new RuntimeException(
                'Rollback stopped to preserve verification history.'
            );
        }

        Schema::drop('verifications');
    }
};