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

    public static function group(): string
    {
        return 'notifications';
    }
}
