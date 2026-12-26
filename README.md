# FansAPI Profile Service

A Laravel-based profile refresh service demonstrating asynchronous processing with Redis queues, SQLite persistence, profile payload normalization, revision protection, refresh scheduling, retry handling, and workload simulation.

## 1. Architecture

- **Laravel 13:** Application framework and job orchestration.
- **SQLite:** Persistent storage for accounts, profile snapshots, and refresh attempts during local development.
- **Redis 7:** Queue broker for asynchronous profile refresh jobs.
- **Laravel Queue Workers:** Execute profile refresh jobs.
- **Laravel Scheduler:** Dispatches accounts whose profiles are due for refresh.
- **Laravel Scout:** Provides database-backed profile search.
- **Simulated upstream client:** Generates predictable profile responses and failure scenarios for testing.

The upstream integration is currently simulated. A production integration requires an authorized upstream API endpoint and its corresponding authentication and response specifications.

## 2. Requirements

- PHP 8.4 or compatible version
- Composer
- Laravel 13
- SQLite PHP extension
- Docker Desktop
- Redis 7
- Node.js is not required for the backend workload

## 3. Installation

Install dependencies:

```bash
composer install
```

Create the environment file:

```bash
cp .env.example .env
```

On Windows PowerShell:

```powershell
Copy-Item .env.example .env
```

Generate the application key:

```bash
php artisan key:generate
```

Create the SQLite database if it doesn't exist:

```powershell
New-Item -ItemType File -Force database\database.sqlite
```

Configure `.env`:

```env
DB_CONNECTION=sqlite
DB_DATABASE=database/database.sqlite

QUEUE_CONNECTION=redis

REDIS_CLIENT=predis
REDIS_HOST=127.0.0.1
REDIS_PORT=6379

SCOUT_DRIVER=database
```

Run migrations:

```bash
php artisan migrate
```

Clear cached configuration:

```bash
php artisan optimize:clear
```

## 4. Start Redis

Start Redis through Docker:

```bash
docker run -d --name fansapi-redis -p 6379:6379 redis:7-alpine
```

For subsequent starts:

```bash
docker start fansapi-redis
```

Verify connectivity:

```bash
docker exec fansapi-redis redis-cli ping
```

Expected response:

```text
PONG
```

## 5. Horizon and queue processing

Horizon is installed in Composer and configured to supervise the `profiles` Redis queue. Horizon requires Linux process-control extensions (`pcntl` and `posix`), so run the application in WSL or a Linux PHP container; the native XAMPP/Windows PHP runtime can run the test suite but cannot run Horizon workers.

From the project directory in WSL/Linux, install dependencies and publish Horizon's configuration if setting up a fresh checkout:

```bash
composer install
php artisan horizon:install
php artisan migrate
```

Start Redis, then run the dashboard worker in a separate terminal:

```bash
php artisan horizon
```

The job has a 30-minute `retryUntil()` window and a five-exception cap; Horizon does not impose a separate try limit. The job timeout is 45 seconds and Redis `retry_after` is 150 seconds. Keep these values aligned when configuring another worker or deployment environment.

For a one-off worker without Horizon, run `php artisan queue:work redis --queue=profiles --timeout=45 -vvv` inside Linux. The retry deadline and exception cap are properties of the job.

### Linux PHP + Redis with Docker Compose

The checked-in Compose setup provides a Linux PHP 8.4 runtime with `pcntl`, `posix`, SQLite, and a Redis 7 service. It keeps Composer's Linux dependencies in a named volume rather than replacing the Windows `vendor` directory:

```bash
docker compose build app
docker compose up -d redis
docker compose run --rm --no-deps app composer install --no-interaction
docker compose run --rm --no-deps app php artisan migrate --force
docker compose up -d app
```

Then use `docker compose run --rm --no-deps app php artisan ...` for workload and report commands. The app container runs Horizon; Redis is reachable as `redis`. The `.env` file remains local and is not copied into the image.

Run the test suite in the container with an in-memory database so `RefreshDatabase` cannot refresh the mounted development database:

```bash
docker compose run --rm --no-deps -e DB_DATABASE=:memory: app php artisan test --compact
```

## 6. Refresh commands

Dispatch a refresh for an individual account:

```bash
php artisan profiles:refresh {accountId}
```

