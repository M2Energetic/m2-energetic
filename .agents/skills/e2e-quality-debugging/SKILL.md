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
- For a controlled repeat, inspect whether the scheduler is running and identify its output directory, normally `[Magento root]/var/energetic/scheduler`. An existing-session analysis does not require starting or changing services.
- Inspect, rather than assume, the effective diagnostic configuration before the request:
  - `[Magento root]/app/etc/env.php` can enable `energetic.debug.wait_after_trigger`; record whether it is enabled before interpreting `trigger_execute`. Query only this specific non-secret setting; do not print or read the complete configuration file into tool output.
  - `[Magento root]/var/energetic/scheduler/config.toml` must have `debug_output_queries_yamls = true` if scheduler `queries.yaml` is needed for this run. Query the needed non-secret fields only; do not expose connection settings or credentials.
- Use `terminal` for commands, `read_file` for bounded non-sensitive log inspection, and `search_files` for targeted correlation.

## Existing-Session Analysis

When the user supplies a session log or asks for analysis only, inspect that session first without issuing a new request or changing services, configuration, source or samples. Treat a question about whether another component needs changes as an investigation, not by itself authorization to modify that component; separate confirmed causes from optional hardening and propose the smallest relevant acceptance check. Identify its URI, store and cold/hot state, then correlate the session ID and connection in `process.log` to the selected schedule and pipeline completion. Check for same-session scheduler diagnostics before interpreting runtime behavior. A currently deployed schedule or sample is a static comparison unless its identity at the time of the request is independently established; a matching current file hash does not prove historical identity. If evidence is incomplete, report that limit and use the controlled request procedure only when a repeat and its side effects are authorized. When assessing whether PHP changes are needed, trace collector observation separately from runtime cache lookup: the PHP adapter looks up by its SQL-derived ID and does not consume speculative markers or iterator paths, while better provenance may require genuinely observed collector metadata. Do not infer a PHP change is required for lookup solely from an empty collected iterator context.

For persistent-worker regressions, do not stop after confirming that the request Registry resets. Search the Energetic module for mutable singleton fields (`private $cache`, `$allData`, `$partDataVersion`, counters, cached config) and inspect which providers/services hold them. In the running Magento ObjectManager, verify each relevant class is shared and that repeated `get()` returns the same object; inspect whether it implements `ResetAfterRequestInterface` or exposes `_resetState()`, and confirm the installed Resetter recognizes that hook. A Registry cleanup cannot clear a different singleton's private fields. Prioritize caches whose contents are request/session/store scoped, especially Redis result maps and product/store context; separate intentionally process-wide configuration and reusable connections from request data.

Interpret cache counters together with per-query decisions. If `trigger.log` says `cached: NO` but the request reports zero cache-provider reads and zero loaded cache IDs, investigate whether an in-memory provider guard bypassed Redis rather than concluding Redis returned a miss. Trace sentinel/negative-cache fields, the version refresh condition, the session-derived Redis key and the provider's mutable state across sequential requests. The absence of a new scheduler log entry is separate evidence about trigger processing; do not use it alone to explain or exclude stale PHP singleton state.

When a user corrects a logging-evidence assumption, incorporate it into the diagnosis: disabled detailed process logging means missing per-request `process.log` correlation is inconclusive, not evidence the trigger was dropped. Keep scheduler log coverage separate from PHP-side provider state and cache statistics.

## Controlled Request Procedure

Obtain explicit authorization for the request and its cache, session, log and external side effects. Capturing sample output in scratch does not isolate Magento's cache flushes or warm-up subprocesses; verify dedicated namespaces or an isolated environment before collecting. Never manufacture new observation metadata for an old sample to simulate a fresh capture.

1. Warm the public cache from the host:

   ```shell
   curl -k https://zadania-com.test/
   ```

   The request must complete before continuing. This is the intended warm-up for this scenario; confirm the selected schedule rather than assuming its cache-state segment. Match the measurement's cache preparation to the sample-collection procedure: `cold` means the product-tag check did not find a cached entry, not that every Magento cache is empty. Inspect `UrlRequesterTrait::flushAndPrepareCaches()` and `IsColdRequestProvider::provide()` for the current semantics; when the collector warms the homepage before its cold product request, do not compare it as if it represented a product request immediately after a complete cache flush. Report the difference rather than claiming it explains a specific miss without a controlled comparison.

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

   `queries.yaml` contains scheduler runtime entries and their `cache_id_parts`; `queries_blacklisted.yaml` contains skipped or failed entries and their reasons. These files represent the most recent scheduler run that wrote them: correlate `cache_id_parts.session_id` with the exact request as well as checking timestamps and `process.log`. Timestamps alone are not proof when concurrent requests are possible. If correlation is unavailable, use the session trace and `process.log` only and state the evidence limit.

