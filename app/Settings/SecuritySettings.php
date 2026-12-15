<?php

declare(strict_types=1);

namespace App\Settings;

use Spatie\LaravelSettings\Settings;

/**
 * Ajustes de seguridad y firma clínica (#35, decisiones D6/D7 de Walter).
 */
class SecuritySettings extends Settings
{
    /**
     * Roles a los que se les exige MFA. Decisión D6: recepción no.
     *
     * @var list<string>
     */
    public array $mfa_required_roles = ['super_admin', 'medico'];

    /**
     * Lista inicial de roles con MFA obligatorio (la comparte la migración de
     * siembra para no duplicarla).
     *
     * @return list<string>
     */
    public static function defaultMfaRoles(): array
    {
        return ['super_admin', 'medico'];
    }

    /**
     * Permite a usuarios nuevos o sin MFA posponer temporalmente la
     * configuración durante su sesión desde el aviso inicial.
     */
    public bool $allow_mfa_deferral = true;

    /**
     * Pedir la contraseña al firmar una consulta. Decisión D7: sí por defecto.
     */
    public bool $require_password_on_sign = true;

    /**
     * Minutos de gracia tras autenticarse en los que no se vuelve a pedir la
     * contraseña al firmar.
     */
    public int $signature_password_grace_minutes = 15;

    public static function group(): string
    {
        return 'security';
    }
}
