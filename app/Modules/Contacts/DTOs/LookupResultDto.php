<?php

namespace App\Modules\Contacts\DTOs;

readonly class LookupResultDto
{
    public function __construct(
        public string $docType,
        public string $docNumber,
        public string $name,
        public ?string $address,
        public ?string $ubigeo,
        public ?string $condition,
        public ?string $status,
    ) {}
}
