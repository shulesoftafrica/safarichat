@extends('layouts.app')
@section('content')
@php
    $k = $summary['kpis'];
    $ai = $summary['ai_vs_sales'];
    $bandsData = $summary['score_bands'];
    $funnel = $summary['status_funnel'];
    $maxStage = collect($funnel['stages'])->max('count') ?: 1;
@endphp

<style>
    .rp-wrap{padding:6px 2px 28px;}
    .rp-head{display:flex;flex-wrap:wrap;align-items:center;gap:12px;justify-content:space-between;margin-bottom:6px;}
    .rp-title{font-size:1.6rem;font-weight:800;color:#1f2340;margin:0;display:flex;align-items:center;gap:10px;}
    .rp-sub{color:#8990a9;font-size:.92rem;margin:2px 0 16px;}
    .rp-controls{display:flex;flex-wrap:wrap;gap:8px;align-items:center;}
    .rp-range{display:inline-flex;background:#eef0f6;border-radius:10px;padding:3px;}
    .rp-range a{padding:7px 14px;border-radius:8px;font-size:.85rem;font-weight:600;color:#5b607a;text-decoration:none;}
    .rp-range a.active{background:#6c5ce7;color:#fff;}
    .rp-custom{display:flex;gap:6px;align-items:center;}
    .rp-custom input{border:1px solid #d7dae8;border-radius:8px;padding:7px 9px;font-size:.82rem;}
    .rp-btn{background:#6c5ce7;color:#fff;border:0;border-radius:9px;padding:8px 14px;font-weight:600;font-size:.82rem;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;gap:6px;}
    .rp-btn.ghost{background:#eef0f6;color:#4b3fa7;}

    .rp-kpis{display:grid;grid-template-columns:repeat(4,1fr);gap:14px;margin-bottom:18px;}
    @media(max-width:1100px){.rp-kpis{grid-template-columns:repeat(2,1fr);}}
    @media(max-width:560px){.rp-kpis{grid-template-columns:1fr;}}
    .rp-kpi{background:#fff;border:1px solid #e9ebf3;border-radius:14px;padding:16px 18px;border-top:3px solid var(--c,#6c5ce7);}
    .rp-kpi .n{font-size:1.7rem;font-weight:800;color:#1f2340;line-height:1.1;}
    .rp-kpi .l{color:#8990a9;font-size:.84rem;margin-top:3px;}
    .rp-kpi .s{font-size:.76rem;color:#16a34a;margin-top:6px;font-weight:600;}

    .rp-grid{display:grid;grid-template-columns:1fr 1fr;gap:16px;align-items:start;}
    @media(max-width:991px){.rp-grid{grid-template-columns:1fr;}}
    .rp-card{background:#fff;border:1px solid #e9ebf3;border-radius:14px;padding:18px;margin-bottom:16px;}
    .rp-card h3{font-size:1rem;font-weight:700;color:#1f2340;margin:0 0 14px;display:flex;align-items:center;gap:8px;}

    .rp-ai{display:flex;gap:14px;flex-wrap:wrap;margin-bottom:14px;}
    .rp-ai .box{flex:1;min-width:120px;background:linear-gradient(135deg,#f3f1ff,#eef0ff);border:1px solid #e2e0fb;border-radius:11px;padding:12px 14px;}
    .rp-ai .box .n{font-size:1.4rem;font-weight:800;color:#4b3fa7;}
    .rp-ai .box .l{font-size:.78rem;color:#7a7fa0;}
    table.rp-tbl{width:100%;border-collapse:collapse;}
    table.rp-tbl th,table.rp-tbl td{text-align:left;padding:8px 8px;font-size:.84rem;border-bottom:1px solid #f1f2f8;}
    table.rp-tbl th{color:#9aa0b8;font-weight:600;font-size:.74rem;text-transform:uppercase;letter-spacing:.03em;}
    table.rp-tbl td.num,table.rp-tbl th.num{text-align:right;}
    .rp-empty{color:#9aa0b8;font-size:.86rem;padding:10px 2px;}

    .rp-bands{display:grid;grid-template-columns:repeat(4,1fr);gap:10px;}
    @media(max-width:560px){.rp-bands{grid-template-columns:repeat(2,1fr);}}
    .rp-band{border:1px solid #e9ebf3;border-radius:11px;padding:12px;cursor:pointer;transition:.12s;border-left:4px solid var(--c);}
    .rp-band:hover{background:#f7f8fe;transform:translateY(-1px);}
    .rp-band .c{font-size:1.5rem;font-weight:800;color:#1f2340;}
    .rp-band .lab{font-size:.82rem;font-weight:700;color:var(--c);}
    .rp-band .v{font-size:.74rem;color:#9aa0b8;margin-top:2px;}

    .rp-funnel{display:flex;flex-direction:column;gap:8px;}
    .rp-stage{cursor:pointer;}
    .rp-stage .top{display:flex;justify-content:space-between;font-size:.85rem;margin-bottom:3px;}
    .rp-stage .nm{font-weight:600;color:#3b4060;}
    .rp-stage .ct{color:#6b7190;}.rp-stage .ct b{color:#1f2340;}
    .rp-bar{height:14px;border-radius:7px;background:#eef0f6;overflow:hidden;}
    .rp-bar > span{display:block;height:100%;background:linear-gradient(90deg,#6c5ce7,#8b7ff0);}
    .rp-rate{font-size:.72rem;color:#9aa0b8;}
    .rp-other{display:flex;flex-wrap:wrap;gap:8px;margin-top:12px;}
    .rp-other .chip{background:#f6f7fb;border:1px solid #e7e9f2;border-radius:8px;padding:5px 10px;font-size:.78rem;color:#5b607a;cursor:pointer;}
    .rp-other .chip b{color:#1f2340;}

    /* drilldown slide-over */
    .rp-drill{position:fixed;top:0;right:0;width:440px;max-width:94vw;height:100vh;background:#fff;box-shadow:-8px 0 30px rgba(0,0,0,.14);z-index:1080;transform:translateX(100%);transition:.22s;display:flex;flex-direction:column;}
    .rp-drill.open{transform:none;}
    .rp-drill .dh{display:flex;align-items:center;justify-content:space-between;padding:14px 18px;border-bottom:1px solid #eef0f6;}
    .rp-drill .dh .t{font-weight:700;color:#1f2340;}
    .rp-drill .db{flex:1;overflow-y:auto;padding:6px 0;}
    .rp-drill .x{background:none;border:0;font-size:1.3rem;color:#9aa0b8;cursor:pointer;}
    .rp-lead{display:flex;justify-content:space-between;gap:10px;padding:11px 18px;border-bottom:1px solid #f4f5fa;text-decoration:none;}
    .rp-lead:hover{background:#f7f8fe;}
    .rp-lead .nm{font-weight:600;color:#232746;font-size:.88rem;}
    .rp-lead .meta{font-size:.76rem;color:#9aa0b8;}
    .rp-lead .sc{font-weight:800;color:#4b3fa7;font-size:.95rem;}
    .rp-backdrop{position:fixed;inset:0;background:rgba(20,22,40,.35);z-index:1079;display:none;}
    .rp-backdrop.open{display:block;}

    .dark-mode .rp-kpi,.dark-mode .rp-card,.dark-mode .rp-band{background:#232a3d;border-color:#323b52;}
    .dark-mode .rp-kpi .n,.dark-mode .rp-card h3,.dark-mode .rp-band .c{color:#e8eaf3;}
    .dark-mode .rp-drill{background:#232a3d;}
</style>

<div class="rp-wrap">
    <div class="rp-head">
        <div>
            <h2 class="rp-title"><i class="fas fa-chart-line" style="color:#6c5ce7"></i> Sales Intelligence</h2>
            <p class="rp-sub">What your AI and your team actually did — {{ strtolower($rangeLabel) }}.</p>
        </div>
        <div class="rp-controls">
            <div class="rp-range">
                <a href="{{ route('reports.index', ['range'=>'today']) }}" class="{{ $rangeKey==='today'?'active':'' }}">Today</a>
                <a href="{{ route('reports.index', ['range'=>'week']) }}" class="{{ $rangeKey==='week'?'active':'' }}">This week</a>
                <a href="{{ route('reports.index', ['range'=>'month']) }}" class="{{ $rangeKey==='month'?'active':'' }}">This month</a>
            </div>
            <form method="GET" action="{{ route('reports.index') }}" class="rp-custom">
                <input type="hidden" name="range" value="custom">
                <input type="date" name="from" value="{{ $rangeKey==='custom' ? $from : '' }}">
                <input type="date" name="to" value="{{ $rangeKey==='custom' ? $to : '' }}">
                <button class="rp-btn ghost" type="submit">Apply</button>
            </form>
            <a href="{{ route('reports.export') }}" class="rp-btn"><i class="fas fa-download"></i> Export</a>
        </div>
    </div>

    {{-- KPI row --}}
    <div class="rp-kpis">
        <div class="rp-kpi" style="--c:#16a34a"><div class="n">{{ number_format($k['new_leads']) }}</div><div class="l">New leads</div></div>
        <div class="rp-kpi" style="--c:#3b82f6"><div class="n">{{ number_format($k['replies']) }}</div><div class="l">Customer replies</div><div class="s">{{ $k['response_rate'] }}% response rate</div></div>
        <div class="rp-kpi" style="--c:#8b5cf6"><div class="n">{{ number_format($k['appointments']) }}</div><div class="l">Appointments booked</div></div>
        <div class="rp-kpi" style="--c:#f59e0b"><div class="n">{{ number_format($k['won_count']) }}</div><div class="l">Deals won</div><div class="s">{{ number_format($k['won_revenue']) }} revenue</div></div>
    </div>
    <div class="rp-kpis" style="grid-template-columns:repeat(3,1fr)">
        <div class="rp-kpi" style="--c:#6c5ce7"><div class="n">{{ number_format($k['messages_sent']) }}</div><div class="l">Messages sent ({{ strtolower($rangeLabel) }})</div></div>
        <div class="rp-kpi" style="--c:#0ea5e9"><div class="n">{{ number_format($ai['ai']['conversations']) }}</div><div class="l">AI conversations</div></div>
        <div class="rp-kpi" style="--c:#10b981"><div class="n">{{ number_format($k['open_pipeline']) }}</div><div class="l">Open pipeline value (now)</div></div>
    </div>

    <div class="rp-grid">
        {{-- AI vs Sales --}}
        <div class="rp-card">
            <h3><i class="fas fa-people-arrows" style="color:#6c5ce7"></i> AI vs your team — {{ strtolower($rangeLabel) }}</h3>
            <div class="rp-ai">
                <div class="box"><div class="n">{{ number_format($ai['ai']['conversations']) }}</div><div class="l">AI conversations</div></div>
                <div class="box"><div class="n">{{ number_format($ai['ai']['messages']) }}</div><div class="l">AI messages sent</div></div>
                <div class="box"><div class="n">{{ number_format($ai['ai']['appointments']) }}</div><div class="l">AI appointments</div></div>
            </div>
            <table class="rp-tbl">
                <thead><tr><th>Sales person</th><th class="num">Calls</th><th class="num">Visits</th><th class="num">Meetings</th><th class="num">Total</th></tr></thead>
                <tbody>
                    @forelse($ai['agents'] as $a)
                        <tr>
                            <td>{{ $a['name'] }}</td>
                            <td class="num">{{ $a['call'] }}</td>
                            <td class="num">{{ $a['visit'] }}</td>
                            <td class="num">{{ $a['meeting'] }}</td>
                            <td class="num"><b>{{ $a['total'] }}</b></td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="rp-empty">No sales activities logged in this period. Activities your team logs on a customer (calls, visits, meetings) appear here.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{-- Lead score bands --}}
        <div class="rp-card">
            <h3><i class="fas fa-fire" style="color:#f59e0b"></i> Leads by score <span style="font-weight:400;color:#9aa0b8;font-size:.82rem">· click to drill down</span></h3>
            <div class="rp-bands">
                @foreach($bandsData as $key => $b)
                    <div class="rp-band" style="--c:{{ $b['color'] }}" onclick="rpDrill('band','{{ $key }}','{{ $b['label'] }} leads')">
                        <div class="c">{{ number_format($b['count']) }}</div>
                        <div class="lab">{{ $b['label'] }}</div>
                        <div class="v">{{ number_format($b['value']) }} value</div>
                    </div>
                @endforeach
            </div>
        </div>
    </div>

    {{-- Status funnel --}}
    <div class="rp-card">
        <h3><i class="fas fa-filter" style="color:#6c5ce7"></i> Pipeline by status <span style="font-weight:400;color:#9aa0b8;font-size:.82rem">· click a stage to drill down</span></h3>
        <div class="rp-funnel">
            @foreach($funnel['stages'] as $st)
                <div class="rp-stage" onclick="rpDrill('status','{{ $st['stage'] }}','{{ $st['stage'] }} leads')">
                    <div class="top">
                        <span class="nm">{{ $st['stage'] }}</span>
                        <span class="ct"><b>{{ number_format($st['count']) }}</b> leads @if($st['rate']!==null)<span class="rp-rate">· {{ $st['rate'] }}% from previous</span>@endif</span>
                    </div>
                    <div class="rp-bar"><span style="width:{{ $maxStage>0 ? max(2, round($st['count']/$maxStage*100)) : 2 }}%"></span></div>
                </div>
            @endforeach
        </div>
        @if(!empty($funnel['other']))
            <div class="rp-other">
                @foreach($funnel['other'] as $o)
                    <span class="chip" onclick="rpDrill('status','{{ $o['label'] }}','{{ $o['label'] }} leads')">{{ $o['label'] }}: <b>{{ $o['count'] }}</b></span>
                @endforeach
            </div>
        @endif
    </div>
</div>

{{-- Drilldown slide-over --}}
<div class="rp-backdrop" id="rpBackdrop" onclick="rpClose()"></div>
<div class="rp-drill" id="rpDrill">
    <div class="dh"><span class="t" id="rpDrillTitle">Leads</span><button class="x" onclick="rpClose()">&times;</button></div>
    <div class="db" id="rpDrillBody"></div>
</div>

<script>
(function () {
    var crmBase = "{{ url('crm/customer') }}";
    window.rpDrill = function (type, key, title) {
        var drill = document.getElementById('rpDrill'), bd = document.getElementById('rpBackdrop');
        document.getElementById('rpDrillTitle').textContent = title || 'Leads';
        document.getElementById('rpDrillBody').innerHTML = '<div class="rp-empty" style="padding:20px 18px"><i class="fas fa-spinner fa-spin"></i> Loading…</div>';
        drill.classList.add('open'); bd.classList.add('open');
        var url = "{{ route('reports.drilldown') }}?type=" + encodeURIComponent(type) + "&key=" + encodeURIComponent(key);
        fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (!d.success) { document.getElementById('rpDrillBody').innerHTML = '<div class="rp-empty" style="padding:20px 18px">Not available.</div>'; return; }
                if (!d.leads.length) { document.getElementById('rpDrillBody').innerHTML = '<div class="rp-empty" style="padding:20px 18px">No leads here.</div>'; return; }
                var html = '';
                d.leads.forEach(function (l) {
                    var href = l.contact_id ? (crmBase + '/' + l.contact_id) : '#';
                    html += '<a class="rp-lead" href="' + href + '">'
                        + '<div><div class="nm">' + rpEsc(l.name) + '</div>'
                        + '<div class="meta">' + rpEsc(l.status) + (l.value ? ' · ' + Number(l.value).toLocaleString() : '') + (l.last_at ? ' · ' + rpEsc(l.last_at) : '') + '</div></div>'
                        + '<div class="sc">' + l.score + '</div></a>';
                });
                document.getElementById('rpDrillBody').innerHTML = html;
            })
            .catch(function () { document.getElementById('rpDrillBody').innerHTML = '<div class="rp-empty" style="padding:20px 18px">Network error.</div>'; });
    };
    window.rpClose = function () {
        document.getElementById('rpDrill').classList.remove('open');
        document.getElementById('rpBackdrop').classList.remove('open');
    };
    function rpEsc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : s; return d.innerHTML; }
})();
</script>
@endsection
