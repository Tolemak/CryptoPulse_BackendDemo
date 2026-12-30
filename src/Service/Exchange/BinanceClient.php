<?php

namespace App\Service\Exchange;

use App\Enum\Exchange;
use App\Exception\UnknownSymbolException;

final class BinanceClient extends BatchExchangeClient
{
    private const int INVALID_SYMBOL = -1121;

    public function exchange(): Exchange
    {
        return Exchange::Binance;
    }

    protected function requestPrices(array $pairs): array
    {
        $pairValuesBySymbol = [];
        foreach ($pairs as $pair) {
            $pairValuesBySymbol[$this->symbolMapper->toBinanceSymbol($pair)] = $pair->value;
        }

        $response = $this->client->request('GET', '/api/v3/ticker/price', [
            'query' => ['symbols' => json_encode(array_keys($pairValuesBySymbol), JSON_THROW_ON_ERROR)],
        ]);
        if (400 === $response->getStatusCode() && self::INVALID_SYMBOL === ($response->toArray(false)['code'] ?? null)) {
            throw new UnknownSymbolException();
        }

        $prices = [];
        foreach ($this->decode($response) as $row) {
            if (!is_array($row) || !is_string($row['symbol'] ?? null)) {
                continue;
            }

            $pairValue = $pairValuesBySymbol[$row['symbol']] ?? null;
            $price = PriceValue::positive($row['price'] ?? null);
            if (null !== $pairValue && null !== $price) {
                $prices[$pairValue] = $price;
            }
        }

        return $prices;
    }
}