Dispatch refreshes for accounts whose scheduled refresh time is due:

```bash
php artisan profiles:dispatch-due
```

Run the two-account workload:

```bash
php artisan profiles:run-workload
```

Generate the workload report:

```bash
php artisan profiles:report-workload
```

Recover the simulated rate-limited account:

```bash
php artisan profiles:recover-workload
```

Reproduce the old broken nested-payload handler, including its false success for 429 and 500 responses:

```bash
php artisan profiles:reproduce-bug
```

Run the deliberately failing baseline regression by itself (it is outside the normal test suites by design):

```bash
php artisan test tests/Reproductions/BrokenProfileHandlerTest.php --compact
```

That command is expected to exit non-zero with `Failed asserting that 0 is identical to 120000`. The fixed implementation is then verified by `php artisan test tests/Feature/RefreshProfileTest.php --compact`.

## 7. Refresh behavior

The service currently demonstrates:

- Asynchronous profile refreshes.
- Profile payload normalization.
- Validation and normalization of both legacy top-level and nested profile data, including top-level revision values.
- Acceptance of zero likes as a valid value.
- Rejection of missing, negative, or malformed likes.
- Profile revision comparison.
- Protection against older profile revisions overwriting newer data.
- Refresh-attempt history.
- Account-specific refresh scheduling.

## 8. Refresh scheduling rules

| Likes count | Refresh interval |
|---|---|
| Greater than 100,000 | 24 hours |
| 100,000 or below | 72 hours |

The scheduler checks for active accounts whose next refresh time is due.

## 9. Failure handling and workload simulation

The workload simulation uses two accounts and defaults to eight profile jobs for the rate-limited account, plus a separate healthy account job:

- **Rate-limited account:** Simulates HTTP 429 without `Retry-After`, with a randomized 5–15 second delay multiplied by the queue attempt number.
- **Healthy account:** Returns a valid profile response.

The jobs have per-profile unique identifiers, and a Redis throttle keyed by account allows one job every two seconds for each account. A failing account therefore cannot occupy every queue slot or run an unbounded burst, while healthy-account work remains independent.

Other simulator scenarios are `server_error_empty` (HTTP 500 with an empty body), `timeout`, and `permanent_failure`. HTTP 500 and timeouts use bounded retry backoff. Permanent failures and malformed profile responses are terminal for that delivery and are recorded as `permanent_failure` or `invalid_response`; they do not consume the transient retry window. These are simulator states; the configurable HTTP client is a generic integration and still needs an authorized upstream URL/response contract.

Failed attempts are retained for reporting and troubleshooting.

The recovery command switches the simulated rate-limited account to a healthy scenario and dispatches another refresh.

## 10. Duplicate and revision protection

Refresh jobs implement Laravel's unique-job mechanism per profile and an overlapping-job lock per profile. A queue-pending lease prevents the minute scheduler from repeatedly enqueueing work that is already queued or delayed.

Each profile stores its revision in a dedicated column. The write is an atomic conditional update (`WHERE revision < :new_revision`) inside the database transaction. A late older response is recorded as `ignored_stale`; an equal revision is `unchanged_revision`. Neither outcome throws or consumes retries, and both reschedule the account from the last good likes value.

Replay after a commit is covered by running the same job twice: the second delivery is `unchanged_revision` and does not create another profile. This is an application-level duplicate-delivery simulation, not a real worker process kill/Redis redelivery test.

## 11. Automated tests

Run:

```bash
php artisan test
```

Current automated coverage includes:

- Legacy and current JSON fixture normalization.
- Zero likes validation.
- Missing likes rejection.
- Negative likes rejection.
- Invalid likes rejection.
- 24-hour and 72-hour scheduling thresholds.
- Successful profile persistence with both payload formats.
- A failed HTTP 500 and timeout leaving the last good profile untouched.
- Jittered 429 retry metadata and immediate permanent failure.
- Configured HTTP requests using both response fixtures, plus 429/Retry-After, 5xx, 4xx, malformed JSON, and connection-failure mapping.
- Malformed profile payloads recorded as `invalid_response` without overwriting last-good data.
- Older response delivery after a newer response.
- Duplicate dispatch suppression and job replay after commit.

