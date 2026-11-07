---
name: e2e-quality-debugging
description: Debug Energetic end-to-end cache quality regressions.
---

# End-to-End Energetic Quality Debugging

Use this procedure to investigate reduced end-to-end Energetic quality for a Magento request. It correlates the PHP trigger trace, queries that PHP did not accelerate, and the scheduler query output for one controlled storefront scenario.

## When to Use

- A page has reduced Energetic cache quality or more uncached database queries than expected.
- A PHP-side cache key may not match a key produced by the scheduler.
- The selected schedule, cache state, or scheduler output must be verified for a configurable product request.

Do not use this procedure for a generic scheduler unit-test failure without a storefront request.

## Prerequisites

- Identify `[Magento root]` for the environment under investigation.
- Confirm that the scheduler is running and that its output directory is `[Magento root]/var/energetic/scheduler`.
- Inspect, rather than assume, the effective diagnostic configuration before the request:
  - `[Magento root]/app/etc/env.php` can enable `energetic.debug.wait_after_trigger`; record whether it is enabled before interpreting `trigger_execute`.
  - `[Magento root]/var/energetic/scheduler/config.toml` must have `debug_output_queries_yamls = true` if scheduler `queries.yaml` is needed for this run.
- Use `terminal` for commands, `read_file` for bounded log inspection, and `search_files` for targeted correlation. Do not expose secrets from `env.php`.

## Controlled Request Procedure

1. Warm the public cache from the host:

   ```shell
   curl -k https://zadania-com.test/
   ```

   The request must complete before continuing. This is the intended warm-up; confirm the actual selected schedule rather than assuming its cache-state segment.

2. Request a configurable product as a guest from the host:

   ```shell
   curl -k https://zadania-com.test/carina-basic-capri.html
   ```

   The request can take more than ten seconds. This is expected while `energetic.debug.wait_after_trigger = 1` is enabled; do not classify this wait as a performance regression. The corresponding session `stats.log` should report `trigger_execute` above ten seconds.

3. Locate the newly created per-session directory under:

   ```text
   [Magento root]/var/energetic/
   ```

   Use timestamps and the request time to select the directory created by the product request. Check which of `db.log`, `db_cached.log`, `trigger.log`, and `stats.log` actually exist; logging settings differ. If detailed correlation artifacts are absent, report the evidence limit rather than treating an absent log as a cache miss.

4. Confirm schedule selection in:

   ```text
   [Magento root]/var/energetic/scheduler/process.log
   ```

   Record the actual selected path, including its hot/cold, product-type and guest/customer segments. A warmed homepage is not proof that the selected schedule is `hot`; use `process.log` as the source of truth and investigate any unexpected selection before comparing coverage. For a genericity check, request another product of the same type as the sample product when the user asks for that distinction.

5. Confirm scheduler diagnostics were refreshed in:

   ```text
   [Magento root]/var/energetic/scheduler/queries.yaml
   [Magento root]/var/energetic/scheduler/queries_blacklisted.yaml
   ```

   `queries.yaml` contains scheduler-executed queries and their `cache_id_parts`. The files represent the most recent scheduler run that wrote them; concurrent requests can replace them, so correlate their timestamps with the controlled product request. If `debug_output_queries_yamls` is disabled, do not associate an older YAML artifact with the request; use the session trace and `process.log` only.

6. Inspect the selected schedule before attributing a cache hit to iterator execution. Parse YAML with a `!sql` scalar constructor and count both explicit non-empty `iterator_context_driver_indexes` paths and `queries_periods_templates`. For each legacy period, map its driver and members to query indexes and HTML blocks; inspect `parent_indexes` to distinguish members expanded under the driver from members hoisted to root. Trace the actual scheduler's normalization code: in a build that supports it, expanded legacy members use the shared iterator runtime despite having no native path in the persisted YAML. Zero explicit paths therefore rules out native metadata, not legacy-period iteration or use of a newer shared runtime.

   Identify the running scheduler executable (for example via `/proc/<pid>/exe`) and compare its SHA-256 with the deployed binary. A matching hash establishes binary identity only; independently establish build/source correspondence before claiming it contains the inspected code. Correlate the selected period or native paths to concrete runtime instances and PHP hits; count unique cache IDs separately from logical instances, physical SQL executions and repeated PHP log entries.

