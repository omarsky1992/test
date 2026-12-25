<?php

namespace Tests\Feature;

use App\Exceptions\BusinessRuleException;
use App\Filament\Pages\RouterTradePage;
use App\Filament\Resources\DeviceSales\Pages\ListDeviceSales;
use App\Models\DeviceType;
use App\Models\User;
use App\Services\EmployeeFinance;
use App\Services\TreasuryService;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;
use Tests\TestCase;

class SaleBoxChangeTest extends TestCase
{
    private function employee(string $name): User
    {
        $u = User::factory()->create(['name' => $name, 'is_active' => true]);
        $u->assignRole('employee');

        return $u;
    }

    public function test_a_sale_moves_from_one_custody_to_another_and_a_void_takes_it_from_the_right_one(): void
    {
        $treasury = app(TreasuryService::class);
        $ali = app(EmployeeFinance::class)->custodyAccount($this->employee('علي'));
        $ahmed = app(EmployeeFinance::class)->custodyAccount($this->employee('أحمد'));
        $sale = $treasury->recordDeviceSale(DeviceType::first(), 'راوتر', 45000, into: $ali);
        $this->assertSame([45000, 0], [$treasury->balance($ali), $treasury->balance($ahmed)]);

        Livewire::test(ListDeviceSales::class)
            ->assertTableColumnStateSet('moneyAccount.name', $ali->name, $sale)
            ->callTableAction('changeSaleBox', $sale, ['money_account_id' => $ahmed->id, 'reason' => 'استلمها أحمد'])
            ->assertHasNoTableActionErrors();

        $this->assertSame([0, 45000], [$treasury->balance($ali), $treasury->balance($ahmed)]);
        $this->assertSame($ahmed->id, $sale->fresh()->money_account_id);
        $this->assertSame(45000, (int) $sale->fresh()->total_amount);
        $this->assertDatabaseHas('audit_logs', ['action' => 'sale.box_changed']);

        // Ahmed's statement shows it; a void takes the money from Ahmed, not from Ali.
        $rows = app(EmployeeFinance::class)->statement($ahmed->user);
        $this->assertTrue($rows->contains(fn ($r) => $r['label'] === 'تصحيح بيع: نُقل إلى العهدة'));
        $treasury->voidDeviceSale($sale->fresh(), 'خطأ');
        $this->assertSame([0, 0], [$treasury->balance($ali), $treasury->balance($ahmed)]);
    }

    public function test_router_sales_too_and_only_with_the_permission(): void
    {
        $treasury = app(TreasuryService::class);
        $sale = $treasury->recordDeviceSale(DeviceType::first(), 'راوتر', 30000, into: $this->cash(), router: true);
        $box = app(EmployeeFinance::class)->custodyAccount($this->employee('حسن'));
        Livewire::test(RouterTradePage::class)
            ->callAction('changeSaleBox', ['money_account_id' => $box->id, 'reason' => 'عند حسن'], ['id' => $sale->id])
            ->assertHasNoActionErrors();
        $this->assertSame(30000, $treasury->balance($box));

        $this->actingAs($this->employee('موظف'));
        $this->expectException(AuthorizationException::class);
        $treasury->changeSaleBox($sale->fresh(), $this->cash(), 'x');
    }

    public function test_a_sale_on_debt_or_to_the_same_box_is_refused(): void
    {
        $treasury = app(TreasuryService::class);
        $sale = $treasury->recordDeviceSale(DeviceType::first(), 'راوتر', 30000, into: $this->cash());
        $this->expectException(BusinessRuleException::class);
        $treasury->changeSaleBox($sale, $this->cash(), 'x');
    }
}