The normal suite is `php artisan test --compact` (**35 tests, 75 assertions passed** on Windows and in Linux PHP 8.4 with `DB_DATABASE=:memory:`). The intentionally failing baseline test under `tests/Reproductions/` is excluded from that suite and should be run separately as shown above. A real process crash between commit and acknowledgement and production upstream behavior still need integration validation.

## 12. Workload reporting

The workload report summarizes:

- Accounts in the workload.
- Stored likes and revisions.
- Refresh-attempt totals.
- Successful attempts.
- Failed attempts.
- Attempt totals grouped by status.

It also prints the successful refresh count, attempts per successful refresh, pending job count, and oldest waiting age. With Redis configured, the report reads the ready and delayed `profiles` queue payload timestamps and scopes them to the active workload run; it falls back to the account lease estimate if Redis queue inspection is unavailable. Capture the same seeded scenario before recovery and after recovery with `php artisan profiles:report-workload --phase=baseline` and `--phase=after`; do not compare runs with different `--burst` values. Reserved jobs are executing, not waiting, and are excluded from the waiting age.

Further reporting enhancements include queue throughput, average and percentile processing duration, retry counts, duplicate suppression, and workload-run-specific metrics.

## 13. Scaling considerations

The likely first bottleneck in this implementation is SQLite's single-writer behavior: every attempt inserts a `refresh_attempts` row and then updates it, while retries multiply those writes. Once writes move off SQLite, per-account throttling and the upstream's own limits are the next throughput constraints. Evidence to collect includes database write latency and lock waits, attempts per successful refresh, Redis memory and queue depth by account tier, and 429/5xx rates. The first scaling change should be moving to PostgreSQL or MySQL; then batch or sample attempt-history writes if database write volume remains dominant.

A workload of 50 million jobs per day requires approximately:

```text
50,000,000 / 86,400 = 579 jobs per second
```

This is an average requirement and does not account for peak traffic or retries.

At this scale, the architecture would also require:

- Horizontally scalable Redis queue workers.
- Queue partitioning and workload isolation.
- Per-account rate limiting and backoff.
- Database indexing and connection management.
- Distributed observability and alerting.
- Load testing and capacity planning.
- High availability and disaster recovery.

Increasing worker count alone cannot overcome upstream API rate limits.

## 14. Current limitations

- The workload defaults to simulated upstream responses. The configurable HTTP client needs an authorized production URL and provider-specific contract before use.
- Confirm with Sebastian whether the simulated workload is acceptable for the requested demonstration before presenting it as production-source data.
- Production deployment is not configured.
- Redis and database high availability are not configured.
- Distributed tracing and alerting are not implemented.
- Full-scale workload benchmarking has not been completed.
- The native Windows runtime cannot execute Horizon; use WSL/Linux with `pcntl` and `posix`. Horizon and the 5-profile Redis burst were exercised locally in Docker, not in production.
- A real process crash between commit and acknowledgement, broker redelivery, and production concurrency have not been verified.
- The workload metrics are instrumentation, not a production-scale benchmark; do not treat simulator throughput as upstream capacity.

## 15. Before-and-after evidence

The isolated baseline reproduction uses the same three response classes: nested HTTP 200, HTTP 429 with no `Retry-After`, and empty-body HTTP 500. Before the fix, the broken parser treated all three as successful and wrote zero likes for each response without a top-level `likes` key. The captured baseline test run reported **3 tests, 1 failed, 2 passed**; its failure was `Failed asserting that 0 is identical to 120000`.

| Same three first-attempt responses | Broken baseline | Fixed handler |
|---|---:|---:|
| Successful refresh outcomes | 3 (incorrectly includes 429 and 500) | 1 (only the valid HTTP 200) |
| Attempts per successful refresh | 1.00 (misleading: failures counted as success) | 3.00 for this deliberately one-attempt-per-response comparison |
| Oldest waiting queue job | Not queued in the isolated reproduction | Not queued in the isolated reproduction |
| Stored likes after nested response | 0 | Existing value preserved on failures; valid response parsed correctly |

This deterministic contract comparison is not a throughput benchmark. The following live run was captured in the local Linux PHP 8.4 + Horizon + Redis Compose setup using a five-profile rate-limited burst and one independent healthy profile. Both reports used run ID `4bc19a70-2470-4728-8ba0-ed43b5e3bad2`.

