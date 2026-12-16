# Changelog

All notable changes to `approvals-for-laravel` are documented in this file. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## Unreleased

## 2.4.1 - 2026-12-16

### Fixed

- A decision never lands in a stage that settled while it was being written: the write re-checks
  its stage under the round lock and the decision is worked out again for the stage open now;
  `resolve()` tallies and closes under the same lock.
- The expiry sweep lapses a decision only while it is still as read (one conditional update): a
  decision its actor re-decided meanwhile is no longer lapsed, announced and counted again.
- A toggle re-reads the approval it withdraws under a row lock: one superseded meanwhile is no
  longer cancelled, trashed and announced again; the toggle approves instead.

## 2.4.0 - 2026-11-23

**Upgrade note:** scoped delegations need the new migration `0010_add_scope_to_approval_delegations_table`
(`php artisan vendor:publish --tag="approvals-migrations"` then `php artisan migrate`). It only adds a nullable
`scope` morph (`scope_type`, `scope_id`, in the configured key type) and an index to `approval_delegations`; every
existing delegation stays valid everywhere. Until it runs, delegations keep working: the package reads and writes
the columns only once you scope a delegation or configure `approvals.delegations.scope_resolver`.

### Added

- Scoped delegations: limit a delegation to one context (a team, a tenant) with
  `Approvals::delegations($boss)->to($deputy)->within($team)->grant()` or
  `$boss->delegateApprovalsTo($deputy, scope: $team)`. A delegation without a scope keeps counting everywhere.
- `approvals.delegations.scope_resolver`: a `ResolvesDelegationScope` class (`scopeOf(ApprovalRequest $round): ?Model`)
  that places each round in a context. A round then counts the unscoped delegations plus those limited to its
  context (only the unscoped ones when the resolver returns null), when deciding, withdrawing, and re-checking
  the threshold; an out-of-scope delegate is refused with `UnauthorizedApprovalException`. Without a resolver
  nothing changes.
- `Approvals::delegationFor($delegate, ?$at, ?$scope)` and `Approvals::delegations($boss)->active(?$at, ?$scope)`
  take an optional scope. `ApprovalDelegation` gains the `scope()` relation, `isScoped()`, `countsWithin()` and the
  `within(?Model)` query scope; its factory a `scoped($scope)` state.
- `ApprovalRoundOpened`, fired once per round that opens, flat or staged, from `request()` or `workflow()`, after
  the surrounding transaction commits. It carries the round (`$round`, with `subject()`), the models asked to
  decide now (`$approvers`: the round's, or the first stage's) and, for a staged round, the first stage
  (`$stage`). A staged round fires it before its first `ApprovalStageOpened`. Advancing a stage and replacing
  approvers do not fire it.
- `Approvals::fake()`: `assertRoundOpened(?Closure)` / `assertNoRoundsOpened()`, `assertDelegatedWithin($delegator,
  $scope, ?$to)`, and the delegation's `scope` in the recorded context.

### Changed

- A staged round and its stages are now written in one transaction, and the first `ApprovalStageOpened` waits
  for the surrounding commit when one is open (outside a transaction it still fires at once).

## 2.3.0 - 2026-11-16

**Upgrade note:** single-use confirmations need the new migration `0009_create_approval_confirmations_table`
(`php artisan vendor:publish --tag="approvals-migrations"` then `php artisan migrate`). It creates one table and
changes no existing one. Until it runs, everything else works as before, `approvals:expire` included.

### Added

- Single-use confirmations: one named person confirms one exact action, bound to its payload hash, once, before
  it expires. `Approvals::confirmation($subject)->payload($hash)->by($person)->expiresIn($interval)->request()`
  asks for one (`singleUse()` is accepted as a marker: every confirmation is single use).
  `Approvals::confirm($confirmation, $person, $hash)` succeeds only for the named person and the matching hash
  (compared with `hash_equals`) while it is pending and unexpired, and uses it up with one conditional update,
  so of two concurrent confirms exactly one succeeds. `Approvals::decline($confirmation, $person, ?$reason)`
  declines it the same way.
