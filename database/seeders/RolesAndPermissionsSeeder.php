<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Roles y permisos de Shield. Idempotente y sin cuentas de usuario: es el único seeder que corre en producción.
 */
class RolesAndPermissionsSeeder extends Seeder
{
    use WithoutModelEvents;

    public const string SUPER_ADMIN_ROLE = 'super_admin';

    public const string MEDICO_ROLE = 'medico';

    public const string RECEPCION_ROLE = 'recepcion';

    /**
     * Administrador de una sede: gestiona su sede (usuarios, servicios y
     * precios propios) y verifica las transferencias de esa sede. No es un
     * administrador global: no toca credenciales bancarias de otras sedes ni
     * el catálogo de sedes.
     */
    public const string ADMIN_SEDE_ROLE = 'admin_sede';

    /**
     * @var list<string>
     */
    public const array ALL_PERMISSIONS = [
        'ViewAny:Patient', 'View:Patient', 'Create:Patient', 'Update:Patient',
        'ViewAny:Appointment', 'View:Appointment', 'Create:Appointment', 'Update:Appointment',
        'ViewAny:MedicalConsultation', 'View:MedicalConsultation', 'Create:MedicalConsultation', 'Update:MedicalConsultation',
        'ViewAny:ClinicalRecord', 'View:ClinicalRecord', 'Update:ClinicalRecord',
        'ViewAny:Doctor', 'View:Doctor', 'Create:Doctor', 'Update:Doctor',
        'ViewAny:Prescription', 'View:Prescription', 'Create:Prescription', 'Update:Prescription',
        'ViewAny:AuditEvent', 'View:AuditEvent',
        'ViewAny:User', 'View:User', 'Create:User', 'Update:User',
        'ViewAny:Role', 'View:Role', 'Create:Role', 'Update:Role', 'Delete:Role',
        'View:SigcmStatsOverviewWidget',
        'View:MedicoHoyWidget',
        'View:RecepcionHoy',
        'View:BitacoraAuditoriaPage',
        'View:HorarioAtencionPage',
        // Multisede (#36): catálogo de sedes, solo administración.
        'ViewAny:Site', 'View:Site', 'Create:Site', 'Update:Site',
        // Servicios y cobros (#37–#40). Es la fuente de verdad de la matriz de
        // roles; las migraciones solo hacen backfill.
        'ViewAny:Service', 'View:Service', 'Create:Service', 'Update:Service', 'Delete:Service',
        'ViewAny:ServicePrice', 'View:ServicePrice', 'Create:ServicePrice', 'Update:ServicePrice', 'Delete:ServicePrice',
        'ViewAny:Charge', 'View:Charge', 'Create:Charge', 'Update:Charge', 'Delete:Charge',
        'ViewAny:Payment', 'View:Payment', 'Create:Payment', 'Update:Payment', 'Verify:Payment', 'Delete:Payment',
        'ViewAny:CashSession', 'View:CashSession', 'Create:CashSession', 'Update:CashSession', 'Delete:CashSession',
        'ViewAny:CobrosReport', 'View:CobrosReport',
        // Pantallas del paquete de cobros (SIG-COB-50). Credenciales: solo
        // administración. Avisos: lectura para quien opera la sede.
        'ViewAny:CobrosCredential', 'Update:CobrosCredential', 'Delete:CobrosCredential', 'Test:CobrosCredential',
        'ViewAny:CobrosNotice', 'View:CobrosNotice',
        // Modelos clínicos y de agenda con Policy propia (#57).
        'ViewAny:PatientAllergy', 'View:PatientAllergy', 'Create:PatientAllergy', 'Update:PatientAllergy',
        'ViewAny:PatientCondition', 'View:PatientCondition', 'Create:PatientCondition', 'Update:PatientCondition',
        'ViewAny:PatientMedication', 'View:PatientMedication', 'Create:PatientMedication', 'Update:PatientMedication',
        'ViewAny:ClinicalDocument', 'View:ClinicalDocument', 'Create:ClinicalDocument', 'Update:ClinicalDocument',
        'ViewAny:ClinicalOrder', 'View:ClinicalOrder', 'Create:ClinicalOrder', 'Update:ClinicalOrder',
        'ViewAny:Referral', 'View:Referral', 'Create:Referral', 'Update:Referral',
        'ViewAny:FollowUpPlan', 'View:FollowUpPlan', 'Create:FollowUpPlan', 'Update:FollowUpPlan',
        'ViewAny:CareEpisode', 'View:CareEpisode', 'Create:CareEpisode', 'Update:CareEpisode',
        'ViewAny:ConsultationAmendment', 'View:ConsultationAmendment', 'Create:ConsultationAmendment',
        'ViewAny:AppointmentReschedule', 'View:AppointmentReschedule',
    ];

