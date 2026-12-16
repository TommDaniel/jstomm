@php
    $brl = fn ($v) => ((float) $v < 0 ? '-' : '').'R$ '.number_format(abs((float) $v), 2, ',', '.');
    $num = fn ($k) => ($k['property'] ?? 'Kitnets') === 'Kitnets' ? ($k['code'] ?? $k['label']) : $k['label'];
    $dm = fn ($d) => $d ? \Carbon\Carbon::parse($d)->format('d/m') : '—';
    $pct = fn ($v) => number_format((float) $v * 100, 0, ',', '.').'%';
    $ocupados = $ocupados ?? [];
    $vagos = $vagos ?? [];
    $bloqueados = $bloqueados ?? [];
    $leavingSoon = $leavingSoon ?? [];
    $th = 'text-align:left; padding:10px 8px; border-bottom:2px solid #1F3A2E; font-size:14px; color:#1F3A2E;';
    $td = 'padding:10px 8px; border-bottom:1px solid #DDD6C8; font-size:16px;';
    $h2 = 'margin:28px 0 10px; font-size:20px; color:#1F3A2E;';
@endphp
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Kitnets — resumo do dia</title>
</head>
<body style="margin:0; padding:16px; background:#F3F6F2; font-family: Arial, Helvetica, sans-serif; color:#1E1E1E; font-size:16px; line-height:1.45;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:640px; margin:0 auto; background:#FFFFFF; border-radius:10px;">
<tr><td style="padding:28px 24px 8px;">
    <p style="margin:0; font-size:18px; color:#5B5346;">Bom dia, Vó Jacinta!</p>
    <h1 style="margin:4px 0 0; font-size:26px; color:#1F3A2E;">Aluguéis hoje</h1>
    <p style="margin:4px 0 0; font-size:15px; color:#5B5346;">{{ ucfirst(\Carbon\Carbon::now()->locale('pt_BR')->isoFormat('dddd, D [de] MMMM [de] YYYY')) }}</p>
</td></tr>

{{-- Placar --}}
<tr><td style="padding:16px 24px 0;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
        <tr>
            <td width="50%" style="padding:16px; background:#FBE9E2; border-radius:8px 0 0 8px; text-align:center;">
                <div style="font-size:40px; font-weight:bold; color:#8A2D17;">{{ count($ocupados) }}</div>
                <div style="font-size:17px; color:#8A2D17;">ocupados</div>
            </td>
            <td width="50%" style="padding:16px; background:#E3F1E5; border-radius:0 8px 8px 0; text-align:center;">
                <div style="font-size:40px; font-weight:bold; color:#1B5E2A;">{{ count($vagos) }}</div>
                <div style="font-size:17px; color:#1B5E2A;">vagos</div>
            </td>
        </tr>
    </table>
    @if (count($bloqueados))
        <p style="margin:8px 0 0; font-size:14px; color:#5B5346;">Bloqueados no Airbnb hoje: {{ collect($bloqueados)->pluck('label')->join(', ', ' e ') }}.</p>
    @endif
</td></tr>

