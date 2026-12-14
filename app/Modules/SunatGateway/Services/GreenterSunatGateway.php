<?php

namespace App\Modules\SunatGateway\Services;

use App\Models\Company;
use App\Modules\SunatGateway\Contracts\SunatGatewayInterface;
use App\Modules\SunatGateway\DTOs\SunatBuildResult;
use App\Modules\SunatGateway\DTOs\SunatSendResult;
use App\Modules\SunatGateway\Enums\SunatSendOutcome;
use App\Modules\Tenancy\Services\UbigeoCatalog;
use App\Support\CertificateVault;
use DateTime;
use Greenter\Model\Client\Client;
use Greenter\Model\Company\Address;
use Greenter\Model\Company\Company as GreenterCompany;
use Greenter\Model\Response\BillResult;
use Greenter\Model\Sale\Cuota;
use Greenter\Model\Sale\Detraction;
use Greenter\Model\Sale\FormaPagos\FormaPagoContado;
use Greenter\Model\Sale\FormaPagos\FormaPagoCredito;
use Greenter\Model\Sale\Invoice as GreenterInvoice;
use Greenter\Model\Sale\Legend;
use Greenter\Model\Sale\Note as GreenterNote;
use Greenter\Model\Sale\SaleDetail;
use Greenter\Report\XmlUtils;
use Greenter\See;
use Greenter\Ws\Services\BillSender;
use Greenter\Ws\Services\ConsultCdrService;
use Greenter\Ws\Services\SoapClient;
use Greenter\Ws\Services\SunatEndpoints;
use Greenter\Ws\Services\WsdlProvider;
use RuntimeException;
use Throwable;

class GreenterSunatGateway implements SunatGatewayInterface
{
    public function __construct(
        private SunatErrorClassifier $classifier = new SunatErrorClassifier
    ) {}

    public function buildAndSign(Company $company, array $payload): SunatBuildResult
    {
        $pemContent = CertificateVault::get($company->cdt_pem_path);

        if (! is_string($pemContent) || trim($pemContent) === '') {
            throw new RuntimeException('No se encontró el certificado digital PEM de la empresa.');
        }

        $see = new See;
        $see->setCertificate($pemContent);

        $greenterCompany = $this->buildGreenterCompany($company);
        $client = $this->buildGreenterClient($payload['customer']);
        [$details, $mtoOperGravadas, $mtoOperExoneradas, $mtoOperInafectas] = $this->buildSaleDetails($payload['items']);

        $currency = $payload['currency'] ?? 'PEN';
        $doc = $this->buildGreenterDocument($payload, $currency, $greenterCompany, $client);

        if ($mtoOperGravadas > 0) {
            $doc->setMtoOperGravadas(round($mtoOperGravadas, 2));
        }
        if ($mtoOperExoneradas > 0) {
            $doc->setMtoOperExoneradas(round($mtoOperExoneradas, 2));
        }
        if ($mtoOperInafectas > 0) {
            $doc->setMtoOperInafectas(round($mtoOperInafectas, 2));
        }

        $currencyLabel = $currency === 'USD' ? 'DOLARES AMERICANOS' : 'SOLES';
        $legends = [
            (new Legend)
                ->setCode('1000')
                ->setValue('SON '.number_format((float) $payload['total'], 2, '.', '').' '.$currencyLabel),
        ];

        if ($payload['doc_type'] === '01' && (($payload['operation_type'] ?? '0101') === '1001' || ! empty($payload['detraction']))) {
            $legends[] = (new Legend)
                ->setCode('2006')
                ->setValue('Operación sujeta a detracción');
        }

        $doc->setMtoIGV((float) $payload['igv'])
            ->setTotalImpuestos((float) $payload['igv'])
            ->setValorVenta(round((float) $payload['subtotal'], 2))
            ->setSubTotal((float) $payload['total'])
            ->setMtoImpVenta((float) $payload['total'])
            ->setDetails($details)
            ->setLegends($legends);

        $xmlSigned = $see->getXmlSigned($doc);
        if (! is_string($xmlSigned) || $xmlSigned === '') {
            throw new RuntimeException('No se pudo generar o firmar el XML del comprobante.');
        }

        $hashCpe = (new XmlUtils)->getHashSign($xmlSigned) ?? '';

        $qrPayload = implode('|', [
            $company->ruc,
            $payload['doc_type'],
            $payload['series'],
            $payload['number'],
            number_format((float) $payload['igv'], 2, '.', ''),
            number_format((float) $payload['total'], 2, '.', ''),
            $payload['issue_date'],
            $payload['customer']['doc_type'],
            $payload['customer']['doc_number'],
            $hashCpe,
        ]);

        return new SunatBuildResult($xmlSigned, $hashCpe, $qrPayload);
    }