- `ConfirmationRefusedException` with a typed `ConfirmationRefusal` and `errorCode()`: `mismatch`, `used`,
  `expired`, `not_the_person` and `declined`, each with an English and a Slovak message
  (`approvals::confirmations.refused.*`, publishable with `--tag=approvals-translations`).
  `InvalidConfirmationException` for a confirmation that cannot be asked for.
- `ApprovalConfirmationRequested`, `ApprovalConfirmationConfirmed`, `ApprovalConfirmationDeclined` and
  `ApprovalConfirmationExpired` events.
- `Approvals::pendingConfirmationsFor($person)` and `Approvals::confirmationsFor($subject)` (plus the
  `pending()`, `pendingFor()`, `forSubject()` and `overdue()` scopes on `ApprovalConfirmation`). A confirmation
  past its expiry reads as expired at once; `Approvals::expireConfirmations()` and
  `approvals:expire-confirmations` lapse such confirmations and fire `ApprovalConfirmationExpired`.
- `approvals.confirmation_model` (swappable `ApprovalConfirmation`, with a factory) and
  `approvals.confirmations.expiry` (default 900 seconds, `APPROVALS_CONFIRMATION_EXPIRY`; null never expires).
- `Approvals::fake()`: `assertConfirmationRequested()` / `assertNoConfirmationsRequested()`,
  `assertConfirmed()` / `assertNothingConfirmed()`, `assertDeclined()` / `assertNothingDeclined()`,
  `assertConfirmationsExpired()` / `assertNoConfirmationsExpired()`, and the `ApprovalOperation` cases
  `RequestConfirmation`, `Confirm`, `Decline` and `ExpireConfirmations`.

## 2.2.0 - 2026-11-09

**Upgrade note:** the new guards need the new migration `0008_add_decision_guards_to_approvals_tables`
(`php artisan vendor:publish --tag="approvals-migrations"` then `php artisan migrate`). It only adds
nullable columns. Until it runs, everything else keeps working: the package writes those columns
only when a guard is in use (an exclusion list, or a subject that provides a fingerprint).

### Added

