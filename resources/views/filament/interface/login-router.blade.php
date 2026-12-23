{{-- «الراوتر يرحب بيك»: the router above the sign-in form and the welcome after signing in (App\Filament\Pages\Auth\Login). Decoration only: the sign-in and its redirect never depend on it. --}}
<div class="subs-router" aria-hidden="true">
    <svg viewBox="0 0 150 104" class="subs-router-svg">
        <g class="subs-wifi"><path d="M60 10 a20 20 0 0 1 30 0"/><path d="M52 2 a32 32 0 0 1 46 0"/><path d="M44 -6 a44 44 0 0 1 62 0"/></g>
        <g class="subs-body">
            <line x1="40" y1="38" x2="30" y2="16" class="subs-ant"/><line x1="110" y1="38" x2="120" y2="16" class="subs-ant"/>
            <rect x="15" y="36" width="120" height="62" rx="16" class="subs-box"/>
            <circle cx="55" cy="62" r="11" class="subs-eye"/><circle cx="95" cy="62" r="11" class="subs-eye"/>
            <circle cx="55" cy="62" r="5" class="subs-pupil" data-x="55"/><circle cx="95" cy="62" r="5" class="subs-pupil" data-x="95"/>
            <g class="subs-lids"><rect x="42" y="50" width="26" height="24" rx="12" class="subs-box"/><rect x="82" y="50" width="26" height="24" rx="12" class="subs-box"/></g>
            <path class="subs-mouth" d="M62 84 Q75 84 88 84"/>
            <g class="subs-leds">@foreach (range(0, 5) as $i)<circle cx="{{ 45 + $i * 12 }}" cy="93" r="2.6"/>@endforeach</g>
        </g>
    </svg>
