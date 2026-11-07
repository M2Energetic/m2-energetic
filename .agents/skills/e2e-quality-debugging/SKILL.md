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
- Preserve the current diagnostic configuration:
  - `[Magento root]/app/etc/env.php` sets `energetic.debug.wait_after_trigger = 1`.
  - `[Magento root]/var/energetic/scheduler/config.toml` sets `debug_output_queries_yamls = true`.
- Use `terminal` for commands, `read_file` for bounded log inspection, and `search_files` for targeted correlation. Do not expose secrets from `env.php`.

## Controlled Request Procedure

1. Warm the public cache from the host:

   ```shell
   curl -k https://zadania-com.test/
   ```

   The request must complete before continuing. This establishes the `hot` schedule condition.

2. Request a configurable product as a guest from the host:

   ```shell
   curl -k https://zadania-com.test/carina-basic-capri.html
   ```

   The request can take more than ten seconds. This is expected while `energetic.debug.wait_after_trigger = 1` is enabled; do not classify this wait as a performance regression. The corresponding session `stats.log` should report `trigger_execute` above ten seconds.

3. Locate the newly created per-session directory under:

   ```text
   [Magento root]/var/energetic/
   ```

   Use timestamps and the request time to select the directory created by the product request. Confirm it contains `db.log`, `trigger.log`, and `stats.log` before analysing it.

4. Confirm schedule selection in:

   ```text
   [Magento root]/var/energetic/scheduler/process.log
   ```

   For this controlled request, the scheduler must select:

   ```text
   /var/www/html/var/energetic/schedules/default_luma/ee/catalog_product_view/hot/configurable/guest.yaml
   ```

   Its segments are significant:

   - `hot`: the home page warm-up happened first;
   - `configurable`: `carina-basic-capri.html` is a configurable product;
   - `guest`: the requester is not authenticated.

   Stop and correct the test conditions if another schedule was selected.

5. Confirm scheduler diagnostics were refreshed in:

   ```text
   [Magento root]/var/energetic/scheduler/queries.yaml
   [Magento root]/var/energetic/scheduler/queries_blacklisted.yaml
   ```

   `queries.yaml` contains scheduler-executed queries and their `cache_id_parts`. The files represent the most recent scheduler run that wrote them; concurrent requests can replace them, so correlate their timestamps with the controlled product request.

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

## Verification

The diagnosis is complete only when all of the following are recorded:

- the exact per-session directory associated with the product request;
- the selected schedule path from `process.log`;
- the relevant `db.log`, `trigger.log`, and `queries.yaml` entries;
- whether PHP reported `cached: YES` or `cached: NO`;
- a field-by-field `cache_id_parts` comparison, including the first mismatch when one exists;
- the resulting failure class and the code path or configuration that must be investigated next.

## Pitfalls

- Do not treat a `trigger_execute` duration above ten seconds as the cause of reduced quality while the debug wait is enabled.
- Do not compare artifacts from different requests. `queries.yaml` and `queries_blacklisted.yaml` are overwritten by the last scheduler run that writes them.
- Do not assume a matching SQL substring proves equivalent cache identity. Compare `cache_id_parts`, rendered binds, and runtime context.
- Do not copy credentials or other sensitive values from `env.php` into logs, tickets, or agent responses.
