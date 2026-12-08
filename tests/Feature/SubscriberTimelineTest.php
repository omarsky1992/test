<?php

namespace Tests\Feature;

use App\Enums\DebtBucket;
use App\Enums\PaymentMethod;
use App\Enums\PaymentType;
use App\Filament\Resources\Subscribers\Pages\ViewSubscriber;
use App\Filament\Resources\Subscribers\SubscriberResource;
use App\Filament\Widgets\DetectedShortActivations;
use App\Filament\Widgets\RecentlyActivated;
use App\Models\Account;
use App\Models\AccountRenewal;
use App\Models\Debt;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\ActivationReminderService;
use App\Services\DebtService;
use App\Services\LocationService;
use App\Services\PaymentService;
use App\Services\RenewalService;
use App\Support\SubscriberTimeline;
use App\Sync\CompanyClient;
use App\Sync\CompanySync;
use App\WhatsApp\CommandExecutor;
use App\WhatsApp\NumberRegistry;
use Livewire\Livewire;
use Tests\Support\FakeCompanyClient;
use Tests\TestCase;

/** «شنو صار ويا هذا المشترك»: why he has (or has no) debt, in sentences, and «رجوع» on every page. */
class SubscriberTimelineTest extends TestCase
{
    /** A subscriber the sync knows, then a short activation on the site (waits for «نعم/لا»). */
    private function synced(string $username, int $days): AccountRenewal
    {
        $site = new FakeCompanyClient;
        $this->app->instance(CompanyClient::class, $site);
        $record = ['customer_id' => 'c'.$username, 'name' => 'مشترك '.$username, 'plan' => 'BASIC', 'username' => $username, 'subscription_id' => 's'.$username];
        $site->set(['status' => 'Expired', 'ends_at' => now()->subDays(3)->toIso8601String()] + $record);
        app(CompanySync::class)->run('manual');
        $site->set(['status' => 'Active', 'ends_at' => now()->addDays($days)->toIso8601String()] + $record);
        app(CompanySync::class)->run('manual');

        return AccountRenewal::whereHas('account', fn ($q) => $q->where('username', $username))->sole();
    }

    private function texts(int $subscriberId): string
    {
        $story = SubscriberTimeline::for(Subscriber::findOrFail($subscriberId));

        return collect($story['now'])->pluck('text')->merge($story['events']->pluck('text'))->implode("\n");
    }

    public function test_it_tells_why_a_short_activation_has_no_debt(): void
    {
        $waiting = $this->synced('WAIT1', 7);
        $this->assertStringContainsString('ينتظر قرارك بـ«المكتشف 7 أيام»', $this->texts($waiting->subscriber_id));

        $declined = $this->synced('NO1', 7);
        app(RenewalService::class)->declineSecondary($declined);
        $text = $this->texts($declined->subscriber_id);
        $this->assertStringContainsString($this->admin->name.' ضغط «لا» بالمكتشف 7 أيام: ما انسجل دين ثانوي.', $text);
        $this->assertStringContainsString('ما عليه أي دين مفتوح هسه.', $text);

        $test = $this->synced('TEST1', 2);
        $this->assertStringContainsString('النظام اعتبره تيست من المشترك وما يسجّل دين', $this->texts($test->subscriber_id));

        $yes = $this->synced('YES1', 7);
        app(RenewalService::class)->approveSecondary($yes, 30000);
        $text = $this->texts($yes->subscriber_id);
        $this->assertStringContainsString('ضغط «نعم» بالمكتشف 7 أيام: انسجل دين ثانوي '.$yes->fresh()->debt->number.' بـ30,000', $text);
        $this->assertStringContainsString('عليه هسه: دين ثانوي 30,000', $text);
    }

    public function test_it_tells_payments_voided_debts_and_an_account_the_sync_does_not_read(): void
    {
        $account = $this->account('صادق تجربة');
        $debt = app(DebtService::class)->create($account, 20000, DebtBucket::Primary, notes: 'تنصيب');
        $payment = app(PaymentService::class)->record($account, 20000, PaymentMethod::Cash, $this->cash(), PaymentType::DebtPayment);
        $other = app(DebtService::class)->create($account, 15000, DebtBucket::Primary);
        app(DebtService::class)->void($other, 'سجلته بالغلط');

        $text = $this->texts($account->subscriber_id);
        $this->assertStringContainsString("انسجل دين أولي {$debt->number} بـ20,000", $text);
        $this->assertStringContainsString("سند قبض {$payment->receipt_number} بـ20,000 د.ع استلمه {$this->admin->name}", $text);
        $this->assertStringContainsString("سدّد: {$debt->number} (20,000 د.ع)", $text);
        $this->assertStringContainsString("انلغى الدين أولي {$other->number} (15,000 د.ع) من {$this->admin->name}، السبب: «سجلته بالغلط»", $text);
        $this->assertStringContainsString("الجهاز {$account->username} ما مربوط بموقع الشركة بعد", $text);

        // On the subscriber's page, for who may see it; money lines only with the debts/receipts permissions.
        $this->get(SubscriberResource::getUrl('view', ['record' => $account->subscriber_id]))->assertOk()
            ->assertSee('📜 شنو صار ويا هذا المشترك')->assertSee('السبب: «سجلته بالغلط»', false);
        $viewer = User::factory()->create(['branch_id' => $this->admin->branch_id]);
        $viewer->givePermissionTo('subscribers.view');
        $this->actingAs($viewer);
        $text = $this->texts($account->subscriber_id);
        $this->assertStringNotContainsString('سند قبض', $text);
        $this->assertStringNotContainsString('20,000', $text);
        $this->assertSame(2, Debt::count());
        $this->assertSame(1, Account::count());
    }

