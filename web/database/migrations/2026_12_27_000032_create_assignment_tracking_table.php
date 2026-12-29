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
            default => throw new RuntimeException('Use MySQL or SQLite.'),
        };
        $index = $mysql ? ', INDEX tracking_ttl (expires_at)' : '';
        $engine = $mysql ? 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
        DB::statement(<<<SQL
            CREATE TABLE assignment_tracking (
                assignment_id BIGINT UNSIGNED PRIMARY KEY NOT NULL,
                sender_id BIGINT UNSIGNED NULL,
                point_cipher TEXT NULL,
                observed_at DATETIME(6) NULL,
                expires_at DATETIME(6) NULL,
                point_version BIGINT UNSIGNED NOT NULL DEFAULT 0,
                service_label VARCHAR(40) NULL,
                approved_step INT UNSIGNED NULL,
                published_at DATETIME(6) NULL,
                publication_version BIGINT UNSIGNED NOT NULL DEFAULT 0,
                CONSTRAINT tracking_assignment_fk FOREIGN KEY (assignment_id) REFERENCES assignments(id) ON DELETE RESTRICT,
                CONSTRAINT tracking_sender_fk FOREIGN KEY (sender_id) REFERENCES users(id) ON DELETE RESTRICT,
                CONSTRAINT tracking_point_ok CHECK (
                    (point_cipher IS NULL AND sender_id IS NULL AND observed_at IS NULL AND expires_at IS NULL)
                    OR (point_cipher IS NOT NULL AND sender_id IS NOT NULL AND observed_at IS NOT NULL
                        AND expires_at IS NOT NULL AND expires_at > observed_at)),
                CONSTRAINT tracking_publish_ok CHECK (
                    (service_label IS NULL AND approved_step IS NULL AND published_at IS NULL)
                    OR (service_label IS NOT NULL AND approved_step IS NOT NULL AND approved_step <= 4 AND published_at IS NOT NULL))
                {$index}
            ) {$engine}
        SQL);
        if (!$mysql) DB::statement('CREATE INDEX tracking_ttl ON assignment_tracking (expires_at)');
    }

    public function down(): void
    {
        if (DB::table('assignment_tracking')->exists()) {
            throw new RuntimeException('Do not drop tracking records during rollback.');
        }
        Schema::drop('assignment_tracking');
    }
};
