<?php

namespace App\Modules\SunatGateway\Services;

use App\Modules\SunatGateway\Enums\SunatSendOutcome;

class SunatErrorClassifier
{
    public function classifyErrorCode(string $code): SunatSendOutcome
    {
        if ($code === '1033') {
            return SunatSendOutcome::AlreadyExists1033;
        }

        if (ctype_digit($code)) {
            $numeric = (int) $code;
            if ($numeric >= 2000 && $numeric <= 3999) {
                return SunatSendOutcome::Rejected;
            }
        }

        return SunatSendOutcome::TransientFailure;
    }

    public function formatFriendlyMessage(string $code, string $rawMessage): string
    {
        return match ($code) {
            '1033' => 'El comprobante ya figuraba registrado en SUNAT. Se recuperará el CDR automáticamente.',
            '2017' => 'El RUC del cliente no se encuentra activo o habido en SUNAT.',
            '2324' => 'El comprobante ya fue anulado o modificado previamente.',
            default => "[{$code}] {$rawMessage}",
        };
    }
}
