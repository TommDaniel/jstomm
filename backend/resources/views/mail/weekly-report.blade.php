@php
    $d = fn ($x) => \Carbon\Carbon::parse($x)->locale('pt_BR');
    $day = fn ($x) => ucfirst($d($x)->isoFormat('dddd, D/MM'));
    $dm = fn ($x) => $x ? $d($x)->format('d/m') : 'sem data';
    $num = fn ($k) => ($k['property'] ?? 'Kitnets') === 'Kitnets' ? 'Kit '.($k['code'] ?? $k['label']) : $k['label'];
    $h2 = 'margin:28px 0 10px; font-size:21px; color:#1B2A24;';
    $row = 'margin:0; padding:10px 0; border-bottom:1px solid #DFE6E1;';
    ob_start();
@endphp
<h2 style="{{ $h2 }}">Quem entra nesta semana</h2>
@forelse ($entradas as $e)
    <p style="{{ $row }}"><strong>{{ $day($e['date']) }}</strong><br>{{ $e['label'] }} — {{ $e['name'] }}{{ $e['airbnb'] ? ' (Airbnb)' : '' }}, até {{ $dm($e['check_out']) }}</p>
@empty
    <p style="margin:0; color:#4A5A52;">Ninguém entra nesta semana.</p>
@endforelse

<h2 style="{{ $h2 }}">Quem sai nesta semana</h2>
@forelse ($saidas as $s)
    <p style="{{ $row }}"><strong>{{ $day($s['date']) }}</strong><br>{{ $s['label'] }} — {{ $s['name'] }}</p>
@empty
    <p style="margin:0; color:#4A5A52;">Ninguém sai nesta semana.</p>
@endforelse

<h2 style="{{ $h2 }}">Alugados hoje ({{ count($ocupados) }})</h2>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">
    @foreach ($ocupados as $k)
        <tr>
            <td style="padding:8px 6px 8px 0; border-bottom:1px solid #DFE6E1; font-weight:bold; white-space:nowrap; vertical-align:top;">{{ $num($k) }}</td>
            <td style="padding:8px 6px; border-bottom:1px solid #DFE6E1;">{{ $k['booking']['tenant_name'] ?? '' }}</td>
            <td style="padding:8px 0 8px 6px; border-bottom:1px solid #DFE6E1; white-space:nowrap; text-align:right; vertical-align:top;">até {{ $dm($k['until']) }}</td>
        </tr>
    @endforeach
</table>

<h2 style="{{ $h2 }} color:#1E7A46;">Vagos hoje ({{ count($vagos) }})</h2>
@if (count($vagos))
    <p style="margin:0;">{{ collect($vagos)->map($num)->join(', ', ' e ') }}.</p>
@else
    <p style="margin:0; color:#4A5A52;">Nenhum imóvel vago.</p>
@endif
@php $body = ob_get_clean(); @endphp
@include('mail.layout', [
    'title' => 'Sua semana nos aluguéis',
    'subtitle' => 'De '.$d($start)->isoFormat('D [de] MMMM').' a '.$d($end)->isoFormat('D [de] MMMM'),
    'body' => $body,
    'footnote' => 'O PDF com a relação do mês vai anexado.',
])
