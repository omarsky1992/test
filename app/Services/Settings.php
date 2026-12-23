<?php

namespace App\Services;

use App\Models\Setting;

class Settings
{
    public const DEFAULTS = [
        'activation.partial_days' => 7,
        'activation.min_partial_days' => 4,
        'activation.full_days' => 30,
        'pricing.discount_rounding' => 250,
        'accounts.max_per_subscriber_warning' => 2,
        'company.name' => '[اسم الوكيل]',
        'company.address' => '',
        'company.phone' => '',
        'sync.enabled' => false,
        'sync.interval_minutes' => 60,
        'sync.base_url' => 'https://admin.ftth.iq',
        'sync.token_url' => 'https://sso.ftth.iq/auth/realms/Partners/protocol/openid-connect/token',
        'sync.client_id' => 'earthlink-portals',
        'sync.client_app' => '53d57a7f-3f89-4e9d-873b-3d071bc6dd9f',
        'sync.hierarchy_level' => '',
        'sync.detail_limit' => 200,
        // 0 = every running account (the readings have their own run, so they never slow the sync).
        'sync.rx_limit' => 0,
        // A device read within these hours is skipped, so a second press finishes the rest.
        'sync.rx_fresh_hours' => 6,
        'subscribers.expiring_days' => 7,
        // The «الرصيد الكلي» tile (and its reset button) on the dashboard.
        'dashboard.show_total_balance' => true,
        // The sign-in page's look (App\Filament\Pages\Auth\Login::STYLES).
        'login.style' => 'router',
        'periods.start_day' => 1,
        'periods.purchases_start' => null,
        'secondary_sales.reset_at' => null,
        'reports.rotation_target' => null,
        'periods.sales_start' => null,
        'whatsapp.enabled' => false,
        'whatsapp.voice_enabled' => true,
        'whatsapp.unauthorized_message' => 'هذا الرقم غير مصرح له باستخدام النظام.',
        'whatsapp.duplicate_hours' => 12,
        'whatsapp.driver' => 'qr',
        'whatsapp.batch_size' => 15,
        'whatsapp.daily_limit' => 300,
        'whatsapp.send_from_hour' => 9,
        'whatsapp.send_until_hour' => 21,
        'alerts.must_activate' => true,
        'alerts.secondary_expiring' => true,
        'alerts.hours_before' => 24,
        // A WhatsApp message on every new purchase/expense, to the chosen authorized numbers (none chosen = all).
        'alerts.expenses' => false,
        'alerts.custody' => true,
        'alerts.custody_hour' => 9,
        'alerts.expenses_numbers' => [],
        'subscriber_messages.enabled' => false,
        'whatsapp.notify_separate' => false,
        'subscriber_messages.renewal' => true,
        'subscriber_messages.expiring' => true,
        'subscriber_messages.expired' => true,
        'subscriber_messages.debt' => true,
        'subscriber_messages.payment' => true,
        'subscriber_messages.expiring_hours' => 24,
        // «قرب الانتهاء» goes to everyone at once, once a day at this hour (Baghdad).
        'subscriber_messages.expiring_at_hour' => 10,
        'subscriber_messages.debt_every_days' => 3,
    ];

    /** @var array<string, mixed>|null */
    private ?array $cache = null;

    public function get(string $key): mixed
    {
        $this->cache ??= Setting::pluck('value', 'key')->all();

        return $this->cache[$key] ?? self::DEFAULTS[$key] ?? null;
    }

    public function set(string $key, mixed $value): void
    {
        if ($value === null) {
            Setting::whereKey($key)->delete();
        } else {
            Setting::updateOrCreate(['key' => $key], ['value' => $value, 'updated_at' => now(), 'updated_by' => auth()->id()]);
        }
        $this->cache = null;
    }

    public function partialDays(): int
    {
        return (int) $this->get('activation.partial_days');
    }

    /** «ينتهي قريباً»: a subscription ending within this many days. */
    public function expiringDays(): int
    {
        return max(1, (int) $this->get('subscribers.expiring_days'));
    }

    public function fullDays(): int
    {
        return (int) $this->get('activation.full_days');
    }

    public function extensionDays(): int
    {
        return $this->fullDays() - $this->partialDays();
    }
}