</div>
<style>
    .subs-router{display:flex;justify-content:center;margin:-4px 0 4px}
    .subs-router-svg{width:140px;height:98px;overflow:visible}
    .subs-ant{stroke:#8a879b;stroke-width:4;stroke-linecap:round}
    .subs-box{fill:#2b2840}
    .subs-eye{fill:#f4f2ee}
    .subs-pupil{fill:#141218;transition:cx .15s,cy .15s}
    .subs-lids{transform-origin:75px 50px;transform:scaleY(0);transition:transform .2s}
    .subs-router.shy .subs-lids{transform:scaleY(1)}
    .subs-mouth{fill:none;stroke:#f4f2ee;stroke-width:3;stroke-linecap:round;transition:d .3s}
    .subs-leds circle{fill:#47435f;transition:fill .2s}
    .subs-leds circle.on{fill:var(--primary-500,#a78bfa)}
    .subs-wifi path{fill:none;stroke:var(--primary-500,#a78bfa);stroke-width:4;stroke-linecap:round;opacity:0}
    .subs-router.cheer .subs-wifi path{animation:subs-wf 1s ease-out 2}
    .subs-router.cheer .subs-wifi path:nth-child(2){animation-delay:.15s}
    .subs-router.cheer .subs-wifi path:nth-child(3){animation-delay:.3s}
    .subs-router.cheer .subs-body{animation:subs-hop .5s ease-out 2}
    @keyframes subs-wf{0%{opacity:0}40%{opacity:1}100%{opacity:0}}
    @keyframes subs-hop{50%{transform:translateY(-8px)}}
    .fi-simple-main.subs-flip{transition:transform .35s ease-in}
    .fi-simple-main.subs-flip.half{transform:perspective(1000px) rotateY(90deg)}
    .fi-simple-main.subs-welcomed > :not(.subs-welcome){display:none}
    .subs-welcome{display:flex;flex-direction:column;gap:12px;padding:6px 2px;text-align:start}
    .subs-welcome .when{color:#9b99a6;font-size:14px;margin:0}
    .subs-welcome .hi{font-size:26px;font-weight:800;line-height:1.25;margin:0}
    .subs-welcome .tiles{display:grid;grid-template-columns:1fr 1fr;gap:10px}
    .subs-welcome .tile{border:1px solid #8884;border-radius:14px;padding:12px;opacity:0;transform:translateY(12px);animation:subs-up .45s ease-out forwards}
    .subs-welcome .tile:last-child:nth-child(odd){grid-column:1/-1}
    .subs-welcome .tile small{display:block;color:#9b99a6;font-size:13px}
    .subs-welcome .tile b{font-size:24px;font-weight:800;direction:ltr;display:inline-block}
    .subs-welcome .go{font-size:14px;color:#9b99a6;text-align:center;margin:4px 0 0}
    @keyframes subs-up{to{opacity:1;transform:none}}
    @media (prefers-reduced-motion:reduce){.subs-router *,.subs-welcome *,.fi-simple-main.subs-flip{animation:none!important;transition:none!important;opacity:1!important;transform:none!important}}
</style>
<script>
(() => {
    if (window.subsRouterReady) return;
    window.subsRouterReady = true;
    const bot = () => document.querySelector('.subs-router');
    const isUser = el => el?.matches?.('input[autocomplete="username"]');
    const isPass = el => el?.matches?.('input[autocomplete="current-password"]');
    const look = n => bot()?.querySelectorAll('.subs-pupil').forEach(p => { p.setAttribute('cx', +p.dataset.x + 5 - Math.min(n, 20) / 2); p.setAttribute('cy', 65); });
    const leds = n => bot()?.querySelectorAll('.subs-leds circle').forEach((c, i) => c.classList.toggle('on', i < n));
    document.addEventListener('focusin', e => {
        if (isUser(e.target)) { bot()?.classList.remove('shy'); look(e.target.value.length); }
        if (isPass(e.target)) bot()?.classList.add('shy');
    });
    document.addEventListener('focusout', e => { if (isPass(e.target)) bot()?.classList.remove('shy'); });
    document.addEventListener('input', e => {
        if (isUser(e.target)) { look(e.target.value.length); leds(Math.ceil(Math.min(e.target.value.length, 12) / 2)); }
        if (isPass(e.target)) leds(6);
    });
    const esc = v => String(v).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    window.addEventListener('subs-welcome', async ({ detail: d }) => {
        const b = bot(), card = document.querySelector('.fi-simple-main');
        if (!b || !card || !d) return;
        const still = matchMedia('(prefers-reduced-motion: reduce)').matches, wait = ms => new Promise(r => setTimeout(r, still ? 0 : ms));
        b.classList.remove('shy');
        b.querySelectorAll('.subs-pupil').forEach(p => p.setAttribute('cx', p.dataset.x));
        b.querySelector('.subs-mouth').setAttribute('d', 'M62 82 Q75 94 88 82');
        leds(6);
        b.classList.add('cheer');
        await wait(900);
        card.classList.add('subs-flip', 'half');
        await wait(350);
        const box = document.createElement('div');
        box.className = 'subs-welcome';
        box.innerHTML = `<p class="when">${esc(d.date)}</p><p class="hi">${esc(d.greeting)}، ${esc(d.name)}</p>`
            + `<div class="tiles">${(d.tiles || []).map((t, i) => `<div class="tile" style="animation-delay:${i * 0.12}s"><small>${esc(t.label)}</small><b data-n="${+t.value || 0}">0</b>${t.money ? ' <small style="display:inline">د.ع</small>' : ''}</div>`).join('')}</div>`
            + '<p class="go">جاري فتح النظام…</p>';
        card.appendChild(box);
        box.prepend(b);
        card.classList.add('subs-welcomed');
        card.classList.remove('half');
        box.querySelectorAll('[data-n]').forEach(el => {
            const n = +el.dataset.n, t0 = performance.now();
            const step = t => { const k = still ? 1 : Math.min((t - t0) / 900, 1); el.textContent = Math.round(n * (1 - (1 - k) ** 3)).toLocaleString('en-US'); if (k < 1) requestAnimationFrame(step); };
            requestAnimationFrame(step);
        });
    });
})();
</script>