6. Inspect the selected schedule before attributing a cache hit to iterator execution. Parse YAML with a `!sql` scalar constructor and count both explicit non-empty `iterator_context_driver_indexes` paths and `queries_periods_templates`. For each legacy period, map its driver and members to query indexes and HTML blocks; inspect `parent_indexes`, placeholders and SQL constants, then trace the actual scheduler's normalization code to determine which members expand under the driver and which are hoisted to root. Period membership alone does not make a literal dynamic or prove per-row execution. In a build that supports normalization, expanded legacy members use the shared iterator runtime despite having no native path in the persisted YAML. Zero explicit paths therefore rules out native metadata, not legacy-period iteration or use of a newer shared runtime.

   Identify the running scheduler executable (for example via `/proc/<pid>/exe`) and compare its SHA-256 with the deployed binary. A matching hash establishes binary identity only; independently establish build/source correspondence before claiming it contains the inspected code. Correlate the selected period or native paths to concrete runtime instances and PHP hits; count unique cache IDs separately from logical instances, physical SQL executions and repeated PHP log entries.

7. Inspect the corresponding collector sample before assigning blame to generation. Compare the sample request URI, driver result cardinality, explicit `iterator_context`, legacy collection flags and the types of related products exercised. Separate query families absent from the sample from those observed but emitted with the wrong dependency or a frozen value; changing the sampled product only addresses the former. Trace representative raw indexes through output `input_index` to template placeholders and runtime SQL. When the user means product relations broadly, examine related, up-sell, cross-sell and other applicable relation blocks separately; do not equate an empty related block with no relation opportunities. An empty driver or a sample from a different product cannot establish that the page has no iterator opportunity. Scan available schedules and samples programmatically, then verify a candidate with a controlled request and report absent or untested relation types explicitly.

   For frozen literals, trace each candidate value through the sample producer's result and the consumer's `input_index`, `parent_indexes`, placeholders and SQL. Compare a working neighboring template that uses the same producer with one retaining a constant: a driver row, a selected result row, and a result-wide list have different scope and cardinality. Follow both parent IDs and downstream child IDs, attribute IDs and SKU lists where present; use the sample trace or application consumer to establish provenance before proposing a structural dependency. A mismatch with a current static template is evidence of that template's inability to match the observed SQL, not proof that no other runtime owner supplied the same cache ID.

   Inspect the capture boundary in `QueryCollector::execute()` and `SetRequestAttributesOnPredispatch`: queries before `REQUEST_ATTRIBUTES` are not captured, and collect preparation can differ from a normal request. Treat a missing family as an observation, not proof that the queries never ran or were discarded; use trace or a controlled comparison to distinguish the possibilities. If a runtime query returns IDs of related or parent objects, trace the application consumer and its filtering before proposing a child iterator: membership in a result list alone does not prove that PHP iterates or loads every returned object.

8. Parse `trigger.log`, `db.log` and `db_cached.log` as complete records split at `energetic_session_id:`. For the requested block, count and group uncached records by SQL family and relevant runtime IDs; preserve duplicate calls (including identical gallery queries), and report hits and misses as record counts separately from unique IDs. Cross-check representative `db.log` entries with PHP `cached: NO` and cache IDs in `trigger.log`; matching totals across logs alone are not a record-level join. Compare totals with `stats.log` only after checking each counter's scope, and do not assume every counter equals a log's record count. Treat its aggregate cache-ID ratio as distinct from the fraction of PHP query records hit.

   Interpret `db.log` fields precisely: `is_uncacheable: false` only says the SQL cache-ID provider did not reject the query; it does not say that a Redis lookup succeeded. Join that exact SQL and block to `trigger.log` for `cache_id`, `cached: YES/NO`, `time_from_trigger`, and cache-ID parts. If `trigger.log` is absent, do not claim per-query lookup outcome. For collection-wide `IN (...)` misses, compare the exact batch cache ID with scheduler entries and inspect the associated driver result cardinality; same-block cached per-item queries do not satisfy a distinct earlier batch lookup, and an empty scheduler result is valid only for the exact cache ID and result contract. Count constituent IDs and duplicate projections, but do not infer missing rows or truncation from the number of IDs alone. A session-level `stats.log` flag such as `is_scheduler_off: true` is supporting evidence that the provider stopped attempting cache lookups after repeated missing Redis version reads, not proof that the flag was already set for a particular earlier SQL record. Inspect the provider's threshold and `load_result_from_cache_count`/`load_result_from_cache_empty_count` semantics, then check the same session's scheduler completion/process diagnostics and the exact Redis data-version/part keys read-only when available. Missing scheduler YAML or expired Redis parts limits historical attribution; state that limit rather than inferring cache admission or publication from an uncached SQL log.

   For a baseline, compare URI, store, hot/cold state and per-block workload. Match records across sessions using `(html_block, cache_id_parts.cache_id, cache_id_parts.bind_json)`, excluding the session-specific hash; use multisets so duplicate calls are not lost. Report workload differences, such as date-dependent queries, separately before calculating block-level hit/miss changes. Preserve real schedules and samples unless their regeneration is explicitly authorized.

