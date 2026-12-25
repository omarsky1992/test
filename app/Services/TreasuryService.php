<?php

namespace App\Services;

use App\Enums\DebtBucket;
use App\Enums\DebtSource;
use App\Enums\DebtStatus;
use App\Enums\DistributionKind;
use App\Enums\DocumentStatus;
use App\Enums\MoneyAccountKind;
use App\Exceptions\BusinessRuleException;
use App\Models\Account;
use App\Models\Activation;
use App\Models\CompanySettlement;
use App\Models\Debt;
use App\Models\DeviceSale;
use App\Models\DeviceType;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\FinancialTransaction;
use App\Models\FundTransfer;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\MoneyAccount;
use App\Models\MoneyAccountReset;
use App\Models\SettlementDistribution;
use App\Support\Arabic;
use App\WhatsApp\Notifier;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Cash boxes, wallets and the company balance: opening balances, transfers between them,
 * the company's commission (الراجع) and its distribution, and expenses.
 */
class TreasuryService
{
    public function __construct(private Ledger $ledger, private Sequencer $sequencer, private Audit $audit) {}

    public function createMoneyAccount(int $branchId, MoneyAccountKind $kind, string $name, ?string $holderName = null, ?int $userId = null): MoneyAccount
    {
        return DB::transaction(function () use ($branchId, $kind, $name, $holderName, $userId) {
            $prefix = match ($kind) {
                MoneyAccountKind::Cash => 'CASH',
                MoneyAccountKind::Electronic => 'WALLET',
                MoneyAccountKind::Company => 'COMPANY',
                MoneyAccountKind::Custody => 'CUSTODY',
            };
            $ledgerAccount = LedgerAccount::create([
                'code' => $prefix.':'.uniqid(),
                'name_ar' => $name,
                'type' => 'asset',
                'branch_id' => $branchId,
                'is_system' => false,
            ]);
            $ledgerAccount->update(['code' => "{$prefix}:{$ledgerAccount->id}"]);

            $moneyAccount = MoneyAccount::create([
                'branch_id' => $branchId,
                'kind' => $kind,
                'name' => $name,
                'holder_name' => $holderName,
                'user_id' => $userId,
                'ledger_account_id' => $ledgerAccount->id,
            ]);
            $this->audit->log('money_account.created', $moneyAccount, null, ['name' => $name, 'kind' => $kind->value]);

            return $moneyAccount;
        });
    }

    public function balance(MoneyAccount $moneyAccount): int
    {
        return $this->ledger->balance($moneyAccount->ledger_account_id);
    }

