<?php

namespace App\WhatsApp;

use App\Models\WhatsappNumber;
use App\Services\Audit;
use App\Services\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Looks after the linked phones (WAHA) every few minutes, each on its own: a session that has stopped
 * («FAILED» / «STOPPED») is restarted, as the «إعادة تشغيل الاتصال» button does (at most once every
 * RESTART_MINUTES per phone); one still not working after DOWN_MINUTES is reported once (then every
 * REPEAT_HOURS) to the alert numbers through the commands' phone. A phone waiting for its QR code is never
 * restarted (only a person can scan it). It never sends a subscriber message or touches money.
 */
class LineWatch
{
    public const RESTART_MINUTES = 15;

    public const DOWN_MINUTES = 10;

    public const REPEAT_HOURS = 3;

    private const LABELS = ['main' => 'هاتف الأوامر والتنبيهات', 'notify' => 'هاتف إشعارات المشتركين'];

    public function __construct(private Outbox $outbox, private Settings $settings, private Audit $audit) {}

    /** @return array<string, string> phone => what was done (for the command's output) */
    public function check(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        if ($this->settings->get('whatsapp.driver') === 'meta' || ! WahaGateway::configured()) {
            return [];
        }
        $lines = ['main' => WahaGateway::line('main')];
        if ($this->outbox->separateLines()) {
            $lines['notify'] = WahaGateway::line('notify');
        }
        $done = [];
        $states = [];
        foreach ($lines as $name => $gateway) {
            $status = $gateway->status()['status'];
            $states[$name] = $status;
            $key = "whatsapp:line:{$name}:down_since";
            if ($status === 'WORKING') {
                Cache::forget($key);
                $done[$name] = 'WORKING';

                continue;
            }
            $since = CarbonImmutable::createFromTimestamp((int) Cache::rememberForever($key, fn () => $now->getTimestamp()));
            $action = $status;
            if (in_array($status, ['FAILED', 'STOPPED'], true) && Cache::add("whatsapp:line:{$name}:restarted", 1, now()->addMinutes(self::RESTART_MINUTES))) {
                try {
                    $gateway->restart();
                    $action .= ' → restarted';
                    $this->audit->log('whatsapp.line_restarted', 'whatsapp', null, ['line' => $name, 'status' => $status], null, null, 'system');
                } catch (\Throwable $e) {
                    $action .= ' → restart failed: '.mb_substr($e->getMessage(), 0, 120);
                }
            }
            $done[$name] = $action;
            if ($now->diffInMinutes($since, true) >= self::DOWN_MINUTES) {
                $this->report($name, $status, $since, $now, $states['main'] ?? null);
            }
        }

        return $done;
    }

    /** «📵 هاتف … مفصول» to the alert numbers, through the commands' phone (only while that one works). */
    private function report(string $name, string $status, CarbonImmutable $since, CarbonImmutable $now, ?string $mainStatus): void
    {
        if ($name === 'main' || $mainStatus !== 'WORKING') {
            return; // the commands' phone itself is down: nothing can carry the message
        }
        $tz = config('app.timezone');
        $label = WahaGateway::STATUS_LABELS[$status] ?? $status;
        $body = '📵 '.self::LABELS[$name]." متوقف ({$label}) من ".$since->setTimezone($tz)->format('H:i')
            ."\nرسائل المشتركين تنتظره ولا تطلع من رقم الأوامر."
            ."\nحاولت أعيد تشغيله تلقائياً. إذا ما رجع: إعدادات واتساب ← «إعادة تشغيل الاتصال»، وإذا بقى: «فصل الهاتف» واربطه بالباركود من جديد.";
        $window = intdiv($now->getTimestamp(), self::REPEAT_HOURS * 3600);
        $numbers = WhatsappNumber::where('is_active', true)->where('receives_alerts', true)->get();
        if ($numbers->isEmpty()) {
            $numbers = CustodyReminders::adminNumbers();
        }
        foreach ($numbers as $number) {
            $this->outbox->queue($number->phone, $body, 'alert_line', "line:down:{$name}:{$window}:{$number->id}");
        }
    }
}