9. Attribute each before/after `NO → YES` to same-session scheduler evidence: normalize hash case, join the PHP `cache_id` to `queries.yaml`, then map its template index into the selected schedule. Report template `prefetch_speculative`, structural driver path, row ordinal, result dependencies and `was_executed`; distinguish spec-only cache IDs from IDs also owned by base templates, since reused work is not an additional physical query. Count record transitions, unique cache IDs, logical instances and physical executions separately. Group remaining misses by block, SQL family and entity ID, inspect the corresponding sample and scheduler skips, and do not assert the source of a missing family without tracing the consumer. `db_missed.log` is not the list of PHP cache misses; check `QueryLogger`'s contract.

10. Summarize `queries_blacklisted.yaml` by state and speculative template; trace each `skipped_dependency` to its parent. For `skipped_speculative_collision`, join the normalized PHP cache ID to same-session successful owners in `queries.yaml`, preserving index, runtime lineage, SQL, binds and result type. Show representative base and speculative SQL side by side, explain exactly which execution form differs and which normalized ID they share, and report whether PHP observed `cached: YES`, `NO`, or no lookup for that ID. A skipped variant or dependant is not itself a PHP miss: a successful base owner may already supply that ID, while an absent PHP lookup says nothing about whether the scheduler prepared it. Correlated PHP hits plus physical scheduler execution establish the observed effect, not result-content equivalence, coverage for unobserved queries or a benchmark of runtime speed.

11. When asked whether a conflicting query was cached, distinguish (a) cache-ID calculation and admission, (b) physical SQL execution, (c) accepted cache entry, (d) publication to Redis, and (e) PHP lookup/hit. Inspect the owner's `state`, `was_executed`, `cache_value` and export exclusions (`SkipPartCache` and result processors), the pipeline flush/version path, completion log and effective diagnostic settings. An ID or diagnostic `cache_value` proves neither Redis publication nor PHP consumption; a completed pipeline and normal configuration support an inference, not a direct observation of a particular published entry. For direct evidence, inspect the exact session/prefix/database's numbered Redis `part_data` values read-only, decode their PHP-serialized maps and check the normalized ID in the map; the SQL cache ID is an entry within a part, not necessarily a standalone Redis key. Check part/version and TTL without printing credentials. Missing keys may reflect expiry, cleanup, or a different namespace/database and do not prove that publication never happened. Explicitly label publication as unverified when historical parts are unavailable, and report the PHP trace separately. For a controlled repeat, preserve the overwritten scheduler YAMLs in scratch first, request the same URI, then immediately inspect the numbered parts and TTL before expiry. Recreate the PHP provider with the actual session and calculate its own cache ID from the actual observed PHP SQL or the collector's original shape with the runtime values and exact binds. Also check the scheduler-rendered SQL separately, but do not use it as a substitute for PHP's original SQL: Python SQL generation may rewrite `x IS NOT NULL` to `NOT x IS NULL`, and `pipeline/sql_cache_id.go` explicitly converts the scheduler form back to the PHP form before hashing. These two PHP-provider probes can legitimately yield different IDs even while the real PHP-form SQL matches the scheduler's ID. Request the resulting ID from the real provider before Redis expiry. Label any reconstructed PHP-form probe synthetic unless PHP actually issued that exact SQL in its request log.

