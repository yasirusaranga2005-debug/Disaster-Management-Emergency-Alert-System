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
            CREATE TABLE automatic_referrals (
                referral_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
                authority_version INT UNSIGNED NOT NULL,
                CONSTRAINT auto_ref_version_ok CHECK (authority_version >= 1),
                CONSTRAINT automatic_referrals_parent_fk FOREIGN KEY (referral_id)
                    REFERENCES referrals(id) ON DELETE RESTRICT ON UPDATE RESTRICT
            ) {$options}
        SQL);
    }

    public function down(): void
    {
        if (DB::table('automatic_referrals')->exists()) {
            throw new RuntimeException('Rollback stopped to preserve automatic_referrals history.');
        }
        Schema::drop('automatic_referrals');
    }
};
