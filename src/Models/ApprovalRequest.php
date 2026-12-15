<?php

declare(strict_types=1);

namespace RoundlyConsulting\Approvals\Models;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use RoundlyConsulting\Approvals\Database\Factories\ApprovalRequestFactory;
use RoundlyConsulting\Approvals\DataTransferObjects\ApprovalProgress;
use RoundlyConsulting\Approvals\DataTransferObjects\DecisionTally;
use RoundlyConsulting\Approvals\DataTransferObjects\NamedApprover;
use RoundlyConsulting\Approvals\Enums\ApprovalRule;
use RoundlyConsulting\Approvals\Enums\ApprovalStatus;
use RoundlyConsulting\Approvals\Events\ApprovalCancelled;
use RoundlyConsulting\Approvals\Events\ApprovalRequestResolved;
use RoundlyConsulting\Approvals\Events\ApprovalStageCleared;
use RoundlyConsulting\Approvals\Events\ApprovalStageOpened;
use RoundlyConsulting\Approvals\Events\ApprovalStatusChanged;
use RoundlyConsulting\Approvals\Exceptions\InvalidStatusTransitionException;
use RoundlyConsulting\Approvals\Support\ApprovalModelResolver;
use RoundlyConsulting\Approvals\Support\ApprovalRequestStageModelResolver;
use RoundlyConsulting\Approvals\Support\RuleEvaluator;

/**
 * @property int $id
 * @property int|null $subject_id
 * @property string|null $subject_type
 * @property ApprovalRule $rule
 * @property int|null $quorum
 * @property int|null $required_approvers
 * @property array<array-key, mixed>|null $approvers
 * @property bool $staged
 * @property bool $reject_on_stage_rejection
 * @property string|null $workflow
 * @property array<array-key, mixed>|null $excluded_approvers
 * @property string|null $subject_fingerprint
 * @property ApprovalStatus $status
 * @property CarbonImmutable|null $resolved_at
 * @property CarbonImmutable|null $expires_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property CarbonInterface|null $deleted_at
 */
class ApprovalRequest extends Model
{
    /** @use HasFactory<ApprovalRequestFactory> */
    use HasFactory;

    use SoftDeletes;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rule' => ApprovalRule::class,
            'status' => ApprovalStatus::class,
            'approvers' => 'array',
            'excluded_approvers' => 'array',
            'staged' => 'boolean',
            'reject_on_stage_rejection' => 'boolean',
            'resolved_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return MorphMany<Approval, $this>
     */
    public function decisions(): MorphMany
    {
        return $this->morphMany(ApprovalModelResolver::class(), 'approval_request');
    }

    /**
     * @return HasMany<ApprovalRequestStage, $this>
     */
    public function stages(): HasMany
    {
        return $this->hasMany(ApprovalRequestStageModelResolver::class(), 'approval_request_id')
            ->orderBy('position');
    }

    /**
     * The approvers a flat request names. Empty when it was opened without names — then
     * any approver may decide. A staged request names its approvers per stage.
     *
     * @return list<NamedApprover>
     */
    public function namedApprovers(): array
    {
        return NamedApprover::listFrom($this->approvers);
    }

    /**
     * The actors the round's opener excluded from deciding it (`->excluding()`). Those
     * the configured exclusion resolver names come on top, at decision time.
     *
     * @return list<NamedApprover>
     */
    public function excludedApprovers(): array
    {
        // Read only when the column was selected: a host that has not run the 2.2.0
        // migration yet has no such column, and a strict model would throw on it.
        return array_key_exists('excluded_approvers', $this->attributes)
            ? NamedApprover::listFrom($this->excluded_approvers)
            : [];
    }

    /**
     * The subject's ProvidesApprovalFingerprint value stored when the round opened; null
     * when it provided none (or the column has not been migrated yet).
     */
    public function openedWithFingerprint(): ?string
    {
        return array_key_exists('subject_fingerprint', $this->attributes) ? $this->subject_fingerprint : null;
    }

    /**
     * The approvers who may decide right now: the open stage's for a staged request,
     * the request's own for a flat one. Empty means any approver may decide.
     *
     * @return list<NamedApprover>
     */
    public function approversFor(?ApprovalRequestStage $stage = null): array
    {
        if ($stage instanceof ApprovalRequestStage) {
            return $stage->namedApprovers();
        }

        return $this->staged ? [] : $this->namedApprovers();
    }

