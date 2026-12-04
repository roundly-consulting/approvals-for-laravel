<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\Approvals\DataTransferObjects\ApprovalProgress;
use RoundlyConsulting\Approvals\DataTransferObjects\DecisionTally;
use RoundlyConsulting\Approvals\DataTransferObjects\NamedApprover;
use RoundlyConsulting\Approvals\Enums\ApprovalRule;
use RoundlyConsulting\Approvals\Enums\ApprovalStatus;
use RoundlyConsulting\Approvals\Support\ApproverList;
use RoundlyConsulting\Approvals\Support\DecisionScope;
use RoundlyConsulting\Approvals\Support\RuleEvaluator;

/*
 * The contract fixtures the Rust twin (approvals-for-rust-laravel) copies byte-identical: the
 * package tables' SQLite schema, the stored JSON payloads (named and excluded approvers, the
 * decision slot keys), the rule evaluation and the progress ratio. Run with
 * APPROVALS_WRITE_CONTRACT=1 to rewrite them.
 */

function approvalsContract(string $name, string $actual): void
{
    $path = __DIR__.'/../Fixtures/contract/'.$name;

    if (getenv('APPROVALS_WRITE_CONTRACT') === '1') {
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

/** @param array<mixed> $value */
function approvalsContractJson(array $value): string
{
    return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
}

it('matches the schema contract fixture', function (): void {
    // The fixture is the SQLite schema the Rust twin compares against; other engines report it differently.
    if (DB::connection()->getDriverName() !== 'sqlite') {
        $this->markTestSkipped('The schema fixture is the SQLite dump.');
    }

    $tables = [];

    foreach (['approvals', 'approval_requests', 'approval_request_stages', 'approval_delegations', 'approval_confirmations'] as $table) {
        $indexes = array_map(static fn (array $index): array => [
            'name' => $index['name'],
            'columns' => $index['columns'],
            'unique' => (bool) $index['unique'],
            'primary' => (bool) $index['primary'],
        ], Schema::getIndexes($table));
        usort($indexes, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        $foreignKeys = array_map(static fn (array $key): array => [
            'columns' => $key['columns'],
            'foreign_table' => $key['foreign_table'],
            'foreign_columns' => $key['foreign_columns'],
            'on_update' => strtolower((string) $key['on_update']),
            'on_delete' => strtolower((string) $key['on_delete']),
        ], Schema::getForeignKeys($table));
        usort($foreignKeys, static fn (array $a, array $b): int => strcmp(implode(',', $a['columns']), implode(',', $b['columns'])));

        $tables[$table] = [
            'columns' => array_map(static fn (array $column): array => [
                'name' => $column['name'],
                'type' => strtolower((string) $column['type']),
                'nullable' => (bool) $column['nullable'],
                'default' => $column['default'],
                'auto_increment' => (bool) $column['auto_increment'],
            ], Schema::getColumns($table)),
            'indexes' => $indexes,
            'foreign_keys' => $foreignKeys,
        ];
    }

    approvalsContract('schema.sqlite.json', approvalsContractJson($tables));
});

it('matches the stored payloads contract fixture', function (): void {
    $named = [
        new NamedApprover('user', 7, 1),
        new NamedApprover('user', 12, 3),
        new NamedApprover('team', 'a1b2', 0),
    ];
    $excluded = [new NamedApprover('user', 7), new NamedApprover('member', '9')];

    // What a stored column reads back as: malformed entries are skipped, a non-integer
    // weight falls back to 1.
    $stored = [
        ['type' => 'user', 'id' => 1, 'weight' => 2],
        ['type' => 'user', 'id' => '2'],
        ['type' => 'user', 'id' => 3, 'weight' => '5'],
        ['type' => 'user', 'id' => 4.5, 'weight' => 1],
        ['id' => 5, 'weight' => 1],
        ['type' => 7, 'id' => 6],
        'not an approver',
        ['type' => 'team', 'id' => 'x9', 'weight' => -2],
    ];

    approvalsContract('stored-payloads.json', approvalsContractJson([
        'approvers' => [
            'named' => array_map(static fn (NamedApprover $approver): array => ['type' => $approver->type, 'id' => $approver->id, 'weight' => $approver->weight], $named),
            'payload' => ApproverList::payload($named),
            'empty_payload' => ApproverList::payload([]),
        ],
        'excluded_approvers' => [
            'payload' => ApproverList::exclusionPayload($excluded),
            'empty_payload' => ApproverList::exclusionPayload([]),
        ],
        'read_back' => [
            'stored' => $stored,
            'approvers' => array_map(static fn (NamedApprover $approver): array => $approver->toPayload(), NamedApprover::listFrom($stored)),
        ],
        'decision_scope' => [
            ['request' => null, 'stage' => null, 'key' => DecisionScope::key(null, null)],
            ['request' => null, 'stage' => 4, 'key' => DecisionScope::key(null, 4)],
            ['request' => 12, 'stage' => null, 'key' => DecisionScope::key(12, null)],
            ['request' => 12, 'stage' => 34, 'key' => DecisionScope::key(12, 34)],
        ],
    ]));
});

it('matches the rule evaluation contract fixture', function (): void {
    $evaluator = new RuleEvaluator;
    $vectors = [];

    foreach (ApprovalRule::cases() as $rule) {
        foreach ([0, 1, 3] as $required) {
            foreach ([null, 2] as $quorum) {
                foreach ([0, 1, 2] as $approved) {
                    foreach ([0, 1] as $rejected) {
                        foreach ([0, 1, 2] as $outstanding) {
                            foreach ([null, 0, 3] as $outstandingWeight) {
                                $tally = new DecisionTally(
                                    approvedCount: $approved,
                                    rejectedCount: $rejected,
                                    approvedWeight: $approved * 2,
                                    rejectedWeight: $rejected,
                                    required: $required,
                                    quorum: $quorum,
                                    outstandingCount: $outstanding,
                                    outstandingWeight: $outstandingWeight,
                                );

                                $vectors[] = [
                                    $rule->value,
                                    $tally->approvedCount,
                                    $tally->rejectedCount,
                                    $tally->approvedWeight,
                                    $tally->rejectedWeight,
                                    $tally->required,
                                    $tally->quorum,
                                    $tally->outstandingCount,
                                    $tally->outstandingWeight,
                                    $evaluator->evaluate($rule, $tally)?->value,
                                ];
                            }
                        }
                    }
                }
            }
        }
    }

    // One vector per line: the grid is large, and a pretty-printed row would take twelve.
    $columns = ['rule', 'approved_count', 'rejected_count', 'approved_weight', 'rejected_weight', 'required', 'quorum', 'outstanding_count', 'outstanding_weight', 'outcome'];
    $rows = array_map(static fn (array $vector): string => '        '.json_encode($vector, JSON_THROW_ON_ERROR), $vectors);

    approvalsContract('rule-evaluation.json', "{\n"
        .'    "weights": "approved_weight = 2 × approved_count, rejected_weight = rejected_count",'."\n"
        .'    "columns": '.json_encode($columns, JSON_THROW_ON_ERROR).",\n"
        ."    \"vectors\": [\n".implode(",\n", $rows)."\n    ]\n}\n");
});

it('matches the progress contract fixture', function (): void {
    $vectors = [];

    foreach ([ApprovalStatus::Pending, ApprovalStatus::Approved] as $status) {
        foreach ([[0, 0, null, 0, 0], [1, 3, null, 0, 0], [2, 3, 2, 0, 0], [5, 3, null, 0, 0], [0, 0, 4, 0, 0], [1, 1, null, 3, 1], [0, 2, null, 3, 3], [2, 2, null, 3, 2]] as [$approved, $required, $threshold, $total, $cleared]) {
            $progress = new ApprovalProgress(
                status: $status,
                approved: $approved,
                rejected: 0,
                required: $required,
                threshold: $threshold,
                currentStage: null,
                totalStages: $total,
                clearedStages: $cleared,
            );

            $vectors[] = [
                'status' => $status->value,
                'approved' => $approved,
                'required' => $required,
                'threshold' => $threshold,
                'total_stages' => $total,
                'cleared_stages' => $cleared,
                'ratio' => round($progress->ratio(), 6),
                'percentage' => $progress->percentage(),
            ];
        }
    }

    approvalsContract('progress.json', approvalsContractJson(['vectors' => $vectors]));
});