    public function sendSignedXml(Company $company, string $xmlFileNameWithoutExt, string $xmlContent): SunatSendResult
    {
        try {
            $endpoint = $company->sunat_env === 'prod'
                ? SunatEndpoints::FE_PRODUCCION
                : SunatEndpoints::FE_BETA;

            $soap = $this->configuredSoapClient($company, $endpoint);

            $sender = new BillSender;
            $sender->setClient($soap);
            $result = $sender->send($xmlFileNameWithoutExt, $xmlContent);

            if (! $result || ! $result->isSuccess()) {
                $error = $result?->getError();
                $code = $error?->getCode() ?: 'SOAP';
                $msg = $error?->getMessage() ?: 'Error de conexión con SUNAT';

                return new SunatSendResult(
                    $this->classifier->classifyErrorCode($code),
                    $code,
                    $this->classifier->formatFriendlyMessage($code, $msg)
                );
            }

            return $this->mapCdrResult($result, 'CDR', 'SUNAT no devolvió el archivo CDR.');
        } catch (Throwable $e) {
            return new SunatSendResult(SunatSendOutcome::TransientFailure, 'HTTP', $e->getMessage());
        }
    }

    public function consultCdr(Company $company, string $docType, string $series, int $number): SunatSendResult
    {
        if ($company->sunat_env !== 'prod') {
            return new SunatSendResult(
                SunatSendOutcome::TransientFailure,
                'BETA',
                'La consulta CDR (billConsultService) solo está habilitada en SUNAT Producción.'
            );
        }

        try {
            $soap = $this->configuredSoapClient(
                $company,
                SunatEndpoints::FE_CONSULTA_CDR,
                WsdlProvider::getConsultPath()
            );

            $service = new ConsultCdrService;
            $service->setClient($soap);
            $result = $service->getStatusCdr($company->ruc, $docType, $series, $number);

            if (! $result->isSuccess()) {
                $error = $result->getError();

                return new SunatSendResult(
                    SunatSendOutcome::TransientFailure,
                    $error?->getCode() ?: $result->getCode() ?: 'CDR',
                    $error?->getMessage() ?: $result->getMessage() ?: 'No se pudo consultar el CDR'
                );
            }

            return $this->mapCdrResult(
                $result,
                $result->getCode() ?: 'CDR',
                $result->getMessage() ?: 'No se pudo consultar el CDR'
            );
        } catch (Throwable $e) {
            return new SunatSendResult(SunatSendOutcome::TransientFailure, 'HTTP', $e->getMessage());
        }
    }

    protected function createSoapClient(?string $wsdl = null): SoapClient
    {
        $sslOptions = [];
        $caBundle = config('services.sunat.ca_bundle');
        if (is_string($caBundle) && $caBundle !== '') {
            $sslOptions['cafile'] = $caBundle;
        }

        return SoapClient::createSecure($wsdl ?? '', $sslOptions);
    }

    private function configuredSoapClient(Company $company, string $endpoint, ?string $wsdl = null): SoapClient
    {
        $soap = $this->createSoapClient($wsdl);
        $soap->setService($endpoint);
        $soap->setCredentials(
            $company->ruc.$company->sunat_sol_user,
            (string) $company->sunat_sol_pass_enc
        );

        return $soap;
    }

    private function mapCdrResult(BillResult $result, string $missingCode, string $missingMessage): SunatSendResult
    {
        $cdr = $result->getCdrResponse();
        if ($cdr === null) {
            return new SunatSendResult(
                SunatSendOutcome::TransientFailure,
                $missingCode,
                $missingMessage
            );
        }

        $cdrCode = (string) $cdr->getCode();
        $numericCode = ctype_digit($cdrCode) ? (int) $cdrCode : null;
        $outcome = match (true) {
            $cdrCode === '0' => SunatSendOutcome::Accepted,
            $numericCode !== null && $numericCode >= 2000 && $numericCode <= 3999 => SunatSendOutcome::Rejected,
            default => SunatSendOutcome::AcceptedWithObs,
        };

        return new SunatSendResult(
            $outcome,
            $cdrCode,
            $cdr->getDescription(),
            $result->getCdrZip()
        );
    }