<tr><td style="padding:0 24px 24px;">

    {{-- Hoje: entradas e saídas, em destaque --}}
    <div style="margin:20px 0 0; padding:16px 18px; border:2px solid #1F3A2E; border-radius:8px;">
        <p style="margin:0 0 6px; font-size:20px; font-weight:bold; color:#1F3A2E;">Hoje</p>
        @forelse ($checkInsToday as $b)
            <p style="margin:6px 0; font-size:18px;"><strong>Entra</strong> no {{ $b['apartment'] }}: {{ $b['tenant_name'] }}{{ $b['airbnb'] ?? false ? ' (Airbnb)' : '' }}{{ ($b['check_out'] ?? null) ? ', até '.$b['check_out'] : '' }}</p>
        @empty
            <p style="margin:6px 0; font-size:18px;">Ninguém entra hoje.</p>
        @endforelse
        @foreach ($checkOutsToday ?? [] as $b)
            <p style="margin:6px 0; font-size:18px;"><strong>Sai</strong> do {{ $b['apartment'] }}: {{ $b['tenant_name'] }}</p>
        @endforeach
    </div>

    {{-- Vagos --}}
    <h2 style="{{ $h2 }}">Vagos</h2>
    @if (empty($vagos))
        <p style="margin:0; color:#5B5346;">Nenhum kit vago.</p>
    @else
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">
            <tr><th style="{{ $th }}">Kit</th><th style="{{ $th }}">Vago desde</th><th style="{{ $th }}">Próxima entrada</th></tr>
            @foreach ($vagos as $k)
                <tr>
                    <td style="{{ $td }} font-weight:bold;">{{ $num($k) }}</td>
                    <td style="{{ $td }}">{{ $dm($k['vacant_since']) }}</td>
                    <td style="{{ $td }}">{{ $dm($k['next_booking']['check_in'] ?? null) }}</td>
                </tr>
            @endforeach
        </table>
    @endif

    {{-- Ocupados --}}
    <h2 style="{{ $h2 }}">Ocupados</h2>
    @if (empty($ocupados))
        <p style="margin:0; color:#5B5346;">Nenhum kit ocupado.</p>
    @else
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">
            <tr><th style="{{ $th }}">Kit</th><th style="{{ $th }}">Inquilino</th><th style="{{ $th }}">Até</th><th style="{{ $th }} text-align:right;">Valor</th></tr>
            @foreach ($ocupados as $k)
                <tr>
                    <td style="{{ $td }} font-weight:bold;">{{ $num($k) }}</td>
                    <td style="{{ $td }}">{{ $k['booking']['tenant_name'] ?? '' }}</td>
                    <td style="{{ $td }}">{{ $k['until'] ? $dm($k['until']) : 'sem data' }}</td>
                    <td style="{{ $td }} text-align:right; white-space:nowrap;">
                        @if (($k['booking']['price_per_period'] ?? null) !== null)
                            {{ $brl($k['booking']['price_per_period']) }}{{ $k['booking']['rental_type'] === 'mensal' ? '/mês' : ($k['booking']['rental_type'] === 'diaria' ? '/dia' : '') }}
                        @else
                            —
                        @endif
                    </td>
                </tr>
            @endforeach
        </table>
    @endif

    {{-- Saídas próximas --}}
    @if (! empty($leavingSoon))
        <h2 style="{{ $h2 }}">Saem nos próximos 7 dias</h2>
        @foreach ($leavingSoon as $k)
            <p style="margin:4px 0;"><strong>{{ $k['label'] }}</strong> — {{ $dm($k['until']) }}</p>
        @endforeach
    @endif

    {{-- Próximas entradas --}}
    @if (! empty($upcomingCheckIns))
        <h2 style="{{ $h2 }}">Entram nos próximos 7 dias</h2>
        @foreach ($upcomingCheckIns as $b)
            <p style="margin:4px 0;"><strong>{{ $b['check_in'] }}</strong> — {{ $b['tenant_name'] }}, {{ $b['apartment'] }}</p>
        @endforeach
    @endif

    {{-- Números do mês --}}
    @if (! empty($month))
        @php $t = $month['totals']; @endphp
        <h2 style="{{ $h2 }}">Números de {{ \Carbon\Carbon::createFromFormat('!Y-m', $month['month'])->locale('pt_BR')->isoFormat('MMMM') }}</h2>
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">
            <tr><td style="{{ $td }}">Previsto no mês <span style="color:#5B5346; font-size:13px;">(competência)</span></td><td style="{{ $td }} text-align:right; font-weight:bold; white-space:nowrap;">{{ $brl($t['expected']) }}</td></tr>
            <tr><td style="{{ $td }}">Recebido até hoje <span style="color:#5B5346; font-size:13px;">(caixa)</span></td><td style="{{ $td }} text-align:right; font-weight:bold; white-space:nowrap;">{{ $brl($t['received']) }}</td></tr>
            <tr><td style="{{ $td }}">Diferença</td><td style="{{ $td }} text-align:right; font-weight:bold; white-space:nowrap; color:{{ $t['balance'] < 0 ? '#8A2D17' : '#1B5E2A' }};">{{ $brl($t['balance']) }}</td></tr>
            <tr><td style="{{ $td }}">Ocupação do mês</td><td style="{{ $td }} text-align:right; font-weight:bold;">{{ $pct($t['occupancy_rate']) }}</td></tr>
        </table>
        @if ($t['bookings_without_value'] > 0)
            <p style="margin:8px 0 0; font-size:14px; color:#5B5346;">{{ $t['bookings_without_value'] }} locação(ões) do mês estão sem valor (por exemplo, as do Airbnb) e não entram no previsto.</p>
        @endif
    @endif

    {{-- Pagamentos --}}
    @if (! empty($overduePayments))
        <h2 style="{{ $h2 }} color:#8A2D17;">Sem pagamento lançado há mais de 35 dias</h2>
        @foreach ($overduePayments as $b)
            <p style="margin:4px 0;"><strong>{{ $b['apartment'] }}</strong> — {{ $b['tenant_name'] }} (último: {{ $b['last_paid'] ?? 'nenhum' }})</p>
        @endforeach
    @endif

    <p style="margin:32px 0 0; text-align:center;">
        <a href="{{ $panelUrl ?? 'https://jstomm.com/kitnets' }}" style="display:inline-block; background:#1F3A2E; color:#FFFFFF; text-decoration:none; font-size:18px; font-weight:bold; padding:14px 28px; border-radius:8px;">Abrir o painel</a>
    </p>
</td></tr>
</table>
</body>
</html>
