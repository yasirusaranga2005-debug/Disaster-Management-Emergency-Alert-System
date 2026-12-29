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
            CREATE TABLE verified_zones (
                verification_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
                centre_latitude DECIMAL(9,6) NOT NULL,
                centre_longitude DECIMAL(9,6) NOT NULL,
                suggested_radius_m INT UNSIGNED NULL,
                CONSTRAINT zone_lat_ok CHECK (centre_latitude BETWEEN -90 AND 90),
                CONSTRAINT zone_lon_ok CHECK (centre_longitude BETWEEN -180 AND 180),
                CONSTRAINT zone_suggestion_ok CHECK (suggested_radius_m IS NULL OR suggested_radius_m BETWEEN 1 AND 100000),
                CONSTRAINT verified_zones_parent_fk FOREIGN KEY (verification_id)
                    REFERENCES verifications(id) ON DELETE RESTRICT ON UPDATE RESTRICT
            ) {$options}
        SQL);
    }

    public function down(): void
    {
        if (DB::table('verified_zones')->exists()) {
            throw new RuntimeException('Rollback stopped to preserve verified_zones history.');
        }
        Schema::drop('verified_zones');
    }
};
