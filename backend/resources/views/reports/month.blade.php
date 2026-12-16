@php
    $brl = fn ($v) => ((float) $v < 0 ? '-' : '').'R$ '.number_format(abs((float) $v), 2, ',', '.');
    $dm = fn ($d) => $d ? \Carbon\Carbon::parse($d)->format('d/m/Y') : '';
    $pct = fn ($v) => number_format((float) $v * 100, 0, ',', '.').'%';
    $t = $report['totals'];
@endphp
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<title>Aluguéis — {{ $report['month_name'] }}</title>
<style>
    @page { margin: 22px 26px 34px; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 11px; color: #1b2a24; }
    h1 { font-size: 22px; margin: 0; }
    .sub { color: #4a5a52; font-size: 11px; margin: 2px 0 12px; }
    .cards { width: 100%; border-collapse: separate; border-spacing: 6px 0; margin: 0 -6px 6px; }
    .cards td { background: #f3f6f2; border: 1px solid #cfd8d2; padding: 8px 10px; width: 20%; vertical-align: top; }
    .cards .k { font-size: 10px; color: #4a5a52; }
    .cards .v { font-size: 16px; font-weight: bold; margin-top: 2px; }
    .cmp { font-size: 10.5px; color: #4a5a52; margin: 4px 0 10px; }
    h2 { font-size: 13px; margin: 14px 0 4px; padding-bottom: 2px; border-bottom: 2px solid #1b2a24; }
    table.list { width: 100%; border-collapse: collapse; }
    table.list th { text-align: left; font-size: 9.5px; color: #4a5a52; font-weight: bold; padding: 4px 5px; border-bottom: 1px solid #1b2a24; }
    table.list td { padding: 4px 5px; border-bottom: 1px solid #dfe6e1; vertical-align: top; }
    table.list tr.vago td { color: #6b7a72; }
    .num, table.list th.num { text-align: right; white-space: nowrap; }
    .group { page-break-inside: avoid; }
    .neg { color: #a3261b; }
    .tag { font-size: 9px; padding: 1px 4px; border-radius: 3px; background: #e4f2e8; color: #1e7a46; }
    .tag.red { background: #f8e3e0; color: #a3261b; }
    tfoot td { font-weight: bold; border-top: 2px solid #1b2a24; border-bottom: none; padding-top: 5px; }
    .alert { margin-top: 12px; padding: 8px 10px; border: 1px solid #a3261b; color: #a3261b; }
    .foot { position: fixed; bottom: -22px; left: 0; right: 0; font-size: 9px; color: #6b7a72; }
</style>
</head>
<body>
    <h1>Aluguéis — {{ $report['month_name'] }}</h1>
    <p class="sub">Relação dos imóveis no mês: quem esteve em cada um e quanto entrou.</p>

    <table class="cards">
        <tr>
            <td><div class="k">Aluguel recebido</div><div class="v">{{ $brl($t['received_rent']) }}</div></td>
            <td><div class="k">Extras (limpeza, água…)</div><div class="v">{{ $brl($t['received_extras']) }}</div></td>
            <td><div class="k">Total que entrou</div><div class="v">{{ $brl($t['received']) }}</div></td>
            <td><div class="k">Previsto (contratos)</div><div class="v">{{ $brl($t['expected']) }}</div></td>
            <td><div class="k">Ocupação</div><div class="v">{{ $pct($t['occupancy_rate']) }}</div></td>
        </tr>
    </table>
    <p class="cmp">
        {{ ucfirst($report['previous']['month_name']) }}: {{ $brl($report['previous']['received']) }}.
        @if ($report['last_year']['received'] > 0)
            {{ ucfirst($report['last_year']['month_name']) }}: {{ $brl($report['last_year']['received']) }}.
        @endif
    </p>

    @foreach ($report['groups'] as $property => $rows)
        <div class="group">
        <h2>{{ $property }}</h2>
        <table class="list">
            <thead>
                <tr>
                    <th style="width: 9%">{{ $property === 'Kitnets' ? 'Kit' : 'Unidade' }}</th>
                    <th style="width: 33%">Inquilino no mês</th>
                    <th style="width: 10%">Entrada</th>
                    <th style="width: 10%">Saída</th>
                    <th class="num" style="width: 10%">Contratado</th>
                    <th class="num" style="width: 7%">Dias</th>
                    <th class="num" style="width: 11%">Aluguel</th>
                    <th class="num" style="width: 10%">Extras</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $r)
                    @php
                        $tenants = $r['tenants'];
                        $last = end($tenants) ?: null;
                    @endphp
                    <tr class="{{ $r['occupied_days'] === 0 && ! $r['received'] ? 'vago' : '' }}">
                        <td><strong>{{ $r['code'] ?? $r['label'] }}</strong></td>
                        <td>
                            @forelse ($tenants as $tn)
                                {{ $tn['name'] }}@if ($tn['entered_this_month']) <span class="tag">entrou</span>@endif @if ($tn['left_this_month'])<span class="tag red">saiu</span>@endif<br>
                            @empty
                                @if ($r['airbnb_stays'] > 0)
                                    Airbnb: {{ $r['airbnb_stays'] }} {{ $r['airbnb_stays'] === 1 ? 'reserva' : 'reservas' }}
                                @elseif ($r['received'] > 0)
                                    Diárias
                                @else
                                    Vago
                                @endif
                            @endforelse
                            @if ($tenants && $r['airbnb_stays'] > 0)
                                Airbnb: {{ $r['airbnb_stays'] }} {{ $r['airbnb_stays'] === 1 ? 'reserva' : 'reservas' }}
                            @endif
                            @if ($r['unpaid'])<span class="tag red">sem pagamento</span>@endif
                        </td>
                        <td>{{ $last ? $dm($last['check_in']) : '' }}</td>
                        <td>{{ $last ? ($last['check_out'] ? $dm($last['check_out']) : 'sem data') : '' }}</td>
                        <td class="num">{{ $r['contract'] !== null ? $brl($r['contract']) : '' }}</td>
                        <td class="num">{{ $r['occupied_days'] ?: '' }}</td>
                        <td class="num">{{ $r['received_rent'] ? $brl($r['received_rent']) : '' }}</td>
                        <td class="num">{{ $r['received_extras'] ? $brl($r['received_extras']) : '' }}</td>
                    </tr>
                @endforeach
            </tbody>
            @php $g = collect($rows); @endphp
            <tfoot>
                <tr>
                    <td colspan="6">Total {{ $property }}</td>
                    <td class="num">{{ $brl($g->sum('received_rent')) }}</td>
                    <td class="num">{{ $brl($g->sum('received_extras')) }}</td>
                </tr>
            </tfoot>
        </table>
        </div>
    @endforeach

    @if (count($report['unpaid']))
        <div class="alert">
            <strong>Sem aluguel lançado no mês:</strong>
            {{ collect($report['unpaid'])->pluck('label')->join(', ', ' e ') }}.
        </div>
    @endif

    <div class="foot">Gerado em {{ now()->format('d/m/Y H:i') }} — jstomm.com/kitnets</div>
</body>
</html>
