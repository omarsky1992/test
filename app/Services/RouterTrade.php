<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\DeviceSale;
use App\Models\DeviceType;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\PeriodClosing;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * «مبيعات ومشتريات الراوترات»: router sales and purchases counted on their own (never in the general
 * sales and purchases), their profit (sales − purchases) since the section's own «تصفير», and moving
 * or editing an existing sale or purchase. Moving or editing only changes labels (section, description,
 * category, the other party): never an amount, a box or a ledger posting.
 */
class RouterTrade
{
    public function __construct(private AccountingPeriods $periods, private Audit $audit) {}

    public function since(): CarbonImmutable
    {
        return $this->periods->lastReset('routers');
    }

    /**
     * @return array{purchases: int, sales: int, difference: int, purchases_count: int, sales_count: int, cost_profit: int, since: CarbonImmutable}
     */
    public function totals(): array
    {
        $since = $this->since();
        $now = CarbonImmutable::now()->addSecond();
        $t = $this->periods->totals($since, $now, exact: true, routers: true);
        // Profit by the cost written on each sale (when written), for information.
        $costProfit = (int) DeviceSale::where('status', DocumentStatus::Posted)->where('is_router', true)
            ->where('sold_at', '>=', $since)->where('sold_at', '<', $now)->whereNotNull('cost_amount')
            ->sum(DB::raw('total_amount - cost_amount'));

        return [...array_intersect_key($t, array_flip(['purchases', 'sales', 'difference', 'purchases_count', 'sales_count'])), 'cost_profit' => $costProfit, 'since' => $since];
    }

    /** «تصفير الراوترات»: keeps the totals as a closed period; deletes nothing, moves no balance. */
    public function close(?string $notes = null): PeriodClosing
    {
        if (! Auth::user()?->can('routers.reset')) {
            throw new AuthorizationException('ليست لديك صلاحية تصفير الراوترات.');
        }

        return DB::transaction(function () use ($notes) {
            // One at a time: two clicks never close the same period twice.
            DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', ['period_closings:routers']);
            $start = $this->since();
            $end = CarbonImmutable::now();
            if (! $end->greaterThan($start)) {
                throw new BusinessRuleException('تم التصفير للتو.');
            }
            $t = $this->periods->totals($start, $end, exact: true, routers: true);
            $tz = config('app.timezone');
            $closing = PeriodClosing::create([
                'scope' => 'routers', 'starts_at' => $start, 'ends_at' => $end,
                'starts_on' => $start->setTimezone($tz)->toDateString(),
                'ends_on' => max($start->setTimezone($tz)->toDateString(), $end->subSecond()->setTimezone($tz)->toDateString()),
                'total' => $t['difference'], 'operations' => $t['sales_count'] + $t['purchases_count'],
                'breakdown' => ['sales' => $t['breakdown']['device_sales'], 'purchases' => $t['breakdown']['expenses']],
                'notes' => filled($notes) ? trim($notes) : null, 'closed_by' => Auth::id(), 'closed_at' => now(),
            ]);
            $this->audit->log('routers.reset', $closing, null, [
                'from' => $start->toIso8601String(), 'to' => $end->toIso8601String(),
                'sales' => $t['sales'], 'purchases' => $t['purchases'], 'total' => $t['difference'],
            ], $closing->notes);

            return $closing;
        });
    }

    /**
     * Edits a sale's or a purchase's labels and/or moves it between the general section and the
     * routers' one. Amounts, boxes and the ledger are never touched.
     *
     * @param  array{is_router?: bool, description?: string, category_id?: int, item_type_id?: int, paid_to?: ?string, buyer_name?: ?string, notes?: ?string}  $changes
     */
    public function edit(Expense|DeviceSale $record, array $changes): Expense|DeviceSale
    {
        if (! Auth::user()?->can('routers.manage')) {
            throw new AuthorizationException('ليست لديك صلاحية تعديل ونقل المبيعات والمشتريات.');
        }
        $allowed = $record instanceof Expense
            ? ['is_router', 'description', 'category_id', 'paid_to', 'notes']
            : ['is_router', 'description', 'item_type_id', 'buyer_name', 'notes'];
        $changes = array_intersect_key($changes, array_flip($allowed));
        if (array_key_exists('description', $changes) && blank($changes['description'])) {
            throw new BusinessRuleException('الوصف مطلوب.');
        }
        if (isset($changes['category_id']) && ! ExpenseCategory::whereKey($changes['category_id'])->exists()) {
            throw new BusinessRuleException('الفئة غير موجودة.');
        }
        if (isset($changes['item_type_id']) && ! DeviceType::whereKey($changes['item_type_id'])->exists()) {
            throw new BusinessRuleException('النوع غير موجود.');
        }
        foreach (['paid_to', 'buyer_name', 'notes'] as $key) {
            if (array_key_exists($key, $changes)) {
                $changes[$key] = filled($changes[$key]) ? trim((string) $changes[$key]) : null;
            }
        }
        if (isset($changes['is_router'])) {
            $changes['is_router'] = (bool) $changes['is_router'];
        }

        return DB::transaction(function () use ($record, $changes) {
            $record = $record::whereKey($record->id)->lockForUpdate()->firstOrFail();
            if ($record->status !== DocumentStatus::Posted) {
                throw new BusinessRuleException('لا يمكن تعديل عملية ملغاة.');
            }
            $old = [];
            foreach ($changes as $key => $value) {
                if ($record->{$key} != $value) {
                    $old[$key] = $record->{$key};
                } else {
                    unset($changes[$key]);
                }
            }
            if ($changes === []) {
                return $record;
            }
            $record->update($changes);
            $kind = $record instanceof Expense ? 'expense' : 'sale';
            $this->audit->log(isset($changes['is_router']) ? "{$kind}.moved" : "{$kind}.updated", $record, $old, $changes,
                subscriberId: $record instanceof DeviceSale ? $record->subscriber_id : null);

            return $record;
        });
    }
}
