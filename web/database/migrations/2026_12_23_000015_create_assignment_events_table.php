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
            CREATE TABLE assignment_events (
                id {$id},
                assignment_id BIGINT UNSIGNED NOT NULL,
                responder_id BIGINT UNSIGNED NOT NULL,
                sequence_no INT UNSIGNED NOT NULL,
                progress VARCHAR(32) NOT NULL,
                note TEXT NULL,
                recorded_at DATETIME(6) NOT NULL,
                CONSTRAINT assignment_events_assignment_fk FOREIGN KEY (assignment_id) REFERENCES assignments(id)
                    ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT assignment_events_responder_fk FOREIGN KEY (responder_id) REFERENCES users(id)
                    ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT assignment_step_once UNIQUE (assignment_id, sequence_no),
                CONSTRAINT assignment_stage_once UNIQUE (assignment_id, progress)
            ) {$options}
        SQL);
    }

    public function down(): void
    {
        if (DB::table('assignment_events')->exists()) {
            throw new RuntimeException('Rollback stopped to preserve assignment_events records.');
        }

        Schema::drop('assignment_events');
    }
};