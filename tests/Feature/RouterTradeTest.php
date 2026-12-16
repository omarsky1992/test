<?php

namespace Tests\Feature;

use App\Enums\DocumentStatus;
use App\Exceptions\BusinessRuleException;
use App\Filament\Pages\RouterTradePage;
use App\Filament\Resources\DeviceSales\Pages\ListDeviceSales;
use App\Filament\Resources\Expenses\Pages\ListExpenses;
use App\Models\DeviceSale;
use App\Models\DeviceType;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\PeriodClosing;
use App\Models\User;
use App\Services\AccountingPeriods;
use App\Services\RotationReport;
use App\Services\RouterTrade;
use App\Services\TreasuryService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;
use Tests\TestCase;

class RouterTradeTest extends TestCase
{
    private function generalTotals(): array
    {
        $p = app(AccountingPeriods::class);

        return $p->totals($p->lastReset('sales'), CarbonImmutable::now()->addSecond(), exact: true);
    }

    public function test_router_sales_and_purchases_are_counted_on_their_own_with_their_profit(): void
    {
        $treasury = app(TreasuryService::class);
        $treasury->openingBalance($this->cash(), 500000);
        $balance = $treasury->balance($this->cash());

        // Recorded from the routers' page.
        Livewire::test(RouterTradePage::class)
            ->callAction('newRouterPurchase', ['category_id' => ExpenseCategory::first()->id, 'description' => '10 راوتر', 'amount' => 300000, 'money_account_id' => $this->cash()->id])
            ->assertHasNoActionErrors()
            ->callAction('newRouterSale', ['item_type_id' => DeviceType::first()->id, 'description' => 'راوتر TP-Link', 'unit_price' => 45000, 'quantity' => 2, 'settlement' => 'paid', 'money_account_id' => $this->cash()->id])
            ->assertHasNoActionErrors()
            ->assertSeeHtml('data-test="router-profit"');
        // General sales and purchases.
        $treasury->recordExpense(ExpenseCategory::first(), 'كابل', 5000, $this->cash());
        $treasury->recordDeviceSale(DeviceType::first(), 'ONT', 30000, into: $this->cash());

        $t = app(RouterTrade::class)->totals();
        $this->assertSame([90000, 300000, -210000], [$t['sales'], $t['purchases'], $t['difference']]);
        $g = $this->generalTotals();
        $this->assertSame([30000, 5000], [$g['sales'], $g['purchases']]);
        // The money really moved: the box counts everything.
        $this->assertSame($balance - 300000 + 90000 - 5000 + 30000, $treasury->balance($this->cash()));

        // The general lists no longer show router rows.
        Livewire::test(ListExpenses::class)->assertCanSeeTableRecords(Expense::where('is_router', false)->get())
            ->assertCanNotSeeTableRecords(Expense::where('is_router', true)->get());
        Livewire::test(ListDeviceSales::class)->assertCanNotSeeTableRecords(DeviceSale::where('is_router', true)->get());

        // The rotation report keeps the routers' profit in its profit.
        $this->assertSame(30000 - 5000 - 210000, app(RotationReport::class)->compute()['profit']);
    }

    public function test_an_existing_sale_or_purchase_is_edited_and_moved_and_back_without_touching_money(): void
    {
        $treasury = app(TreasuryService::class);
        $treasury->openingBalance($this->cash(), 500000);
        $expense = $treasury->recordExpense(ExpenseCategory::first(), 'شراء راوتر', 40000, $this->cash());
        $sale = $treasury->recordDeviceSale(DeviceType::first(), 'راوتر', 55000, into: $this->cash());
        $balance = $treasury->balance($this->cash());
        $txn = $expense->txn_id;

        Livewire::test(ListExpenses::class)->callTableAction('editItem', $expense, ['section' => 'routers', 'description' => 'شراء راوتر Huawei', 'category_id' => ExpenseCategory::first()->id])
            ->assertHasNoTableActionErrors();
        Livewire::test(ListDeviceSales::class)->callTableAction('editItem', $sale, ['section' => 'routers', 'description' => 'راوتر Huawei', 'item_type_id' => DeviceType::first()->id, 'buyer_name' => 'أحمد'])
            ->assertHasNoTableActionErrors();

        $expense->refresh();
        $this->assertTrue($expense->is_router);
        $this->assertSame(['شراء راوتر Huawei', 40000, $txn], [$expense->description, (int) $expense->amount, $expense->txn_id]);
        $this->assertSame('أحمد', $sale->fresh()->buyer_name);
        $this->assertSame($balance, $treasury->balance($this->cash()));
        $t = app(RouterTrade::class)->totals();
        $this->assertSame([55000, 40000, 15000], [$t['sales'], $t['purchases'], $t['difference']]);
        $this->assertSame([0, 0], [$this->generalTotals()['sales'], $this->generalTotals()['purchases']]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'expense.moved']);

        // Back to the general section from the routers' page.
        Livewire::test(RouterTradePage::class)
            ->callAction('editItem', ['section' => 'general', 'description' => 'راوتر Huawei', 'item_type_id' => DeviceType::first()->id], ['kind' => 'sale', 'id' => $sale->id])
            ->assertHasNoActionErrors();
        $this->assertFalse($sale->fresh()->is_router);
        $this->assertSame(55000, $this->generalTotals()['sales']);

        // A voided one cannot be edited.
        $treasury->voidExpense($expense, 'خطأ');
        $this->expectException(BusinessRuleException::class);
        app(RouterTrade::class)->edit($expense->fresh(), ['is_router' => false]);
    }

    public function test_reset_keeps_the_totals_and_starts_from_zero(): void
    {
        $treasury = app(TreasuryService::class);
        $treasury->openingBalance($this->cash(), 500000);
        $treasury->recordExpense(ExpenseCategory::first(), 'راوترات', 100000, $this->cash(), router: true);
        $treasury->recordDeviceSale(DeviceType::first(), 'راوتر', 60000, quantity: 2, into: $this->cash(), router: true);
        $treasury->recordExpense(ExpenseCategory::first(), 'كابل', 5000, $this->cash());

        $this->travel(1)->minutes();
        Livewire::test(RouterTradePage::class)->callAction('resetRouters', ['notes' => 'آخر الشهر'])->assertHasNoActionErrors();
        $closing = PeriodClosing::where('scope', 'routers')->sole();
        $this->assertSame([20000, 2], [(int) $closing->total, $closing->operations]);
        $this->assertSame(120000, $closing->breakdown['sales']['total']);
        $t = app(RouterTrade::class)->totals();
        $this->assertSame([0, 0, 0], [$t['sales'], $t['purchases'], $t['difference']]);
        // The general purchases are not reset, and nothing was deleted.
        $this->assertSame(5000, $this->generalTotals()['purchases']);
        $this->assertSame(2, Expense::where('status', DocumentStatus::Posted)->count());
        // The general periods page never lists the routers' closing.
        $this->get('/accounting-periods')->assertOk();
    }

    public function test_an_employee_needs_the_routers_permissions(): void
    {
        $employee = User::factory()->create();
        $employee->assignRole('employee');
        $this->actingAs($employee);
        $this->assertFalse(RouterTradePage::canAccess());
        $this->get('/router-trade')->assertForbidden();
        try {
            app(RouterTrade::class)->close();
            $this->fail('reset allowed');
        } catch (AuthorizationException) {
        }
        $employee->givePermissionTo('routers.view');
        $this->get('/router-trade')->assertOk();
    }
}
