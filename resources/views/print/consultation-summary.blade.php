<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('sigcm.print.summary_document_title', ['id' => $consultation->id]) }} — SIGCM</title>
    <style>
        body { font-family: system-ui, -apple-system, Segoe UI, Roboto, sans-serif; color: #111827; margin: 24px auto; max-width: 820px; line-height: 1.5; }
        .toolbar { display: flex; justify-content: space-between; margin-bottom: 20px; padding: 12px 16px; background: #f3f4f6; border-radius: 8px; }
        .btn { background: #0f766e; color: #fff; border: 0; padding: 8px 16px; border-radius: 6px; cursor: pointer; font-weight: 600; text-decoration: none; font-size: 14px; }
        .header { border-bottom: 2px solid #0f766e; padding-bottom: 12px; margin-bottom: 20px; display: flex; justify-content: space-between; align-items: flex-start; }
        .header h1 { margin: 0; font-size: 20px; color: #0f766e; }
        .grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px 20px; margin-bottom: 20px; font-size: 14px; }
        .section { margin-bottom: 18px; }
        .section h2 { font-size: 15px; color: #0f766e; border-bottom: 1px solid #d1d5db; padding-bottom: 4px; margin-bottom: 8px; }
        .box { background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 6px; padding: 10px 12px; margin-bottom: 8px; font-size: 14px; }
        table { width: 100%; border-collapse: collapse; font-size: 13px; margin-top: 6px; }
        th, td { border: 1px solid #d1d5db; padding: 6px 8px; text-align: left; }
        th { background: #f3f4f6; }
        .badge { display: inline-block; padding: 2px 8px; border-radius: 9999px; font-size: 11px; font-weight: 600; }
        .badge-success { background: #dcfce7; color: #166534; }
        .badge-warning { background: #fef3c7; color: #92400e; }
        .badge-danger { background: #fee2e2; color: #991b1b; }
        .badge-gray { background: #f3f4f6; color: #374151; }
        .ref { display: block; color: #6b7280; font-size: 11px; margin-top: 2px; }
        .signature { margin-top: 36px; border-top: 1px solid #9ca3af; width: 280px; padding-top: 6px; font-size: 13px; }
        @media print {
            .toolbar { display: none; }
            body { margin: 0; }
        }
    </style>
</head>
<body>
    <div class="toolbar">
        <span><strong>SIGCM</strong> · {{ __('sigcm.print.clinical_document') }}</span>
        <button type="button" class="btn" onclick="window.print()">{{ __('sigcm.print.print_save_pdf') }}</button>
    </div>

    <div class="header">
        <div>
            <h1>{{ __('sigcm.print.consultation_summary_title') }}</h1>
            <div>{{ __('sigcm.print.attention_number', ['id' => $consultation->id]) }} · {{ __('sigcm.print.status') }}: {{ $consultation->status?->getLabel() }}</div>
        </div>
        <div style="text-align: right; font-size: 13px;">
            <div><strong>{{ __('sigcm.fields.occurred_at') }}:</strong> {{ \App\Support\Formatting\PrintableFormat::dateTime($consultation->occurred_at) }}</div>
            @if ($consultation->signed_at)
                <div><strong>{{ __('sigcm.fields.signed_at') }}:</strong> {{ \App\Support\Formatting\PrintableFormat::dateTime($consultation->signed_at) }}</div>
            @endif
        </div>
    </div>

    <div class="grid">
        <div><strong>{{ __('sigcm.print.patient') }}:</strong> {{ $consultation->patient?->full_name }}</div>
        <div>
            <strong>{{ __('sigcm.print.medical_record') }}:</strong>
            {{ $consultation->patient?->clinicalRecord ? 'HC-' . str_pad((string) $consultation->patient->clinicalRecord->id, 4, '0', STR_PAD_LEFT) : __('sigcm.print.pending') }}
        </div>
        <div>
            <strong>{{ __('sigcm.print.document') }}:</strong>
            {{ $consultation->patient?->document_type && $consultation->patient?->document_number ? "{$consultation->patient->document_type}-{$consultation->patient->document_number}" : __('sigcm.print.no_document') }}
        </div>
        <div><strong>{{ __('sigcm.print.attending_doctor') }}:</strong> {{ $consultation->doctor?->full_name }} ({{ $consultation->doctor?->professional_license }})</div>
        @if ($consultation->isRegisteredOnBehalf())
            <div style="grid-column: span 2;"><strong>{{ __('sigcm.fields.registered_on_behalf') }}:</strong> {{ $consultation->registeredOnBehalfLabel() }}</div>
        @endif
    </div>

    <div class="section">
        <h2>{{ __('sigcm.consultation.sections.clinical_note') }}</h2>
        <div class="box"><strong>{{ __('sigcm.consultation.sections.anamnesis_label') }}:</strong><br>{{ $consultation->chief_complaint }}</div>
        @if ($consultation->subjective)
            <div class="box"><strong>{{ __('sigcm.print.current_illness') }}:</strong><br>{{ $consultation->subjective }}</div>
        @endif
        @if ($consultation->objective)
            <div class="box"><strong>{{ __('sigcm.consultation.sections.physical_exam_label') }}:</strong><br>{{ $consultation->objective }}</div>
        @endif
        @if ($consultation->assessment)
            <div class="box"><strong>{{ __('sigcm.consultation.sections.diagnostic_impression_label') }}:</strong><br>{{ $consultation->assessment }}</div>
        @endif
        @if ($consultation->plan)
            <div class="box"><strong>{{ __('sigcm.consultation.sections.management_plan_label') }}:</strong><br>{{ $consultation->plan }}</div>
        @endif
    </div>

    @if ($consultation->observations->isNotEmpty())
        <div class="section">
            <h2>{{ __('sigcm.consultation.sections.vitals') }}</h2>
            <table>
                <thead><tr><th>{{ __('sigcm.fields.parameter') }}</th><th>{{ __('sigcm.fields.value') }}</th><th>{{ __('sigcm.fields.unit') }}</th><th>{{ __('sigcm.fields.status') }}</th><th>{{ __('sigcm.fields.date_time') }}</th></tr></thead>
                <tbody>
                    @foreach ($consultation->observations as $obs)
                        @php($assessment = $obs->assessment())
                        <tr>
                            <td>{{ $obs->codeLabel() }}</td>
                            <td>{{ $obs->formattedValue() }}</td>
                            <td>{{ $obs->unit_code ?: '-' }}</td>
                            <td>
                                <span class="badge badge-{{ $assessment->color }}">{{ $assessment->badgeText }}</span>
                                @if ($assessment->referenceRange)
                                    <span class="ref">{{ __('sigcm.consultation.vitals.reference_range', ['range' => $assessment->referenceRange]) }}</span>
                                @endif
                            </td>
                            <td>{{ \App\Support\Formatting\PrintableFormat::dateTime($obs->observed_at) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if ($consultation->diagnoses->isNotEmpty())
        <div class="section">
            <h2>{{ __('sigcm.consultation.sections.diagnoses') }}</h2>
            <table>
                <thead><tr><th>{{ __('sigcm.fields.code') }}</th><th>{{ __('sigcm.fields.diagnosis_text') }}</th><th>{{ __('sigcm.fields.certainty') }}</th><th>{{ __('sigcm.fields.is_primary') }}</th></tr></thead>
                <tbody>
                    @foreach ($consultation->diagnoses as $dx)
                        <tr>
                            <td>{{ $dx->code_system }} {{ $dx->code ?: '-' }}</td>
                            <td>{{ $dx->diagnosis_text }}</td>
                            <td>{{ $dx->certainty }}</td>
                            <td>{{ $dx->is_primary ? __('sigcm.print.yes') : __('sigcm.print.no') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if ($consultation->amendments->isNotEmpty())
        <div class="section">
            <h2>{{ __('sigcm.print.amendments') }}</h2>
            @foreach ($consultation->amendments as $amendment)
                <div class="box">
                    <strong>{{ \App\Support\Formatting\PrintableFormat::dateTime($amendment->created_at) }} · {{ $amendment->author?->name }}:</strong>
                    {{ $amendment->reason }} — {{ $amendment->additional_note }}
                </div>
            @endforeach
        </div>
    @endif

    <div class="signature">
        {{ $consultation->doctor?->full_name }}<br>
        {{ __('sigcm.print.professional_license') }}: {{ $consultation->doctor?->professional_license }}
    </div>
</body>
</html>
