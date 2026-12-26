<?php

declare(strict_types=1);

namespace Walter\Cobros\Siat\Http;

use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use SimpleXMLElement;
use Walter\Cobros\Siat\Data\SiatCredentials;
use Walter\Cobros\Siat\Data\SiatReceiptResult;
use Walter\Cobros\Siat\Enums\SiatInvoiceStatus;
use Walter\Cobros\Siat\Enums\SiatSector;
use Walter\Cobros\Siat\Exceptions\SiatException;

/**
 * Cliente SOAP HTTP para SIAT Facturación en Línea (piloto / producción v2).
 */
final class SiatClient
{
    public const string CODIGOS_PATH = '/FacturacionCodigos';

    public function __construct(private readonly SiatCredentials $credentials) {}

    /**
     * @return array{codigo: string, fechaVigencia: CarbonInterface}
     */
    public function cuis(): array
    {
        $xml = $this->post(self::CODIGOS_PATH, $this->solicitudCuisXml());
        $respuesta = $this->firstElement($xml, 'RespuestaCuis');

        if (! $this->transaccion($respuesta)) {
            throw new SiatException(
                (string) __('cobros-siat::messages.errors.cuis_rejected'),
                ['operation' => 'cuis'],
            );
        }

        $codigo = $this->text($respuesta, 'codigo');
        $vigencia = $this->text($respuesta, 'fechaVigencia');

        if ($codigo === null || $vigencia === null) {
            throw new SiatException((string) __('cobros-siat::messages.errors.codes_unavailable'), ['operation' => 'cuis']);
        }

        return [
            'codigo' => $codigo,
            'fechaVigencia' => Carbon::parse($vigencia),
        ];
    }

    /**
     * @return array{codigo: string, codigoControl: string, fechaVigencia: CarbonInterface, direccion: ?string}
     */
    public function cufd(string $cuis): array
    {
        $xml = $this->post(self::CODIGOS_PATH, $this->solicitudCufdXml($cuis));
        $respuesta = $this->firstElement($xml, 'RespuestaCufd');

        if (! $this->transaccion($respuesta)) {
            throw new SiatException(
                (string) __('cobros-siat::messages.errors.cufd_rejected'),
                ['operation' => 'cufd'],
            );
        }

        $codigo = $this->text($respuesta, 'codigo');
        $control = $this->text($respuesta, 'codigoControl');
        $vigencia = $this->text($respuesta, 'fechaVigencia');

        if ($codigo === null || $control === null || $vigencia === null) {
            throw new SiatException((string) __('cobros-siat::messages.errors.codes_unavailable'), ['operation' => 'cufd']);
        }

        return [
            'codigo' => $codigo,
            'codigoControl' => $control,
            'fechaVigencia' => Carbon::parse($vigencia),
            'direccion' => $this->text($respuesta, 'direccion'),
        ];
    }

    public function recepcionFactura(
        string $cuis,
        string $cufd,
        string $xmlInvoice,
        CarbonInterface $fechaEnvio,
        SiatSector $sector = SiatSector::CompraVenta,
    ): SiatReceiptResult {
        $compressed = gzencode($xmlInvoice, 9);

        if ($compressed === false) {
            throw new SiatException((string) __('cobros-siat::messages.errors.gzip_failed'));
        }

        $hash = hash('sha256', $compressed);
        $archivo = base64_encode($compressed);
        $body = $this->solicitudRecepcionFacturaXml($cuis, $cufd, $archivo, $hash, $fechaEnvio, $sector);
        $xml = $this->post($sector->servicePath(), $body);

        return $this->parseRecepcion($xml);
    }

    public function verificacionEstadoFactura(
        string $cuis,
        string $cufd,
        string $cuf,
        SiatSector $sector = SiatSector::CompraVenta,
    ): SiatReceiptResult {
        $body = $this->solicitudVerificacionEstadoXml($cuis, $cufd, $cuf, $sector);
        $xml = $this->post($sector->servicePath(), $body);

        return $this->parseRecepcion($xml);
    }