- Exclude actors from deciding. `Approvals::request($subject)->excluding([$requester])` excludes them
  from one round (also after `workflow()`), and `approvals.exclusions.resolver` names a
  `ResolvesExcludedApprovers` class that excludes actors app-wide (an approvable's author, say). An
  excluded actor can neither decide nor be asked, cannot act as a delegate, and no delegate can
  decide for it (`UnauthorizedApprovalException`). Naming one as an approver is refused.
- `ProvidesApprovalFingerprint`: a subject that implements it has its fingerprint stored on each
  round when it opens and on each decision, so every decision records the version it was made on.
  `Approvals::subjectChanged($subject)` tells whether the open round's subject changed, and
  `Approvals::for($subject)->voidIfChanged()` voids such rounds (closed as cancelled, then
  `ApprovalRequestVoided`). `approvals.fingerprint.on_change` (`ignore` by default, `refuse`,
  `void`) refuses decisions on a changed subject with `ChangedApprovalSubjectException`, and voids
  the round under `void`.
- `Approvals::for($subject)->replaceFlatApprovers($approvers)` replaces the pending approvers of a
  flat round in place, as `replaceApprovers()` does for a stage.
- `Approvals::for($subject)->recheckThreshold(?$closeAs)` tells whether the open round can still
  reach its threshold with the approvers who can still decide (not deleted, not excluded, passing
  the decision gate or delegating to someone who does), as a `ThresholdVerdict`. With
  `ApprovalStatus::Cancelled` or `Rejected` it closes an unreachable round and fires
  `ApprovalThresholdUnreachable`.
- `ApprovalApproversReplaced` fires for every replacement, flat or staged, with the approvers added
  and removed.
- `Approvals::fake()`: `assertVoided()` / `assertNothingVoided()`, `assertRechecked()` /
  `assertNothingRechecked()`, and the `ApprovalOperation::Void` and `Recheck` cases.

### Changed

- The guards above take the round's row lock, as decisions and stage replacements do, so a decision
  racing a flat replacement, a void or a closing re-check is refused instead of recorded.

### Planned for the next major

- `approvals.fingerprint.on_change` defaults to `refuse`, so a subject that provides a fingerprint
  never takes a decision on a version its round did not open on.

## 2.1.0 - 2026-11-08

### Added

- `Approvals::for($subject)->within($round)->replaceApprovers($stage, $approvers)` hands the open stage of a staged
  round to other approvers in place. Decisions already made on the stage keep counting, and the round keeps its
  absolute expiry. The replaced approvers' outstanding asks are withdrawn. `ApprovalStageOpened` fires for the stage
  again, and the round never resolves on the way (no `ApprovalRequestResolved`). An empty list is refused, and so
  are an approver who already decided, a closed, overdue or flat round, an unknown or not-open stage, and a list under
  which the stage could never resolve or would settle at once. Without `within()` it uses the subject's open round.
  It writes under the round's row lock, so a decision still in flight from a replaced approver (or its delegate) is
  refused with `UnauthorizedApprovalException` rather than recorded.
- `Approvals::fake()` records replacements: `assertApproversReplaced($subject, ?$stage)` and `assertNothingReplaced()`,
  and the `ApprovalOperation::Replace` case.

### Changed

- Maintenance: the PHP 8.6 test job resolves Laravel 13.32 or newer.

## 2.0.0 - 2026-11-07

### Changed

- **Breaking:** requires Laravel 13; Laravel 12 is no longer supported. Upgrade the application to Laravel 13 before updating.
- Requires the 2.x releases of the Roundly packages it builds on (their Laravel 13 releases).
- Maintenance: tested on PHP 8.4, 8.5 and 8.6; the test suite runs on Pest 5.

## 1.2.5 - 2026-10-17

### Fixed

- Factories build the configured model when a host swaps it.

## 1.2.4 - 2026-10-11

### Changed

- Maintenance: requires the latest roundly packages — package-toolkit `^1.3.0`, enums `^1.1.0`; dev:
  testing `^1.2.1`.

## 1.2.3 - 2026-10-10

**Upgrade note:** more settings that used to be dropped silently are now refused. `reject()`
after `expiresIn()` / `expiringAt()`, `cancel()` after `weight()` or an expiry, and `close()`
after `as()`, `weight()` or an expiry throw `InvalidApprovalRequestException` and record nothing,
so code that used to run silently gets an exception. The setting was never applied, so drop it.
An answer to an ask without a reason of its own no longer inherits the ask's reason: pass
`because()` to the `approve()` or `reject()` if you want one.

### Fixed

- An answer to an ask no longer takes the asker's reason. `approve()` or `reject()` without a
  reason of its own used to keep the ask's (an approval read "Please review…"); it now records
  no reason, and one given with `because()` replaces the ask's as before. The same holds for
  `toggle()` answering an ask, the `GivesApprovals` trait and `Approval::approve()` /
  `Approval::reject()` called directly. Withdrawals are unchanged: `cancel()` or toggling off
  without a reason, a superseded decision and an ask retired when its round closes keep the
  decision's own reason, and repeating a decision the actor already holds changes nothing.
- `reject()` dropped `expiresIn()` / `expiringAt()` silently. A rejection has no expiry, so
  `reject()` now throws `InvalidApprovalRequestException` when one was set, and records nothing.
  `because()`, `weight()` and `within()` still apply, and a bare `reject()` works as before.
- `cancel()` dropped `weight()` and `expiresIn()` / `expiringAt()` silently. A withdrawal records
  no decision, so `cancel()` now throws `InvalidApprovalRequestException` when either was set, and
  withdraws nothing. `because()` and `within()` still apply, and a bare `cancel()` works as
  before.
- `close()` dropped `as()`, `weight()` and `expiresIn()` / `expiringAt()` silently. Closing a round
  records no decision and involves no actor (no authorization gate runs), so `close()` now throws
  `InvalidApprovalRequestException` when any of them was set, and leaves the round open. A bare
  `close()`, or one pinned with `within()`, works as before. `Approvals::fake()` refuses all of
  these the same way and records nothing. Toggling off still ignores `weight()` and the expiry,
  as documented.

## 1.2.2 - 2026-10-10

**Upgrade note:** two settings that used to be dropped silently are now refused. `ask()` after
`weight()`, and `close()` after `because()`, throw `InvalidApprovalRequestException` and record
nothing, so code that used to run silently gets an exception. The setting was always ignored, so
pass it where it has a place (the weight on the `approve()` or `reject()` that answers the ask),
or drop it (`close()` keeps no reason). `toggle()` pinned with `within()` to a closed round, or to
a round of another subject, now throws the way `approve()` does instead of toggling the subject's
open round.

### Fixed

- `toggle()` now honours `within()`. Pinned to a closed round,
  `Approvals::for($subject)->as($user)->within($round)->toggle()` used to approve the subject's
  open later round, or withdraw the approval held there, instead of throwing. It now throws
  `ClosedApprovalRequestException`, as `approve()` does. A pinned open round is the one toggled,
  and a round of another subject throws `InvalidApprovalRequestException`. `toggle()` also
  dropped `because()`, `weight()` and `expiresIn()` / `expiringAt()` silently: toggling on now
  records them on the approval, as `approve()` does, and toggling off records `because()` as the
  withdrawal's reason, as `cancel()` does. A bare `toggle()` works as before.
  `ToggleApprovalAction::execute()` takes the `DecisionData` and the request to pin as optional
  third and fourth arguments.
- `ask()` dropped `because()` silently: it now records the reason on the pending decision, next
  to the reply-by expiry it already took. An answer without a reason of its own keeps it. A bare
  `ask()` works as before.
- `ask()` dropped `weight()` silently. A pending decision counts towards no threshold, and the
  answer resolves its own weight, so `ask()` now throws `InvalidApprovalRequestException` when
  `weight()` was set, and records nothing. Set `weight()` on the `approve()` or `reject()` that
  answers the ask.
- `close()` dropped `because()` silently. A round has nowhere to keep a reason, so
  `Approvals::for($subject)->because($reason)->close()` now throws
  `InvalidApprovalRequestException` and leaves the round open. A bare `close()`, or
  `because(null)`, works as before.
- `Approvals::fake()` records each decision's `weight()` and expiry as well: a decision's
  `RecordedApprovalOperation::$context` gains `weight` and `expires_at` (`null` when not set),
  next to `reason`.

## 1.2.1 - 2026-10-10

**Security:** upgrade if you open approval rounds from a workflow preset. A round opened with
`from()` before `workflow()` lost its named approvers, so under a preset rule that needs no names
any approver could decide it. That call now throws `InvalidApprovalRequestException` instead of
opening the round: code that used to run silently gets an exception. Pass the approvers to
`open($approvers)` and drop the rule, `stages()` and `continueOnRejection()` calls, which the
preset defines. Rounds opened that way before this release still have no named approvers; review
any that are open.

### Fixed

- Named approvers can no longer be lost on the way into a workflow preset.
  `Approvals::request($subject)->from([$cfo])->workflow('payout')->open()` used to drop `from()`
  silently and open the round with no named approvers; under a preset rule that needs no names,
  any approver could then decide it. `workflow()` dropped the rule (`rule()`, `any()`,
  `quorum()`, `weighted()`), `stages()` and `continueOnRejection()` the same way. It now throws
  `InvalidApprovalRequestException` naming each of those settings made before it, because the
  preset defines them; pass the approvers to `open($approvers)` instead. A bare `workflow()`, or
  one after `expiresIn()` / `expiringAt()`, works as before.

## 1.2.0 - 2026-10-10

### Added

- A round opened from a workflow preset can take its own deadline:
  `Approvals::request($subject)->workflow('payout')->expiresIn(3600)->open($approvers)`, or
  `->expiringAt($at)`. It replaces the preset's `expiry` for that round. A staged preset's round
  gets one deadline for all its stages, the way the preset's own `expiry` works. Without one, the
  round keeps the preset's `expiry`, as before. `OpenWorkflowRequestAction::execute()` takes the
  deadline as an optional fourth argument.

### Fixed

- `Approvals::request($subject)->expiresIn(...)->workflow('payout')->open()` (or `->expiringAt()`)
  no longer drops the expiry. It used to open the round with the preset's own `expiry`, or with no
  deadline at all; the round now gets the expiry you set.

## 1.1.1 - 2026-10-10

If `php artisan migrate` failed for you on MySQL 8 with SQLSTATE 1071, follow the recovery steps
in the [installation docs](https://roundly-consulting.com/open-source/docs/approvals-for-laravel/installation):
republish the migrations with `--force`, drop the empty `approvals` table the failed run left
behind, then migrate.

### Changed

- Maintenance: CI also runs the test suite against MySQL 8, alongside SQLite and PostgreSQL.

### Fixed

- `php artisan migrate` now runs on MySQL 8 with utf8mb4. The `0001_create_approvals_table`
  migration failed there with SQLSTATE 1071, because its `approvals_actor_approvable_status_index`
  came to 3076 bytes, over MySQL's 3072-byte index limit. The index now covers `actor_id`,
  `actor_type`, `approvable_id` and `approvable_type` (`status` keeps its own index). `0001` is
  fixed in place, since no utf8mb4 MySQL install could have run it. An install that already ran it
  (PostgreSQL, or MySQL on utf8mb3) keeps its index and needs nothing. On MySQL, republish the
  migrations with `--force`, drop the empty `approvals` table the failed run left behind, and
  migrate.

## 1.1.0 - 2026-10-10

### Added

- `Approvals::for($subject)->close()` closes a subject's open approval round from outside, for a
  host that cancels or expires the subject itself. It closes as cancelled by default, or pass
  `ApprovalStatus::Expired`; `->within($request)` closes only that round. The round closes the way
  the engine closes one it resolves: its outstanding asks are cancelled (`ApprovalCancelled` and
  `ApprovalStatusChanged` pending → cancelled for each), then `ApprovalRequestResolved` and
  `ApprovalStatusChanged` fire for the round. A round that is already closed, or that a decision
  resolved first, is left alone and nothing fires. A round past its expiry closes as expired. It
  returns the number of rounds it closed, and any other outcome throws
  `InvalidStatusTransitionException`. The same operation is available as
  `CloseApprovalRequestAction`.
- `Approvals::fake()` records closes as `ApprovalOperation::Close`, with `assertClosed($subject,
  ?$outcome)` and `assertNothingClosed()`. If you `match` over `ApprovalOperation` without a
  default arm, add the new case.

## 1.0.1 - 2026-10-05

### Changed

- New migration `0007_change_approval_request_id_to_bigint`. To upgrade, publish it
  (`php artisan vendor:publish --tag=approvals-migrations`; the migrations you already published
  stay as they are) and run `php artisan migrate`. It only acts on PostgreSQL with `key_type`
  `uuid`; anywhere else it does nothing.
- Opening a request or stage that could never be approved now throws
  `InvalidApprovalRequestException`: a request without named approvers under the default
  `unanimous` rule, `quorum` / `weighted` with neither a quorum nor `requiredApprovers`, or
  `requiredApprovers: 0`. Before, such a request opened and never resolved. To open one without
  names, use `->any()`, `->quorum(n)` or `requiredApprovers: n`.
- Toggling an approval off now also dispatches `ApprovalCancelled`, as `cancel()` does, and a
  retired ask dispatches it too. If you listen to both `ApprovalCancelled` and `ApprovalToggled`,
  check that a toggle-off is not handled twice.
- `ApprovalDelegation::revoke($at)` with a moment in the future now throws
  `InvalidDelegationException`. A revocation takes effect at once and cannot be scheduled; give
  the delegation an end date (`->until()`) instead.
- Documentation: the README banner loads from an absolute URL, so it also shows on Packagist.
- Maintenance: the `composer.json` `homepage` and `support.docs` point at the documentation site.

### Fixed

- Rejecting an ask no longer keeps the ask's reply-by deadline. Before, once that deadline passed
  the rejection stopped counting, and every later approve, reject, toggle or ask by that actor on
  the model failed with `InvalidStatusTransitionException`. Slots already stuck this way free
  themselves on the actor's next decision.
- PostgreSQL with `key_type` `uuid`: every decision on a request failed, because
  `approvals.approval_request_id` was a uuid column pointing at the bigint `approval_requests.id`.
  A new migration turns it into a bigint. See **Changed**.
- When a request resolves (approved, rejected or expired), the asks still outstanding in it are
  cancelled, and so are a stage's asks when the stage settles. Before, they stayed pending forever,
  and the asked actor could neither answer nor withdraw them.
- `currentStage()` (facade, trait and model) and `progress()->currentStage` return `null` once a
  staged request is closed or past its expiry. Before, they reported a stage of a finished request.
- Withdrawing a decision (`cancel()` / `cancelApproval()`) on a staged request only reaches the
  open stage. Before, it could cancel a decision of a stage that had already settled.
- `progress()` / `approvalProgress()` report `expired` for a request past its expiry, as
  `status()` already did.

### Security

- A delegate whose delegation was revoked or has ended could still withdraw the decisions it had
  made for the delegator. It no longer can; only the delegator can withdraw them now.

## 1.0.0 - 2026-10-03

Initial public release.

### Added

- Approvals between any two Eloquent models: an actor (user, team, service account) approves,
  rejects, requests or cancels a decision on any approvable model, with an optional reason.
- One public API in three layers: the `Approvals` facade, the injectable `ApprovalsManager`
  behind it, and the action classes it runs. `Approvals::for($model)->as($actor)` decides
  (`approve/reject/ask/cancel/toggle`, `within($request)`, `weight()`, reads `isApproved()`,
  `isRejected()`, `hasPending()`); `Approvals::request($subject)` opens flat, staged or
  workflow requests (`from/rule/any/quorum/weighted/stages/continueOnRejection/expiresIn/
  expiringAt/workflow`, terminal `open()`); `status()`, `progress()`, `currentStage()`,
  `preset()`; `delegations($boss)->to()->…->grant()`, `->revoke()`, `->active()`,
  `delegationFor()`; `expire()`.
- `Approvals::fake()` — a recording, still-performing `ApprovalsFake` (a manager subtype, so
  injected managers get it too) with `assertApproved/Rejected/Asked/Cancelled/Toggled/Opened/
  Delegated/Revoked/Expired` and an `assertNothing*` for each, covering calls made through the
  model traits.
- `OpenApprovalRequestAction` for flat requests (`RequiresApproval::requestApproval()` now
  delegates to it through the manager).
- The `GivesApprovals` / `HasApprovals` / `RequiresApproval` traits with helpers such as
  `approve()`, `reject()`, `hasApproved()` and `pendingApprovals()`; every state change goes
  through the manager.
- Explicit decision statuses (`pending`, `approved`, `rejected`, `cancelled`, `expired`) and
  optional expiry, swept by `Approvals::expire()` or the `approvals:expire` command.
- Multi-approver requests that resolve automatically under an `ApprovalRule`: unanimous, quorum,
  any-one or weighted thresholds.
- Sequential, staged approval pipelines with `requestStagedApproval()` and `approvalProgress()`.
- Time-boxed delegation of approval authority (`Approvals::delegations($boss)->to($deputy)`,
  `delegateApprovalsTo($deputy, from:, until:)`).
- Named workflow presets from config (`Approvals::request($x)->workflow('payout')->open()`).
- Gate-based authorisation of who may decide.
- Blade directives `@approved`, `@rejected` and `@pendingApproval`.
- Events for every transition, plus one umbrella `ApprovalStatusChanged` event.
- Pest expectations (`toBeApproved()`, `toBePendingApproval()`, `toBeRejected()`) and the
  `InteractsWithApprovals` test helpers.

### Changed

- The manager moved from `Support\ApprovalManager` to `RoundlyConsulting\Approvals\ApprovalsManager`
  and is no longer `final` (the fake extends it).
- `PendingApproval::request()` is now `ask()`; `PendingApproval::workflow()` moved to
  `Approvals::request($subject)->workflow($name)`, whose terminal is `open()` (was `request()`).
- `Approvals::delegate($from, $to)` is replaced by `Approvals::delegations($from)->to($to)`, and
  the builder's terminal is `grant()` (`save()` and `delegation()` are gone).
- `GivesApprovals::delegateApprovalsTo($delegate, ?$from, ?$until)` now grants immediately and
  returns the `ApprovalDelegation` instead of a builder.
- `RequiresApproval::requestStagedApproval()` accepts an optional `$expiresAt`.
- A decision pinned to a request (`within()`, or the actions' `$request` argument) whose subject
  is not the approvable throws `InvalidApprovalRequestException`.
- The actor-side relation of `GivesApprovals` is `givenApprovals()` (was `approvals()`), so one
  model can use both `GivesApprovals` and `HasApprovals`.
- The `approvals.default_status` config key is gone: a toggle always approves.
- `approvals:expire` / `Approvals::expire()` also lapse overdue approvals and requests, and
  return the number of decisions and requests lapsed. `Approvals::expire(subjectType: X::class)`
  (and `ExpireApprovalsAction::execute($now, $subjectType)`) lapses only decisions on that type
  of approvable and requests for that type of subject; the fake's `assertExpired()` takes the
  same `$subjectType`.
- A decision pinned to an expired request throws `ClosedApprovalRequestException` (was
  `InvalidApprovalRequestException`).

### Fixed

- A request's approvers are stored (per request, and per stage) and enforced: an actor it does
  not name — and who is not the delegate of one it names — gets `UnauthorizedApprovalException`
  from approve, reject, toggle and ask. Requests opened without named approvers still accept
  any approver.
- An actor holds one live decision per request, stage or standalone slot, guarded by a unique
  index: concurrent approvals by one actor count once, changing your mind withdraws the earlier
  decision, and approving an earlier request no longer blocks approving the next one or a later
  stage.
- Weighted and quorum requests compare their threshold in approver weight, so a light approver
  deciding first no longer rejects the request; unreachable thresholds are refused at open.
- A resolving request (and each stage) is finalized with a conditional update, so concurrent
  decisions resolve it once.
- Decision and request expiry is enforced: approvals and requests stop counting once their
  expiry passes and the sweep lapses them; `approvals.expiry.default` is applied.
- Every decision path (toggle, ask and cancel included) goes through the authorization gate,
  and `APPROVALS_AUTHORIZATION=1` / `yes` / `on` enable it.
- Revoking delegations also revokes scheduled (future) ones; a delegate can withdraw what it
  decided on the delegator's behalf; a toggle over a held rejection approves.
- `ApprovalStatusChanged` fires for toggles and superseded decisions, and a stage opened after a
  rejected one fires `ApprovalStageOpened`.
- A closed request (approved, rejected, cancelled or expired) records nothing more: a late
  approve, reject, toggle or ask on its subject or pinned to it, and a withdrawal of one of its
  decisions, throw `ClosedApprovalRequestException` — for delegates too, and also when the round
  closes mid-write (the request row is locked). Repeating a decision the actor already holds
  there stays a no-op; a model that never had a request still takes standalone decisions.
- Delegation built fluently fired `ApprovalDelegated` before its window was set and saved
  `from()` / `until()` straight onto the row, so a window ending before it started was never
  rejected. Delegations are now created by a lazy `grant()` that validates the whole window
  first and announces the final one.
