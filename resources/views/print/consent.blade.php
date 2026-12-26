<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('consent_ui.clinical') }} · {{ $template->code }} v{{ $template->version }}</title>
    <style>
        @page { size: A4; margin: 19mm }
        body { margin: 2rem auto; max-width: 48rem; padding: 0 1rem; font: 11pt/1.5 sans-serif; color: #172e3a; overflow-wrap: anywhere }
        button { background: #086865; color: white; border: 0; border-radius: .4rem; padding: .8rem; cursor: pointer }
        h1 { font-size: 19pt; line-height: 1.15 } header { border-bottom: 1px solid; margin-bottom: 1.5rem }
        article { white-space: pre-wrap } footer { margin-top: 3rem; break-inside: avoid }
        footer p { border-top: 1px solid; margin-top: 2.7rem }
        @media print { nav { display: none } body { margin: 0; padding: 0; color: black } }
    </style>
</head>
<body>
<nav><button onclick="window.print()">{{ __('consent_ui.print_button') }}</button> {{ __('consent_ui.unsigned') }}</nav>
<header>
    <p>{{ __('consents.types.'.$template->consent_type) }} · {{ $template->code }} · {{ __('consent_ui.version') }} {{ $template->version }}</p>
    <h1>{{ $template->title }}</h1>
    <p>{{ __('consent_ui.patient') }} · {{ $patient->full_name }} · {{ $patient->document_type }} {{ $patient->document_number }}</p>
    @if($visit)<p>{{ __('consent_ui.consultation') }} #{{ $visit->id }}</p>@endif
    @if($order)<p>ORD-#{{ $order->id }} · {{ $order->title }}</p>@endif
</header>
<article>{{ $template->body }}</article>
<footer>
    @foreach(['name', 'document', 'relationship', 'location', 'signature', 'professional'] as $label)
        <p>{{ __('consent_ui.'.$label) }}</p>
    @endforeach
</footer>
</body>
</html>
