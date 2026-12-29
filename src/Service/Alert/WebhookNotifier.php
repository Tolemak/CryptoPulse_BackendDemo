<?php

namespace App\Service\Alert;

use App\Dto\AlertTrigger;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Every webhook of a round is sent concurrently, so a poll waits for the
 * slowest receiver per attempt, not for the sum of all of them.
 */
class WebhookNotifier
{
    private const int MAX_ATTEMPTS = 3;
    private const int RETRY_DELAY_MS = 250;
    private const int MAX_RESPONSE_BYTES = 65536;

    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<AlertTrigger> $triggers
     *
     * @return array<string, bool> delivered or not, keyed by alert id
     */
    public function notifyAll(array $triggers): array
    {
        $pending = [];
        foreach ($triggers as $trigger) {
            $pending[$trigger->alert->id] = $trigger;
        }
        $delivered = array_fill_keys(array_keys($pending), false);

        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS && [] !== $pending; ++$attempt) {
            if ($attempt > 1) {
                usleep(self::RETRY_DELAY_MS * 1000);
            }

            foreach ($this->send($pending) as $alertId => $response) {
                if ($this->succeeded($pending[$alertId], $response, $attempt)) {
                    $delivered[$alertId] = true;
                    unset($pending[$alertId]);
                }
            }
        }

        foreach (array_keys($pending) as $alertId) {
            $this->logger->error('Webhook delivery failed after all retries.', ['alertId' => $alertId]);
        }

        return $delivered;
    }

    /**
     * @param array<string, AlertTrigger> $triggers
     *
     * @return array<string, ResponseInterface>
     */
    private function send(array $triggers): array
    {
        $responses = [];
        foreach ($triggers as $alertId => $trigger) {
            try {
                $responses[$alertId] = $this->client->request('POST', $trigger->alert->webhookUrl, [
                    'json' => self::payload($trigger),
                    // The limit bounds what is buffered while other receivers are awaited, hence uncompressed.
                    'headers' => ['Accept-Encoding' => 'identity'],
                    'on_progress' => self::limitResponseSize(...),
                ]);
            } catch (ExceptionInterface $e) {
                $this->logFailure('Webhook request could not be sent.', $trigger, $e);
            }
        }

        return $responses;
    }

    private function succeeded(AlertTrigger $trigger, ResponseInterface $response, int $attempt): bool
    {
        $alertId = $trigger->alert->id;

        try {
            $status = $response->getStatusCode();
        } catch (ExceptionInterface $e) {
            // The transfer can break after the status has already arrived.
            $status = $response->getInfo('http_code');
            if ($status < 200) {
                $this->logFailure('Webhook delivery attempt failed.', $trigger, $e, ['attempt' => $attempt]);

                return false;
            }
        }

        // Only the status counts: drop the body instead of downloading it.
        $response->cancel();

        if ($status < 200 || $status >= 300) {
            $this->logger->warning('Webhook answered with a non-2xx status.', ['alertId' => $alertId, 'attempt' => $attempt, 'status' => $status]);

            return false;
        }

        return true;
    }

    /**
     * Never the exception message: it quotes the webhook URL, which often carries a token.
     *
     * @param array<string, mixed> $context
     */
    private function logFailure(string $message, AlertTrigger $trigger, \Throwable $e, array $context = []): void
    {
        $this->logger->warning($message, $context + [
            'alertId' => $trigger->alert->id,
            'error' => $e::class,
            'host' => parse_url($trigger->alert->webhookUrl, PHP_URL_HOST),
        ]);
    }

    private static function limitResponseSize(int $downloaded): void
    {
        if ($downloaded > self::MAX_RESPONSE_BYTES) {
            throw new \LengthException('Webhook response is too large.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function payload(AlertTrigger $trigger): array
    {
        return [
            'alertId' => $trigger->alert->id,
            'pair' => $trigger->alert->pair->value,
            'condition' => $trigger->alert->condition->value,
            'threshold' => $trigger->alert->threshold,
            'price' => $trigger->price,
            'firedAt' => $trigger->firedAt->format(DATE_ATOM),
        ];
    }
}
