<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\SecondaryPurchase;
use App\Models\SecondarySale;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * «المشتريات الثانوية»: what was bought (the material), for which subscriber, at what price, and what he is
 * charged for it. Counted on their own beside the secondary sales (same «تصفير»): nothing is posted, no box,
 * debt or general figure changes, and nothing shows on the subscriber (audit entries carry no subscriber).
 * A price charged also records the linked secondary sale, so the profit = secondary sales − purchases.
 */
class SecondaryPurchaseService
{
    public function __construct(private Sequencer $sequencer, private Audit $audit, private SecondarySaleService $sales) {}

    public function record(string $description, int $cost, ?int $charged = null, ?int $subscriberId = null, ?string $supplier = null, ?string $notes = null, ?string $idempotencyKey = null): SecondaryPurchase
    {
        $this->authorize('secondary_purchases.create');
        if ($idempotencyKey !== null && ($existing = SecondaryPurchase::where('idempotency_key', $idempotencyKey)->first())) {
            return $existing;
        }
        $description = trim($description);
        if ($description === '') {
            throw new BusinessRuleException('اكتب المادة المشتراة.');
        }
        if ($cost <= 0) {
            throw new BusinessRuleException('سعر الشراء يجب أن يكون أكبر من صفر.');
        }
        if ($charged !== null && $charged < 0) {
            throw new BusinessRuleException('السعر المحسوب لا يكون بالسالب.');
        }

        return DB::transaction(function () use ($description, $cost, $charged, $subscriberId, $supplier, $notes, $idempotencyKey) {
            $sale = $charged > 0
                ? $this->sales->record($description, $charged, $subscriberId, notes: 'من المشتريات الثانوية', idempotencyKey: $idempotencyKey)
                : null;
            $now = CarbonImmutable::now();
            $purchase = SecondaryPurchase::create([
                'number' => $this->sequencer->next('secondary_purchase', $now),
                'description' => mb_substr($description, 0, 200),
                'amount' => $cost,
                'charged_amount' => $charged,
                'subscriber_id' => $subscriberId,
                'supplier' => filled($supplier) ? mb_substr(trim($supplier), 0, 120) : null,
                'secondary_sale_id' => $sale?->id,
                'purchased_at' => $now,
                'status' => 'posted',
                'notes' => filled($notes) ? trim($notes) : null,
                'idempotency_key' => $idempotencyKey,
                'created_by' => Auth::id(),
            ]);
            $this->audit->log('secondary_purchase.created', $purchase, null, ['number' => $purchase->number, 'amount' => $cost, 'charged' => $charged, 'description' => $purchase->description]);

            return $purchase;
        });
    }

    /** Voids the purchase and the secondary sale it recorded (that sale came from it). */
    public function void(SecondaryPurchase $purchase, string $reason): SecondaryPurchase
    {
        $this->authorize('secondary_purchases.void');

        return DB::transaction(function () use ($purchase, $reason) {
            $purchase = SecondaryPurchase::whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            if ($purchase->status !== 'posted') {
                throw new BusinessRuleException('الشراء ملغى مسبقاً.');
            }
            $reason = mb_substr(trim($reason), 0, 300);
            $purchase->update(['status' => 'voided', 'voided_at' => now(), 'voided_by' => Auth::id(), 'void_reason' => $reason]);
            $sale = $purchase->secondary_sale_id ? SecondarySale::whereKey($purchase->secondary_sale_id)->lockForUpdate()->first() : null;
            if ($sale?->status === 'posted') {
                $sale->update(['status' => 'voided', 'voided_at' => now(), 'voided_by' => Auth::id(), 'void_reason' => $reason]);
            }
            $this->audit->log('secondary_purchase.voided', $purchase, ['status' => 'posted'], ['status' => 'voided', 'amount' => $purchase->amount, 'sale' => $sale?->number], $reason);

            return $purchase;
        });
    }

    /** @return array{total: int, count: int} since the same reset as the secondary sales */
    public function totals(): array
    {
        $row = SecondaryPurchase::where('status', 'posted')->where('purchased_at', '>=', $this->sales->since())
            ->selectRaw('coalesce(sum(amount), 0) as total, count(*) as n')->first();

        return ['total' => (int) $row->total, 'count' => (int) $row->n];
    }

    private function authorize(string $permission): void
    {
        if (! Auth::user()?->can($permission)) {
            throw new AuthorizationException('ليست لديك صلاحية لهذا الإجراء.');
        }
    }
}
