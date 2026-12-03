<?php

declare(strict_types=1);

namespace App\Models;

/**
 * Pago de SIGCM (#39).
 *
 * El paquete ya conoce el estado `pending_verification` y los campos de
 * verificación, así que la app no necesita un modelo propio: se usa tal cual el
 * del núcleo.
 *
 * @deprecated Usar {@see \Walter\Cobros\Models\Payment}. Se conserva la clase
 *   solo por compatibilidad de imports; no añade comportamiento.
 */
class Payment extends \Walter\Cobros\Models\Payment {}
