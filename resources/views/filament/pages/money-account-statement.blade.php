@php
    use App\Support\Money;
    $th = 'padding:8px 6px;text-align:right;font-weight:600;color:var(--subs-muted);border-bottom:1px solid var(--subs-border);white-space:nowrap';
    $td = 'padding:8px 6px;border-bottom:1px solid var(--subs-subtle);vertical-align:top';
    $n = fn (int $v) => $v === 0 ? '' : number_format($v);
@endphp
<x-filament-panels::page>
    <x-filament::section>
        <div style="display:flex;flex-wrap:wrap;gap:12px;align-items:flex-end">
            <label style="display:flex;flex-direction:column;gap:4px;font-size:13px;font-weight:600">الصندوق
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model.live="box">
                        @foreach ($boxes as $id => $name)
                            <option value="{{ $id }}">{{ $name }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </label>
            <label style="display:flex;flex-direction:column;gap:4px;font-size:13px;font-weight:600">من
                <x-filament::input.wrapper><x-filament::input type="date" wire:model.live="from" /></x-filament::input.wrapper>
            </label>
            <label style="display:flex;flex-direction:column;gap:4px;font-size:13px;font-weight:600">إلى
                <x-filament::input.wrapper><x-filament::input type="date" wire:model.live="to" /></x-filament::input.wrapper>
            </label>
            <label style="display:flex;flex-direction:column;gap:4px;font-size:13px;font-weight:600;flex:1;min-width:200px">بحث (المشترك، الجهاز، رقم السند)
                <x-filament::input.wrapper><x-filament::input type="search" wire:model.live.debounce.400ms="q" placeholder="مثلاً: علي حسين أو R-2026-000123" /></x-filament::input.wrapper>
            </label>
            <x-filament::button color="gray" icon="heroicon-o-printer" onclick="window.print()">طباعة</x-filament::button>
        </div>
    </x-filament::section>

    @if (! $statement)
        <p style="color:var(--subs-muted)">لا توجد صناديق.</p>
    @else
        <div style="font-size:18px;font-weight:700">{{ $account->name }} <span style="font-size:13px;font-weight:500;color:var(--subs-muted)">· {{ $periodLabel }}</span></div>

        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:16px">
            @foreach ([
                ['الرصيد في بداية الفترة', $statement['opening'], null],
                ['الداخل', $statement['total_in'], 'var(--subs-green)'],
                ['الخارج', $statement['total_out'], 'var(--subs-red)'],
                ['الرصيد في نهاية الفترة', $statement['closing'], null],
                ['الرصيد الحالي', $statement['current'], 'rgb(15 118 110)'],
            ] as [$label, $value, $color])
                <x-filament::section>
                    <div style="font-size:13px;color:var(--subs-muted);font-weight:600">{{ $label }}</div>
                    <div style="font-size:22px;font-weight:700;margin-top:4px;{{ $color ? "color:$color" : '' }}" dir="ltr">{{ Money::format($value) }}</div>
                </x-filament::section>
            @endforeach
        </div>

        @php
            $found = $statement['search'];
        @endphp
        @if ($found)
            <x-filament::section>
                <div style="font-size:14px">نتيجة البحث «{{ $q }}»: <b>{{ number_format($found['rows']->count()) }}</b> حركة
                    · <b>{{ number_format($found['subscribers']) }}</b> مشترك
                    · داخل <b style="color:var(--subs-green)">{{ Money::format($found['in']) }}</b>
                    · خارج <b style="color:var(--subs-red)">{{ Money::format($found['out']) }}</b></div>
            </x-filament::section>
        @endif

        <x-filament::section heading="الحركات">
            @if ($statement['rows']->isEmpty())
                <p style="color:var(--subs-muted);font-size:14px">لا توجد حركات في هذه الفترة.</p>
            @else
                @if ($statement['truncated'])
                    <p style="color:var(--subs-amber);font-size:13px">عُرضت أول {{ number_format($statement['rows']->count()) }} حركة فقط؛ ضيّق الفترة لرؤية الباقي.</p>
                @endif
                <div style="overflow-x:auto">
                    <table style="width:100%;font-size:13.5px;border-collapse:collapse;min-width:820px">
                        <thead><tr>
                            <th style="{{ $th }}">التاريخ والوقت</th><th style="{{ $th }}">النوع</th><th style="{{ $th }}">المشترك</th><th style="{{ $th }}">التفاصيل</th>
                            <th style="{{ $th }}">داخل</th><th style="{{ $th }}">خارج</th><th style="{{ $th }}">الرصيد الناتج</th><th style="{{ $th }}">المستخدم</th>
                        </tr></thead>
                        <tbody>
                            @if (! $found)
                            <tr>
                                <td style="{{ $td }}" colspan="6"><b>الرصيد السابق</b></td>
                                <td style="{{ $td }};font-weight:700" dir="ltr">{{ number_format($statement['opening']) }}</td><td style="{{ $td }}"></td>
                            </tr>
                            @endif
                            @foreach ($found ? $found['rows'] : $statement['rows'] as $r)
                                <tr>
                                    <td style="{{ $td }}" dir="ltr">{{ $r['at']->format('Y/m/d H:i') }}</td>
                                    <td style="{{ $td }};white-space:nowrap">{{ $r['label'] }}</td>
                                    <td style="{{ $td }};white-space:nowrap">
                                        @if ($r['subscriber'])
                                            @if (auth()->user()->can('subscribers.view'))
                                                <a href="{{ \App\Filament\Resources\Subscribers\SubscriberResource::getUrl('view', ['record' => $r['subscriber_id']]) }}" style="font-weight:600;color:var(--primary-600)">{{ $r['subscriber'] }}</a>
                                            @else
                                                <b>{{ $r['subscriber'] }}</b>
                                            @endif
                                            @if ($r['device'])<div style="font-size:12px;color:var(--subs-muted)" dir="ltr">{{ $r['device'] }}</div>@endif
                                        @else
                                            <span style="color:var(--subs-muted)">—</span>
                                        @endif
                                    </td>
                                    <td style="{{ $td }}">{{ $r['memo'] }}</td>
                                    <td style="{{ $td }};font-weight:600;color:var(--subs-green)" dir="ltr">{{ $n($r['in']) }}</td>
                                    <td style="{{ $td }};font-weight:600;color:var(--subs-red)" dir="ltr">{{ $n($r['out']) }}</td>
                                    <td style="{{ $td }};font-weight:700" dir="ltr">{{ number_format($r['balance']) }}</td>
                                    <td style="{{ $td }}">{{ $r['by'] ?? 'تلقائي' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-filament::section>
    @endif
</x-filament-panels::page>
