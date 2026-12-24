<?php

declare(strict_types=1);

namespace App\Settings;

use Spatie\LaravelSettings\Settings;

/**
 * Canales de aviso por evento (#35, decisión D9: primero dentro del sistema).
 */
class NotificationSettings extends Settings
{
    /**
     * Canal de notificaciones dentro del panel (`database`).
     */
    public bool $database_channel_enabled = true;

    /**
     * Correo. Llega después de la Ola 2; queda apagado.
     */
    public bool $mail_channel_enabled = false;

    /**
     * WhatsApp. Llega después de la Ola 2; queda apagado.
     */
    public bool $whatsapp_channel_enabled = false;

    /**
     * Avisar al paciente cuando se confirma su cita.
     */
    public bool $notify_appointment_confirmed = true;

    /**
     * Avisar al paciente cuando se cancela su cita.
     */
    public bool $notify_appointment_cancelled = true;

    /**
     * Avisar al médico cuando una consulta queda firmada.
     */
    public bool $notify_consultation_signed = false;

    /**
     * Avisar al médico cuando su paciente ingresa a sala de espera (#29).
     */
    public bool $notify_patient_checked_in = true;

    /**
     * Avisar al médico cuando se crea, reprograma o cancela una cita de hoy o mañana (#29).
     */
    public bool $notify_appointment_today_tomorrow_changed = true;

    /**
     * Avisar al médico y recepción de la sede cuando una cita pasa a vencida (#29).
     */
    public bool $notify_appointment_expired = true;

    /**
     * Avisar al médico cuando un borrador clínico lleva más de 24 horas sin firma (#29).
     */
    public bool $notify_unsigned_draft_24h = true;

    /**
     * Avisar al médico solicitante cuando se registra un informe diagnóstico (#29).
     */
    public bool $notify_diagnostic_report_registered = true;

    /** Aviso informativo a recepción, independiente de la tarea del verificador. */
    public bool $notify_payment_reported = true;

    public static function group(): string
    {
        return 'notifications';
    }
}