7. Inspect the corresponding collector sample before assigning blame to generation. Compare the sample request URI, driver result cardinality, explicit `iterator_context` and legacy collection flags. When the user means product relations broadly, examine related, up-sell, cross-sell and other applicable relation blocks separately; do not equate an empty related block with no relation opportunities. An empty driver or a sample from a different product cannot establish that the page has no iterator opportunity. Scan available schedules and samples programmatically, then verify a candidate with a controlled request and report absent or untested relation types explicitly.

8. Separate cache operation from quality improvement. Parse `db_cached.log` and `db.log` into complete records at the `energetic_session_id:` boundary and count matching block entries, rather than counting lines or SQL substrings. Report log records, unique SQL+bind combinations, unique cache IDs and physical scheduler executions as distinct quantities; `stats.log`'s aggregate cache-ID ratio is not the hit ratio for a specific block. Claim an improvement only against a comparable baseline with the same product, request state, instrumentation and workload. If no baseline or correlated runtime artifacts exist, state that improvement is unmeasured rather than inferring it from schedule metadata or aggregate hits. Preserve real schedules and samples unless their regeneration is explicitly authorized.

## Cache-Key Mismatch Investigation

Use these three artifacts together:

| Artifact | Purpose |
| --- | --- |
| Per-session `db.log` | Database queries that Energetic did not accelerate. |
| Per-session `trigger.log` | Per-query PHP cache decision, including `cache_id_parts` and `cached: YES/NO`. |
| Scheduler `queries.yaml` | Scheduler query output, including its `cache_id_parts`. |

1. Select a query from the session `db.log` that should have been accelerated.
2. Find its record in `trigger.log`. Capture only the non-sensitive correlation data: SQL/template identity, `cache_id_parts`, final cache ID, and `cached: YES/NO`.
3. Search `queries.yaml` for the same logical query. Prefer structural fields in `cache_id_parts` and the SQL/template context over a broad text match.
4. Compare PHP and scheduler data in this order:
   - cache hash algorithm;
   - SQL/template identity after the same rendering rules;
   - bind template and resolved bind values;
   - session and request context used by the cache ID;
   - the final cache ID.
5. Classify the result:
   - PHP has `cached: NO` and no equivalent scheduler entry: schedule selection, query materialization, or scheduler execution is missing.
   - Both sides have the same `cache_id_parts` but different final IDs: investigate cache-ID serialization or hashing compatibility.
   - `cache_id_parts` differ: identify the first differing part; this is the root-cause candidate, not a hash collision.
   - Both sides have the same final ID but PHP has `cached: NO`: investigate Redis publication, cache lifetime, namespace/session key, or request timing.

When detailed logs are unavailable, correlate eligible legacy-period members to collector queries using their emitted `input_index`, then use `sql_fingerprints.get_fingerprint` on sample and session SQL as a secondary, shape-only check. Parse and count each log record once even when several schedule members share its fingerprint; report ambiguous groups and unparseable records separately. A matching fingerprint supports a query-family correlation, not proof of identical SQL/binds, cache ID, scheduler execution path or physical execution count.

## Verification

The diagnosis is complete only when all of the following are recorded:

- the exact per-session directory associated with the product request;
- the selected schedule path, count of explicit iterator paths, and any relevant legacy-period driver and expanded members, clearly distinguishing code capability from the running binary;
- the relevant `db.log`, `trigger.log`, and, when refreshed for the same request, `queries.yaml` entries;
- whether PHP reported `cached: YES` or `cached: NO`;
- a field-by-field `cache_id_parts` comparison, including the first mismatch when one exists;
- the resulting failure class and the code path or configuration that must be investigated next.

## Pitfalls

- Do not treat a `trigger_execute` duration above ten seconds as the cause of reduced quality while the debug wait is enabled.
- Do not compare artifacts from different requests. `queries.yaml` and `queries_blacklisted.yaml` are overwritten by the last scheduler run that writes them; with diagnostic YAML disabled, their timestamps cannot establish request correlation.
- Do not claim that ordinary scheduler cache hits prove native iterator execution or improved quality. Correlate the selected native path or normalized legacy period, the actual running build, runtime instances and PHP results; distinguish static metadata from observed execution and a measured baseline.
- Do not assume a matching SQL substring proves equivalent cache identity. Compare `cache_id_parts`, rendered binds, and runtime context.
- Do not copy credentials or other sensitive values from `env.php` into logs, tickets, or agent responses.
