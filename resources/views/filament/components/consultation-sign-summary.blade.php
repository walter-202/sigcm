<div class="space-y-3 text-sm">
    <div class="rounded-lg border border-warning-300 bg-warning-50 p-3 text-warning-900 dark:border-warning-700 dark:bg-warning-950/50 dark:text-warning-200">
        {{ __('sigcm.consultation.actions.sign_immutability_notice') }}
    </div>

    @if (filled($onBehalfLabel ?? null))
        <div class="rounded-lg border border-info-300 bg-info-50 p-3 font-medium text-info-900 dark:border-info-700 dark:bg-info-950/50 dark:text-info-200">
            {{ $onBehalfLabel }}
        </div>
    @endif

    <div class="grid grid-cols-1 gap-2 rounded-lg border border-gray-200 bg-gray-50 p-3 dark:border-gray-700 dark:bg-gray-900/50 sm:grid-cols-2">
        <div>
            <span class="font-semibold text-gray-700 dark:text-gray-300">{{ __('sigcm.fields.patient') }}:</span>
            <span class="text-gray-900 dark:text-gray-100">{{ $patientName ?: '-' }}</span>
        </div>
        <div>
            <span class="font-semibold text-gray-700 dark:text-gray-300">{{ __('sigcm.fields.attending_doctor') }}:</span>
            <span class="text-gray-900 dark:text-gray-100">{{ $doctorName ?: '-' }}</span>
        </div>
        <div class="sm:col-span-2">
            <span class="font-semibold text-gray-700 dark:text-gray-300">{{ __('sigcm.fields.chief_complaint') }}:</span>
            <span class="text-gray-900 dark:text-gray-100">{{ filled($chiefComplaint ?? null) ? $chiefComplaint : __('sigcm.consultation.actions.sign_summary.missing_chief_complaint') }}</span>
        </div>
        <div class="sm:col-span-2">
            <span class="font-semibold text-gray-700 dark:text-gray-300">{{ __('sigcm.consultation.actions.sign_summary.primary_diagnosis') }}:</span>
            @if (! empty($primaryDiagnoses))
                <span class="text-gray-900 dark:text-gray-100">{{ implode(' · ', $primaryDiagnoses) }}</span>
            @else
                <span class="font-medium text-danger-600 dark:text-danger-400">{{ __('sigcm.consultation.actions.sign_summary.missing_primary_diagnosis') }}</span>
            @endif
        </div>
        <div>
            <span class="font-semibold text-gray-700 dark:text-gray-300">{{ __('sigcm.consultation.actions.sign_summary.prescriptions') }}:</span>
            <span class="text-gray-900 dark:text-gray-100">
                @if (! empty($prescriptionsSummary))
                    {{ count($prescriptionsSummary) }} ({{ implode(' · ', $prescriptionsSummary) }})
                @else
                    {{ __('sigcm.consultation.actions.sign_summary.none_registered') }}
                @endif
            </span>
        </div>
        <div>
            <span class="font-semibold text-gray-700 dark:text-gray-300">{{ __('sigcm.consultation.actions.sign_summary.orders') }}:</span>
            <span class="text-gray-900 dark:text-gray-100">
                @if (! empty($ordersSummary))
                    {{ count($ordersSummary) }} ({{ implode(' · ', $ordersSummary) }})
                @else
                    {{ __('sigcm.consultation.actions.sign_summary.none_registered') }}
                @endif
            </span>
        </div>
    </div>
</div>
