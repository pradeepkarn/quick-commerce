<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const CONSTRAINTS = [
        'check_listings_mrp' => 'mrp > 0',
        'check_listings_selling_price' => 'selling_price > 0',
        'check_listings_price_le_mrp' => 'selling_price <= mrp',
        'check_listings_stock' => 'stock >= 0',
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // MySQL 8.0.16+, MariaDB and PostgreSQL support ALTER TABLE ADD CONSTRAINT CHECK
        // SQLite does not support adding constraints to existing tables via ALTER TABLE
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb', 'pgsql'], true)) {
            return;
        }

        foreach (self::CONSTRAINTS as $name => $check) {
            DB::statement("ALTER TABLE listings ADD CONSTRAINT {$name} CHECK ({$check})");
        }
    }

    /**
     * Reverse the migrations.
     *
     * DROP CONSTRAINT works on MariaDB, MySQL 8.0.19+ and PostgreSQL (MariaDB rejects MySQL's DROP CHECK).
     * Each constraint is looked up first, so a partly reversed migration can be reversed again.
     */
    public function down(): void
    {
        $driver = DB::getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb', 'pgsql'], true)) {
            return;
        }

        $schema = $driver === 'pgsql' ? 'current_schema()' : 'database()';

        foreach (array_keys(self::CONSTRAINTS) as $name) {
            $exists = DB::selectOne(
                "select 1 from information_schema.table_constraints where table_schema = {$schema} and table_name = ? and constraint_name = ?",
                ['listings', $name]
            );

            if ($exists) {
                DB::statement("ALTER TABLE listings DROP CONSTRAINT {$name}");
            }
        }
    }
};
