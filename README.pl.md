# CryptoPulse

[![status: done](https://img.shields.io/badge/status-done-blue)](https://github.com/Tolemak/CryptoPulse_BackendDemo)

[English version](README.md)

API w Symfony, które pobiera ceny krypto z Binance, Kraken i Coinbase, trzyma medianę dla każdej pary (z co najmniej dwóch giełd) w Redisie i wysyła alerty webhookiem, gdy cena przekroczy próg. Redis to jedyny magazyn, bez bazy SQL. Frontend: [CryptoPulse_Frontend](https://github.com/Tolemak/CryptoPulse_Frontend).

## Uruchomienie

```bash
cd container
docker compose up -d --build
docker compose exec web-server composer install
docker compose exec web-server php bin/console app:poll-prices
```

API pod `http://localhost:40057`. Bez Dockera: PHP 8.6, Composer, lokalny Redis 8.12, potem `composer install` i `php -S 127.0.0.1:8000 -t public`.

Obraz produkcyjny: po zielonych testach na `master` CI buduje cały runtime z `container/Dockerfile.app` (`vendor` z Composera, Apache na porcie 8080 bez roota), wypycha go jako `ghcr.io/tolemak/cryptopulse-app:<sha commita>` (i `:latest`) i dołącza podpisane poświadczenie pochodzenia builda. Serwer sam pobiera obraz i weryfikuje poświadczenie; CI nigdy się z nim nie łączy.

Ceny odświeża cron, nie aplikacja:

```
0 * * * * php bin/console app:poll-prices
0 3 * * * php bin/console app:refresh-ath
```

## API

```
GET    /api/health              {"ok":true}, 503 {"ok":false} gdy Redis nie odpowiada
GET    /api/prices
GET    /api/prices/{pair}       BTC_USD, ETH_USD, SOL_USD
POST   /api/prices/refresh      raz na 60 s, zwraca ceny z cache i odpytuje giełdy po odpowiedzi
POST   /api/alerts              {pair, condition: above|below, threshold, webhookUrl}
GET    /api/alerts/{id}
DELETE /api/alerts/{id}
```

## Testy

```bash
vendor/bin/phpunit
```

Testy wymagają działającego Redisa. Czyszczą bazę z `TEST_REDIS_URL` (domyślnie `redis://localhost:6379/1`), a `REDIS_URL` ignorują. W kontenerze Compose, z katalogu `container/`:

```bash
docker compose exec -e TEST_REDIS_URL=redis://redis:6379/1 web-server vendor/bin/phpunit
```

## Uwagi operacyjne

Limity, zaufane proxy, webhooki, cache, stan alertów i obraz: [uwagi operacyjne](docs/operations.pl.md).
