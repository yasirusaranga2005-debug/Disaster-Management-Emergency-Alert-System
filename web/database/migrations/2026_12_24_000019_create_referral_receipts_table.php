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

        // One receipt per referral. Its authority is already recorded on the referral.
        DB::statement(<<<SQL
            CREATE TABLE referral_receipts (
                referral_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
                acknowledged_by BIGINT UNSIGNED NOT NULL,
                acknowledged_at DATETIME(6) NOT NULL,
                CONSTRAINT receipt_referral_fk FOREIGN KEY (referral_id)
                    REFERENCES referrals(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT receipt_officer_fk FOREIGN KEY (acknowledged_by)
                    REFERENCES users(id) ON DELETE RESTRICT ON UPDATE RESTRICT
            ) {$options}
        SQL);
    }

    public function down(): void
    {
        if (DB::table('referral_receipts')->exists()) {
            throw new RuntimeException('Rollback stopped to preserve acknowledgement history.');
        }
        Schema::drop('referral_receipts');
    }
};