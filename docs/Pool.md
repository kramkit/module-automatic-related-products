# Verify a PHP-FPM pool before cutover

Use the current supported PHP patch for your Magento version. Restart the isolated replacement pool with the matching OPcache extension after compilation. If you are comparing the PHP 8.4 builds used in development, choose the patched 8.4.29 build over 8.4.18. The [PHP changelog](https://www.php.net/ChangeLog-8.php) records runtime fixes. A passing request alone cannot identify the cause of an earlier worker signal.

## PHP 8.4 startup checks

For PHP 8.4, use a supported build that includes the [OPcache inheritance cache fix](https://www.php.net/ChangeLog-8.php#8.4.27) shipped in 8.4.27. The [upstream issue](https://github.com/php/php-src/issues/23637) documents how concurrent workers could see a class before its runtime cache was ready. The invalid cache read can surface in different operations, including argument verification and object property assignment. A stack trace alone cannot establish which operation invalidated the pointer. Confirm the build and settings of the actual FPM service. The CLI interpreter may use different files.

Before starting a new pool, run its own `php-fpm -v` and `php-fpm -t` with the intended configuration. A loader error for a missing symbol occurs before Magento starts. Install PHP, its extensions and linked libraries from a consistent package set, then verify startup again. A PHP execution timeout in generated code calls for checking compilation and deployment completeness. Keep these failures separate from a native worker signal.

Leave the new pool idle through at least one configured timeout interval before warmup. Record worker PIDs and check for exits even if the access log is empty. On the macOS development build of PHP-FPM 8.4.29, setting `php_admin_value[max_execution_time]` in the pool reproduced an idle `SIGALRM` at that interval. The test pool remained stable with the interpreter default and an explicit FPM `request_terminate_timeout`. These limits have different semantics. Check appropriate execution and wall-clock limits on the target host before deployment.

## Deployment sequence

1. Leave the active store on its healthy pool. Install dependencies and generate Magento code before directing requests to the replacement pool. Use the same extension set for CLI and FPM. Check the effective worker configuration and log destinations.
2. Keep the new origin private and reachable from the release host. Make sure the endpoint goes directly to that pool without a response cache or routing to existing pools. Select a stable, enabled store view, a simple salable source product and its known first automatic recommendation.
3. Run the check once per origin and store before sending concurrent traffic. Use the store-specific GraphQL URL and the SKUs from the fixture. For example, run the following on the release host.

```sh
php bin/magento kramkit:related:verify-pool \
  --endpoint=https://origin.example.com/graphql --store=default \
  --source=MACHINE --expected=FILTER
```

4. Require exit status 0 and inspect PHP-FPM and origin logs. Follow with concurrent requests for known, unknown and incompatible products. Verify the results, error rate, memory, worker replacements and request time against a healthy baseline. Admit traffic gradually only after these checks pass.

For an immutable release, benchmark the pool with the intended production OPcache settings. If timestamp checks are off, replace the pool on every code or generated-file change, including rollback. Leave timestamp checks enabled for installations that edit code in place.

## Size the pool for concurrent requests

Measure client latency, FPM request duration and CPU, the listen queue, available memory and database load together. Keep the status endpoint private. If client p95 rises while worker duration stays flat, check for queueing before changing selection rules. Use a representative mix of store traffic, including requests outside the module.

On an isolated pool, compare a small set of worker counts at the same client concurrency, then repeat in reverse order. Keep the catalog, queries, warmup and PHP settings fixed. Choose a count that leaves room for peak worker memory, OPcache, other services and database connections. Recheck error rates and tails at that count. The appropriate value of `pm.max_children` depends on the deployment.

## Check session cleanup when p99 jumps

On a store using PHP file sessions, guest requests that do not return cookies can leave one session file per request. A worker selected to collect expired sessions may have to scan the entire directory. With a one-in-a-hundred probability, even a small change in which requests run collection can move p99 substantially.

1. Inspect the effective session handler, directory, lifetime, `session.gc_probability` and `session.gc_divisor` in the target pool. Check for Magento configuration overrides and existing cleanup jobs. Record counts and durations without logging session identifiers or contents.
2. Compare the same warmed requests on an isolated pool with the same session lifetime. Time the cleanup callback separately. Check whether slow requests coincide with collection and whether they also delay requests queued behind them.
3. For file sessions, follow the [PHP session collection guide](https://www.php.net/manual/en/function.session-gc.php). Verify that a periodic collector can access the same directory with the same permissions, lifetime and filesystem namespace as the pool. Test one expired and one current disposable session. Confirm that only the expired one disappears.
4. Only after the replacement job is running and monitored, test a pool with `session.gc_probability=0`. Keep session creation and expiry enabled. Check cleanup duration, file growth, guest and signed-in responses, and queue time under sustained load. Restore the previous probability if cleanup stops working.

The module leaves session configuration unchanged. Redis, database and custom session handlers have their own expiry mechanisms. Review those separately.

## Check command behavior

The command sends two sequential, uncached GraphQL POST requests using the store header. A random missing SKU must return an empty list. The configured SKU must return the expected first product and complete price data. The client accepts HTTPS or HTTP over IPv4 loopback, follows no redirects and uses a 30-second timeout per request. No visitor identifiers or order data are needed.

Exit status 2 means the invocation is invalid. Exit status 1 means an unexpected result or a failed request, including a GraphQL error inside an HTTP 200 response. The command performs no automatic retry or traffic switch.

## Handling a failure

Keep the pool out of rotation. Preserve the timestamp, PHP and extension build identifiers, server errors and worker exit status. Check deployment completeness if a request times out generating classes. For a signal or a native crash, test a supported patched runtime on the same compiled release and repeat cold starts before serving traffic. A PHP exception handler cannot recover a terminated process. Keep the healthy pool available for rollback and investigate recurring crashes with the runtime maintainer.