    /**
     * @var list<string>
     */
    public const array MEDICO_PERMISSIONS = [
        'ViewAny:Patient', 'View:Patient', 'Create:Patient', 'Update:Patient',
        'ViewAny:Appointment', 'View:Appointment', 'Create:Appointment', 'Update:Appointment',
        'ViewAny:MedicalConsultation', 'View:MedicalConsultation', 'Create:MedicalConsultation', 'Update:MedicalConsultation',
        'ViewAny:ClinicalRecord', 'View:ClinicalRecord', 'Update:ClinicalRecord',
        'ViewAny:Doctor', 'View:Doctor',
        'ViewAny:Prescription', 'View:Prescription', 'Create:Prescription', 'Update:Prescription',
        'View:SigcmStatsOverviewWidget',
        'View:MedicoHoyWidget',
        // Práctica clínica: acceso completo a los datos del expediente.
        'ViewAny:PatientAllergy', 'View:PatientAllergy', 'Create:PatientAllergy', 'Update:PatientAllergy',
        'ViewAny:PatientCondition', 'View:PatientCondition', 'Create:PatientCondition', 'Update:PatientCondition',
        'ViewAny:PatientMedication', 'View:PatientMedication', 'Create:PatientMedication', 'Update:PatientMedication',
        'ViewAny:ClinicalDocument', 'View:ClinicalDocument', 'Create:ClinicalDocument', 'Update:ClinicalDocument',
        'ViewAny:ClinicalOrder', 'View:ClinicalOrder', 'Create:ClinicalOrder', 'Update:ClinicalOrder',
        'ViewAny:Referral', 'View:Referral', 'Create:Referral', 'Update:Referral',
        'ViewAny:FollowUpPlan', 'View:FollowUpPlan', 'Create:FollowUpPlan', 'Update:FollowUpPlan',
        'ViewAny:CareEpisode', 'View:CareEpisode', 'Create:CareEpisode', 'Update:CareEpisode',
        'ViewAny:ConsultationAmendment', 'View:ConsultationAmendment', 'Create:ConsultationAmendment',
        'ViewAny:AppointmentReschedule', 'View:AppointmentReschedule',
        // Cobros: el médico consulta el cobro de sus consultas y nada más.
        'ViewAny:Service', 'View:Service',
        'ViewAny:ServicePrice', 'View:ServicePrice',
        'ViewAny:Charge', 'View:Charge',
        'ViewAny:Payment', 'View:Payment',
    ];