    public function test_directions_show_only_when_the_house_location_is_known(): void
    {
        $none = $this->account('بدون موقع');
        Livewire::test(ViewSubscriber::class, ['record' => $none->subscriber_id])
            ->assertActionHidden('directions_google')->assertActionHidden('directions_choose');

        // The employee picks the map app: the phone's own chooser (Waze, Darbuna…), Google Maps, Waze or Apple Maps.
        $saved = $this->account('موقع محفوظ');
        app(LocationService::class)->save($saved->subscriber, 33.3128, 44.3615, 5, 'gps');
        Livewire::test(ViewSubscriber::class, ['record' => $saved->subscriber_id])
            ->assertActionVisible('directions_choose')
            ->assertActionHasUrl('directions_choose', 'geo:33.3128000,44.3615000?q=33.3128000,44.3615000')
            ->assertActionHasUrl('directions_google', 'https://www.google.com/maps/dir/?api=1&destination=33.3128000,44.3615000')
            ->assertActionHasUrl('directions_waze', 'https://waze.com/ul?ll=33.3128000,44.3615000&navigate=yes')
            ->assertActionHasUrl('directions_apple', 'https://maps.apple.com/?daddr=33.3128000,44.3615000')
            // Darbuna takes no location link: opened on Android (else its store page), the coordinates copied first.
            ->assertActionHasUrl('directions_darbuna', 'intent://www.google.com/maps/dir/?api=1&destination=33.3128000,44.3615000#Intent;scheme=https;package=iq.darbuna.app;S.browser_fallback_url=https%3A%2F%2Fplay.google.com%2Fstore%2Fapps%2Fdetails%3Fid%3Diq.darbuna.app;end')
            ->assertActionVisible('directions_copy');

        // Without a saved location, the GPS the company site gave the account.
        $company = $this->account('موقع الشركة');
        $company->update(['gps' => '33.31,44.36']);
        Livewire::test(ViewSubscriber::class, ['record' => $company->subscriber_id])
            ->assertActionHasUrl('directions_waze', 'https://waze.com/ul?ll=33.3100000,44.3600000&navigate=yes');

        // The location summary on his page offers the same choice.
        $this->get(SubscriberResource::getUrl('view', ['record' => $saved->subscriber_id]))->assertOk()
            ->assertSee('فتح الاتجاهات')->assertSee('اختيار التطبيق')->assertSee('geo:33.3128000,44.3615000', false)
            ->assertSee('https://waze.com/ul?ll=33.3128000,44.3615000&amp;navigate=yes', false)
            ->assertSee('دربونة')->assertSee('package=iq.darbuna.app', false)->assertSee('apps.apple.com/iq/app/id6823260015', false)->assertSee('مشاركة الموقع')->assertSee('نسخ الإحداثيات');
    }

    public function test_every_page_but_the_home_pages_has_a_back_button(): void
    {
        $account = $this->account();
        $this->get(SubscriberResource::getUrl('view', ['record' => $account->subscriber_id]))->assertOk()->assertSee('class="subs-back"', false);
        $this->get('/debts?tab=secondary')->assertOk()->assertSee('class="subs-back"', false);
        $this->get('/')->assertOk()->assertDontSee('class="subs-back"', false);
        $this->get('/home')->assertOk()->assertDontSee('class="subs-back"', false);
    }

    public function test_activations_of_a_qardah_subscriber_are_marked_and_still_wait_for_the_owner(): void
    {
        app(NumberRegistry::class)->add('07709998877', $this->admin, 'هاتف التنبيهات');
        $short = $this->synced('LOAN7', 7);
        $month = $this->synced('LOAN30', 30);
        $plain = $this->synced('PLAIN7', 7);
        foreach ([$short, $month] as $renewal) {
            app(ActivationReminderService::class)->set($renewal->account, null, 7, CommandExecutor::LOAN_HOURS_BEFORE, CommandExecutor::LOAN_TITLE);
        }
        // An ordinary reminder is not a «قرضه».
        app(ActivationReminderService::class)->set($plain->account);

        $this->assertSame([true, true, false], [ActivationReminderService::isLoan($short), ActivationReminderService::isLoan($month), ActivationReminderService::isLoan($plain)]);
        Livewire::test(DetectedShortActivations::class)->assertSee('🤝 قرضة فراس')->assertSee('PLAIN7');
        Livewire::test(RecentlyActivated::class)->assertSee('🤝 قرضة فراس');

        // A label only: both still wait for the owner, no debt is recorded.
        $this->assertSame(['pending_debt', 'pending_debt'], [$short->fresh()->status, $plain->fresh()->status]);
        $this->assertNull($month->fresh()->decision);
        $this->assertSame(0, Debt::count());
    }
}
