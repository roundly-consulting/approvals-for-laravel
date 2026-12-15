<?php

declare(strict_types=1);

namespace RoundlyConsulting\Approvals\Actions;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use RoundlyConsulting\Approvals\Enums\ApprovalStatus;
use RoundlyConsulting\Approvals\Events\ApprovalExpired;
use RoundlyConsulting\Approvals\Events\ApprovalStatusChanged;
use RoundlyConsulting\Approvals\Models\Approval;
use RoundlyConsulting\Approvals\Support\ApprovalModelResolver;
use RoundlyConsulting\Approvals\Support\ApprovalRequestModelResolver;
use RoundlyConsulting\Approvals\Support\MorphType;

final class ExpireApprovalsAction
{
    /**
     * Lapse every decision (pending or approved) and every pending request whose expiry
     * is at or before the given moment (now when omitted).
     *
     * With a subject type — a model class or its morph alias — only decisions on that
     * type of approvable and requests for that type of subject are lapsed; without one
     * the sweep is app-wide.
     *
     * @return int the number of decisions and requests expired
     */
    public function execute(?CarbonInterface $now = null, ?string $subjectType = null): int
    {
        $now ??= CarbonImmutable::now();

        // Rows store the morph alias when the host maps one: a class-string must match it.
        $subjectType = $subjectType === null ? null : MorphType::of($subjectType);

        return $this->expireDecisions($now, $subjectType) + $this->expireRequests($now, $subjectType);
    }

    private function expireDecisions(CarbonInterface $now, ?string $subjectType): int
    {
        $model = ApprovalModelResolver::class();

        $approvals = $model::query()
            ->whereIn('status', [ApprovalStatus::Pending, ApprovalStatus::Approved])
            ->expiringBefore($now)
            ->when($subjectType !== null, static fn (Builder $query): Builder => $query->where('approvable_type', $subjectType))
            ->get();

        $count = 0;

        foreach ($approvals as $approval) {
            if ($this->lapse($approval)) {
                $count++;
            }
        }

        return $count;
    }

    private function expireRequests(CarbonInterface $now, ?string $subjectType): int
    {
        $model = ApprovalRequestModelResolver::class();

        $count = 0;

        $overdue = $model::query()
            ->where('status', ApprovalStatus::Pending)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $now)
            ->when($subjectType !== null, static fn (Builder $query): Builder => $query->where('subject_type', $subjectType))
            ->get();

        foreach ($overdue as $request) {
            if ($request->lapseIfOverdue($now)) {
                $count++;
            }
        }

        return $count;
    }

    private function lapse(Approval $approval): bool
    {
        $from = $approval->status;

        // The row may have changed since the sweep read it (its actor decided again, which
        // lapses it first): only a decision still as read is lapsed and announced.
        $claimed = $approval->newQuery()
            ->whereKey($approval->getKey())
            ->where('status', $from)
            ->update(['status' => ApprovalStatus::Expired, 'decided_at' => CarbonImmutable::now()]);

        if ($claimed === 0) {
            return false;
        }

        $approval->refresh();

        ApprovalExpired::dispatch($approval);

        ApprovalStatusChanged::dispatch($approval, $from, ApprovalStatus::Expired, $this->actorOf($approval));

        return true;
    }

    /**
     * Resolve the recorded actor only when its morph alias maps to a known class, so an
     * unmapped alias never breaks the lapse.
     */
    private function actorOf(Approval $approval): ?Model
    {
        $type = $approval->actor_type;

        if (Relation::getMorphedModel($type) === null && ! class_exists($type)) {
            return null;
        }

        $actor = $approval->actor;

        return $actor instanceof Model ? $actor : null;
    }
}
