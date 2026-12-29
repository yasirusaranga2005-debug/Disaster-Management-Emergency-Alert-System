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

        // Keep the constraints and MySQL indexes in the original CREATE, with no ALTER grant.
        $extra = DB::getDriverName()==='mysql' ? ', INDEX push_deliveries_0 (state,next_at), INDEX push_deliveries_1 (expires_at)' : '';
        DB::statement(<<<SQL
            CREATE TABLE push_deliveries (
                id {$key},
                device_id BIGINT UNSIGNED NOT NULL,
                event_id BIGINT UNSIGNED NULL,
                state VARCHAR(16) NOT NULL,
                attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
                next_at DATETIME(6) NOT NULL,
                expires_at DATETIME(6) NOT NULL,
                changed_at DATETIME(6) NOT NULL,
                http_code SMALLINT UNSIGNED NULL,
                CONSTRAINT pdl_device FOREIGN KEY (device_id) REFERENCES push_devices(id) ON DELETE CASCADE,
                CONSTRAINT pdl_event FOREIGN KEY (event_id) REFERENCES status_events(id) ON DELETE RESTRICT,
                CONSTRAINT pdl_once UNIQUE (device_id, event_id),
                CONSTRAINT pdl_state CHECK (state IN ('queued','sending','retry','accepted','expired','failed','skipped')),
                CONSTRAINT pdl_limit CHECK (attempts BETWEEN 0 AND 4)
                {$extra}
            ) {$suffix}
        SQL);
        if (DB::getDriverName()==='sqlite') {
            DB::statement("CREATE INDEX push_deliveries_0 ON push_deliveries (state,next_at)");
            DB::statement("CREATE INDEX push_deliveries_1 ON push_deliveries (expires_at)");
        }
    }

    public function down(): void
    {
        if (DB::table('push_deliveries')->exists()) {
            throw new RuntimeException('Pending delivery records exist. Review before rollback.');
        }
        Schema::drop('push_deliveries');
    }
};
