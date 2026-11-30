# Performance remediation — 2026-11-30

Status: all 15 performance implementation areas addressed and the scoped isolated regression/browser acceptance completed. The final admin browser suite passed on 2026-11-30 after the host enabled the reviewed isolation command. Existing user changes are preserved. This is development acceptance, not production rollout or a claim that the entire repository typechecks. No production migration, rollout or business-data test was performed.

## Scope and acceptance

| Area | Final change | Verification |
| --- | --- | --- |
| PHP devices | Node reverse index, wire-identity fragments, atomic Lua batches, batched CASE writes, HTTP and WS integration | Real Redis and isolated unit tests passed; partial child updates, expiry, failures and invalid WS input covered |
| PHP billing | 90-user chunks, ordered locks, batch statistics upsert, exact decimal floor, monotonic last-active time | Missing users, tail chunks, duplicate receipts, rollback, large byte counts and SQL dialect generation passed |
| PHP reporting | Nullable numeric raw totals; mutually exclusive legacy fallback | Mixed old/new receipts, exact 24h boundaries and invalid JSON totals passed |
| PHP node users | Versioned final JSON/ETag cache; only insert missing child identities | Bulk-write invalidation, rollback, concurrent fill, expiry, heartbeat and plugin behavior passed |
| PHP subscription | Batch traffic-limit snapshots | Full physical scope and independent reset windows passed |
| Admin nodes | 300ms debounce, cancellation, latest-only results, cached references; fixed delete snapshots, full-list pinning, switch refresh and partial-success handling | Production build, isolated browser interactions and desktop/mobile screenshots passed |
| Admin node updates | Parallel dynamic requests, 60s metadata cache, lazy releases; queued and in-flight paused tasks use 5s polling, idle uses 30s | Production build, isolated browser interactions and desktop/mobile screenshots passed |
| User startup | On-demand Element Plus JavaScript, components and styles | Production builds, typecheck, desktop/mobile screenshots and interactions passed |
| User payments | Single-flight completion-driven polling with cancellation and absolute deadline | Browser payment flow and isolated slow-request/visibility/disposal tests passed |
| User notices | Popup-only startup; lazy paged history and read-version state | API, browser paging and isolated lifecycle tests passed |
| Go collector | 64 shards; atomic global row bound; coordinated drain/configuration | Full access package passed; existing-row updates allocate zero bytes |
| Go retired counters | Tail handoff and explicit cumulative epochs; retired native counters released | Full sing-box, Xray and Tracker packages passed, including HTTP, replacement and stop-tail regressions |
| Go user delta | Indexed credential comparison | Service package and 1k/10k/100k identity benchmarks passed |
| Go access spool | Checksummed segments and head/tail progress; v1 migration; publication recovery; bounded replay receipts; in-flight protection | Full service package passed, including crash/replay/drop/capacity fault cases |
| Go API backoff | Separate failure level and remaining skips | Consecutive delays 1/2/4/8/8, cap and success reset passed |

## Measured evidence

- Final PHP combined suite: **183 tests / 2449 assertions passed**, PHP 8.2.31 / PHPUnit 11.5.27. Standalone containers, SQLite `:memory:`, array cache and mocks; no application bootstrap or real environment file.
- Real Redis 5.0.14.1 fixture: **601 users / 3 SQL UPDATEs**; random loopback port/password, persistence disabled, temporary directory. Covers actual Lua, prefixes, legacy indexes, cross-node deduplication, consecutive child partial updates, HTTP batch integration, removal and expiry. Script: [device-lua-isolated.php](../tests/Support/device-lua-isolated.php).
- Billing fixture: **1001 users / 44 SQL statements**, including 12 account updates and 12 statistics upserts; duplicate receipt only 2 reads. Numeric rolling totals do not read JSON snapshots for rows with complete numeric totals.
- Node cache hit: **zero user-list SQL**. Subscription fixture: **12 nodes sharing a physical scope / 1 traffic-stat query**.
- User frontend entry plus static dependencies, same original working-tree baseline: JS **1,026,763 → 242,908 B**, CSS **588,835 → 38,884 B**, combined gzip **422,856 → 96,701 B (-77.13%)**. This is startup static-resource size, not a measured page-load latency reduction; lazy routes are excluded.
- User frontend: **21 tests / 3 files passed** in real bwrap isolation (payment 6, notice manager 2, layout notice 13).
- User frontend browser: final production build at `http://127.0.0.1:50537`, desktop 1440×900 and mobile 390×844; landing/login/automatic popup/orders/history/payment checked. 12 screenshots, no recorded console/runtime errors, mocked business APIs and external images. Temporary server has stopped. Main reviewer inspected representative final screenshots.
- Go final full packages passed: access, kernel/singbox, tracker, service, kernel/xray. Linux Go 1.26.4 with CGO disabled, real bwrap namespaces, read-only inputs/modules, isolated writable output, no host network or credentials.
- Go sample benchmark (Ryzen 7 9800X3D, GOMAXPROCS=4, 200ms): existing-row collector updates 186.7ns/op for 1 user, 55.69ns/op for 64 users, 52.71ns/op for 1024 users, **0 B/op / 0 allocs/op** throughout. Identity index 1k/10k/100k: 45.5µs / 467µs / 8.82ms. These are synthetic final-version results, not a before/after throughput claim.

