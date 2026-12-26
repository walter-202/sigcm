@php
    use App\Filament\Resources\Charges\Pages\ViewCharge;
    use Walter\Cobros\Enums\PaymentStatus;
@endphp

<table style="width:100%;font-size:.875rem;border-collapse:collapse;">
    <thead>
        <tr>
            <th style="text-align:left;padding:.5rem;border-bottom:1px solid #d1d5db;">{{ __('caja.fields.id') }}</th>
            <th style="text-align:left;padding:.5rem;border-bottom:1px solid #d1d5db;">{{ __('caja.fields.method') }}</th>
            <th style="text-align:left;padding:.5rem;border-bottom:1px solid #d1d5db;">{{ __('caja.fields.amount') }}</th>
            <th style="text-align:left;padding:.5rem;border-bottom:1px solid #d1d5db;">{{ __('caja.fields.status') }}</th>
            @can('Create:Payment')
                <th style="text-align:left;padding:.5rem;border-bottom:1px solid #d1d5db;">{{ __('caja.actions.print_receipt') }}</th>
            @endcan
        </tr>
    </thead>
    <tbody>
        @foreach ($payments as $payment)
            <tr>
                <td style="padding:.5rem;border-bottom:1px solid #e5e7eb;">#{{ (int) $payment->getKey() }}</td>
                <td style="padding:.5rem;border-bottom:1px solid #e5e7eb;">{{ __('caja.methods.'.$payment->method->value) }}</td>
                <td style="padding:.5rem;border-bottom:1px solid #e5e7eb;">{{ $payment->amount->format() }}</td>
                <td style="padding:.5rem;border-bottom:1px solid #e5e7eb;">{{ $payment->status->label() }}</td>
                @can('Create:Payment')
                    <td style="padding:.5rem;border-bottom:1px solid #e5e7eb;">
                        @if (! in_array($payment->status, [PaymentStatus::Rejected, PaymentStatus::Processing], true) && auth()->user()?->can('view', $payment))
                            <a
                                href="{{ ViewCharge::receiptUrl($payment) }}"
                                target="_blank"
                                rel="noopener noreferrer"
                                style="color:#0f766e;font-weight:600;text-decoration:underline;"
                            >
                                {{ __('caja.actions.print_receipt') }}
                            </a>
                        @elseif ($payment->status === PaymentStatus::Rejected)
                            {{ __('caja.receipt.not_printable') }}
                        @else
                            —
                        @endif
                    </td>
                @endcan
            </tr>
        @endforeach
    </tbody>
</table>