    /**
     * Recepción gestiona agenda y datos administrativos del paciente. Decisión D4:
     * ve las alergias (aviso de seguridad) en solo lectura, y no accede a
     * condiciones, medicación, documentos clínicos ni antecedentes.
     *
     * @var list<string>
     */
    public const array RECEPCION_PERMISSIONS = [
        'ViewAny:Patient', 'View:Patient', 'Create:Patient', 'Update:Patient',
        'ViewAny:Appointment', 'View:Appointment', 'Create:Appointment', 'Update:Appointment',
        'ViewAny:Doctor', 'View:Doctor',
        'View:SigcmStatsOverviewWidget',
        'View:RecepcionHoy',
        'ViewAny:PatientAllergy', 'View:PatientAllergy',
        'ViewAny:AppointmentReschedule', 'View:AppointmentReschedule',
        // Servicios: consulta del catálogo y sus precios.
        'ViewAny:Service', 'View:Service',
        'ViewAny:ServicePrice', 'View:ServicePrice',
        // Cobros y caja: registra pagos y abre/cierra su caja. NO verifica los
        // pagos que ella misma registra (segregación de funciones).
        'ViewAny:Charge', 'View:Charge', 'Create:Charge', 'Update:Charge',
        'ViewAny:Payment', 'View:Payment', 'Create:Payment', 'Update:Payment',
        'ViewAny:CashSession', 'View:CashSession', 'Create:CashSession', 'Update:CashSession',
        // Avisos de pago recibidos: solo lectura, filtrados por sede. No incluye
        // credenciales (administración de secretos).
        'ViewAny:CobrosNotice', 'View:CobrosNotice',
    ];

    /**
     * @var list<string>
     */
    public const array ADMIN_SEDE_PERMISSIONS = [
        // Agenda y pacientes de la sede: los mismos datos administrativos que
        // recepción, sin permisos de verificación clínica.
        'ViewAny:Patient', 'View:Patient', 'Create:Patient', 'Update:Patient',
        'ViewAny:Appointment', 'View:Appointment', 'Create:Appointment', 'Update:Appointment',
        'ViewAny:Doctor', 'View:Doctor',
        'ViewAny:PatientAllergy', 'View:PatientAllergy',
        'ViewAny:AppointmentReschedule', 'View:AppointmentReschedule',
        // Su sede: consulta y edición de los datos de esa sede, sin crear ni
        // borrar sedes.
        'ViewAny:Site', 'View:Site', 'Update:Site',
        // Catálogo de servicios y precios de su sede.
        'ViewAny:Service', 'View:Service', 'Create:Service', 'Update:Service', 'Delete:Service',
        'ViewAny:ServicePrice', 'View:ServicePrice', 'Create:ServicePrice', 'Update:ServicePrice', 'Delete:ServicePrice',
        // Cobros, pagos y caja. **Verifica** las transferencias de su sede, que
        // es la razón de ser del rol.
        'ViewAny:Charge', 'View:Charge', 'Create:Charge', 'Update:Charge',
        'ViewAny:Payment', 'View:Payment', 'Create:Payment', 'Update:Payment', 'Verify:Payment',
        'ViewAny:CashSession', 'View:CashSession', 'Create:CashSession', 'Update:CashSession',
        'ViewAny:CobrosReport', 'View:CobrosReport',
        // Avisos de pago de su sede: lectura. Credenciales del banco: solo
        // administración global, para no exponer secretos entre sedes.
        'ViewAny:CobrosNotice', 'View:CobrosNotice',
        // Sus usuarios. La política acota además a las sedes del actor.
        'ViewAny:User', 'View:User', 'Create:User', 'Update:User',
        'View:SigcmStatsOverviewWidget',
        'View:RecepcionHoy',
    ];

    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (self::ALL_PERMISSIONS as $permissionName) {
            Permission::firstOrCreate([
                'name' => $permissionName,
                'guard_name' => 'web',
            ]);
        }

        $this->syncRole(self::SUPER_ADMIN_ROLE, self::ALL_PERMISSIONS);
        $this->syncRole(self::MEDICO_ROLE, self::MEDICO_PERMISSIONS);
        $this->syncRole(self::RECEPCION_ROLE, self::RECEPCION_PERMISSIONS);
        $this->syncRole(self::ADMIN_SEDE_ROLE, self::ADMIN_SEDE_PERMISSIONS);
    }

    /**
     * @param  list<string>  $permissionNames
     */
    private function syncRole(string $roleName, array $permissionNames): void
    {
        Role::firstOrCreate([
            'name' => $roleName,
            'guard_name' => 'web',
        ])->syncPermissions($permissionNames);
    }
}