    private function post(string $path, string $innerXml): SimpleXMLElement
    {
        $envelope = '<?xml version="1.0" encoding="UTF-8"?>'
            .'<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" xmlns:siat="https://siat.impuestos.gob.bo/">'
            .'<soapenv:Header/>'
            .'<soapenv:Body>'.$innerXml.'</soapenv:Body>'
            .'</soapenv:Envelope>';

        try {
            $response = $this->http()
                ->withHeaders([
                    'Authorization' => 'Token '.$this->credentials->token,
                    'SOAPAction' => '',
                ])
                ->withBody($envelope, 'text/xml; charset=UTF-8')
                ->post($this->credentials->baseUrl.$path);
        } catch (ConnectionException) {
            throw new SiatException((string) __('cobros-siat::messages.errors.connection'));
        }

        return $this->decode($response, $path);
    }

    private function decode(Response $response, string $path): SimpleXMLElement
    {
        if (! $response->successful()) {
            Log::warning('cobros.siat.http_error', [
                'path' => $path,
                'http_status' => $response->status(),
            ]);

            throw new SiatException(
                (string) __('cobros-siat::messages.errors.http_error', ['status' => $response->status()]),
                ['path' => $path, 'http_status' => $response->status()],
            );
        }

        $previousUseErrors = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($response->body());
        libxml_clear_errors();
        libxml_use_internal_errors($previousUseErrors);

        if (! $xml instanceof SimpleXMLElement) {
            throw new SiatException((string) __('cobros-siat::messages.errors.invalid_xml'), ['path' => $path]);
        }

        $fault = $this->firstElementOrNull($xml, 'Fault');

        if ($fault !== null) {
            throw new SiatException(
                (string) __('cobros-siat::messages.errors.soap_fault'),
                ['path' => $path],
            );
        }

        return $xml;
    }

    private function http(): PendingRequest
    {
        return Http::accept('text/xml')->withoutRedirecting()
            ->timeout(max(1, (int) config('cobros-siat.http.timeout', 12)))
            ->connectTimeout(max(1, (int) config('cobros-siat.http.connect_timeout', 3)));
    }

    private function solicitudCuisXml(): string
    {
        return '<siat:cuis><SolicitudCuis>'
            .$this->codigoFields(includeCuis: false)
            .'</SolicitudCuis></siat:cuis>';
    }

    private function solicitudCufdXml(string $cuis): string
    {
        return '<siat:cufd><SolicitudCufd>'
            .$this->codigoFields(includeCuis: true, cuis: $cuis)
            .'</SolicitudCufd></siat:cufd>';
    }

    private function solicitudRecepcionFacturaXml(
        string $cuis,
        string $cufd,
        string $archivo,
        string $hash,
        CarbonInterface $fechaEnvio,
        SiatSector $sector,
    ): string {
        return '<siat:recepcionFactura><SolicitudServicioRecepcionFactura>'
            .$this->recepcionFields($cuis, $cufd, $sector)
            .'<archivo>'.$archivo.'</archivo>'
            .'<fechaEnvio>'.$fechaEnvio->format('Y-m-d\TH:i:s.v').'</fechaEnvio>'
            .'<hashArchivo>'.$hash.'</hashArchivo>'
            .'</SolicitudServicioRecepcionFactura></siat:recepcionFactura>';
    }

