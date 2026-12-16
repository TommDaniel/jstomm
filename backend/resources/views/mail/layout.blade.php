{{-- Base dos e-mails para a Vó: letra grande, uma coluna, botão para o painel. --}}
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
</head>
<body style="margin:0; padding:16px; background:#F3F6F2; font-family: Arial, Helvetica, sans-serif; color:#1E1E1E; font-size:17px; line-height:1.45;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:640px; margin:0 auto; background:#FFFFFF; border-radius:10px;">
<tr><td style="padding:28px 24px 8px;">
    <p style="margin:0; font-size:18px; color:#4A5A52;">{{ $greeting ?? 'Bom dia, Vó Jacinta!' }}</p>
    <h1 style="margin:4px 0 0; font-size:27px; color:#1B2A24;">{{ $title }}</h1>
    @isset($subtitle)<p style="margin:4px 0 0; font-size:16px; color:#4A5A52;">{{ $subtitle }}</p>@endisset
</td></tr>
<tr><td style="padding:8px 24px 24px;">
    {!! $body !!}
    <p style="margin:32px 0 0; text-align:center;">
        <a href="{{ rtrim((string) config('app.url'), '/') }}/kitnets" style="display:inline-block; background:#1B2A24; color:#FFFFFF; text-decoration:none; font-size:19px; font-weight:bold; padding:15px 30px; border-radius:8px;">Abrir o painel</a>
    </p>
    @isset($footnote)<p style="margin:12px 0 0; text-align:center; font-size:15px; color:#4A5A52;">{{ $footnote }}</p>@endisset
</td></tr>
</table>
</body>
</html>
