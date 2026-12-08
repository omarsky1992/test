{{-- «🧭 فتح الاتجاهات ▾»: the house in the map app the employee picks (App\Support\MapLinks). --}}
@props(['links', 'btn'])
<details data-test="directions" style="position:relative;display:inline-block">
    <summary style="{{ $btn }};background:rgb(22 163 74);color:white;list-style:none;cursor:pointer">🧭 فتح الاتجاهات ▾</summary>
    <div style="position:absolute;z-index:30;margin-top:6px;min-width:230px;background:var(--subs-surface);border:1px solid var(--subs-border);border-radius:12px;box-shadow:0 8px 24px rgba(0,0,0,.18);padding:6px;display:flex;flex-direction:column">
        @php
            $coords = $coordinates ?? '';
            $item = 'padding:9px 10px;border-radius:8px;text-decoration:none;color:var(--subs-text);font-weight:600;font-size:14px;background:none;border:0;text-align:right;cursor:pointer;font-family:inherit';
        @endphp
        @foreach (\App\Support\MapLinks::APPS as $app => $label)
            <a href="{{ $links[$app] }}" @if (\App\Support\MapLinks::newTab($app)) target="_blank" rel="noopener" @endif data-app="{{ $app }}"
                @if ($app === 'darbuna' && $coords) onclick="{{ \App\Support\MapLinks::darbunaJs($coords) }}" @endif
                style="{{ $item }}">{{ $label }}</a>
        @endforeach
        @if ($coords)
            {{-- The phone's share sheet (any app that takes a shared location), and the coordinates to paste anywhere. --}}
            <button type="button" data-app="share" style="{{ $item }}"
                onclick="var t={{ json_encode($coords) }};if(navigator.share){navigator.share({title:'موقع المشترك',text:t+'\n'+{{ json_encode($links['google']) }}}).catch(function(){})}else{try{navigator.clipboard.writeText(t)}catch(e){}this.textContent='✅ نُسخت الإحداثيات'}">📤 مشاركة الموقع</button>
            <button type="button" data-app="copy" style="{{ $item }}"
                onclick="try{navigator.clipboard.writeText({{ json_encode($coords) }})}catch(e){}this.textContent='✅ نُسخت: {{ $coords }}'">📋 نسخ الإحداثيات</button>
        @endif
    </div>
</details>
