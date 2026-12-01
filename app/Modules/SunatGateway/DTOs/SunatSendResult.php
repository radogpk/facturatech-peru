<?php

namespace App\Modules\SunatGateway\DTOs;

use App\Modules\SunatGateway\Enums\SunatSendOutcome;

readonly class SunatSendResult
{
    public function __construct(
        public SunatSendOutcome $outcome,
        public ?string $code = null,
        public ?string $message = null,
        public ?string $cdrZip = null,
    ) {}
}
