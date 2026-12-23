{{-- The sign-in page's look (Settings → «شاشة الدخول», App\Filament\Pages\Auth\Login::STYLES) and the welcome after signing in. Decoration only: the sign-in and its redirect never depend on it. --}}
@php
    $style = \App\Filament\Pages\Auth\Login::style();
    $points = [];
    $seed = 7;
    foreach (range(0, 27) as $i) {
        $seed = ($seed * 9301 + 49297) % 233280;
        $x = round(10 + $seed / 233280 * 280, 1);
        $seed = ($seed * 9301 + 49297) % 233280;
        $points[] = [$x, round(8 + $seed / 233280 * 94, 1)];
    }
@endphp
@if ($style !== 'plain')
<div class="subs-login" data-style="{{ $style }}" aria-hidden="true">
    @switch($style)
        @case('house')
            <svg viewBox="0 0 300 100" class="subs-art subs-house">
                <rect x="250" y="6" width="7" height="94" class="pole"/><rect x="240" y="12" width="28" height="5" rx="2" class="pole"/>
                <path id="subs-cable" d="M253 18 C 190 60, 120 30, 70 52" class="cable"/>
                <circle r="6" class="spark"><animateMotion id="subs-motion" dur="0.9s" begin="indefinite" fill="freeze"><mpath href="#subs-cable"/></animateMotion></circle>
                <path d="M22 60 L62 32 L102 60 Z" class="roof"/><rect x="30" y="58" width="64" height="42" class="wall"/>
                <rect x="38" y="66" width="16" height="14" rx="2" class="win"/><rect x="70" y="66" width="16" height="14" rx="2" class="win"/><rect x="54" y="84" width="14" height="16" class="door"/>
            </svg>
            @break
        @case('map')
            <svg viewBox="0 0 300 110" class="subs-art subs-map">
                @foreach ($points as [$x, $y])
                    <line x1="{{ $x }}" y1="{{ $y }}" x2="150" y2="55" class="link"/>
                    <circle cx="{{ $x }}" cy="{{ $y }}" r="2.6" class="dot"/>
                @endforeach
                <path d="M150 40 L143 68 H157 Z" class="tower"/><circle cx="150" cy="40" r="4" class="tower"/>
                <text x="150" y="106" class="count" text-anchor="middle"></text>
            </svg>
            @break
        @case('lock')
            <svg viewBox="0 0 120 112" class="subs-art subs-lock">
                <path class="shackle" d="M38 52 V36 a22 22 0 0 1 44 0 V52"/>
                <rect x="24" y="50" width="72" height="58" rx="14" class="body"/>
                <g class="key"><circle cx="60" cy="78" r="7"/><rect x="57" y="78" width="6" height="16" rx="2"/></g>
                <g class="teeth"></g>
            </svg>
            @break
        @case('portal')
            <svg viewBox="0 0 120 70" class="subs-art subs-portal"><circle cx="60" cy="35" r="26" class="r1"/><circle cx="60" cy="35" r="16" class="r2"/><circle cx="60" cy="35" r="6" class="r3"/></svg>
            @break
        @default
            <svg viewBox="0 0 150 104" class="subs-art subs-router">
                <g class="wifi"><path d="M60 10 a20 20 0 0 1 30 0"/><path d="M52 2 a32 32 0 0 1 46 0"/><path d="M44 -6 a44 44 0 0 1 62 0"/></g>
                <g class="body">
                    <line x1="40" y1="38" x2="30" y2="16" class="ant"/><line x1="110" y1="38" x2="120" y2="16" class="ant"/>
                    <rect x="15" y="36" width="120" height="62" rx="16" class="box"/>
                    <circle cx="55" cy="62" r="11" class="eye"/><circle cx="95" cy="62" r="11" class="eye"/>
                    <circle cx="55" cy="62" r="5" class="pupil" data-x="55"/><circle cx="95" cy="62" r="5" class="pupil" data-x="95"/>
                    <g class="lids"><rect x="42" y="50" width="26" height="24" rx="12" class="box"/><rect x="82" y="50" width="26" height="24" rx="12" class="box"/></g>
                    <path class="mouth" d="M62 84 Q75 84 88 84"/>
                    <g class="leds">@foreach (range(0, 5) as $i)<circle cx="{{ 45 + $i * 12 }}" cy="93" r="2.6"/>@endforeach</g>
                </g>
            </svg>
    @endswitch
</div>
<style>
    .subs-login{--acc:var(--primary-500,#a78bfa);display:flex;justify-content:center;margin:-4px 0 4px}
    .subs-art{width:100%;max-width:300px;height:auto;overflow:visible}
    .subs-router{max-width:140px}
    .subs-router .ant{stroke:#8a879b;stroke-width:4;stroke-linecap:round}
    .subs-router .box{fill:#2b2840}.subs-router .eye{fill:#f4f2ee}
    .subs-router .pupil{fill:#141218;transition:cx .15s,cy .15s}
    .subs-router .lids{transform-origin:75px 50px;transform:scaleY(0);transition:transform .2s}
    .subs-login.shy .lids{transform:scaleY(1)}
    .subs-router .mouth{fill:none;stroke:#f4f2ee;stroke-width:3;stroke-linecap:round}
    .subs-router .leds circle{fill:#47435f;transition:fill .2s}
    .subs-art .on{fill:var(--acc)}
    .subs-router .wifi path{fill:none;stroke:var(--acc);stroke-width:4;stroke-linecap:round;opacity:0}
    .subs-login.cheer .wifi path{animation:subs-wf 1s ease-out 2}
    .subs-login.cheer .wifi path:nth-child(2){animation-delay:.15s}.subs-login.cheer .wifi path:nth-child(3){animation-delay:.3s}
    .subs-login.cheer .subs-router .body{animation:subs-hop .5s ease-out 2}
    .subs-house{max-width:260px}.subs-house .pole{fill:#6b7080}.subs-house .cable{fill:none;stroke:#6b7080;stroke-width:3}
    .subs-house .cable.on{stroke:var(--acc);fill:none;transition:stroke .3s}
    .subs-house .spark{fill:#ffd27a;opacity:0}.subs-house .roof{fill:#3a3f55}.subs-house .wall{fill:#2b3047}.subs-house .door{fill:#1b1e2e}
    .subs-house .win{fill:#1b1e2e;transition:fill .3s}.subs-house .win.lit{fill:#ffd27a}
    .subs-map .dot{fill:#8a879b;opacity:.5;transition:fill .2s,opacity .2s}.subs-map .dot.on{fill:var(--acc);opacity:1}
    .subs-map .link{stroke:var(--acc);stroke-width:1;stroke-dasharray:200;stroke-dashoffset:200;transition:stroke-dashoffset .5s}
    .subs-map .link.on{stroke-dashoffset:0}.subs-map .tower{fill:var(--acc)}.subs-map .count{font:700 11px Tajawal,sans-serif;fill:currentColor}
    .subs-lock{max-width:96px}.subs-lock .shackle{fill:none;stroke:#9a97a6;stroke-width:9;stroke-linecap:round;transition:transform .45s cubic-bezier(.3,1.6,.5,1)}
    .subs-lock .body{fill:var(--acc)}.subs-lock .key{fill:#1b1420;transform-origin:60px 78px;transition:transform .5s ease-in-out}
    .subs-lock .teeth rect{fill:#fff}
    .subs-login.turn .key{transform:rotate(90deg)}.subs-login.open .shackle{transform:translateY(-12px)}
    .subs-portal{max-width:90px}.subs-portal circle{fill:none;stroke:var(--acc);stroke-width:3;transform-origin:60px 35px}
    .subs-portal .r1{opacity:.35;animation:subs-pulse 2.4s ease-in-out infinite}.subs-portal .r2{opacity:.6;animation:subs-pulse 2.4s ease-in-out .3s infinite}.subs-portal .r3{fill:var(--acc)}
    .subs-login.typing .subs-portal .r1,.subs-login.typing .subs-portal .r2{animation-duration:.9s}
    @keyframes subs-pulse{50%{transform:scale(1.12)}}
    @keyframes subs-wf{0%{opacity:0}40%{opacity:1}100%{opacity:0}}
    @keyframes subs-hop{50%{transform:translateY(-8px)}}
    .fi-simple-main.subs-stage{position:relative;overflow:hidden}
    .fi-simple-main.subs-flip{transition:transform .35s ease-in}
    .fi-simple-main.subs-flip.half{transform:perspective(1000px) rotateY(90deg)}
    .fi-simple-main.subs-welcomed > :not(.subs-welcome):not(.subs-cover){display:none}
    .subs-cover{position:absolute;inset:0;z-index:20;background:#fff;display:flex;flex-direction:column;justify-content:center;padding:24px}
    .dark .subs-cover{background:#18181b}
    .subs-cover.circle{clip-path:circle(0 at var(--px,50%) var(--py,85%));transition:clip-path .8s cubic-bezier(.6,0,.2,1)}
    .subs-cover.circle.in{clip-path:circle(150% at var(--px,50%) var(--py,85%))}
    .subs-cover.slide{transform:translateY(100%);transition:transform .6s cubic-bezier(.2,.8,.2,1)}.subs-cover.slide.in{transform:none}
    .subs-doors{position:absolute;inset:0;z-index:21;pointer-events:none}
    .subs-doors i{position:absolute;top:0;bottom:0;width:50.5%;background:var(--primary-600,#7c3aed);transition:transform .8s cubic-bezier(.6,0,.2,1)}
    .subs-doors i:first-child{right:0}.subs-doors i:last-child{left:0}
    .subs-doors.split i:first-child{transform:translateX(102%)}.subs-doors.split i:last-child{transform:translateX(-102%)}
    .subs-welcome{display:flex;flex-direction:column;gap:12px;padding:6px 2px;text-align:start}
    .subs-welcome.zoom{transform-origin:25% 100%;animation:subs-zoom .6s cubic-bezier(.2,.8,.2,1) both}
    @keyframes subs-zoom{from{transform:scale(.08);opacity:0}to{transform:none;opacity:1}}
    .subs-welcome .when{color:#9b99a6;font-size:14px;margin:0}
    .subs-welcome .hi{font-size:26px;font-weight:800;line-height:1.25;margin:0}
    .subs-welcome .tiles{display:grid;grid-template-columns:1fr 1fr;gap:10px}
    .subs-welcome .tile{border:1px solid #8884;border-radius:14px;padding:12px;opacity:0;transform:translateY(12px);animation:subs-up .45s ease-out forwards}
    .subs-welcome .tile:last-child:nth-child(odd){grid-column:1/-1}
    .subs-welcome .tile small{display:block;color:#9b99a6;font-size:13px}
    .subs-welcome .tile b{font-size:24px;font-weight:800;direction:ltr;display:inline-block}
    .subs-welcome .go{font-size:14px;color:#9b99a6;text-align:center;margin:4px 0 0}
    @keyframes subs-up{to{opacity:1;transform:none}}
    @media (prefers-reduced-motion:reduce){.subs-login *,.subs-welcome,.subs-welcome *,.subs-cover,.subs-doors i,.fi-simple-main.subs-flip{animation:none!important;transition:none!important;opacity:1!important;transform:none!important;clip-path:none!important}}
</style>
<script>
(() => {
    if (window.subsLoginReady) return;
    window.subsLoginReady = true;
    const root = () => document.querySelector('.subs-login');
    const style = () => root()?.dataset.style;
    const isUser = el => el?.matches?.('input[autocomplete="username"]');
    const isPass = el => el?.matches?.('input[autocomplete="current-password"]');
    const still = () => matchMedia('(prefers-reduced-motion: reduce)').matches;
    const wait = ms => new Promise(r => setTimeout(r, still() ? 0 : ms));
    const all = sel => [...(root()?.querySelectorAll(sel) || [])];
    const look = n => all('.pupil').forEach(p => { p.setAttribute('cx', +p.dataset.x + 5 - Math.min(n, 20) / 2); p.setAttribute('cy', 65); });
    const leds = n => all('.leds circle').forEach((c, i) => c.classList.toggle('on', i < n));
    const teeth = n => { const g = root()?.querySelector('.teeth'); if (g) g.innerHTML = Array.from({ length: Math.min(n, 8) }, (_, i) => `<rect x="${32 + i * 7}" y="32" width="5" height="${6 + (i * 37 % 3) * 4}" rx="1.5"/>`).join(''); };
    const dots = n => { const d = all('.dot'); d.forEach((c, i) => c.classList.toggle('on', i < Math.round(n / 14 * d.length))); };
    let typingTimer;
    document.addEventListener('focusin', e => {
        if (isUser(e.target)) { root()?.classList.remove('shy'); look(e.target.value.length); }
        if (isPass(e.target)) root()?.classList.add('shy');
    });
    document.addEventListener('focusout', e => { if (isPass(e.target)) root()?.classList.remove('shy'); });
    document.addEventListener('input', e => {
        if (!isUser(e.target) && !isPass(e.target)) return;
        const n = e.target.value.length;
        root()?.classList.add('typing'); clearTimeout(typingTimer); typingTimer = setTimeout(() => root()?.classList.remove('typing'), 600);
        if (isUser(e.target)) { look(n); leds(Math.ceil(Math.min(n, 12) / 2)); dots(n); }
        if (isPass(e.target)) { leds(6); teeth(n); dots(7 + n); }
    });
    const esc = v => String(v).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const welcome = d => {
        const box = document.createElement('div');
        box.className = 'subs-welcome';
        box.innerHTML = `<p class="when">${esc(d.date)}</p><p class="hi">${esc(d.greeting)}، ${esc(d.name)}</p>`
            + `<div class="tiles">${(d.tiles || []).map((t, i) => `<div class="tile" style="animation-delay:${i * 0.12}s"><small>${esc(t.label)}</small><b data-n="${+t.value || 0}">0</b>${t.money ? ' <small style="display:inline">د.ع</small>' : ''}</div>`).join('')}</div>`
            + '<p class="go">جاري فتح النظام…</p>';
        return box;
    };
    const count = box => box.querySelectorAll('[data-n]').forEach(el => {
        const n = +el.dataset.n, t0 = performance.now();
        const step = t => { const k = still() ? 1 : Math.min((t - t0) / 900, 1); el.textContent = Math.round(n * (1 - (1 - k) ** 3)).toLocaleString('en-US'); if (k < 1) requestAnimationFrame(step); };
        requestAnimationFrame(step);
    });
    const cover = (card, box, cls) => { const c = document.createElement('div'); c.className = 'subs-cover ' + cls; c.appendChild(box); card.appendChild(c); return c; };
    // Each look: what it does once signed in, then how the welcome comes in. A cover lies over the form
    // (the card keeps its height); the others replace the card's content.
    const looks = {
        async router(card, box, r) {
            r.classList.remove('shy');
            all('.pupil').forEach(p => p.setAttribute('cx', p.dataset.x));
            r.querySelector('.mouth')?.setAttribute('d', 'M62 82 Q75 94 88 82'); leds(6);
            r.classList.add('cheer'); await wait(900);
            card.classList.add('subs-flip', 'half'); await wait(350);
            card.appendChild(box); box.prepend(r); card.classList.add('subs-welcomed'); card.classList.remove('half');
        },
        async house(card, box, r) {
            const s = r.querySelector('.spark'); s.style.opacity = 1;
            try { document.getElementById('subs-motion').beginElement(); } catch (e) {}
            r.querySelector('.cable').classList.add('on'); await wait(900);
            s.style.opacity = 0; all('.win').forEach(w => w.classList.add('lit')); await wait(450);
            box.classList.add('zoom'); card.appendChild(box); card.classList.add('subs-welcomed');
        },
        async portal(card, box) {
            const b = card.querySelector('button[type="submit"]'), cr = card.getBoundingClientRect(), br = b?.getBoundingClientRect();
            const c = cover(card, box, 'circle');
            if (br) { c.style.setProperty('--px', (br.left + br.width / 2 - cr.left) + 'px'); c.style.setProperty('--py', (br.top + br.height / 2 - cr.top) + 'px'); }
            await wait(30); c.classList.add('in'); await wait(800);
        },
        async map(card, box, r) {
            const links = all('.link'), d = all('.dot'), t = r.querySelector('.count');
            for (let i = 0; i < links.length; i++) { links[i].classList.add('on'); d[i]?.classList.add('on'); if (t) t.textContent = `متصل ${i + 1} من ${links.length}`; await wait(35); }
            await wait(350);
            const c = cover(card, box, 'slide'); await wait(30); c.classList.add('in'); await wait(600);
        },
        async lock(card, box, r) {
            r.classList.add('turn'); await wait(500); r.classList.add('open'); await wait(450);
            cover(card, box, '');
            const doors = document.createElement('div'); doors.className = 'subs-doors'; doors.innerHTML = '<i></i><i></i>'; card.appendChild(doors);
            await wait(60); doors.classList.add('split'); await wait(800); doors.remove();
        },
    };
    window.addEventListener('subs-welcome', async ({ detail: d }) => {
        const r = root(), card = document.querySelector('.fi-simple-main');
        if (!r || !card || !d) return;
        card.classList.add('subs-stage');
        const box = welcome(d);
        try { await (looks[style()] || looks.router)(card, box, r); } catch (e) { card.appendChild(box); card.classList.add('subs-welcomed'); }
        count(box);
    });
})();
</script>
@endif
