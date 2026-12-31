# CryptoPulse

[![status: done](https://img.shields.io/badge/status-done-blue)](https://github.com/Tolemak/CryptoPulse_BackendDemo)

[Polska wersja](README.pl.md)

Symfony API that polls Binance, Kraken and Coinbase for crypto prices, keeps the median per pair (at least two exchanges) in Redis and sends webhook alerts when a price crosses a threshold. Redis is the only store, no SQL database. Frontend: [CryptoPulse_Frontend](https://github.com/Tolemak/CryptoPulse_Frontend).

**Live demo: [crypto-pulse.tolemak.pl](https://crypto-pulse.tolemak.pl/)**

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/Tolemak/CryptoPulse_Frontend/main/docs/board-dark-en.webp">
  <img alt="CryptoPulse board with cryptocurrency prices" src="https://raw.githubusercontent.com/Tolemak/CryptoPulse_Frontend/main/docs/board-light-en.webp">
</picture>

What the code shows:

- **Median price:** a price is saved only when at least two exchanges quote the pair.
- **Rate limits:** 60 API requests per minute and 10 new alerts per hour for one visitor; calls to the exchanges have their own limits.
- **Alerts with retries:** a webhook is tried up to 3 times. If it still fails, later polls try again while the price stays past the threshold.
- **Protected webhooks:** requests to private network addresses are blocked and redirects are not followed.

## Running

```bash
cd container
docker compose up -d --build
docker compose exec web-server composer install
docker compose exec web-server php bin/console app:poll-prices
```

API on `http://localhost:40057`. Without Docker: PHP 8.6, Composer, local Redis 8.12, then `composer install` and `php -S 127.0.0.1:8000 -t public`.

Prices are refreshed by cron, not by the app:

```
0 * * * * php bin/console app:poll-prices
0 3 * * * php bin/console app:refresh-ath
```

## API

```
GET    /api/health              {"ok":true}, 503 {"ok":false} if Redis is down
GET    /api/prices
GET    /api/prices/{pair}       BTC_USD, ETH_USD, SOL_USD
POST   /api/prices/refresh      once per 60 s, returns the cached prices and polls after the response
POST   /api/alerts              {pair, condition: above|below, threshold, webhookUrl}
GET    /api/alerts/{id}
DELETE /api/alerts/{id}
```

## Production image

After the checks pass on `master`, CI builds the whole runtime in `container/Dockerfile.app` (Composer `vendor`, Apache on port 8080 as a non-root user), pushes it as `ghcr.io/tolemak/cryptopulse-app:<commit sha>` (and `:latest`) and attaches a signed build provenance attestation. The server pulls the image and verifies the attestation itself; CI never connects to it.

## Tests

```bash
vendor/bin/phpunit
```

The tests need a running Redis. They flush the database in `TEST_REDIS_URL` (default `redis://localhost:6379/1`) and ignore `REDIS_URL`. In the Compose container, from `container/`:

```bash
docker compose exec -e TEST_REDIS_URL=redis://redis:6379/1 web-server vendor/bin/phpunit
```

## Operational notes

Limits, trusted proxies, webhooks, cache, alert state and the runtime image: [operational notes](docs/operations.md).
