<?php

namespace Tests\Feature;

use App\Filament\Resources\SecondaryPurchases\Pages\ListSecondaryPurchases;
use App\Filament\Resources\Subscribers\SubscriberResource;
use App\Filament\Widgets\SecondarySalesStat;
use App\Models\AuditLog;
use App\Models\FinancialTransaction;
use App\Models\LedgerEntry;
use App\Models\SecondaryPurchase;
use App\Models\SecondarySale;
use App\Services\SecondaryPurchaseService;
use App\Services\SecondarySaleService;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class SecondaryPurchasesTest extends TestCase
{
    public function test_a_purchase_is_its_own_record_and_its_charged_price_makes_the_linked_sale(): void
    {
        $subscriber = $this->account('حيدر سالم')->subscriber;
        $before = [FinancialTransaction::count(), LedgerEntry::count()];

        Livewire::test(ListSecondaryPurchases::class)
            ->callAction('newSecondaryPurchase', data: ['description' => 'كيبل 50 متر', 'subscriber_id' => $subscriber->id, 'amount' => 12000, 'charged_amount' => 20000, 'idempotency_key' => (string) Str::uuid()])
            ->assertNotified('سُجّل الشراء الثانوي')
            ->assertSee('كيبل 50 متر')->assertSee('حيدر سالم')->assertSee('12,000')->assertSee('8,000');
        app(SecondaryPurchaseService::class)->record('شريط لاصق', 3000); // bought, nothing charged

        $purchase = SecondaryPurchase::where('description', 'كيبل 50 متر')->sole();
        $this->assertMatchesRegularExpression('/^SP-2026-0+1$/', $purchase->number);
        $sale = $purchase->sale;
        $this->assertSame([20000, $subscriber->id], [$sale->amount, $sale->subscriber_id]);
        $this->assertSame(1, SecondarySale::count());

        $t = app(SecondarySaleService::class)->totals();
        $this->assertSame([20000, 15000, 5000, 2], [$t['total'], $t['purchases'], $t['profit'], $t['purchases_count']]);
        Livewire::test(SecondarySalesStat::class)->assertSee('المشتريات الثانوية')->assertSee('15,000')->assertSee('5,000');

        // A log only, and nothing on the subscriber.
        $this->assertSame($before, [FinancialTransaction::count(), LedgerEntry::count()]);
        $this->assertSame(0, AuditLog::where('subscriber_id', $subscriber->id)->where('action', 'like', 'secondary%')->count());
        $this->get(SubscriberResource::getUrl('view', ['record' => $subscriber]))->assertOk()->assertDontSee('كيبل 50 متر');

        // Voiding the purchase voids the sale it made.
        app(SecondaryPurchaseService::class)->void($purchase, 'خطأ');
        $this->assertSame(['voided', 'voided'], [$purchase->fresh()->status, $sale->fresh()->status]);
        $t = app(SecondarySaleService::class)->totals();
        $this->assertSame([0, 3000, -3000], [$t['total'], $t['purchases'], $t['profit']]);
    }

    public function test_one_reset_starts_both_again(): void
    {
        app(SecondaryPurchaseService::class)->record('كونكتر', 2000, 5000);
        $this->travel(1)->minutes();
        app(SecondarySaleService::class)->reset();
        $t = app(SecondarySaleService::class)->totals();
        $this->assertSame([0, 0, 0], [$t['total'], $t['purchases'], $t['profit']]);
        $this->assertSame(1, SecondaryPurchase::count(), 'nothing is deleted');
    }
}
