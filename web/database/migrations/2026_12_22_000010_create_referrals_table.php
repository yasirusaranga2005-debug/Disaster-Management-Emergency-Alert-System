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
            CREATE TABLE referrals (
                id {$id},
                verification_id BIGINT UNSIGNED NOT NULL,
                authority_id BIGINT UNSIGNED NOT NULL,
                routed_by BIGINT UNSIGNED NOT NULL,
                routed_at DATETIME(6) NOT NULL,
                CONSTRAINT referrals_verification_id_fk FOREIGN KEY (verification_id) REFERENCES verifications(id)
                    ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT referrals_authority_id_fk FOREIGN KEY (authority_id) REFERENCES authorities(id)
                    ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT referrals_routed_by_fk FOREIGN KEY (routed_by) REFERENCES users(id)
                    ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT referrals_once UNIQUE (verification_id, authority_id)
            ) {$options}
        SQL);
    }

    public function down(): void
    {
        if (DB::table('referrals')->exists()) {
            throw new RuntimeException('Rollback stopped to preserve referrals records.');
        }

        Schema::drop('referrals');
    }
};
