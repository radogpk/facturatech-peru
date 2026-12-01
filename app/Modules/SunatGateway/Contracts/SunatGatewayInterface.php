<?php

namespace App\Modules\SunatGateway\Contracts;

use App\Models\Company;
use App\Modules\SunatGateway\DTOs\SunatBuildResult;
use App\Modules\SunatGateway\DTOs\SunatSendResult;

interface SunatGatewayInterface
{
    public function buildAndSign(Company $company, array $payload): SunatBuildResult;

    public function sendSignedXml(Company $company, string $xmlFileNameWithoutExt, string $xmlContent): SunatSendResult;

    public function consultCdr(Company $company, string $docType, string $series, int $number): SunatSendResult;
}
