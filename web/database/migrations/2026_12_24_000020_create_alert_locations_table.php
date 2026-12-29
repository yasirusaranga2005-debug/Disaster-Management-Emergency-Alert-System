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
        $indexes = DB::getDriverName() === 'mysql'
            ? 'INDEX al_geo (latitude, user_id), INDEX al_expiry (expires_at),' : '';

        DB::statement(<<<SQL
            CREATE TABLE alert_locations (
                user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
                latitude DECIMAL(9,6) NOT NULL,
                longitude DECIMAL(9,6) NOT NULL,
                selected_at DATETIME(6) NOT NULL,
                expires_at DATETIME(6) NOT NULL,
                {$indexes}
                CONSTRAINT al_latitude_ok CHECK (latitude BETWEEN -90 AND 90),
                CONSTRAINT al_longitude_ok CHECK (longitude BETWEEN -180 AND 180),
                CONSTRAINT al_window_ok CHECK (expires_at > selected_at),
                CONSTRAINT al_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) {$options}
        SQL);
    }

    public function down(): void
    {
        if (DB::table('alert_locations')->exists()) {
            throw new RuntimeException('Rollback blocked to preserve alert_locations records.');
        }
        Schema::drop('alert_locations');
    }
};