    /**
     * Whether the request (or its open stage, for a staged request) names `$model` as
     * an approver.
     */
    public function hasNamedApprover(Model $model): bool
    {
        return NamedApprover::listIncludes($this->approversFor($this->currentStage()), $model);
    }

    /**
     * The stage currently open for decisions, if the request is staged and still pending.
     * A closed request, or one past its expiry, has none.
     */
    public function currentStage(): ?ApprovalRequestStage
    {
        if (! $this->staged || $this->status !== ApprovalStatus::Pending || $this->isOverdue()) {
            return null;
        }

        return $this->stages()
            ->where('status', ApprovalStatus::Pending)
            ->orderBy('position')
            ->first();
    }

    /**
     * Evaluate the request's rule against its current decisions and persist the outcome.
     *
     * Resolution is idempotent: once a request is final it is returned unchanged. A
     * request past its expiry resolves as expired, whatever decisions came in.
     */
    public function resolve(): static
    {
        if ($this->status->isFinal()) {
            return $this;
        }

        // Under the round's row lock, which every decision write takes too: the tally and
        // the close (or a stage's settle) see no decision written or withdrawn in between.
        return $this->getConnection()->transaction(function (): static {
            $locked = $this->newQuery()->whereKey($this->getKey())->lockForUpdate()->first();

            if ($locked instanceof self) {
                $this->setRawAttributes($locked->getAttributes(), true);
            }

            return $this->resolveLocked();
        });
    }

    private function resolveLocked(): static
    {
        if ($this->status->isFinal()) {
            return $this;
        }

        if ($this->isOverdue()) {
            $this->finalize(ApprovalStatus::Expired);

            return $this;
        }

        return $this->staged ? $this->resolveStaged() : $this->resolveFlat();
    }

    /**
     * Whether the request is still pending but its expiry has passed (at the moment,
     * now when omitted) — it no longer accepts decisions.
     */
    public function isOverdue(?CarbonInterface $moment = null): bool
    {
        return $this->status === ApprovalStatus::Pending
            && $this->expires_at !== null
            && $this->expires_at->lessThanOrEqualTo($moment ?? CarbonImmutable::now());
    }

    /**
     * Lapse the request if it is overdue: it resolves as expired, firing
     * ApprovalRequestResolved and ApprovalStatusChanged.
     *
     * @return bool whether this call lapsed it
     */
    public function lapseIfOverdue(?CarbonInterface $moment = null): bool
    {
        if (! $this->isOverdue($moment)) {
            return false;
        }

        return $this->finalize(ApprovalStatus::Expired);
    }

    /**
     * Close the round from outside, as cancelled or expired — the way the engine closes
     * one it resolves: the conditional status write, its outstanding asks retired, then
     * ApprovalRequestResolved and ApprovalStatusChanged. A round already closed (or one
     * a concurrent decision resolved first) is left as it is, and nothing fires. A round
     * past its expiry already reads as expired, so it lapses as expired, whatever
     * outcome is given.
     *
     * Hosts close a round through `Approvals::for($subject)->close()`, so the fake
     * records it; this is the engine step the close action runs.
     *
     * @internal
     *
     * @return bool whether this call closed it
     *
     * @throws InvalidStatusTransitionException when the outcome is not cancelled or expired
     */
    public function close(ApprovalStatus $outcome): bool
    {
        if ($outcome !== ApprovalStatus::Cancelled && $outcome !== ApprovalStatus::Expired) {
            throw InvalidStatusTransitionException::notAClosingOutcome($outcome);
        }

        return $this->finalize($this->isOverdue() ? ApprovalStatus::Expired : $outcome);
    }

    private function resolveFlat(): static
    {
        $outcome = app(RuleEvaluator::class)->evaluate($this->rule, $this->flatTally());

        if ($outcome === null) {
            return $this;
        }

        $this->finalize($outcome);

        return $this;
    }

