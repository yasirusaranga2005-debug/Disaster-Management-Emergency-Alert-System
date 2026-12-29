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
            CREATE TABLE routing_rules (
                id {$id},
                category_id BIGINT UNSIGNED NOT NULL,
                authority_id BIGINT UNSIGNED NOT NULL,
                active BOOLEAN NOT NULL DEFAULT 1,
                CONSTRAINT routing_rules_category_id_fk FOREIGN KEY (category_id) REFERENCES disaster_categories(id)
                    ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT routing_rules_authority_id_fk FOREIGN KEY (authority_id) REFERENCES authorities(id)
                    ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT routing_rules_once UNIQUE (category_id, authority_id)
            ) {$options}
        SQL);
    }

    public function down(): void
    {
        if (DB::table('routing_rules')->exists()) {
            throw new RuntimeException('Rollback stopped to preserve routing_rules records.');
        }

        Schema::drop('routing_rules');
    }
};
