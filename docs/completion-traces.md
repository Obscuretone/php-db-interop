# Comparing transaction completion traces

[Experiment guide](experiments.md) · [17 cases](../tests/completion-traces.json) · [PHP comparator](../tests/compare-completion.php)

Give each implementer the same scenarios. A runner calls its host's public API and records what happened. The comparator reads that record. It never opens a database or decides whether a commit succeeded.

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
