<?php

namespace App\Modules\Contacts\Contracts;

use App\Modules\Contacts\DTOs\LookupResultDto;

interface DocumentLookupInterface
{
    public function lookup(string $docType, string $docNumber): ?LookupResultDto;
}
