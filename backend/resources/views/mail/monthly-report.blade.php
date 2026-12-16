@php
    $brl = fn ($v) => ((float) $v < 0 ? '-' : '').'R$ '.number_format(abs((float) $v), 2, ',', '.');
    $pct = fn ($v) => number_format((float) $v * 100, 0, ',', '.').'%';
    $dm = fn ($x) => $x ? \Carbon\Carbon::parse($x)->format('d/m') : '';
    $t = $report['totals'];
    $h2 = 'margin:28px 0 10px; font-size:21px; color:#1B2A24;';
    $td = 'padding:10px 0; border-bottom:1px solid #DFE6E1;';
    $tdr = $td.' text-align:right; font-weight:bold; white-space:nowrap;';
    $diff = $t['received'] - $report['previous']['received'];
    ob_start();
@endphp
<div style="margin:8px 0 0; padding:20px; background:#E4F2E8; border-radius:8px; text-align:center;">
    <div style="font-size:16px; color:#1E7A46;">Entrou no mês</div>
    <div style="font-size:38px; font-weight:bold; color:#1B2A24;">{{ $brl($t['received']) }}</div>
    <div style="font-size:15px; color:#4A5A52;">
        {{ $diff >= 0 ? $brl($diff).' a mais' : $brl(-$diff).' a menos' }} que {{ $report['previous']['month_name'] }}
    </div>
</div>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse; margin-top:16px;">
    <tr><td style="{{ $td }}">Aluguel</td><td style="{{ $tdr }}">{{ $brl($t['received_rent']) }}</td></tr>
    <tr><td style="{{ $td }}">Extras (limpeza, água…)</td><td style="{{ $tdr }}">{{ $brl($t['received_extras']) }}</td></tr>
    <tr><td style="{{ $td }}">Previsto pelos contratos</td><td style="{{ $tdr }}">{{ $brl($t['expected']) }}</td></tr>
    <tr><td style="{{ $td }}">Ocupação</td><td style="{{ $tdr }}">{{ $pct($t['occupancy_rate']) }}</td></tr>
    @if ($report['last_year']['received'] > 0)
        <tr><td style="{{ $td }}">Mesmo mês do ano passado</td><td style="{{ $tdr }}">{{ $brl($report['last_year']['received']) }}</td></tr>
    @endif
</table>

<h2 style="{{ $h2 }}">Por imóvel</h2>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">
    @foreach ($report['groups'] as $property => $rows)
        @php $g = collect($rows); @endphp
        <tr>
            <td style="{{ $td }}">{{ $property }}<br><span style="font-size:14px; color:#4A5A52;">{{ $g->where('occupied_days', '>', 0)->count() }} de {{ $g->count() }} ocupados no mês</span></td>
            <td style="{{ $tdr }}">{{ $brl($g->sum('received')) }}</td>
        </tr>
    @endforeach
</table>

@if (count($report['unpaid']))
    <h2 style="{{ $h2 }} color:#A3261B;">Sem aluguel lançado</h2>
    <p style="margin:0;">{{ collect($report['unpaid'])->pluck('label')->join(', ', ' e ') }}.</p>
    <p style="margin:6px 0 0; font-size:15px; color:#4A5A52;">Se já recebeu, é só registrar o pagamento na tela do imóvel.</p>
@endif

@if (count($report['entered']) || count($report['left']))
    <h2 style="{{ $h2 }}">Movimento do mês</h2>
    @foreach ($report['entered'] as $m)
        <p style="margin:4px 0;"><strong>Entrou {{ $dm($m['date']) }}</strong> — {{ $m['label'] }}, {{ $m['name'] }}</p>
    @endforeach
    @foreach ($report['left'] as $m)
        <p style="margin:4px 0;"><strong>Saiu {{ $dm($m['date']) }}</strong> — {{ $m['label'] }}, {{ $m['name'] }}</p>
    @endforeach
@endif
@php $body = ob_get_clean(); @endphp
@include('mail.layout', [
    'title' => 'Fechamento de '.$report['month_name'],
    'body' => $body,
    'footnote' => 'Anexos: o PDF do mês, a relação em Excel e a planilha do ano no seu formato.',
])
