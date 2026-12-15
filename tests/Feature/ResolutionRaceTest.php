<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use RoundlyConsulting\Approvals\Actions\ExpireApprovalsAction;
use RoundlyConsulting\Approvals\DataTransferObjects\StageDefinition;
use RoundlyConsulting\Approvals\Enums\ApprovalRule;
use RoundlyConsulting\Approvals\Enums\ApprovalStatus;
use RoundlyConsulting\Approvals\Events\ApprovalExpired;
use RoundlyConsulting\Approvals\Events\ApprovalRequestResolved;
use RoundlyConsulting\Approvals\Events\ApprovalStageCleared;
use RoundlyConsulting\Approvals\Events\ApprovalStatusChanged;
use RoundlyConsulting\Approvals\Facades\Approvals;
use RoundlyConsulting\Approvals\Models\Approval;
use RoundlyConsulting\Approvals\Models\ApprovalRequest;
use RoundlyConsulting\Approvals\Tests\Fixtures\ApprovesFirstResolver;
use RoundlyConsulting\Approvals\Tests\ReleaseTestModel;
use RoundlyConsulting\Approvals\Tests\ReviewerTestModel;

/**
 * Two decisions landing at once each resolve the request from their own in-memory copy.
 * Only the first may finalize it: the second used to finalize it again, firing
 * ApprovalRequestResolved twice and rewriting resolved_at.
 */
afterEach(fn () => CarbonImmutable::setTestNow());

it('finalizes a request once when a stale copy resolves it again', function (): void {
    CarbonImmutable::setTestNow('2026-09-28 12:00:00');

    $release = ReleaseTestModel::create();
    [$a, $b] = [ReviewerTestModel::create(), ReviewerTestModel::create()];

    $request = $release->requestApproval([$a, $b], ApprovalRule::Any);

    // The other process loaded the request before this decision resolved it.
    $stale = ApprovalRequest::query()->findOrFail($request->getKey());

    Event::fake([ApprovalRequestResolved::class, ApprovalStatusChanged::class]);

    $a->approve($release);

    CarbonImmutable::setTestNow('2026-09-28 12:05:00');

    $stale->resolve();

    Event::assertDispatchedTimes(ApprovalRequestResolved::class, 1);

    expect(Event::dispatched(
        ApprovalStatusChanged::class,
        fn (ApprovalStatusChanged $event): bool => $event->subject instanceof ApprovalRequest,
    ))->toHaveCount(1)
        ->and($stale->status)->toBe(ApprovalStatus::Approved)
        ->and($request->fresh()?->resolved_at?->toDateTimeString())->toBe('2026-09-28 12:00:00');
});

it('settles a stage once when two copies settle it', function (): void {
    $release = ReleaseTestModel::create();
    $eng = ReviewerTestModel::create();

    $request = $release->requestStagedApproval([
        new StageDefinition([$eng], ApprovalRule::Any, name: 'engineering'),
        new StageDefinition([ReviewerTestModel::create()], ApprovalRule::Any, name: 'product'),
    ]);

    $stage = $request->currentStage();
    $copy = $stage?->fresh();

    expect($stage?->settle(ApprovalStatus::Approved))->toBeTrue()
        ->and($copy?->settle(ApprovalStatus::Approved))->toBeFalse()
        ->and($copy?->status)->toBe(ApprovalStatus::Approved);
});

it('clears a stage once when a stale request copy resolves it again', function (): void {
    $release = ReleaseTestModel::create();
    $eng = ReviewerTestModel::create();

    $request = $release->requestStagedApproval([
        new StageDefinition([$eng], ApprovalRule::Any, name: 'engineering'),
        new StageDefinition([ReviewerTestModel::create()], ApprovalRule::Any, name: 'product'),
    ]);

    $stale = ApprovalRequest::query()->findOrFail($request->getKey());

    Event::fake([ApprovalStageCleared::class]);

    $eng->approve($release);
    $stale->resolve();

    Event::assertDispatchedTimes(ApprovalStageCleared::class, 1);
});

// 2026-12-15 chat review (Rust twin): a decision whose stage settled between choosing it and
// writing was stored in the settled stage, so the stage now open kept waiting for it.
it('never lands a decision in a stage that settled meanwhile', function (): void {
    $release = ReleaseTestModel::create();
    [$a, $b, $c] = [ReviewerTestModel::create(), ReviewerTestModel::create(), ReviewerTestModel::create()];

    $release->requestStagedApproval([
        new StageDefinition([$a, $b], ApprovalRule::Any),
        new StageDefinition([$a, $c], ApprovalRule::Unanimous),
    ]);

    config()->set('approvals.exclusions.resolver', ApprovesFirstResolver::class);
    ApprovesFirstResolver::$other = $b;

    // B's approval settles stage one and opens stage two while A's decision is under way.
    $decision = $a->approve($release);

    $second = $release->currentStage();

    expect($second?->position)->toBe(2)
        ->and($decision->approval_request_stage_id)->toBe($second?->getKey());

    $c->approve($release);

    expect($release->currentApprovalStatus())->toBe(ApprovalStatus::Approved);
});

it('lapses a decision its actor changed during the sweep only once', function (): void {
    CarbonImmutable::setTestNow('2026-12-15 12:00:00');

    $release = ReleaseTestModel::create();
    [$ada, $bob] = [ReviewerTestModel::create(), ReviewerTestModel::create()];

    Approvals::for($release)->as($ada)->expiresIn(60)->approve();
    $bobs = Approvals::for($release)->as($bob)->expiresIn(60)->approve();

    CarbonImmutable::setTestNow('2026-12-15 12:05:00');

    $expired = [];
    $reapproved = false;
    Event::listen(ApprovalExpired::class, function (ApprovalExpired $event) use (&$expired, &$reapproved, $bob, $release): void {
        $expired[] = $event->approval->getKey();

        // Expiring ada's decision has bob approve again, which lapses his overdue one first.
        if (! $reapproved) {
            $reapproved = true;
            $bob->approve($release);
        }
    });

    $swept = app(ExpireApprovalsAction::class)->execute();

    expect(array_count_values($expired)[$bobs->getKey()] ?? 0)->toBe(1)
        ->and($swept)->toBe(1);
});

it('never withdraws an approval superseded after the toggle read it', function (): void {
    $release = ReleaseTestModel::create();
    $ada = ReviewerTestModel::create();

    $approved = $ada->approve($release);

    $changes = [];
    Event::listen(ApprovalStatusChanged::class, function (ApprovalStatusChanged $event) use (&$changes): void {
        if ($event->subject instanceof Approval) {
            $changes[] = [$event->subject->getKey(), $event->from];
        }
    });

    // The toggle reads ada's approval twice (the overdue check, then the one it withdraws):
    // the second read has her reject first.
    $reads = 0;
    Approval::retrieved(function (Approval $approval) use (&$reads, $ada, $release, $approved): void {
        if ($approval->is($approved) && ++$reads === 2) {
            $ada->reject($release);
        }
    });

    $ada->toggleApproval($release);

    $left = array_filter($changes, fn (array $change): bool => $change[0] === $approved->getKey() && $change[1] === ApprovalStatus::Approved);

    expect($left)->toHaveCount(1);
});
