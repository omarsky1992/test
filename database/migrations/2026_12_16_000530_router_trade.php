<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * «مبيعات ومشتريات الراوترات»: a sale or a purchase can belong to the routers' section, counted
     * there and not in the general sales and purchases. A label only: no ledger posting changes.
     * The routers' section has its own «تصفير» (scope `routers`).
     */
    public function up(): void
    {
        foreach (['expenses', 'device_sales'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->boolean('is_router')->default(false);
                $t->index('is_router');
            });
        }
        DB::statement('ALTER TABLE period_closings DROP CONSTRAINT IF EXISTS period_closings_scope_check');
        DB::statement("ALTER TABLE period_closings ADD CONSTRAINT period_closings_scope_check CHECK (scope IN ('purchases','sales','routers'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE period_closings DROP CONSTRAINT IF EXISTS period_closings_scope_check');
        DB::statement("ALTER TABLE period_closings ADD CONSTRAINT period_closings_scope_check CHECK (scope IN ('purchases','sales'))");
        foreach (['expenses', 'device_sales'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('is_router'));
        }
    }
};
