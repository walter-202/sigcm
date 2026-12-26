<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <noscript><meta http-equiv="refresh" content="{{ max(1, $expiresAt->timestamp - now()->timestamp) }}"></noscript>
    <title>{{ __('accesos.emergency') }} · SIGCM</title>
    <style>
        body { margin: 2rem auto; max-width: 46rem; padding: 0 1rem; font: 1rem/1.5 system-ui; color: #18273a; overflow-wrap: anywhere }
        header { background: #fff4ec; color: #7c2d12; border-left: .3rem solid #b45309; padding: 1rem }
        h1 { font-size: 1.4rem } h2 { color: #115e59; font-size: 1rem }
        h2 { border-bottom: 1px solid #cbd5e1; padding-bottom: .4rem; margin: 1.5rem 0 .5rem }
        button { font: inherit; color: white; background: #115e59; border: 0; border-radius: .4rem; padding: .65rem 1rem; cursor: pointer }
        p { white-space: pre-line } @media print { body { display: none } }
    </style>
</head>
<body>
<header><strong>{{ __('accesos.emergency') }}</strong><br>
    {{ __('accesos.until', ['time' => $expiresAt->format('d/m/Y H:i:s')]) }}
</header>
<main>
    <h1>{{ $name }} · #{{ $id }}</h1>
    <form method="post" action="{{ route('sigcm.emergency.end', $id) }}">
        @csrf
        <input type="hidden" name="grant_id" value="{{ $grantId }}">
        <button type="submit">{{ __('accesos.end') }}</button>
    </form>
    <h2>{{ __('accesos.allergies') }}</h2>
    @forelse ($allergies as $allergy)
        <p>{{ $allergy->substance }} · {{ __('accesos.verification.'.$allergy->verification_status) }} · {{ $allergy->reaction }}</p>
    @empty
        <p>{{ __('accesos.empty') }}</p>
    @endforelse
    <h2>{{ __('accesos.medications') }}</h2>
    @forelse ($medications as $medication)
        <p>{{ $medication->medication_name }} · {{ $medication->dose }} · {{ $medication->frequency }}</p>
    @empty
        <p>{{ __('accesos.empty') }}</p>
    @endforelse
    @foreach (['medical_history', 'surgical_history'] as $field)
        <h2>{{ __('sigcm.fields.'.$field) }}</h2>
        <p>{{ $record?->{$field} ?: __('accesos.empty') }}</p>
    @endforeach
</main>
<script>
    // El plazo procede del servidor y no depende del huso horario del dispositivo.
    const remaining = {{ max(0, $expiresAt->getTimestampMs() - now()->getTimestampMs()) }};
    const deadline = Date.now() + remaining;
    function revalidate() {
        document.body.replaceChildren();
        location.reload();
    }
    setTimeout(revalidate, remaining);
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && Date.now() >= deadline) revalidate();
    });
    window.addEventListener('pagehide', () => document.body.replaceChildren());
    window.addEventListener('pageshow', event => {
        if (event.persisted || Date.now() >= deadline) revalidate();
    });
</script>
</body>
</html>
