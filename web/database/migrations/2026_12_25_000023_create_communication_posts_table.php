<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        [$id,$options] = match (DB::getDriverName()) {
            'mysql'=>['BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY','ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'],
            'sqlite'=>['INTEGER PRIMARY KEY AUTOINCREMENT',''],
            default=>throw new RuntimeException('Unsupported database driver.'),
        };
        DB::statement(<<<SQL
            CREATE TABLE communication_posts (
                id {$id},
                author_id BIGINT UNSIGNED NOT NULL,
                author_role VARCHAR(16) NOT NULL,
                verification_id BIGINT UNSIGNED NOT NULL,
                assignment_id BIGINT UNSIGNED NULL,
                referral_id BIGINT UNSIGNED NULL,
                channel VARCHAR(12) NOT NULL,
                request_key CHAR(36) NOT NULL,
                body TEXT NOT NULL,
                sent_at DATETIME(6) NOT NULL,
                CONSTRAINT cp_author_fk FOREIGN KEY (author_id) REFERENCES users(id),
                CONSTRAINT cp_verification_fk FOREIGN KEY (verification_id) REFERENCES verifications(id),
                CONSTRAINT cp_assignment_fk FOREIGN KEY (assignment_id) REFERENCES assignments(id),
                CONSTRAINT cp_referral_fk FOREIGN KEY (referral_id) REFERENCES referrals(id),
                CONSTRAINT cp_replay UNIQUE (author_id, request_key),
                CONSTRAINT cp_actor CHECK (author_role='officer' OR (author_role='responder' AND channel='chat')),
                CONSTRAINT cp_scope CHECK (
                    (channel IN ('chat','team') AND assignment_id IS NOT NULL AND referral_id IS NULL)
                    OR (channel='office' AND assignment_id IS NULL AND referral_id IS NOT NULL)
                    OR (channel='civilian' AND assignment_id IS NULL AND referral_id IS NULL))
            ) {$options}
        SQL);
    }

    public function down(): void
    {
        if (DB::table('communication_posts')->exists()) throw new RuntimeException('Message history exists.');
        Schema::dropIfExists('communication_posts');
    }
};