    /**
     * A box's statement: every movement in and out, oldest first, with where it came from, who
     * recorded it and the balance after it. The opening balance is everything before $from.
     *
     * @return array{opening: int, rows: Collection<int, array>, total_in: int, total_out: int, closing: int, current: int, truncated: bool}
     */
    public function statement(MoneyAccount $moneyAccount, ?CarbonImmutable $from = null, ?CarbonImmutable $to = null, int $limit = 3000, ?string $search = null): array
    {
        $ledgerId = $moneyAccount->ledger_account_id;
        $opening = $from
            ? (int) LedgerEntry::where('ledger_account_id', $ledgerId)->where('occurred_at', '<', $from->startOfDay())->sum(DB::raw('debit - credit'))
            : 0;

        $entries = LedgerEntry::query()
            ->join('financial_transactions as t', 't.id', '=', 'ledger_entries.txn_id')
            ->leftJoin('users as u', 'u.id', '=', 't.created_by')
            ->leftJoin('subscribers as s', 's.id', '=', 'ledger_entries.subscriber_id')
            ->leftJoin('accounts as a', 'a.id', '=', 'ledger_entries.account_id')
            ->where('ledger_entries.ledger_account_id', $ledgerId)
            ->when($from, fn ($q) => $q->where('ledger_entries.occurred_at', '>=', $from->startOfDay()))
            ->when($to, fn ($q) => $q->where('ledger_entries.occurred_at', '<=', $to->endOfDay()))
            ->select('ledger_entries.id', 'ledger_entries.debit', 'ledger_entries.credit', 'ledger_entries.occurred_at', 't.txn_type', 't.memo', 'u.name as by_name', 's.id as subscriber_id', 's.full_name as subscriber_name', 'a.username as device')
            ->orderBy('ledger_entries.occurred_at')->orderBy('ledger_entries.id')
            ->limit($limit + 1)->get();
        $truncated = $entries->count() > $limit;

        $balance = $opening;
        $rows = $entries->take($limit)->map(function ($e) use (&$balance) {
            $in = (int) $e->debit;
            $out = (int) $e->credit;
            $balance += $in - $out;

            return [
                'at' => CarbonImmutable::parse($e->occurred_at),
                'label' => $e->txn_type === 'fund_transfer' ? ($in > 0 ? 'تحويل وارد' : 'تحويل صادر') : (self::TXN_LABELS[$e->txn_type] ?? $e->txn_type),
                'details' => trim(($e->memo ?? '').($e->subscriber_name ? " – {$e->subscriber_name}" : '')),
                'memo' => (string) ($e->memo ?? ''),
                'subscriber_id' => $e->subscriber_id,
                'subscriber' => $e->subscriber_name,
                'device' => $e->device,
                'in' => $in,
                'out' => $out,
                'balance' => $balance,
                'by' => $e->by_name,
            ];
        });

        // A search (subscriber, device, receipt or text) keeps each row's real running balance and totals the matches.
        $search = trim((string) $search);
        $matches = $search === '' ? null : $rows->filter(function (array $r) use ($search) {
            foreach ([$r['subscriber'], $r['device'], $r['memo'], $r['by']] as $field) {
                if ($field !== null && mb_stripos(Arabic::normalize((string) $field), Arabic::normalize($search)) !== false) {
                    return true;
                }
            }

            return false;
        })->values();

        return [
            'opening' => $opening,
            'search' => $search === '' ? null : ['rows' => $matches, 'in' => (int) $matches->sum('in'), 'out' => (int) $matches->sum('out'),
                'subscribers' => $matches->pluck('subscriber_id')->filter()->unique()->count()],
            'rows' => $rows,
            'total_in' => (int) $rows->sum('in'),
            'total_out' => (int) $rows->sum('out'),
            'closing' => $balance,
            'current' => $this->balance($moneyAccount),
            'truncated' => $truncated,
        ];
    }

    public const TXN_LABELS = [
        'payment' => 'قبض من مشترك',
        'sale_box_change' => 'تصحيح صندوق بيع',
        'expense' => 'مصروف / مشتريات',
        'fund_transfer' => 'تحويل بين الصناديق',
        'opening_balance' => 'رصيد ابتدائي',
        'company_settlement' => 'راجع الشركة',
        'distribution' => 'توزيع الراجع',
        'device_sale' => 'بيع جهاز',
        'employee_advance' => 'سلفة موظف',
        'advance_repayment' => 'تسديد سلفة',
        'activation_charge' => 'تفعيل',
        'reversal' => 'إلغاء عملية',
        'card_reset' => 'تصفير رصيد',
    ];

    public function openingBalance(MoneyAccount $moneyAccount, int $amount, ?string $notes = null): FinancialTransaction
    {
        if ($amount <= 0) {
            throw new BusinessRuleException('الرصيد الابتدائي يجب أن يكون أكبر من صفر.');
        }

        $txn = $this->ledger->post('opening_balance', CarbonImmutable::now(), [
            ['account' => $moneyAccount->ledger_account_id, 'debit' => $amount],
            ['account' => Ledger::OPENING_EQUITY, 'credit' => $amount],
        ], $moneyAccount, $notes ?? "رصيد ابتدائي: {$moneyAccount->name}", $moneyAccount->branch_id);
        $this->audit->log('money_account.opening_balance', $moneyAccount, null, ['amount' => $amount]);

        return $txn;
    }

