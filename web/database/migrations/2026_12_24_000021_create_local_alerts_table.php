<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $options = match (DB::getDriverName()) {
            'mysql' => 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'sqlite' => '',
            default => throw new RuntimeException('Unsupported database driver.'),
        };

        DB::statement(<<<SQL
            CREATE TABLE local_alerts (
                user_id BIGINT UNSIGNED NOT NULL,
                verification_id BIGINT UNSIGNED NOT NULL,
                created_at DATETIME(6) NOT NULL,
                read_sequence INT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (user_id, verification_id),
                CONSTRAINT la_read_ok CHECK (read_sequence >= 0),
                CONSTRAINT la_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
                CONSTRAINT la_zone_fk FOREIGN KEY (verification_id)
                    REFERENCES verified_zones(verification_id) ON DELETE RESTRICT
            ) {$options}
        SQL);
    }

    public function down(): void
    {
        if (DB::table('local_alerts')->exists()) {
            throw new RuntimeException('Rollback blocked to preserve local_alerts records.');
        }
        Schema::drop('local_alerts');
    }
};