<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        [$id,$options,$indexes] = match (DB::getDriverName()) {
            'mysql'=>['BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY',
                'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
                ', INDEX ic_field (incident_id, field_key, sequence_no), INDEX ic_date (recorded_at)'],
            'sqlite'=>['INTEGER PRIMARY KEY AUTOINCREMENT','',''],
            default=>throw new RuntimeException('Expected MySQL or SQLite.'),
        };
        DB::statement(<<<SQL
            CREATE TABLE incident_corrections (
                id {$id},
                incident_id BIGINT UNSIGNED NOT NULL,
                verification_id BIGINT UNSIGNED NOT NULL,
                officer_id BIGINT UNSIGNED NOT NULL,
                sequence_no INT UNSIGNED NOT NULL,
                field_key VARCHAR(16) NOT NULL,
                corrected_value TEXT NOT NULL,
                reason TEXT NOT NULL,
                request_key CHAR(36) NOT NULL,
                recorded_at DATETIME(6) NOT NULL,
                CONSTRAINT ic_report FOREIGN KEY (incident_id) REFERENCES incidents(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT ic_decision FOREIGN KEY (verification_id) REFERENCES verifications(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT ic_actor FOREIGN KEY (officer_id) REFERENCES users(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT ic_order UNIQUE (incident_id,sequence_no),
                CONSTRAINT ic_replay UNIQUE (officer_id,request_key),
                CONSTRAINT ic_positive CHECK (sequence_no > 0),
                CONSTRAINT ic_field_type CHECK (field_key IN ('title','landmark','description')),
                CONSTRAINT ic_value CHECK (LENGTH(TRIM(corrected_value)) > 0),
                CONSTRAINT ic_reason CHECK (LENGTH(TRIM(reason)) > 0)
                {$indexes}
            ) {$options}
        SQL);
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('CREATE INDEX ic_field ON incident_corrections (incident_id,field_key,sequence_no)');
            DB::statement('CREATE INDEX ic_date ON incident_corrections (recorded_at)');
            foreach (['UPDATE','DELETE'] as $verb) {
                DB::statement("CREATE TRIGGER ic_block_$verb BEFORE $verb ON incident_corrections
                    BEGIN SELECT RAISE(ABORT, 'Append-only corrections'); END");
            }
        }
    }

    public function down(): void
    {
        if (DB::table('incident_corrections')->exists()) {
            throw new RuntimeException('Rollback stopped to preserve correction history.');
        }
        Schema::drop('incident_corrections');
    }
};
