@php
    use App\Support\Money;
    $td = 'padding:6px;border-bottom:1px solid var(--subs-subtle);font-size:13.5px;vertical-align:top';
    $card = 'flex:1;min-width:170px;border:1px solid var(--subs-border);border-radius:14px;padding:12px;background:var(--subs-surface)';
    $tz = config('app.timezone');
    $pl = $totals['difference'];
@endphp
<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">منذ آخر تصفير ({{ $totals['since']->year < 2001 ? 'من البداية' : $totals['since']->setTimezone($tz)->format('Y/m/d H:i') }})</x-slot>
        <div style="display:flex;flex-wrap:wrap;gap:10px">
            <div style="{{ $card }}"><div style="font-size:12.5px;color:var(--subs-muted)">مبيعات الراوترات ({{ $totals['sales_count'] }})</div>
                <div data-test="router-sales" style="font-size:20px;font-weight:800;color:var(--subs-green)">{{ Money::format($totals['sales']) }}</div></div>
            <div style="{{ $card }}"><div style="font-size:12.5px;color:var(--subs-muted)">مشتريات الراوترات ({{ $totals['purchases_count'] }})</div>
                <div data-test="router-purchases" style="font-size:20px;font-weight:800;color:var(--subs-red)">{{ Money::format($totals['purchases']) }}</div></div>
            <div style="{{ $card }};border-color:{{ $pl < 0 ? 'var(--tr-bd)' : ($pl > 0 ? 'var(--tg-bd)' : 'var(--subs-border)') }}"><div style="font-size:12.5px;color:var(--subs-muted)">الأرباح</div>
                <div data-test="router-profit" dir="ltr" style="font-size:20px;font-weight:800;color:{{ $pl < 0 ? 'var(--subs-red)' : ($pl > 0 ? 'var(--subs-green)' : 'var(--subs-text)') }}">{{ ($pl > 0 ? '+' : '').Money::format($pl) }}</div>
                <div style="font-size:12px;color:var(--subs-muted)">{{ $pl < 0 ? 'خسارة' : ($pl > 0 ? 'ربح' : 'متعادل') }}: المبيعات ناقص المشتريات
                    @if ($totals['cost_profit']) · حسب الكلفة المكتوبة بالبيع: {{ Money::format($totals['cost_profit']) }}@endif</div></div>
        </div>
        <p style="font-size:12.5px;color:var(--subs-muted);margin-top:8px">هذا القسم يُحسب لوحده: ما يدخل بالمبيعات والمشتريات العامة. لنقل عملية موجودة: من «مبيعات الأجهزة» أو «المشتريات والمصروفات» اضغط «تعديل / نقل» واختر «مبيعات ومشتريات الراوترات».</p>
    </x-filament::section>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px">
        @foreach (['sales' => ['مبيعات الراوترات', 'sale'], 'purchases' => ['مشتريات الراوترات', 'purchase']] as $key => [$title, $kind])
            <x-filament::section :heading="$title" collapsible>
                <div style="max-height:420px;overflow:auto">
                    <table style="width:100%;border-collapse:collapse">
                        <tbody>
                            @forelse ($operations[$key] as $op)
                                <tr>
                                    <td style="{{ $td }};white-space:nowrap">{{ $op['at']?->setTimezone($tz)->format('m/d H:i') }}</td>
                                    <td style="{{ $td }}"><b>{{ $op['kind'] }}</b> <span style="color:var(--subs-muted)">{{ $op['number'] }}</span><div style="font-size:12px;color:var(--subs-muted)">{{ $op['details'] }}</div></td>
                                    <td style="{{ $td }};text-align:end;font-weight:700">{{ Money::format($op['amount'], false) }}</td>
                                    @if ($canEdit || ($kind === 'sale' && $canChangeBox))
                                        <td style="{{ $td }};white-space:nowrap">
                                            @if ($canEdit)<x-filament::link tag="button" wire:click="mountAction('editItem', { kind: '{{ $kind }}', id: {{ $op['id'] }} })">تعديل / نقل</x-filament::link>@endif
                                            @if ($kind === 'sale' && $canChangeBox)<br><x-filament::link tag="button" wire:click="mountAction('changeSaleBox', { id: {{ $op['id'] }} })">تصحيح الصندوق</x-filament::link>@endif
                                        </td>
                                    @endif
                                </tr>
                            @empty
                                <tr><td style="{{ $td }}">لا توجد عمليات منذ آخر تصفير.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </x-filament::section>
        @endforeach
    </div>

    <x-filament::section heading="سجل تصفير الراوترات" collapsible>
        @if ($closings->isEmpty())
            <p style="font-size:13.5px;color:var(--subs-muted)">لم يُصفَّر بعد.</p>
        @else
            <div style="overflow:auto">
                <table style="width:100%;border-collapse:collapse">
                    <thead><tr>
                        @foreach (['من', 'إلى', 'المبيعات', 'المشتريات', 'الربح', 'العمليات', 'صفّرها'] as $h)<th style="{{ $td }};text-align:start">{{ $h }}</th>@endforeach
                    </tr></thead>
                    <tbody>
                        @foreach ($closings as $c)
                            <tr>
                                <td style="{{ $td }}">{{ $c->starts_at->year < 2001 ? 'البداية' : $c->starts_at->setTimezone($tz)->format('Y/m/d H:i') }}</td>
                                <td style="{{ $td }}">{{ $c->ends_at->setTimezone($tz)->format('Y/m/d H:i') }}</td>
                                <td style="{{ $td }}">{{ Money::format((int) ($c->breakdown['sales']['total'] ?? 0), false) }}</td>
                                <td style="{{ $td }}">{{ Money::format((int) ($c->breakdown['purchases']['total'] ?? 0), false) }}</td>
                                <td style="{{ $td }};font-weight:700" dir="ltr">{{ Money::format($c->total) }}</td>
                                <td style="{{ $td }}">{{ $c->operations }}</td>
                                <td style="{{ $td }}">{{ $c->closer?->name ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>
</x-filament-panels::page>
