<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * «المشتريات الثانوية»: what a secondary item cost to buy, beside the price charged for it, so the
     * secondary purchases, sales and profit are counted together. Still a log only: nothing posted.
     */
    public function up(): void
    {
        Schema::table('secondary_sales', fn (Blueprint $t) => $t->bigInteger('cost_amount')->nullable());
        DB::statement('ALTER TABLE secondary_sales ADD CONSTRAINT secondary_sales_cost_check CHECK (cost_amount IS NULL OR cost_amount >= 0)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE secondary_sales DROP CONSTRAINT IF EXISTS secondary_sales_cost_check');
        Schema::table('secondary_sales', fn (Blueprint $t) => $t->dropColumn('cost_amount'));
    }
};
