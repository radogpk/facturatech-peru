<?php

namespace App\Modules\SunatGateway\DTOs;

readonly class SunatBuildResult
{
    public function __construct(
        public string $xmlContent,
        public string $hashCpe,
        public string $qrPayload,
    ) {}
}
