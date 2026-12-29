<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $options = match (DB::getDriverName()) {
            'mysql'=>'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'sqlite'=>'',
            default=>throw new RuntimeException('Unsupported database driver.'),
        };
        DB::statement(<<<SQL
            CREATE TABLE communication_receipts (
                user_id BIGINT UNSIGNED NOT NULL,
                post_id BIGINT UNSIGNED NOT NULL,
                recipient_role VARCHAR(16) NOT NULL,
                membership_id BIGINT UNSIGNED NULL,
                read_at DATETIME(6) NULL,
                PRIMARY KEY(user_id, post_id),
                CONSTRAINT cr_user_fk FOREIGN KEY (user_id) REFERENCES users(id),
                CONSTRAINT cr_post_fk FOREIGN KEY (post_id) REFERENCES communication_posts(id),
                CONSTRAINT cr_member_fk FOREIGN KEY (membership_id) REFERENCES team_members(id),
                CONSTRAINT cr_membership CHECK (
                  (recipient_role='responder' AND membership_id IS NOT NULL) OR
                  (recipient_role IN ('officer','civilian') AND membership_id IS NULL))
            ) {$options}
        SQL);
    }

    public function down(): void
    {
        if (DB::table('communication_receipts')->exists()) throw new RuntimeException('Delivery records exist.');
        Schema::dropIfExists('communication_receipts');
    }
};