    private function resolveStaged(): static
    {
        $evaluator = app(RuleEvaluator::class);

        /** @var Collection<int, ApprovalRequestStage> $stages */
        $stages = $this->stages()->get();

        foreach ($stages as $stage) {
            if ($stage->status->isFinal()) {
                continue;
            }

            $stage->markOpened();

            $outcome = $evaluator->evaluate($stage->rule, $this->stageTally($stage));

            if ($outcome === null) {
                // The earliest unresolved stage is the gate: stop here.
                return $this;
            }

            // A concurrent resolution settled this stage first; it carries on from here.
            if (! $stage->settle($outcome)) {
                return $this;
            }

            // The stage takes no more decisions, so nobody is waiting on its asks.
            $this->retireOutstandingAsks($stage->decisions()->getQuery());

            if ($outcome === ApprovalStatus::Rejected && $this->reject_on_stage_rejection) {
                $this->finalize(ApprovalStatus::Rejected);

                return $this;
            }

            if ($outcome === ApprovalStatus::Approved) {
                ApprovalStageCleared::dispatch($stage);
            }

            // The stage settled (cleared, or rejected on a request that continues past
            // rejections): the next one opens now, and says so.
            $next = $this->stages()
                ->where('status', ApprovalStatus::Pending)
                ->orderBy('position')
                ->first();

            if ($next instanceof ApprovalRequestStage) {
                $next->markOpened();
                ApprovalStageOpened::dispatch($next);
            }
        }

        // Every stage settled without an early rejection: the request is approved when
        // at least one stage cleared as approved, otherwise rejected.
        $cleared = $this->stages()->where('status', ApprovalStatus::Approved)->exists();

        $this->finalize($cleared ? ApprovalStatus::Approved : ApprovalStatus::Rejected);

        return $this;
    }

    /**
     * The outcome the stage's rule reaches on its decisions as they stand (null while it
     * is still undecided), without settling anything.
     *
     * @internal
     */
    public function stageOutcome(ApprovalRequestStage $stage): ?ApprovalStatus
    {
        return app(RuleEvaluator::class)->evaluate($stage->rule, $this->stageTally($stage));
    }

    /**
     * The outcome a flat round's rule reaches on its decisions as they stand (null while
     * it is still undecided), without settling anything.
     *
     * @internal
     */
    public function flatOutcome(): ?ApprovalStatus
    {
        return app(RuleEvaluator::class)->evaluate($this->rule, $this->flatTally());
    }

    private function flatTally(): DecisionTally
    {
        return $this->tally(
            $this->decisions()->get(),
            $this->rule,
            $this->required_approvers ?? 0,
            $this->quorum,
            $this->namedApprovers(),
        );
    }

    private function stageTally(ApprovalRequestStage $stage): DecisionTally
    {
        return $this->tally(
            $stage->decisions()->get(),
            $stage->rule,
            $stage->required_approvers ?? 0,
            $stage->quorum,
            $stage->namedApprovers(),
        );
    }

    /**
     * Tally a decision set: approvals and rejections by headcount and by weight, and
     * who is still to decide.
     *
     * With named approvers, the outstanding ones are those without a decision, and the
     * weight they could still add is the weight each carried when the request opened.
     * Without names only a headcount is known; each outstanding slot counts as weight 1,
     * except under the Weighted rule, where an unnamed approver's weight is unknowable.
     *
     * @param  Collection<int, Approval>  $decisions
     * @param  list<NamedApprover>  $named
     */
    private function tally(Collection $decisions, ApprovalRule $rule, int $required, ?int $quorum, array $named): DecisionTally
    {
        // A decision past its expiry stops counting at once, before the sweep lapses it.
        $decided = $decisions->filter(
            static fn (Approval $decision): bool => ($decision->status === ApprovalStatus::Approved
                || $decision->status === ApprovalStatus::Rejected)
                && $decision->isInForce(),
        );

        $approved = $decided->where('status', ApprovalStatus::Approved);
        $rejected = $decided->where('status', ApprovalStatus::Rejected);

        if ($named === []) {
            $outstandingCount = max(0, $required - $decided->count());
            $outstandingWeight = $rule === ApprovalRule::Weighted ? null : $outstandingCount;
        } else {
            $outstanding = array_filter(
                $named,
                static fn (NamedApprover $approver): bool => ! $decided->contains(
                    static fn (Approval $decision): bool => $approver->isActorOf($decision),
                ),
            );

            $outstandingCount = count($outstanding);
            $outstandingWeight = array_sum(array_map(static fn (NamedApprover $approver): int => $approver->weight, $outstanding));
        }

        return new DecisionTally(
            approvedCount: $approved->count(),
            rejectedCount: $rejected->count(),
            approvedWeight: (int) $approved->sum('weight'),
            rejectedWeight: (int) $rejected->sum('weight'),
            required: $required,
            quorum: $quorum,
            outstandingCount: $outstandingCount,
            outstandingWeight: $outstandingWeight,
        );
    }

