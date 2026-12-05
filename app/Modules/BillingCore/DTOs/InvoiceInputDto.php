<?php

namespace App\Modules\BillingCore\DTOs;

readonly class InvoiceInputDto
{
    /** @param InvoiceLineDto[] $items */
    public function __construct(
        public string $docType,
        public int $customerId,
        public array $items,
        public ?int $quotationId = null,
        public ?int $serviceOrderId = null,
        public ?int $relatedInvoiceId = null,
        public ?string $creditNoteReasonCode = null,
        public ?string $creditNoteReasonDesc = null,
        public ?string $externalId = null,
        public string $channel = 'web',
    ) {}
}
