<?php

declare(strict_types=1);

namespace RoundlyConsulting\Approvals\Exceptions;

use RoundlyConsulting\Approvals\Models\ApprovalRequestStage;

/**
 * The stage a decision was written for settled between choosing it and writing (a
 * concurrent decision resolved it). Nothing was recorded; the deciding actions work the
 * decision out again for the stage open now.
 *
 * @internal
 */
final class StageSettledException extends ApprovalsException
{
    public static function for(ApprovalRequestStage $stage): self
    {
        return new self('Approval stage ['.$stage->getKey().'] settled ('.$stage->status->value.') while a decision was being written.');
    }
}
