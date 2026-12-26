<?php

declare(strict_types=1);

return [
    'generic_service' => 'Service rendered',
    'status' => [
        'pending' => 'Pending',
        'accepted' => 'Validated',
        'observed' => 'Observed',
        'failed' => 'Failed',
        'annulled' => 'Annulled',
    ],
    'sector' => [
        'compra_venta' => 'Purchase and Sale (Sector 1)',
        'hospitales_clinicas' => 'Hospitals and Clinics (Sector 17)',
    ],
    'errors' => [
        'sector17_schema' => 'The XSD does not match the reviewed sector 17 schema.',
        'sector17_xml' => 'The XML does not match the sector 17 schema.',
        'sector17_details' => 'Each sector 17 item requires a room number (1 to 9999), physician name and tax or employee ID.',
        'sector17_card' => 'Card payments are not yet supported for sector 17. A masked number is required.',
        'unconfirmed' => 'Receipt not confirmed. Check the invoice by CUF before resending.',
        'connection' => 'Could not connect to SIAT.',
        'invoice_missing' => 'Invoice unavailable.',
        'environment_mismatch' => 'Check the invoice in its original environment.',
        'total_mismatch' => 'The invoice total must match the charge amount.',
        'charge_changed' => 'The charge changed during issuance. Review it again.',
        'xml_storage_failed' => 'The invoice XML could not be stored.',
        'charge_voided' => 'Cannot invoice a voided charge.',
        'charge_not_paid' => 'A SIAT invoice can only be emitted for a fully paid charge.',
        'unsupported_currency' => 'SIAT Bolivia only supports BOB currency; received :currency.',
        'incomplete_credentials' => 'SIAT credentials are incomplete for this site.',
        'unsupported_modality' => 'Only computerized online modality (modality 2) is supported.',
        'missing_buyer_document' => 'The buyer must have a valid fiscal document number.',
        'missing_items' => 'The SIAT invoice must contain at least one item with a positive amount.',
        'invalid_cuf_date' => 'SIAT CUF timestamp must be 17 digits (yyyyMMddHHmmssSSS).',
        'missing_cuf_control' => 'CUFD control code is required to generate the CUF.',
        'codes_unavailable' => 'Could not obtain valid CUIS/CUFD codes from SIAT.',
        'xml_serialization' => 'Could not serialize the SIAT invoice XML.',
        'gzip_failed' => 'Could not compress the SIAT invoice XML.',
        'http_error' => 'SIAT returned HTTP :status.',
        'invalid_xml' => 'SIAT returned a non-XML response.',
        'soap_fault' => 'SIAT returned a SOAP fault.',
        'missing_element' => 'SIAT response is missing element :element.',
        'cuis_rejected' => 'SIAT rejected the CUIS request.',
        'cufd_rejected' => 'SIAT rejected the CUFD request.',
    ],
];
