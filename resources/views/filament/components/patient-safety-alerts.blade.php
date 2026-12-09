@if (! $hasPatient)
    <span style="font-size:0.875rem;opacity:0.75;">Seleccione un paciente para consultar alergias activas y número de historia clínica.</span>
@elseif ($summary === null)
    <span style="font-size:0.875rem;opacity:0.75;">-</span>
@else
    <div style="font-size:0.875rem;display:flex;flex-direction:column;gap:0.25rem;">
        <div><strong>Expediente:</strong> {{ $summary['record_code'] }}</div>
        @if ($summary['allergies'] === [])
            <div style="opacity:0.85;"><strong>Alergias activas:</strong> Sin alergias activas registradas</div>
        @else
            <div style="font-weight:600;color:#ef4444;"><strong>Alergias activas:</strong> {{ implode(', ', $summary['allergies']) }}</div>
        @endif
    </div>
@endif