| Live metric | Before recovery | After recovery |
|---|---:|---:|
| Successful refreshes | 1 | 6 |
| Attempts per successful refresh | 5.00 | 2.00 |
| Waiting Redis jobs | 5 | 0 |
| Oldest waiting job age | 11.15 s | 0 s |
| Accounts with a pending lease | 1 | 0 |
| Rate-limited account outcomes | 4 `rate_limited` | 6 `rate_limited`, 5 `succeeded` |

The healthy account succeeded in the baseline while the rate-limited profiles waited. After `profiles:recover-workload`, all five rate-limited profiles reached revision 11 and the Redis queue drained. The highest recorded delivery attempt was 7, and `php artisan queue:failed` reported no failed jobs, demonstrating that throttle releases did not exhaust a fixed five-try limit. This is a local simulator run, not a provider-capacity benchmark.

## 16. Timeout and redelivery relationship

The job's maximum runtime (`$timeout`) is 45 seconds. Horizon's worker timeout is also 45 seconds, so the worker enforces the same upper bound. Redis `retry_after` is 150 seconds: this is 105 seconds longer than the worker timeout, giving the worker time to terminate and acknowledge/fail the reservation before Redis makes the job visible to another worker. If `retry_after` were shorter than the job/worker timeout, Redis could hand a still-running job to a second worker and cause concurrent duplicate work. Keep `job timeout <= worker timeout < retry_after`, and include shutdown/acknowledgement margin when changing these values. Account-throttle releases count delivery attempts, so the job uses a 30-minute `retryUntil()` timestamp instead of a fixed `tries` count; only thrown exceptions count toward `maxExceptions = 5`.

## 17. Time spent

Estimated effort from the project timestamps and implementation/setup work is about **6–7 hours**, including environment setup. This is an estimate, not a stopwatch measurement.

## 18. Production response plan

### First 15 minutes

1. **0–3 min:** Check Horizon supervisor state, Redis health, queue depth/oldest pending age, recent failures, and structured `profile.refresh.attempt` outcomes. Confirm whether failures are isolated to one account or systemic.
2. **3–6 min:** Pause or reduce the affected account's refresh rate; do not flush queues or delete the last known-good profiles. Preserve Horizon and application logs plus the attempt rows.
3. **6–10 min:** Classify 429, 500, timeout, permanent, stale, and malformed-payload outcomes. Verify that the last-good revision remains unchanged for failures and stale responses.
4. **10–15 min:** If the upstream recovered, run a single canary profile refresh, confirm its revision and likes, then gradually resume the affected account's burst while monitoring queue wait and retry rate.

### Rollout

- Apply the additive migration first, deploy the application and Composer lock, then restart Horizon so workers load the new code/config.
- Begin with one canary account and a small burst; verify a good response, a rate limit, and one stale response before expanding traffic.
- Increase Horizon process counts gradually and only after checking upstream limits and database write latency. Account throttling is enforced in middleware; do not remove it to chase queue throughput.
- Keep Redis `retry_after` above the worker/job timeout and verify the configured values in the deployed environment rather than relying only on `.env.example`.

### Roll back and recovery checks

- Roll back the application if valid responses are rejected, accepted revisions decrease, the last-good payload changes after an error, a terminal failure loops, or queue age/error rates exceed the deployment's agreed threshold.
- Stop new dispatches and drain/stop Horizon gracefully before reverting code. Do not run the migration's `down()` after multiple profiles have been stored for an account; that rollback restores the old account-unique index and can fail with duplicate profile rows. Use a forward-fix migration for schema rollback in production.
- After rollback or forward-fix, confirm Horizon is healthy, queue age is falling, no duplicate active work exists for one profile, the newest database revision remains monotonic, failures resume retrying only when transient, and one canary refresh succeeds.

## 19. Structured attempt logs

Each refresh attempt emits one structured log event containing `account_id`, `profile_id`, `job_id`, `attempt_number`, `outcome`, and `response_status`. Exception messages and credentials are deliberately excluded. Outcomes include `succeeded`, `unchanged_revision`, `ignored_stale`, `rate_limited`, `server_error`, `upstream_timeout`, `invalid_response`, `permanent_failure`, and `transient_failure`.

