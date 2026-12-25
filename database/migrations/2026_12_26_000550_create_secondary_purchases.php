<?php

use App\Services\Sequencer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * «المشتريات الثانوية»: their own log beside the secondary sales (what was bought, for which
     * subscriber, the purchase price and the price charged). A log only: nothing posted, no balance moves.
     * Items recorded since migration 000540 with a purchase price on a secondary sale are copied here once,
     * linked to that sale (the sale itself is not changed).
     */
    public function up(): void
    {
        Schema::create('secondary_purchases', function (Blueprint $table) {
            $table->id();
            $table->string('number', 30)->unique();
            $table->string('description', 200);
            $table->bigInteger('amount');
            $table->bigInteger('charged_amount')->nullable();
            $table->foreignId('subscriber_id')->nullable()->constrained('subscribers')->nullOnDelete();
            $table->string('supplier', 120)->nullable();
            $table->foreignId('secondary_sale_id')->nullable()->constrained('secondary_sales')->nullOnDelete();
            $table->timestampTz('purchased_at');
            $table->string('status', 10)->default('posted');
            $table->text('notes')->nullable();
            $table->uuid('idempotency_key')->nullable()->unique();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestampTz('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users');
            $table->string('void_reason', 300)->nullable();
            $table->timestampsTz();
            $table->index(['status', 'purchased_at']);
        });
        DB::statement('ALTER TABLE secondary_purchases ADD CONSTRAINT secondary_purchases_amount_check CHECK (amount > 0)');
        DB::statement('ALTER TABLE secondary_purchases ADD CONSTRAINT secondary_purchases_charged_check CHECK (charged_amount IS NULL OR charged_amount >= 0)');
        DB::statement("ALTER TABLE secondary_purchases ADD CONSTRAINT secondary_purchases_status_check CHECK (status IN ('posted','voided'))");

        $sequencer = app(Sequencer::class);
        foreach (DB::table('secondary_sales')->whereNotNull('cost_amount')->where('cost_amount', '>', 0)->orderBy('id')->get() as $sale) {
            $at = CarbonImmutable::parse($sale->sold_at);
            DB::table('secondary_purchases')->insert([
                'number' => $sequencer->next('secondary_purchase', $at),
                'description' => $sale->description, 'amount' => $sale->cost_amount, 'charged_amount' => $sale->amount,
                'subscriber_id' => $sale->subscriber_id, 'secondary_sale_id' => $sale->id, 'purchased_at' => $sale->sold_at,
                'status' => $sale->status, 'created_by' => $sale->created_by, 'voided_at' => $sale->voided_at, 'voided_by' => $sale->voided_by,
                'void_reason' => $sale->void_reason, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['secondary_purchases.view', 'secondary_purchases.create', 'secondary_purchases.void'] as $name) {
            Permission::findOrCreate($name, 'web');
        }
        if (DB::table('roles')->where('name', 'employee')->exists()) {
            Role::findByName('employee', 'web')->givePermissionTo(['secondary_purchases.view', 'secondary_purchases.create']);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('secondary_purchases');
    }
};
