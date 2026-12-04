<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $number === null ? __('caja.receipt.pending_title') : __('caja.receipt.title', ['number' => $number]) }} — SIGCM</title>
    <style>
        body { font-family: system-ui, -apple-system, Segoe UI, Roboto, sans-serif; color: #111827; margin: 24px auto; max-width: 720px; line-height: 1.5; }
        .toolbar { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; padding: 12px 16px; background: #f3f4f6; border-radius: 8px; }
        .btn { background: #0f766e; color: #fff; border: 0; padding: 8px 16px; border-radius: 6px; cursor: pointer; font-weight: 600; font-size: 14px; }
        .header { border-bottom: 2px solid #0f766e; padding-bottom: 12px; margin-bottom: 20px; display: flex; justify-content: space-between; gap: 16px; }
        .header h1 { margin: 0 0 4px; font-size: 20px; color: #0f766e; }
        .site { font-size: 13px; color: #374151; }
        .site-code { font-size: 12px; color: #6b7280; }
        .meta { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px 20px; margin-bottom: 20px; font-size: 14px; }
        .meta div { min-width: 0; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 16px; font-size: 14px; }
        th { text-align: left; background: #f9fafb; border-bottom: 1px solid #d1d5db; padding: 8px 10px; }
        td { border-bottom: 1px solid #e5e7eb; padding: 8px 10px; }
        .totals { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; margin-top: 12px; }
        .totals > div { border: 1px solid #d1d5db; border-radius: 6px; padding: 10px 12px; }
        .totals .label { font-size: 12px; text-transform: uppercase; letter-spacing: 0.04em; color: #6b7280; }
        .totals .value { font-size: 18px; font-weight: 700; }
        .pending { margin-top: 16px; background: #fffbeb; border-left: 4px solid #d97706; padding: 10px 14px; font-size: 14px; }
        .foot { margin-top: 28px; font-size: 12px; color: #6b7280; border-top: 1px solid #e5e7eb; padding-top: 10px; }
        @media print {
            .toolbar { display: none; }
            body { margin: 0; }
        }
    </style>
</head>
<body>
    <div class="toolbar">
        <span><strong>SIGCM</strong> · {{ __('caja.receipt.heading') }}</span>
        <button type="button" class="btn" onclick="window.print()">{{ __('sigcm.print.print_save_pdf') }}</button>
    </div>

    <div class="header">
        <div>
            <h1>{{ $site?->name ?? __('caja.receipt.no_site') }}</h1>
            <div class="site">
                @if ($site?->address)
                    <div>{{ $site->address }}</div>
                @endif
                @if ($site?->phone)
                    <div>{{ __('caja.receipt.phone') }}: {{ $site->phone }}</div>
                @endif
            </div>
        </div>
        <div style="text-align: right;">
            <div>
                <strong>{{ __('caja.receipt.number') }}:</strong>
                {{ $number ?? __('caja.receipt.pending_number') }}
                @if ($site !== null)
                    <span class="site-code">· {{ __('caja.receipt.site_code') }}: {{ $site->code ?: $site->getKey() }}</span>
                @endif
            </div>
            <div><strong>{{ __('caja.receipt.date') }}:</strong> {{ $issuedAt }}</div>
        </div>
    </div>

    <div class="meta">
        <div><strong>{{ __('caja.receipt.patient') }}:</strong> {{ $patient?->full_name ?? '—' }}</div>
        <div><strong>{{ __('caja.receipt.document') }}:</strong> {{ $document ?? __('sigcm.print.no_document') }}</div>
        <div><strong>{{ __('caja.receipt.concept') }}:</strong> {{ $concept }}</div>
        <div><strong>{{ __('caja.receipt.appointment') }}:</strong> {{ $appointment }}</div>
        <div><strong>{{ __('caja.receipt.cashier') }}:</strong> {{ $cashier ?? '—' }}</div>
        <div><strong>{{ __('caja.receipt.method') }}:</strong> {{ $method }}</div>
        @if (filled($reference))
            <div><strong>{{ __('caja.receipt.reference') }}:</strong> {{ $reference }}</div>
        @endif
    </div>

    @if ($status === \Walter\Cobros\Enums\PaymentStatus::PendingVerification)
        <div class="pending">
            <strong>{{ __('caja.receipt.pending_title') }}</strong> — {{ __('caja.receipt.pending_body') }}
        </div>
    @endif

    <table>
        <thead>
            <tr>
                <th>{{ __('caja.receipt.concept') }}</th>
                <th style="text-align: right;">{{ __('caja.receipt.amount') }}</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td>{{ $concept }}</td>
                <td style="text-align: right;">{{ $amount }}</td>
            </tr>
        </tbody>
    </table>

    <div class="totals">
        <div>
            {{-- Un pago sin confirmar no es dinero cobrado: no se rotula «pagado». --}}
            <div class="label">{{ $confirmed ? __('caja.receipt.paid') : __('caja.receipt.amount_informed') }}</div>
            <div class="value">{{ $amount }}</div>
        </div>
        <div>
            <div class="label">{{ __('caja.receipt.balance') }}</div>
            <div class="value">{{ $balance ?? '—' }}</div>
        </div>
        <div>
            <div class="label">{{ __('caja.receipt.status') }}</div>
            <div class="value" style="font-size: 15px;">{{ $status?->label() ?? '—' }}</div>
        </div>
    </div>

    <div class="foot">
        @if ($number !== null)
            {{ __('caja.receipt.footer', ['number' => $number]) }}
        @else
            {{ __('caja.receipt.pending_footer') }}
        @endif
    </div>
</body>
</html>
