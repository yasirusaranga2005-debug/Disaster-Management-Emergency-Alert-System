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
            CREATE TABLE resource_versions (
                resource_key VARCHAR(40) NOT NULL,
                revision INT UNSIGNED NOT NULL,
                district_id BIGINT UNSIGNED NOT NULL,
                kind VARCHAR(30) NOT NULL,
                name VARCHAR(120) NOT NULL,
                description VARCHAR(280) NOT NULL,
                latitude DECIMAL(9,6) NOT NULL,
                longitude DECIMAL(9,6) NOT NULL,
                active BOOLEAN NOT NULL,
                route_name VARCHAR(120) NULL,
                route_points TEXT NULL,
                approved BOOLEAN NOT NULL,
                reviewed_by BIGINT UNSIGNED NOT NULL,
                reviewed_at DATETIME(6) NOT NULL,
                PRIMARY KEY(resource_key, revision),
                CONSTRAINT rv_district FOREIGN KEY (district_id) REFERENCES districts(id) ON DELETE RESTRICT,
                CONSTRAINT rv_reviewer FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE RESTRICT,
                CONSTRAINT rv_kind CHECK (kind IN ('Shelter','Hospital','Response unit','Supplies')),
                CONSTRAINT rv_coords CHECK (latitude BETWEEN -90 AND 90 AND longitude BETWEEN -180 AND 180),
                CONSTRAINT rv_state CHECK (revision > 0 AND active IN (0,1) AND approved IN (0,1)),
                CONSTRAINT rv_path CHECK ((route_name IS NULL AND route_points IS NULL AND approved=0)
                    OR (route_name IS NOT NULL AND route_points IS NOT NULL AND (approved=0 OR active=1)))
            ) {$options}
        SQL);
    }

    public function down(): void
    {
        if (DB::table('resource_versions')->exists()) {
            throw new RuntimeException('Resource history exists. Rollback stopped.');
        }
        Schema::dropIfExists('resource_versions');
    }
};