12. To investigate whether a normalized-ID collision represents different results, first inspect the exact SQL and bind types and authoritative database column types. If safe read-only execution is authorized, run each exact SELECT pair against the relevant database in a read-only transaction and compare complete result sets, preserving order and result shape. Report this as equivalence for the current database snapshot and driver, not as proof of historical publication or general semantic equivalence: quoted values and numeric values can compare differently for textual columns, and query results or plans can change between runs. A skipped speculative variant with an equivalent base result need not be a missed opportunity, but do not generalize that conclusion to untested pairs.

   Compare the PHP adapter's actual result type and fetch mode with the scheduler's result construction and serialization before accepting a new candidate: cache IDs do not themselves distinguish these contracts. In particular, verify `fetchAssoc` produces the PHP-expected first-column-keyed map rather than assuming a list of rows is interchangeable. Check real PHP/PDO bind behavior against the scheduler's actual execution SQL, since matching normalized IDs do not establish typed execution or result equivalence. Scheduler collision admission covers registered producers, not every PHP query that may later share a lossy normalized ID. If a contract is not proven, keep affected speculative publication disabled rather than claiming a safe hit.

## Cache-Key Mismatch Investigation

Use these three artifacts together:

| Artifact | Purpose |
| --- | --- |
| Per-session `db.log` | Database queries that Energetic did not accelerate. |
| Per-session `trigger.log` | Per-query PHP cache decision, including `cache_id_parts` and `cached: YES/NO`. |
| Scheduler `queries.yaml` | Scheduler query output, including its `cache_id_parts`. |

1. Select a query from the session `db.log` that should have been accelerated.
2. Find its record in `trigger.log`. Capture only the non-sensitive correlation data: SQL/template identity, `cache_id_parts`, final cache ID, and `cached: YES/NO`.
3. Search the same-session `queries.yaml` for the same logical query. Prefer structural fields in `cache_id_parts` and the SQL/template context over a broad text match. When comparing hexadecimal cache IDs, normalize hex letter case on both sides before joining; PHP and scheduler diagnostic display can use different case. Preserve and compare the original `cache_id_parts`, SQL and bind values as well, so a case-normalized hash match is not mistaken for proof that all transport semantics match.
4. Compare PHP and scheduler data in this order:
   - cache hash algorithm;
   - SQL/template identity after the same rendering rules;
   - bind template and resolved bind values;
   - session and request context used by the cache ID;
   - the final cache ID.

   If SQL contains comments, compare the actual PHP provider and Go cache-ID functions on the exact SQL and binds: the inspected PHP implementation strips comments, whereas the Go implementation retains them. Preserve comment-like text inside quoted strings and backticks in the probe. Separately check line-comment execution: whitespace normalization that removes a newline can extend `--` or `#` comments into the following SQL. Do not blindly strip executable MySQL comments or optimizer hints to force matching keys, because that can conflate queries with different behavior; cache-key parity and executable-SQL semantics require separate validation.
5. Classify the result:
   - PHP has `cached: NO` and no equivalent scheduler entry: inspect whether the query family was absent from the sample/schedule, a contextual template rendered a different value, or a branch was skipped. Compare the raw sample's active row and SQL with the emitted placeholder, then inspect `queries_blacklisted.yaml` for `skipped_render`/`skipped_dependency` and trace the parent chain. Do not classify all misses as a cache-key mismatch or a bad sample.
   - Both sides have the same `cache_id_parts` but different final IDs: investigate cache-ID serialization or hashing compatibility.
   - `cache_id_parts` differ: identify the first differing part; this is the root-cause candidate, not a hash collision.
   - Both sides have the same final ID but PHP has `cached: NO`: investigate Redis publication, cache lifetime, namespace/session key, or request timing.

When detailed logs are unavailable, correlate eligible legacy-period members to collector queries using their emitted `input_index`, then use `sql_fingerprints.get_fingerprint` on sample and session SQL as a secondary, shape-only check. Parse and count each log record once even when several schedule members share its fingerprint; report ambiguous groups and unparseable records separately. A matching fingerprint supports a query-family correlation, not proof of identical SQL/binds, cache ID, scheduler execution path or physical execution count.

## Verification

When the following evidence is available, record it for a complete diagnosis. For an existing request with missing runtime artifacts, explicitly report the missing evidence and a partial, static diagnosis rather than implying execution, publication or a field-by-field comparison was observed:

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