    /**
     * Moves money between two boxes, e.g. topping up the company balance from the cash box.
     */
    public function transfer(MoneyAccount $from, MoneyAccount $to, int $amount, ?string $reference = null, ?string $notes = null, ?string $idempotencyKey = null): FundTransfer
    {
        if ($idempotencyKey !== null && ($existing = FundTransfer::where('idempotency_key', $idempotencyKey)->first())) {
            return $existing;
        }
        if ($from->is($to)) {
            throw new BusinessRuleException('اختر صندوقين مختلفين.');
        }
        if ($amount <= 0) {
            throw new BusinessRuleException('المبلغ يجب أن يكون أكبر من صفر.');
        }

        return DB::transaction(function () use ($from, $to, $amount, $reference, $notes, $idempotencyKey) {
            $now = CarbonImmutable::now();
            // One transfer at a time per box, so two at once cannot both spend the same balance.
            MoneyAccount::whereKey([$from->id, $to->id])->orderBy('id')->lockForUpdate()->get();
            $this->ensureCovers($from, $amount);
            $transfer = FundTransfer::create([
                'kind' => match (true) {
                    $from->kind === MoneyAccountKind::Custody && $to->kind === MoneyAccountKind::Custody => 'custody',
                    $from->kind === MoneyAccountKind::Electronic && $to->kind === MoneyAccountKind::Electronic => 'card',
                    default => 'box',
                },
                'idempotency_key' => $idempotencyKey,
                'number' => $this->sequencer->next('fund_transfer', $now),
                'from_money_account_id' => $from->id,
                'to_money_account_id' => $to->id,
                'amount' => $amount,
                'transferred_at' => $now,
                'reference' => $reference,
                'status' => DocumentStatus::Posted,
                'notes' => $notes,
                'created_by' => Auth::id(),
            ]);
            $txn = $this->ledger->post('fund_transfer', $now, [
                ['account' => $to->ledger_account_id, 'debit' => $amount],
                ['account' => $from->ledger_account_id, 'credit' => $amount],
            ], $transfer, "تحويل {$transfer->number}", $from->branch_id);
            $transfer->update(['txn_id' => $txn->id]);
            $this->audit->log('fund_transfer.created', $transfer, null, ['from' => $from->name, 'to' => $to->name, 'amount' => $amount]);

            return $transfer;
        });
    }

    /**
     * Cancels a transfer by its exact reverse entry; the original stays in the history. The money
     * goes back only if the receiving box still holds it.
     */
    public function voidTransfer(FundTransfer $transfer, string $reason): FundTransfer
    {
        return DB::transaction(function () use ($transfer, $reason) {
            $transfer = FundTransfer::whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            if ($transfer->status !== DocumentStatus::Posted) {
                throw new BusinessRuleException('العملية ملغاة مسبقاً.');
            }
            $this->ensureCovers($transfer->to, $transfer->amount);
            $this->ledger->reverse($transfer->txn, CarbonImmutable::now(), "إلغاء التحويل {$transfer->number}: {$reason}");
            $transfer->update(['status' => DocumentStatus::Voided, 'voided_at' => now(), 'voided_by' => Auth::id(), 'void_reason' => $reason]);
            $this->audit->log('fund_transfer.voided', $transfer, ['status' => 'posted'], ['status' => 'voided'], $reason);

            return $transfer;
        });
    }

    /**
     * «تصفير رصيد البطاقة»: one documented adjustment that brings the balance to zero (the card was
     * emptied outside the system). Old movements are untouched; the adjustment can be reversed.
     */
    public function resetBalance(MoneyAccount $box, string $reason, ?string $idempotencyKey = null, ?int $amount = null): MoneyAccountReset
    {
        if ($idempotencyKey !== null && ($existing = MoneyAccountReset::where('idempotency_key', $idempotencyKey)->first())) {
            return $existing;
        }
        if (trim($reason) === '') {
            throw new BusinessRuleException('اكتب سبب التصفير.');
        }

        if ($amount !== null && $amount <= 0) {
            throw new BusinessRuleException('المبلغ يجب أن يكون أكبر من صفر.');
        }

        return DB::transaction(function () use ($box, $reason, $idempotencyKey, $amount) {
            $box = MoneyAccount::whereKey($box->id)->lockForUpdate()->firstOrFail();
            $current = $this->balance($box);
            if ($current === 0) {
                throw new BusinessRuleException('رصيد البطاقة صفر أصلاً.');
            }
            // A partial reset takes part of a positive balance off the card (money spent from it), never more than is on it.
            if ($amount !== null && $amount > $current) {
                throw new BusinessRuleException('المبلغ أكبر من رصيد البطاقة ('.number_format(max(0, $current)).').');
            }
            $balance = $amount ?? $current;
            $now = CarbonImmutable::now();
            $reset = MoneyAccountReset::create([
                'number' => $this->sequencer->next('card_reset', $now),
                'money_account_id' => $box->id,
                'amount' => $balance,
                'reason' => trim($reason),
                'idempotency_key' => $idempotencyKey,
                'status' => DocumentStatus::Posted,
                'created_by' => Auth::id(),
            ]);
            $abs = abs($balance);
            $txn = $this->ledger->post('card_reset', $now, $balance > 0 ? [
                ['account' => Ledger::CARD_ADJUSTMENTS, 'debit' => $abs],
                ['account' => $box->ledger_account_id, 'credit' => $abs],
            ] : [
                ['account' => $box->ledger_account_id, 'debit' => $abs],
                ['account' => Ledger::CARD_ADJUSTMENTS, 'credit' => $abs],
            ], $reset, "تصفير {$box->name}: {$reason}", $box->branch_id);
            $reset->update(['txn_id' => $txn->id]);
            $this->audit->log('money_account.reset', $box, ['balance' => $current], ['balance' => $current - $balance, 'reset' => $reset->number, 'partial' => $amount !== null], $reason);

            return $reset;
        });
    }

