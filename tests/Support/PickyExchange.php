<?php

namespace App\Tests\Support;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Exchanges that refuse a whole batch when it names a symbol they do not know.
 */
final class PickyExchange
{
    /**
     * @param list<string> $unknown
     */
    public static function binance(array $unknown): MockHttpClient
    {
        return new MockHttpClient(static function (string $method, string $url) use ($unknown): MockResponse {
            $symbols = (array) json_decode(self::query($url, 'symbols'), true, 512, JSON_THROW_ON_ERROR);
            if ([] !== array_intersect($symbols, $unknown)) {
                return new MockResponse('{"code":-1121,"msg":"Invalid symbol."}', ['http_code' => 400]);
            }

            return self::json(array_map(static fn ($symbol) => ['symbol' => $symbol, 'price' => '1.0'], $symbols));
        });
    }

    /**
     * @param list<string> $unknown
     */
    public static function kraken(array $unknown): MockHttpClient
    {
        return new MockHttpClient(static function (string $method, string $url) use ($unknown): MockResponse {
            $symbols = explode(',', self::query($url, 'pair'));
            if ([] !== array_intersect($symbols, $unknown)) {
                return self::json(['error' => ['EQuery:Unknown asset pair']]);
            }

            return self::json(['error' => [], 'result' => array_fill_keys($symbols, ['c' => ['1.0', '1']])]);
        });
    }

    private static function query(string $url, string $name): string
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $value = $query[$name] ?? null;

        return is_string($value) ? $value : throw new \LogicException("The request has no {$name} parameter.");
    }

    /**
     * @param array<mixed> $body
     */
    private static function json(array $body): MockResponse
    {
        return new MockResponse(json_encode($body, JSON_THROW_ON_ERROR));
    }
}