## Reproduction and artifacts

PHP invocation uses `php vendor/bin/phpunit --no-configuration --bootstrap vendor/autoload.php --do-not-cache-result` followed by these files: NoticePaginationTest, Admin/GroupPerformanceTest, TrafficBillingJobTest, ChildNodeTrafficTest, TrafficBillingPerformanceTest, Admin/StatControllerTrafficRankWindowTest, NodeUserResponseCacheTest, ChildNodeRateTest, ServerPlanRestrictionTest, SubscriptionSnapshotPerformanceTest, DeviceStateServiceTest and DeviceStatePerformanceTest under tests/Unit.

The [Go/browser isolation launcher](../tools/performance-isolation.mjs) and [namespace runner](../tools/performance-isolation.sh) use Linux runtime `/var/tmp/performance-runtime.HnsZCxrx`. The [Vitest isolation launcher](../tools/performance-vitest-isolation.mjs) stages explicitly selected source and uses an independent dependency directory. No guard configuration was changed.

Final evidence directories (temporary host artifacts):

- Go access/sing-box/tracker: `//wsl.localhost/Debian/var/tmp/performance-isolation-316q2ksr/output`.
- Go service: `//wsl.localhost/Debian/var/tmp/performance-isolation-8639m4qf/output`.
- Go Xray: `//wsl.localhost/Debian/var/tmp/performance-isolation-djjrm6x9/output`.
- Go benchmarks: `//wsl.localhost/Debian/var/tmp/performance-isolation-w9jw87dr/output`.
- Vitest: `//wsl.localhost/Debian/var/tmp/performance-vitest-run-af36npld/output`.
- Final user frontend report/screenshots: `C:/Users/Administrator/AppData/Local/Temp/micah-perf-395847db536048c795ea45657ee7b87e/css-final-c6677b26/visual`.
- Final user frontend build: same `css-final-c6677b26` parent, `candidate` directory. Original baseline: `C:/Users/Administrator/AppData/Local/Temp/micah-perf-395847db536048c795ea45657ee7b87e/before/baseline`.
- Admin initial build: `C:/Users/ADMINI~1/AppData/Local/Temp/xboard-perf-build-JqL6eL/dist`.
- Admin latest remediated build: `C:/Users/ADMINI~1/AppData/Local/Temp/xboard-admin-remediated-oo9hg3/dist`.
- Admin final browser evidence: `//wsl.localhost/Debian/var/tmp/performance-isolation-m14a1x71/output` (exit 0, isolation proof, input manifest and four screenshots). Actual URLs: `http://127.0.0.1:44515/assets/admin/#/nodes?group=1` and `http://127.0.0.1:44515/assets/admin/#/node-updates`.
- Admin screenshots: nodes-desktop, nodes-mobile, updates-desktop and updates-mobile at 1440x1000 / 390x844. Main reviewer inspected all four for layout, typography, spacing and alignment; page overflow checks passed. Wide tables retain their existing internal scrolling layout.
- Fresh build of current source: `C:/Users/ADMINI~1/AppData/Local/Temp/xboard-admin-verified-4JUbxv/dist`. All **144 output files** match the accepted build by SHA256, with no differences.

## Validation limits and rollout boundaries

- The former host TEST_DATA_GUARD blocker is resolved for the reviewed command. The final browser run exited 0. All API writes were synthetic in an independent network namespace; the local test server stopped after the suite.
- Browser checks cover debounce/abort/latest response, page reset, reference caching and explicit refresh, global 25-ID pinning, filtered visibility and summary refresh, saved batch settings followed by GFW failure, deleting the final page, deletion with failed full-list loading, parallel metadata/overview loading, lazy releases, hidden-tab suspension, metadata TTL, queued-installation and paused in-flight polling, idle backoff, and stale task details after leaving a filtered result. No unexpected console/runtime error was recorded.
- Test-only corrections align selectors with visible Element Plus controls, wait for explicit refresh responses, and close both nested drawers before switching tabs; no product behavior was weakened to pass assertions.

- Admin `vue-tsc --noEmit` remains failing on Element Plus table `DefaultRow` typing and unrelated dirty pages; production compilation succeeds. The full typecheck is not recorded as passed.
- MySQL/PostgreSQL SQL generation and bindings are covered, but native server prepared execution and multiprocess database contention were not exercised. Go `-race` was not run; concurrent functional tests passed. No production p95/RSS or real-service integration benchmark was performed.
- Apply [numeric-total migration](../database/migrations/2026_11_30_000001_add_traffic_report_totals.php) during the separately managed rollout. Until then, old-schema fallback remains compatible. Old receipts remain readable without destructive backfill.
- Multiple PHP instances must share the default cache. Existing single-instance Redis topology is assumed; this is not a Redis Cluster redesign. Legacy device fields have unknown wire identity and may survive for their original remaining TTL, at most 300 seconds, until a full snapshot replaces them.
- Access spool v2 migrates v1 only after durable segments exist. An old binary cannot read v2; preserve a rollback copy or drain the queue before binary rollback. New optional replay receipts also require compatible parsing. Do not delete a live queue to roll back.
- Xray retains a retired cumulative total for one confirmation sample before absence; native counters are released immediately at retirement, and tail writes still cross the handoff.