    public function voidReset(MoneyAccountReset $reset, string $reason): MoneyAccountReset
    {
        return DB::transaction(function () use ($reset, $reason) {
            $reset = MoneyAccountReset::whereKey($reset->id)->lockForUpdate()->firstOrFail();
            if ($reset->status !== DocumentStatus::Posted) {
                throw new BusinessRuleException('التصفير ملغى مسبقاً.');
            }
            $this->ledger->reverse($reset->txn, CarbonImmutable::now(), "إلغاء التصفير {$reset->number}: {$reason}");
            $reset->update(['status' => DocumentStatus::Voided, 'voided_at' => now(), 'voided_by' => Auth::id(), 'void_reason' => $reason]);
            $this->audit->log('money_account.reset_voided', $reset, ['status' => 'posted'], ['status' => 'voided', 'amount' => $reset->amount], $reason);

            return $reset;
        });
    }

    /**
     * Money in and out of a box over a period (movements, not the balance), and its balance now.
     *
     * @return array{in: int, out: int, current: int}
     */
    public function movements(MoneyAccount $box, ?CarbonImmutable $from = null, ?CarbonImmutable $to = null): array
    {
        $row = LedgerEntry::where('ledger_account_id', $box->ledger_account_id)
            ->when($from, fn ($q) => $q->where('occurred_at', '>=', $from->startOfDay()))
            ->when($to, fn ($q) => $q->where('occurred_at', '<=', $to->endOfDay()))
            ->selectRaw('coalesce(sum(debit), 0) as total_in, coalesce(sum(credit), 0) as total_out')->first();

        return ['in' => (int) $row->total_in, 'out' => (int) $row->total_out, 'current' => $this->balance($box)];
    }

    /**
     * Records the commission the company pays for a period. This is the agent's revenue from activations.
     */
    public function recordSettlement(int $amount, string $periodFrom, string $periodTo, MoneyAccount $into, ?string $notes = null): CompanySettlement
    {
        if ($amount <= 0) {
            throw new BusinessRuleException('المبلغ يجب أن يكون أكبر من صفر.');
        }

        return DB::transaction(function () use ($amount, $periodFrom, $periodTo, $into, $notes) {
            $now = CarbonImmutable::now();
            $count = Activation::where('status', DocumentStatus::Posted)
                ->whereBetween('created_at', [CarbonImmutable::parse($periodFrom)->startOfDay(), CarbonImmutable::parse($periodTo)->endOfDay()])
                ->count();

            $settlement = CompanySettlement::create([
                'number' => $this->sequencer->next('settlement', $now),
                'period_from' => $periodFrom,
                'period_to' => $periodTo,
                'amount' => $amount,
                'received_into_money_account_id' => $into->id,
                'received_at' => $now,
                'activations_count' => $count,
                'status' => DocumentStatus::Posted,
                'notes' => $notes,
                'created_by' => Auth::id(),
            ]);
            $txn = $this->ledger->post('company_settlement', $now, [
                ['account' => $into->ledger_account_id, 'debit' => $amount],
                ['account' => Ledger::REV_COMMISSION, 'credit' => $amount],
            ], $settlement, "راجع الشركة {$settlement->number}", $into->branch_id);
            $settlement->update(['txn_id' => $txn->id]);
            $this->audit->log('settlement.created', $settlement, null, ['amount' => $amount, 'from' => $periodFrom, 'to' => $periodTo]);

            return $settlement;
        });
    }

