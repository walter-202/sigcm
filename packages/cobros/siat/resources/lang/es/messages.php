<?php

declare(strict_types=1);

return [
    'generic_service' => 'Servicio prestado',
    'status' => [
        'pending' => 'Pendiente',
        'accepted' => 'Validada',
        'observed' => 'Observada',
        'failed' => 'Fallida',
        'annulled' => 'Anulada',
    ],
    'sector' => [
        'compra_venta' => 'Compra y Venta (Sector 1)',
        'hospitales_clinicas' => 'Hospitales y Clínicas (Sector 17)',
    ],
    'errors' => [
        'sector17_schema' => 'El esquema XSD no coincide con la versión revisada del sector 17.',
        'sector17_xml' => 'El XML no cumple el esquema del sector 17.',
        'sector17_details' => 'El sector 17 requiere gabinete o quirófano (1 a 9999), nombre y NIT o código de dependiente del médico por ítem.',
        'sector17_card' => 'El sector 17 todavía no admite pagos con tarjeta. Se requiere un número ofuscado.',
        'unconfirmed' => 'No se confirmó la recepción. Consulta el estado de la factura con su CUF antes de cualquier reenvío.',
        'connection' => 'No se pudo conectar con SIAT.',
        'invoice_missing' => 'La factura no está disponible.',
        'environment_mismatch' => 'Consulta la factura en su ambiente de origen.',
        'total_mismatch' => 'El detalle de la factura debe sumar el importe del cobro.',
        'charge_changed' => 'El cobro cambió durante la emisión. Vuelve a revisarlo.',
        'xml_storage_failed' => 'No se pudo guardar el XML de la factura.',
        'charge_voided' => 'No se puede facturar un cobro anulado.',
        'charge_not_paid' => 'Solo se puede emitir factura SIAT sobre un cobro completamente pagado.',
        'unsupported_currency' => 'SIAT Bolivia solo admite facturación en moneda BOB; se recibió :currency.',
        'incomplete_credentials' => 'La configuración SIAT está incompleta para esta sede.',
        'unsupported_modality' => 'Solo se admite modalidad computarizada en línea (modalidad 2).',
        'missing_buyer_document' => 'El comprador debe tener un número de documento fiscal válido.',
        'missing_items' => 'La factura SIAT debe incluir al menos un ítem con monto positivo.',
        'invalid_cuf_date' => 'La fecha/hora para generar el CUF debe tener exactamente 17 dígitos (yyyyMMddHHmmssSSS).',
        'missing_cuf_control' => 'Se requiere el código de control del CUFD para generar el CUF.',
        'codes_unavailable' => 'No se pudieron obtener códigos CUIS/CUFD vigentes de SIAT.',
        'xml_serialization' => 'No se pudo serializar el XML de la factura SIAT.',
        'gzip_failed' => 'No se pudo comprimir el XML de la factura SIAT.',
        'http_error' => 'SIAT respondió con código HTTP :status.',
        'invalid_xml' => 'SIAT devolvió una respuesta que no es XML válido.',
        'soap_fault' => 'SIAT devolvió un fallo SOAP.',
        'missing_element' => 'La respuesta de SIAT no contiene el elemento :element.',
        'cuis_rejected' => 'SIAT rechazó la solicitud de CUIS.',
        'cufd_rejected' => 'SIAT rechazó la solicitud de CUFD.',
    ],
];
