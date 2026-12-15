<?php

declare(strict_types=1);

namespace RoundlyConsulting\Approvals\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use RoundlyConsulting\Approvals\Interfaces\ResolvesExcludedApprovers;
use RoundlyConsulting\Approvals\Models\ApprovalRequest;

/**
 * On its first call within a round, has another approver approve first: the call comes
 * from inside the actor's decision, after its stage was chosen and before its write.
 */
final class ApprovesFirstResolver implements ResolvesExcludedApprovers
{
    public static ?Model $other = null;

    public function excludedApprovers(Model $approvable, ?ApprovalRequest $request): iterable
    {
        $other = self::$other;

        if ($request instanceof ApprovalRequest && $other !== null && method_exists($other, 'approve')) {
            self::$other = null;
            $other->approve($approvable);
        }

        return [];
    }
}
