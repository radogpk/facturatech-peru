<?php

namespace App\Modules\SunatGateway\Enums;

enum SunatSendOutcome: string
{
    case Accepted = 'accepted';
    case AcceptedWithObs = 'accepted_with_obs';
    case TransientFailure = 'transient_failure';
    case AlreadyExists1033 = 'already_exists_1033';
    case Rejected = 'rejected';
}