    /**
     * Splits the commission: a share to the zone fund (an internal move) and shares paid out to partners or salaries.
     */
    public function distribute(CompanySettlement $settlement, DistributionKind $kind, int $amount, MoneyAccount $from, ?MoneyAccount $to = null, ?string $beneficiary = null): SettlementDistribution
    {
        if ($amount <= 0) {
            throw new BusinessRuleException('المبلغ يجب أن يكون أكبر من صفر.');
        }
        if ($kind === DistributionKind::ZoneFund && $to === null) {
            throw new BusinessRuleException('اختر صندوق الزون.');
        }

        return DB::transaction(function () use ($settlement, $kind, $amount, $from, $to, $beneficiary) {
            $settlement = CompanySettlement::whereKey($settlement->id)->lockForUpdate()->firstOrFail();
            $distributed = (int) $settlement->distributions()->sum('amount');
            if ($distributed + $amount > $settlement->amount) {
                throw new BusinessRuleException('مجموع التوزيعات أكبر من مبلغ الراجع.');
            }
            $this->ensureCovers($from, $amount);

            $distribution = SettlementDistribution::create([
                'settlement_id' => $settlement->id,
                'kind' => $kind,
                'beneficiary' => $beneficiary,
                'amount' => $amount,
                'from_money_account_id' => $from->id,
                'to_money_account_id' => $kind === DistributionKind::ZoneFund ? $to->id : null,
                'created_by' => Auth::id(),
            ]);
            $debit = $kind === DistributionKind::ZoneFund ? $to->ledger_account_id : Ledger::DISTRIBUTIONS;
            $txn = $this->ledger->post('distribution', CarbonImmutable::now(), [
                ['account' => $debit, 'debit' => $amount],
                ['account' => $from->ledger_account_id, 'credit' => $amount],
            ], $distribution, "توزيع راجع {$settlement->number}", $from->branch_id);
            $distribution->update(['txn_id' => $txn->id]);
            $this->audit->log('settlement.distributed', $settlement, null, ['kind' => $kind->value, 'amount' => $amount, 'beneficiary' => $beneficiary]);

            return $distribution;
        });
    }

    public function recordExpense(ExpenseCategory $category, string $description, int $amount, MoneyAccount $from, ?string $paidTo = null, ?string $notes = null, bool $allowNegative = false, bool $router = false): Expense
    {
        if ($amount <= 0) {
            throw new BusinessRuleException('المبلغ يجب أن يكون أكبر من صفر.');
        }

        return DB::transaction(function () use ($category, $description, $amount, $from, $paidTo, $notes, $allowNegative, $router) {
            $now = CarbonImmutable::now();
            // A purchase from an employee's custody is always recorded: if the custody is short, the
            // employee paid the rest and the custody goes below zero (the company owes it to them).
            if (! $allowNegative && $from->kind !== MoneyAccountKind::Custody) {
                $this->ensureCovers($from, $amount);
            }
            $expense = Expense::create([
                'number' => $this->sequencer->next('expense', $now),
                'branch_id' => $from->branch_id,
                'category_id' => $category->id,
                'description' => $description,
                'amount' => $amount,
                'money_account_id' => $from->id,
                'paid_to' => $paidTo,
                'is_router' => $router,
                'spent_at' => $now,
                'status' => DocumentStatus::Posted,
                'notes' => $notes,
                'created_by' => Auth::id(),
            ]);
            $txn = $this->ledger->post('expense', $now, [
                ['account' => Ledger::EXP_GENERAL, 'debit' => $amount],
                ['account' => $from->ledger_account_id, 'credit' => $amount],
            ], $expense, "مصروف {$expense->number}", $from->branch_id);
            $expense->update(['txn_id' => $txn->id]);
            $this->audit->log('expense.created', $expense, null, ['amount' => $amount, 'category' => $category->name_ar, 'description' => $description]);
            // Once saved: a failed or slow message never touches the expense.
            DB::afterCommit(fn () => rescue(fn () => app(Notifier::class)->expense($expense), report: true));

            return $expense;
        });
    }

