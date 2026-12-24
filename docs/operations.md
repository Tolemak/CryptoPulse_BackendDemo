# Operational notes

[Polska wersja](operations.pl.md) | [README](../README.md)

- Trusted proxies: traffic goes Cloudflare, then the host reverse proxy, then the container. `trusted_proxies` in `config/packages/framework.yaml` lists the private ranges plus the Cloudflare ranges (https://www.cloudflare.com/ips/), so walking `X-Forwarded-For` back past these hops yields the real client IP. Forwarded host and port stay untrusted because nothing builds absolute URLs.
- Upstream rate limits (`config/packages/rate_limiter.yaml`): one token per upstream call; a full poll of every pair is a single batched call (Coinbase adds one per pair missing from its spot list). Public limits: Binance 6000 weight/min (a batch weighs 4), Kraken about 1 req/s, Coinbase 10k req/h, CoinGecko free tier about 5-15 req/min.
- `manual_refresh` is global, not per IP: it caps `POST /api/prices/refresh` for the whole API so clients cannot multiply upstream calls.
- One visitor can create 10 alerts per hour and have 20 active at once; a visitor is a full IPv4 address or an IPv6 /64 network. Deleting an active alert frees a place.
- Webhook URLs come from unauthenticated callers, so the webhook HTTP client must not act as a relay: redirects are refused (they would sidestep the URL check) and private or reserved ranges are blocked after DNS resolution.
- Cache entries carry a `SCHEMA_VERSION`; bump it in `PriceCacheService` / `AthCacheService` whenever `AggregatedPrice` / `AthInfo` changes shape. The ATH TTL (90000 s) sits slightly above its cron cadence so a late run leaves no gap; prices live 21600 s, see below.
- A median needs quotes from at least two exchanges. With fewer, the pair keeps its previous value and `updatedAt` (the sign that it is stale) for up to 21600 s after the last verified poll, then drops out; no alert is evaluated on an unverified price.
- `POST /api/prices/refresh` does not wait for the exchanges: the poll runs on `kernel.terminate`, after the response. It occupies that Apache worker until it finishes; the new prices show on the next read.
- Alert state changes use Redis scripts, and an expired hash is never recreated. One evaluator claims a delivery for at most 3000 s, sends, then marks the alert fired; a failure releases the claim, and an abandoned one expires. A price that returns during a delivery, or a newer claim, voids the older confirmation; a price observed before the one that was claimed changes nothing. Delivery is at-least-once: a run killed between sending and confirming sends again, so receivers should deduplicate on `alertId` and the crossing.
- Kraken uses legacy asset codes for two pairs (BTC as XBT, DOGE as XDG), see `PairSymbolMapper`.
- `config/services.yaml` defines fallback values for env vars that are not set; no `.env` is committed and real deployments provide actual environment variables.
- The Docker image installs `libonig5` next to `libonig-dev` because `mbstring.so` links against it at runtime and apt would otherwise remove it as an orphan when `libonig-dev` is purged.
- The runtime image has no Composer, tests or dev dependencies; opcache does not re-check timestamps, and Apache prefork is capped at 3 workers with a 64M PHP `memory_limit`, sized for a 1 GiB host. Its `HEALTHCHECK` hits `/robots.txt`, not `/api/health`, so a Redis outage does not mark the container unhealthy.
- The compose file is for local use: Redis is capped at 24 MB (48 MB container limit) with `noeviction`, so alerts, the system of record, are never dropped silently; writes fail instead of evicting.
- Compose hides the bundled Redis 8 modules, unused here, behind an empty `tmpfs` to save memory. Redis runs unmodified under AGPLv3.
- PHPStan ignores the unused `Kernel::getAllowedEnvs()` report because Symfony calls it through `KernelTrait`.
