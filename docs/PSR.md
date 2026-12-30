# PSR compliance

Package: `nowo-tech/ai-guard-bundle` (`symfony-bundle`)

| PSR | Status | Notes |
| --- | --- | --- |
| PSR-1 / PER Coding Style (PSR-12 successor) | **Adopted** | PHP-CS-Fixer (`@PER-CS` + `@PER-CS:risky`, `@Symfony`), `make cs-check` in CI |
| PSR-4 Autoloading | **Adopted** | `Nowo\AiGuardBundle\` maps to `src/`, `Nowo\AiGuardBundle\Tests\` to `tests/` |
| PSR-3 Logger | **Adopted** | Channel `ai_guard`; static messages with structured context (codes, ids, exception classes, the URL of a catalog source); never an address, a User-Agent or a secret. Default sink of the audit trail |
| PSR-6 Cache | **Adopted** | `psr/cache` is a requirement. `catalog.store: cache` keeps the accepted ranges in the pool `catalog.cache_pool` (`CacheRangesStore`); the rate-limit counters use the pools `challenge.rate_limit.cache_pool` and `appeals.rate_limit.cache_pool` |
| PSR-16 Simple cache | **N/A** | PSR-6 pools only |
| PSR-14 Event dispatcher | **Adopted** | The domain events are plain classes sent through `Psr\EventDispatcher\EventDispatcherInterface`; the access check is a named event, so that one uses Symfony's dispatcher |
| PSR-20 Clock | **Adopted** | Retention, challenge passes, appeals, allow entries, the age of the ranges and the reverse-DNS checks read an injected clock (`MockClock` in tests) |
| PSR-11 Container | **N/A** | No service receives a container or a service locator |
| PSR-18 HTTP client / PSR-17 HTTP factories | **N/A** | The only outbound calls are the range downloads. They need the pinned addresses (`resolve`) of the outbound URL guard, which PSR-18 cannot express, so `GuardedRangesFetcher` uses Symfony HttpClient behind the port `RangesFetcherInterface`: replace that service to use another client |
| PSR-7 HTTP messages / PSR-15 Middleware | **N/A** | A Symfony kernel listener and Symfony controllers: HttpFoundation requests and responses |