    /**
     * Move the request from pending to its outcome and announce it — only if it is still
     * pending. Two writers closing it at once (two decisions resolving it, or a decision
     * and a host's close()) each hold their own copy of the request; the conditional
     * update lets exactly one of them finalize it, so it resolves (and fires its events)
     * once.
     */
    private function finalize(ApprovalStatus $outcome): bool
    {
        if (! $this->claimFinal($outcome)) {
            return false;
        }

        $this->announceFinal();

        return true;
    }

    /**
     * The status half of finalizing: move the request from pending to `$outcome` with a
     * conditional update and read it back, announcing nothing. Lets a caller holding the
     * round's row lock settle it inside its transaction and announce it once committed.
     *
     * @internal
     *
     * @return bool whether this call moved it
     */
    public function claimFinal(ApprovalStatus $outcome): bool
    {
        $claimed = $this->newQuery()
            ->whereKey($this->getKey())
            ->where('status', ApprovalStatus::Pending->value)
            ->update(['status' => $outcome->value, 'resolved_at' => CarbonImmutable::now()]) === 1;

        $this->refresh();

        return $claimed;
    }

    /**
     * The announcing half of finalizing, run once after claimFinal() moved the request:
     * its outstanding asks are retired (the round takes no more decisions, so a listener
     * never sees a resolved request still waiting on someone), then
     * ApprovalRequestResolved and ApprovalStatusChanged (pending → its status) fire.
     *
     * @internal
     */
    public function announceFinal(): void
    {
        $this->retireOutstandingAsks($this->decisions()->getQuery());

        ApprovalRequestResolved::dispatch($this);
        ApprovalStatusChanged::dispatch($this, ApprovalStatus::Pending, $this->status);
    }

    /**
     * Withdraw the asks still outstanding in a round that takes no more decisions (the
     * request resolved, or the stage they belong to settled), firing ApprovalCancelled
     * and ApprovalStatusChanged (pending → cancelled) for each. Left live, they would
     * keep showing as pending, and the asked actor could neither answer nor withdraw them.
     *
     * @param  Builder<Approval>  $decisions
     */
    private function retireOutstandingAsks(Builder $decisions): void
    {
        $asks = $decisions->where('status', ApprovalStatus::Pending)->where('live', true)->get();

        foreach ($asks as $ask) {
            $ask->cancel();

            ApprovalCancelled::dispatch($ask);
            ApprovalStatusChanged::dispatch($ask, ApprovalStatus::Pending, ApprovalStatus::Cancelled);
        }
    }

    /**
     * A snapshot of how far the request has progressed. A request past its expiry reads
     * as expired, as `Approvals::status()` reports it, even before the sweep lapses it.
     */
    public function approvalProgress(): ApprovalProgress
    {
        if ($this->staged) {
            return $this->stagedProgress();
        }

        $tally = $this->flatTally();

        return new ApprovalProgress(
            status: $this->reportedStatus(),
            approved: $this->rule->isWeighted() ? $tally->approvedWeight : $tally->approvedCount,
            rejected: $this->rule->isWeighted() ? $tally->rejectedWeight : $tally->rejectedCount,
            required: $this->required_approvers ?? 0,
            threshold: $this->quorum,
            currentStage: null,
            totalStages: 0,
            clearedStages: 0,
        );
    }

    private function stagedProgress(): ApprovalProgress
    {
        /** @var Collection<int, ApprovalRequestStage> $stages */
        $stages = $this->stages()->get();

        $cleared = $stages->where('status', ApprovalStatus::Approved)->count();
        $current = $this->currentStage();

        $approvals = 0;
        $rejections = 0;
        $required = 0;
        $threshold = null;

        if ($current instanceof ApprovalRequestStage) {
            $tally = $this->stageTally($current);
            $approvals = $current->rule->isWeighted() ? $tally->approvedWeight : $tally->approvedCount;
            $rejections = $current->rule->isWeighted() ? $tally->rejectedWeight : $tally->rejectedCount;
            $required = $current->required_approvers ?? 0;
            $threshold = $current->quorum;
        }

        return new ApprovalProgress(
            status: $this->reportedStatus(),
            approved: $approvals,
            rejected: $rejections,
            required: $required,
            threshold: $threshold,
            currentStage: $current?->position,
            totalStages: $stages->count(),
            clearedStages: $cleared,
        );
    }

    private function reportedStatus(): ApprovalStatus
    {
        return $this->isOverdue() ? ApprovalStatus::Expired : $this->status;
    }

    protected static function newFactory(): ApprovalRequestFactory
    {
        return ApprovalRequestFactory::new();
    }
}
