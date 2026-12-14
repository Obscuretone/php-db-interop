# Comparing transaction completion traces

[Specification](../proposed/transaction-completion.md) · [Meta document](../proposed/transaction-completion-meta.md) · [17 cases](../tests/completion-traces.json) · [PHP comparator](../tests/compare-completion.php)

Give each implementer the same scenarios. A runner calls its host's public API and records what happened. The comparator reads that record. It never opens a database or decides whether a commit succeeded.

## Run the trial

The [test owner](../tests/CompletionTrial.php) and [runner](../tests/run-completion.php) need PHP 8.4 with PDO SQLite. The SQLite trial works without Composer. The full PostgreSQL launcher also runs the framework tests, so follow the [setup instructions](experiments.md#test-the-evidence-for-commit) and run `composer install` first.

```sh
php tests/run-completion.php
/bin/sh tests/run-postgres-fixture.sh "$(pg_config --bindir)"
```

| Trial | Matched | Mismatched | Unsupported | Missing |
| --- | ---: | ---: | ---: | ---: |
| PDO SQLite | 13 | 0 | 4 | 0 |
| Native PostgreSQL writer and independent PDO reader | 17 | 0 | 0 | 0 |

One owner implements both paths. Each attempt gets a fresh session, an owning PHP fiber or main context, and a stack of savepoint generations. The experiment covers the innermost savepoint at each step. It has no connection pool or shared application scheduler. The retry decision is supplied by the test. The rollback and the next transaction both run on the database.

On SQLite, the owner uses successful commit or rollback of its own controlled transaction. On PostgreSQL, it checks the command tag. On loss of the commit response it drops the writer, delivers `Unknown` for unresolved work and throws `Lab\Uncertain` with the underlying error. A confirmed server rollback in response to commit raises `Lab\CommitRejected`. The [test reporter](../tests/CompletionLog.php) records a thrown observer error and deliberately throws itself.

The four PostgreSQL-only cases are `server-rollback-tag`, `commit-never-arrived`, `commit-reply-lost` and `savepoint-uncertain`. The [local relay](../tests/commit-link.php) cuts a real socket. It never tells the owner which side of commit it cut. In the last case the reader also verifies that only rows 1 and 3 survived.

## Which rules each case checks

| Specification | Cases |
| --- | --- |
| [Registration](../proposed/transaction-completion.md#4-registration) | `two-connections`, `foreign-task`, `repeat-registration`, `retry` |
| [Nesting](../proposed/transaction-completion.md#5-nesting) | `savepoint-commit`, `released-descendant`, `release-then-root-rollback`, `savepoint-reuse`, `isolated-duplicate` |
| [Outcome evidence](../proposed/transaction-completion.md#6-determining-the-outcome) | `commit`, `rollback`, `savepoint-uncertain`, `commit-never-arrived`, `commit-reply-lost`, `server-rollback-tag` |
| [Delivery](../proposed/transaction-completion.md#7-delivery) | `observer-failure`, `reentry` and the timing of every recorded step |

To examine the observation format, export the SQLite run. The standalone comparator exits with code 3 because it sees the four unsupported cases. The SQLite trial itself succeeds only when those exact four cases are unsupported and all other observations match.

```sh
php tests/run-completion.php --json > observations.json
php tests/compare-completion.php observations.json
```

## Recording a run

Each case in the JSON file is a list of pairs. The first value describes the action. The second lists the observations expected during that step, in order. Start each case with a fresh owner and an empty posts table with an integer primary key. Use separate write sessions where specified. Capture every callback, including any that arrive early, late or twice.

- Append `A accepted` when registration returns, or `A rejected` when it throws. Use the supplied letter for each observer. A rejected observer must never fire.
- On entry to the observer, append its letter and the exact reported result, such as `A Committed`. Record the entry before making a nested call or throwing.
- For `rows`, use a separate primary reader with a fresh snapshot. Read IDs in ascending order and encode them as a compact JSON array. Never use the writer to verify persistence.
- Record `caller body error` only if the caller receives the original application error. Use `caller failed` for a known failed commit and `caller uncertain` when the caller learns it must reconcile. Record `reported A` when the indicated check finds A's error in the reporter's log. Keep the original exception and command diagnostics separately.
- An empty step `[]` means the runner observed nothing during that step. Drain any outstanding work before closing the case. Include unexpected notifications in the step where they happened, adding a final step for any after the last check.

## Comparing a report

Save one JSON object keyed by case ID. Each case contains just the recorded lists of observations in step order. For example, this partial report matches ordinary commit and records a limitation.

```json
{
  "commit": [
    ["A accepted"],
    ["rows []"],
    ["A Committed"],
    ["rows [1]"],
    ["B rejected"]
  ],
  "commit-reply-lost": {
    "unsupported": "The runner has no way to interrupt the commit response."
  }
}
```

```sh
php tests/compare-completion.php observations.json
```

The example produces one match, one unsupported case and 15 missing cases. The exit code is 3. A mismatch shows the first differing step for each failing case.

| Exit | Meaning |
| --- | --- |
| 0 | All observations match across all cases. |
| 1 | At least one observation differs, including an extra or missing step. |
| 2 | Invalid file, report format, argument or case ID. |
| 3 | No observed mismatch, with unsupported or missing cases. |

## What a match means

The two lost-response cases should look identical to the caller. The independent reader sees opposite results. Keep the fault injector's knowledge out of the owner. If the harness can only supply a simulated outcome, label the simulation in the run notes and mark the live transport case unsupported. A PostgreSQL adapter that cannot see command tags should report the tag-specific case as unsupported and test its own source of evidence separately.

Retain the host and driver versions, session and attempt identities, task, savepoint generation, fault location and independent reads beside the report. Reuse the same workload for the native, closure and named-interface variants. Document differences in capabilities, such as a commit-only hook having no rollback notification. A match checks the recorded sequence. It cannot establish that the runner told the truth, that callbacks survive process death or that a shared interface reduces integration work. [The consumer comparison](../tests/consumer-comparison.php) isolates API shape. [The interrupted-commit test](../tests/unknown.php) separately checks what the database saved.