    private function buildGreenterCompany(Company $company): GreenterCompany
    {
        $ubigeo = $company->ubigeo ?: '150101';
        $resolved = UbigeoCatalog::find($ubigeo);
        $departamento = $company->departamento ?: ($resolved['departamento'] ?? 'LIMA');
        $provincia = $company->provincia ?: ($resolved['provincia'] ?? 'LIMA');
        $distrito = $company->distrito ?: ($resolved['distrito'] ?? 'LIMA');

        return (new GreenterCompany)
            ->setRuc($company->ruc)
            ->setRazonSocial($company->razon_social)
            ->setNombreComercial($company->nombre_comercial ?: $company->razon_social)
            ->setAddress((new Address)
                ->setUbigueo($ubigeo)
                ->setDepartamento($departamento)
                ->setProvincia($provincia)
                ->setDistrito($distrito)
                ->setDireccion($company->direccion));
    }

    private function buildGreenterClient(array $customer): Client
    {
        return (new Client)
            ->setTipoDoc($customer['doc_type'])
            ->setNumDoc($customer['doc_number'])
            ->setRznSocial($customer['name']);
    }

    /**
     * @return array{0: SaleDetail[], 1: float, 2: float, 3: float}
     */
    private function buildSaleDetails(array $items): array
    {
        $details = [];
        $mtoOperGravadas = 0.0;
        $mtoOperExoneradas = 0.0;
        $mtoOperInafectas = 0.0;

        foreach ($items as $line) {
            $base = round((float) $line['line_total'] - (float) $line['igv_amount'], 2);
            if ($line['igv_type'] === '10') {
                $mtoOperGravadas += $base;
            } elseif ($line['igv_type'] === '20') {
                $mtoOperExoneradas += $base;
            } else {
                $mtoOperInafectas += $base;
            }

            $details[] = (new SaleDetail)
                ->setUnidad($line['unit_code'])
                ->setDescripcion($line['description'])
                ->setCantidad((float) $line['quantity'])
                ->setMtoValorUnitario((float) $line['unit_value'])
                ->setMtoValorVenta($base)
                ->setMtoBaseIgv($base)
                ->setPorcentajeIgv($line['igv_type'] === '10' ? 18.00 : 0.00)
                ->setIgv((float) $line['igv_amount'])
                ->setTipAfeIgv($line['igv_type'])
                ->setTotalImpuestos((float) $line['igv_amount'])
                ->setMtoPrecioUnitario((float) $line['unit_price']);
        }

        return [$details, $mtoOperGravadas, $mtoOperExoneradas, $mtoOperInafectas];
    }

    private function buildGreenterDocument(
        array $payload,
        string $currency,
        GreenterCompany $greenterCompany,
        Client $client
    ): GreenterInvoice|GreenterNote {
        if ($payload['doc_type'] === '07') {
            return (new GreenterNote)
                ->setUblVersion('2.1')
                ->setTipoDoc('07')
                ->setSerie($payload['series'])
                ->setCorrelativo((string) $payload['number'])
                ->setFechaEmision(new DateTime($payload['issue_date']))
                ->setTipDocAfectado($payload['related_doc_type'])
                ->setNumDocfectado($payload['related_series_number'])
                ->setCodMotivo($payload['credit_note_reason_code'])
                ->setDesMotivo($payload['credit_note_reason_desc'])
                ->setTipoMoneda($currency)
                ->setCompany($greenterCompany)
                ->setClient($client);
        }

        $doc = (new GreenterInvoice)
            ->setUblVersion('2.1')
            ->setTipoOperacion($payload['operation_type'] ?? '0101')
            ->setTipoDoc($payload['doc_type'])
            ->setSerie($payload['series'])
            ->setCorrelativo((string) $payload['number'])
            ->setFechaEmision(new DateTime($payload['issue_date']))
            ->setFormaPago(empty($payload['payment'])
                ? new FormaPagoContado
                : new FormaPagoCredito((float) $payload['payment']['net_amount'], $currency))
            ->setTipoMoneda($currency)
            ->setCompany($greenterCompany)
            ->setClient($client);

        if (! empty($payload['payment'])) {
            $doc->setCuotas(array_map(fn (array $installment) => (new Cuota)
                ->setMoneda($currency)
                ->setMonto((float) $installment['amount'])
                ->setFechaPago(new DateTime($installment['due_date'])), $payload['payment']['installments']));
        }

        if (! empty($payload['detraction'])) {
            $doc->setDetraccion((new Detraction)
                ->setCodBienDetraccion($payload['detraction']['code'])
                ->setCodMedioPago('001')
                ->setCtaBanco($payload['detraction']['account'])
                ->setPercent((float) $payload['detraction']['percent'])
                ->setMount((float) $payload['detraction']['amount']));
        }

        return $doc;
    }
}
