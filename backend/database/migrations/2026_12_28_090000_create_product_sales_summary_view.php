<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // migrate:fresh tidak menghapus view di MySQL, jadi view lama dibuang dulu.
        DB::statement('DROP VIEW IF EXISTS product_sales_summary');
        DB::statement(<<<'SQL'
            CREATE VIEW product_sales_summary AS
            SELECT product_id,
                   COUNT(*) AS sale_days,
                   SUM(quantity) AS total_quantity,
                   MIN(sale_date) AS first_sale_date,
                   MAX(sale_date) AS last_sale_date
            FROM sales
            GROUP BY product_id
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP VIEW IF EXISTS product_sales_summary');
    }
};