    public function voidExpense(Expense $expense, string $reason): Expense
    {
        return DB::transaction(function () use ($expense, $reason) {
            $expense = Expense::whereKey($expense->id)->lockForUpdate()->firstOrFail();
            if ($expense->status === DocumentStatus::Voided) {
                throw new BusinessRuleException('المصروف ملغى مسبقاً.');
            }
            $this->ledger->reverse(FinancialTransaction::findOrFail($expense->txn_id), CarbonImmutable::now(), "إلغاء المصروف {$expense->number}");
            $expense->update(['status' => DocumentStatus::Voided, 'voided_at' => now(), 'voided_by' => Auth::id(), 'void_reason' => $reason]);
            $this->audit->log('expense.voided', $expense, null, ['number' => $expense->number], $reason);

            return $expense;
        });
    }

    /**
     * Sells a device (router, ONT…): paid now into a box, or as a primary debt on an account.
     * The profit (price − cost) reaches the balance through the ledger.
     */
    public function recordDeviceSale(
        DeviceType $type,
        string $description,
        int $unitPrice,
        int $quantity = 1,
        ?int $cost = null,
        ?MoneyAccount $into = null,
        ?Account $account = null,
        ?string $buyerName = null,
        ?string $serial = null,
        ?string $notes = null,
        bool $router = false,
    ): DeviceSale {
        if ($unitPrice <= 0 || $quantity <= 0) {
            throw new BusinessRuleException('السعر والكمية يجب أن يكونا أكبر من صفر.');
        }
        if ($into === null && $account === null) {
            throw new BusinessRuleException('اختر صندوق الاستلام، أو حساب المشترك للبيع بالدين.');
        }
        if ($into?->kind === MoneyAccountKind::Company) {
            throw new BusinessRuleException('لا يُستلم ثمن البيع في رصيد الشركة.');
        }

        return DB::transaction(function () use ($type, $description, $unitPrice, $quantity, $cost, $into, $account, $buyerName, $serial, $notes, $router) {
            $now = CarbonImmutable::now();
            $total = $unitPrice * $quantity;
            $sale = DeviceSale::create([
                'number' => $this->sequencer->next('sale', $now),
                'branch_id' => $into?->branch_id ?? $account->branch_id,
                'subscriber_id' => $account?->subscriber_id,
                'account_id' => $account?->id,
                'buyer_name' => $buyerName,
                'item_type_id' => $type->id,
                'description' => $description,
                'serial_number' => $serial,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'total_amount' => $total,
                'cost_amount' => $cost,
                'is_router' => $router,
                'settlement' => $into ? 'paid' : 'debt',
                'money_account_id' => $into?->id,
                'sold_at' => $now,
                'status' => DocumentStatus::Posted,
                'notes' => $notes,
                'created_by' => Auth::id(),
            ]);

            if ($into) {
                $lines = [
                    ['account' => $into->ledger_account_id, 'debit' => $total],
                    ['account' => Ledger::REV_DEVICE_SALES, 'credit' => $total],
                ];
            } else {
                $debt = Debt::create([
                    'number' => $this->sequencer->next('debt', $now),
                    'account_id' => $account->id,
                    'subscriber_id' => $account->subscriber_id,
                    'branch_id' => $account->branch_id,
                    'source' => DebtSource::DeviceSale,
                    'device_sale_id' => $sale->id,
                    'bucket' => DebtBucket::Primary,
                    'original_amount' => $total,
                    'paid_amount' => 0,
                    'balance' => $total,
                    'debt_date' => $now,
                    'status' => DebtStatus::Open,
                    'notes' => "بيع {$description}",
                    'created_by' => Auth::id(),
                ]);
                $lines = [
                    ['account' => Ledger::AR_PRIMARY, 'debit' => $total, 'subscriber_id' => $account->subscriber_id, 'account_id' => $account->id, 'debt_id' => $debt->id],
                    ['account' => Ledger::REV_DEVICE_SALES, 'credit' => $total],
                ];
            }
            $txn = $this->ledger->post('device_sale', $now, $lines, $sale, "بيع {$sale->number}", $sale->branch_id);
            $sale->update(['txn_id' => $txn->id]);
            $this->audit->log('sale.created', $sale, null, ['description' => $description, 'total' => $total, 'settlement' => $sale->settlement], subscriberId: $account?->subscriber_id);

            return $sale;
        });
    }

