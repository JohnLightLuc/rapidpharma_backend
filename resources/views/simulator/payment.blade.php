<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    @if ($payment['status'] !== 'pending')<meta http-equiv="refresh" content="1;url={{ $return }}">@endif
    <title>Paiement simulé</title>
    <style>
        body { margin: 0; padding: 24px 16px; font: 16px/1.5 system-ui, sans-serif; color: #14292F; background: #F4F7F6; }
        main { max-width: 420px; margin: auto; background: #fff; border: 1px solid #E4EAE8; border-radius: 20px; padding: 20px; }
        .tag { display: inline-block; padding: 2px 10px; border-radius: 12px; background: #FDF0DE; color: #9A5300; font-size: 13px; font-weight: 600; }
        .amount { font-size: 30px; font-weight: 700; margin: 12px 0 0; color: #0A4A40; }
        button, .back { display: block; box-sizing: border-box; width: 100%; min-height: 48px; margin-top: 10px; padding: 11px; border: 1.5px solid #D5DCDA; border-radius: 12px; background: #fff; color: inherit; font: inherit; text-align: center; text-decoration: none; cursor: pointer; }
        button:first-of-type, .back { background: #0B7A68; border-color: #0B7A68; color: #fff; font-weight: 600; }
    </style>
</head>
<body>
<main>
    <span class="tag">Simulateur · aucun argent réel</span>
    <p class="amount">{{ number_format($payment['amount_cents'] / 100, 0, ',', ' ') }} FCFA</p>
    <p>{{ $method }} · {{ $payment['reference'] }}</p>
    @if ($payment['status'] === 'pending')
        <form method="POST" action="{{ route('simulator.payment.finish', $id) }}">
            @foreach ($outcomes as $value => $label)<button name="outcome" value="{{ $value }}">{{ $label }}</button>@endforeach
        </form>
    @else
        <p><strong>{{ $payment['status'] === 'success' ? 'Paiement accepté.' : ($payment['reason'] === 'EXPIRED' ? 'Paiement expiré.' : 'Paiement refusé.') }}</strong></p>
        <a class="back" href="{{ $return }}">Revenir à l'application</a>
    @endif
</main>
</body>
</html>