    private function solicitudVerificacionEstadoXml(
        string $cuis,
        string $cufd,
        string $cuf,
        SiatSector $sector,
    ): string {
        return '<siat:verificacionEstadoFactura><SolicitudServicioVerificacionEstadoFactura>'
            .$this->recepcionFields($cuis, $cufd, $sector)
            .'<cuf>'.htmlspecialchars($cuf, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</cuf>'
            .'</SolicitudServicioVerificacionEstadoFactura></siat:verificacionEstadoFactura>';
    }

    private function codigoFields(bool $includeCuis, ?string $cuis = null): string
    {
        $xml = '<codigoAmbiente>'.$this->credentials->ambiente.'</codigoAmbiente>'
            .'<codigoModalidad>'.$this->credentials->modalidad.'</codigoModalidad>'
            .'<codigoPuntoVenta>'.$this->credentials->puntoVenta.'</codigoPuntoVenta>'
            .'<codigoSistema>'.htmlspecialchars($this->credentials->codigoSistema, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</codigoSistema>'
            .'<codigoSucursal>'.$this->credentials->sucursal.'</codigoSucursal>';

        if ($includeCuis && $cuis !== null) {
            $xml .= '<cuis>'.htmlspecialchars($cuis, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</cuis>';
        }

        return $xml.'<nit>'.$this->credentials->nit.'</nit>';
    }

    private function recepcionFields(string $cuis, string $cufd, SiatSector $sector): string
    {
        return '<codigoAmbiente>'.$this->credentials->ambiente.'</codigoAmbiente>'
            .'<codigoDocumentoSector>'.$sector->value.'</codigoDocumentoSector>'
            .'<codigoEmision>'.SiatCredentials::EMISION_ONLINE.'</codigoEmision>'
            .'<codigoModalidad>'.$this->credentials->modalidad.'</codigoModalidad>'
            .'<codigoPuntoVenta>'.$this->credentials->puntoVenta.'</codigoPuntoVenta>'
            .'<codigoSistema>'.htmlspecialchars($this->credentials->codigoSistema, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</codigoSistema>'
            .'<codigoSucursal>'.$this->credentials->sucursal.'</codigoSucursal>'
            .'<cufd>'.htmlspecialchars($cufd, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</cufd>'
            .'<cuis>'.htmlspecialchars($cuis, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</cuis>'
            .'<nit>'.$this->credentials->nit.'</nit>'
            .'<tipoFacturaDocumento>'.SiatCredentials::TIPO_FACTURA_CREDITO_FISCAL.'</tipoFacturaDocumento>';
    }

    private function parseRecepcion(SimpleXMLElement $xml): SiatReceiptResult
    {
        $replies = $this->elements($xml, '//*[local-name()="RespuestaServicioFacturacion"]');
        if (count($replies) !== 1) {
            throw new SiatException((string) __('cobros-siat::messages.errors.invalid_xml'));
        }
        $respuesta = $replies[0];
        $codes = $this->elements($respuesta, './*[local-name()="codigoEstado"]');
        $flags = $this->elements($respuesta, './*[local-name()="transaccion"]');
        $code = trim((string) ($codes[0] ?? ''));
        $flag = strtolower(trim((string) ($flags[0] ?? '')));
        if (count($codes) !== 1 || count($flags) !== 1 || ! preg_match('/^[0-9]{3}$/D', $code)
            || ! in_array($flag, ['true', '1', 'false', '0'], true)) {
            throw new SiatException((string) __('cobros-siat::messages.errors.invalid_xml'));
        }

        $codigoEstado = (int) $code;
        $transaccion = in_array($flag, ['true', '1'], true);
        $status = SiatInvoiceStatus::fromCodigoEstado($codigoEstado, $transaccion);
        if (! $transaccion && $status->isFinal()) {
            throw new SiatException((string) __('cobros-siat::messages.errors.invalid_xml'));
        }

        return new SiatReceiptResult(
            status: $status,
            codigoEstado: $codigoEstado,
            codigoRecepcion: $this->text($respuesta, 'codigoRecepcion'),
            mensaje: $status->label(),
        );
    }

    private function firstElement(SimpleXMLElement $xml, string $localName): SimpleXMLElement
    {
        $element = $this->firstElementOrNull($xml, $localName);

        if ($element === null) {
            throw new SiatException(
                (string) __('cobros-siat::messages.errors.missing_element', ['element' => $localName]),
            );
        }

        return $element;
    }

    private function firstElementOrNull(SimpleXMLElement $xml, string $localName): ?SimpleXMLElement
    {
        $nodes = $this->elements($xml, '//*[local-name()="'.$localName.'"]');

        return $nodes[0] ?? null;
    }

    private function text(SimpleXMLElement $xml, string $localName): ?string
    {
        $nodes = $this->elements($xml, './/*[local-name()="'.$localName.'"]');
        $value = trim((string) ($nodes[0] ?? ''));

        return $value === '' ? null : $value;
    }

    private function transaccion(SimpleXMLElement $xml): bool
    {
        $value = strtolower((string) ($this->text($xml, 'transaccion') ?? ''));

        return in_array($value, ['true', '1'], true);
    }

    /**
     * @return list<SimpleXMLElement>
     */
    private function elements(SimpleXMLElement $xml, string $query): array
    {
        $nodes = $xml->xpath($query);

        return is_array($nodes) ? array_values($nodes) : [];
    }
}