    public function voidDeviceSale(DeviceSale $sale, string $reason): DeviceSale
    {
        return DB::transaction(function () use ($sale, $reason) {
            $sale = DeviceSale::whereKey($sale->id)->lockForUpdate()->firstOrFail();
            if ($sale->status === DocumentStatus::Voided) {
                throw new BusinessRuleException('البيع ملغى مسبقاً.');
            }
            $debt = Debt::where('device_sale_id', $sale->id)->first();
            if ($debt && $debt->paid_amount > 0) {
                throw new BusinessRuleException('على دين هذا البيع تسديدات. ألغِ سندات القبض أولاً.');
            }
            // A box correction is undone first, so the money leaves the box it is in now.
            $changes = FinancialTransaction::where('txn_type', 'sale_box_change')->where('source_type', $sale->getMorphClass())->where('source_id', $sale->id)
                ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('financial_transactions as r')->whereColumn('r.reverses_txn_id', 'financial_transactions.id'))
                ->orderByDesc('id')->get();
            foreach ($changes as $change) {
                $this->ledger->reverse($change, CarbonImmutable::now(), "إلغاء تصحيح صندوق البيع {$sale->number}");
            }
            $this->ledger->reverse(FinancialTransaction::findOrFail($sale->txn_id), CarbonImmutable::now(), "إلغاء البيع {$sale->number}");
            $debt?->update(['status' => DebtStatus::Voided, 'voided_at' => now(), 'voided_by' => Auth::id(), 'void_reason' => $reason]);
            $sale->update(['status' => DocumentStatus::Voided, 'voided_at' => now(), 'voided_by' => Auth::id(), 'void_reason' => $reason]);
            $this->audit->log('sale.voided', $sale, null, ['number' => $sale->number], $reason, $sale->subscriber_id);

            return $sale;
        });
    }

    /**
     * «تصحيح الصندوق» of a paid sale: its money moves to the right box (e.g. one employee's custody to
     * another's) by one posting (debit the new box, credit the old); nothing is edited but the sale's box.
     * A later void undoes it first.
     */
    public function changeSaleBox(DeviceSale $sale, MoneyAccount $to, string $reason): DeviceSale
    {
        if (! Auth::user()?->can('sales.change_box')) {
            throw new AuthorizationException('لا تملك صلاحية تصحيح صندوق البيع.');
        }
        if (trim($reason) === '') {
            throw new BusinessRuleException('اكتب سبب التصحيح.');
        }

        return DB::transaction(function () use ($sale, $to, $reason) {
            $sale = DeviceSale::whereKey($sale->id)->lockForUpdate()->firstOrFail();
            if ($sale->status !== DocumentStatus::Posted) {
                throw new BusinessRuleException('لا يُصحَّح بيع ملغى.');
            }
            if ($sale->settlement !== 'paid' || ! $sale->money_account_id) {
                throw new BusinessRuleException('هذا البيع بالدين، ما دخل بصندوق.');
            }
            if (! $to->is_active || $to->kind === MoneyAccountKind::Company) {
                throw new BusinessRuleException('اختر صندوقاً أو عهدة فعّالة.');
            }
            $from = MoneyAccount::findOrFail($sale->money_account_id);
            if ($from->id === $to->id) {
                throw new BusinessRuleException('نفس الصندوق، ما تغيّر شي.');
            }
            $tag = ['subscriber_id' => $sale->subscriber_id, 'account_id' => $sale->account_id];
            $this->ledger->post('sale_box_change', CarbonImmutable::now(), [
                ['account' => $to->ledger_account_id, 'debit' => (int) $sale->total_amount, ...$tag],
                ['account' => $from->ledger_account_id, 'credit' => (int) $sale->total_amount, ...$tag],
            ], $sale, "تصحيح صندوق البيع {$sale->number}: من {$from->name} إلى {$to->name}", $sale->branch_id);
            $sale->update(['money_account_id' => $to->id]);
            $this->audit->log('sale.box_changed', $sale, ['money_account' => $from->name], ['money_account' => $to->name, 'amount' => (int) $sale->total_amount], $reason, $sale->subscriber_id);

            return $sale;
        });
    }

    public function ensureCovers(MoneyAccount $from, int $amount): void
    {
        if ($from->kind !== MoneyAccountKind::Company && $this->balance($from) < $amount) {
            throw new BusinessRuleException("رصيد «{$from->name}» غير كافٍ.");
        }
    }
}
