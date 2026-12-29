<?php

namespace App\Tests\Service\Alert;

use App\Dto\AlertTrigger;
use App\Dto\AlertView;
use App\Enum\AlertCondition;
use App\Enum\Pair;
use App\Service\Alert\WebhookNotifier;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bridge\PhpUnit\Attribute\TimeSensitive;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class WebhookNotifierTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function privateWebhookUrlProvider(): iterable
    {
        yield 'loopback' => ['http://127.0.0.1:9999/hook', '127.0.0.1'];
        yield 'link-local metadata' => ['http://169.254.169.254/latest/meta-data/', '169.254.169.254'];
        yield 'private range' => ['http://192.168.1.20/hook', '192.168.1.20'];
    }

    /**
     * Asserts the address is refused as blocked rather than merely unreachable -
     * a plain client would also fail here, just for the wrong reason.
     */
    #[DataProvider('privateWebhookUrlProvider')]
    public function testWebhookClientRefusesPrivateAddresses(string $webhookUrl, string $blockedIp): void
    {
        self::bootKernel();
        $client = self::getContainer()->get('app.http_client.webhook');
        self::assertInstanceOf(HttpClientInterface::class, $client);

        try {
            $client->request('POST', $webhookUrl)->getStatusCode();
            self::fail('Expected the request to be blocked.');
        } catch (TransportExceptionInterface $e) {
            self::assertStringContainsString($blockedIp, $e->getMessage());
            self::assertStringContainsString('blocked', $e->getMessage());
        }
    }

    public function testReportsFailureWhenDeliveryIsBlocked(): void
    {
        self::bootKernel();
        $notifier = self::getContainer()->get(WebhookNotifier::class);
        self::assertInstanceOf(WebhookNotifier::class, $notifier);

        $trigger = self::trigger('test-alert', 'http://169.254.169.254/latest/meta-data/');

        self::assertSame(['test-alert' => false], $notifier->notifyAll([$trigger]));
    }

    public function testPostsTheAlertPayload(): void
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) {
            self::assertSame('POST', $method);
            self::assertSame('https://example.test/hook', $url);
            $body = json_decode($options['body'], true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(['alertId' => 'a1', 'pair' => 'BTC_USD', 'condition' => 'above', 'threshold' => 60000.0, 'price' => 65000.5, 'firedAt' => '2026-01-02T03:04:05+00:00'], $body);

            return new MockResponse('', ['http_code' => 204]);
        });

        self::assertSame(['a1' => true], (new WebhookNotifier($httpClient, new NullLogger()))->notifyAll([self::trigger('a1')]));
    }

    public function testRetriesUntilTheReceiverAnswers2xx(): void
    {
        $httpClient = new MockHttpClient([
            new MockResponse('', ['http_code' => 500]),
            new MockResponse('', ['http_code' => 200]),
        ]);

        self::assertSame(['a1' => true], (new WebhookNotifier($httpClient, new NullLogger()))->notifyAll([self::trigger('a1')]));
        self::assertSame(2, $httpClient->getRequestsCount());
    }

    #[TimeSensitive]
    public function testEveryAttemptOfAnAlertCarriesTheSameFiredAt(): void
    {
        $sent = [];
        $statuses = [503, 503, 200, 503, 503, 200];
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$sent, &$statuses): MockResponse {
            $body = json_decode($options['body'], true, 512, JSON_THROW_ON_ERROR);
            $sent[$body['alertId']][] = $body['firedAt'];

            return new MockResponse('', ['http_code' => array_shift($statuses)]);
        });
        $notifier = new WebhookNotifier($httpClient, new NullLogger());

        self::assertSame(['a1' => true], $notifier->notifyAll([self::trigger('a1')]));
        self::assertSame(['a2' => true], $notifier->notifyAll([self::trigger('a2', firedAt: '2026-01-02T04:00:00+00:00')]));
        self::assertSame([
            'a1' => array_fill(0, 3, '2026-01-02T03:04:05+00:00'),
            'a2' => array_fill(0, 3, '2026-01-02T04:00:00+00:00'),
        ], $sent);
    }

    public function testGivesUpAfterThreeAttemptsAndCountsRedirectsAsFailures(): void
    {
        $httpClient = new MockHttpClient(fn () => new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => 'http://127.0.0.1/']]));

        self::assertSame(['a1' => false], (new WebhookNotifier($httpClient, new NullLogger()))->notifyAll([self::trigger('a1')]));
        self::assertSame(3, $httpClient->getRequestsCount());
    }

    public function testOnlyFailedDeliveriesAreRetried(): void
    {
        $attempts = [];
        $httpClient = new MockHttpClient(function (string $method, string $url) use (&$attempts): MockResponse {
            $attempts[] = $url;

            return str_contains($url, 'down')
                ? throw new TransportException('Connection refused.')
                : new MockResponse('', ['http_code' => 200]);
        });

        $result = (new WebhookNotifier($httpClient, new NullLogger()))->notifyAll([
            self::trigger('ok', 'https://up.example.test/hook'),
            self::trigger('ko', 'https://down.example.test/hook'),
        ]);

        self::assertSame(['ok' => true, 'ko' => false], $result);
        self::assertCount(4, $attempts);
    }

    public function testARequestThatCannotBeSentIsAFailureNotACrash(): void
    {
        $httpClient = new MockHttpClient(fn () => throw new TransportException('Unsupported scheme.'));

        $result = (new WebhookNotifier($httpClient, new NullLogger()))->notifyAll([self::trigger('a1', 'gopher://example.test/hook')]);

        self::assertSame(['a1' => false], $result);
    }

    /**
     * @return iterable<string, array{\Closure(): MockResponse}>
     */
    public static function unusableBodyProvider(): iterable
    {
        yield 'over the limit' => [static fn () => new MockResponse(str_repeat('a', 65537))];
        yield 'never arrives' => [static fn () => new MockResponse((static function () {
            yield '';
        })())];
        yield 'breaks after the status' => [static fn () => new MockResponse('', ['error' => 'transfer closed'])];
    }

    /**
     * The receiver has accepted the notification, so sending it again would duplicate it.
     *
     * @param \Closure(): MockResponse $response
     */
    #[DataProvider('unusableBodyProvider')]
    public function testA2xxStatusIsADeliveryWhateverHappensToTheBody(\Closure $response): void
    {
        $httpClient = new MockHttpClient($response);

        self::assertSame(['a1' => true], (new WebhookNotifier($httpClient, new NullLogger()))->notifyAll([self::trigger('a1')]));
        self::assertSame(1, $httpClient->getRequestsCount());
    }

    public function testTheBodyIsNotDownloaded(): void
    {
        $client = new class(new MockHttpClient(new MockResponse('ignored'))) implements HttpClientInterface {
            use DecoratorTrait {
                request as private send;
            }

            public ?ResponseInterface $response = null;

            /** @param array<mixed> $options */
            public function request(string $method, string $url, array $options = []): ResponseInterface
            {
                return $this->response = $this->send($method, $url, $options);
            }
        };

        (new WebhookNotifier($client, new NullLogger()))->notifyAll([self::trigger('a1')]);

        self::assertTrue($client->response?->getInfo('canceled'));
    }

    public function testARefusedConnectionIsAFailure(): void
    {
        $notifier = new WebhookNotifier(HttpClient::create(), new NullLogger());

        self::assertSame(['a1' => false], $notifier->notifyAll([self::trigger('a1', 'http://127.0.0.1:1/hook')]));
    }

    public function testAsksForAnUncompressedResponseSoTheLimitCountsWhatIsBuffered(): void
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            self::assertContains('Accept-Encoding: identity', $options['headers']);

            return new MockResponse();
        });

        self::assertSame(['a1' => true], (new WebhookNotifier($httpClient, new NullLogger()))->notifyAll([self::trigger('a1')]));
    }

    /**
     * Runs the wired notifier and reads what reached the log, so the HTTP
     * client's own messages are covered too.
     */
    public function testTheWebhookUrlNeverReachesTheLog(): void
    {
        self::bootKernel();
        $log = self::$kernel?->getLogDir().'/test.log';
        file_put_contents($log, '');
        $notifier = self::getContainer()->get(WebhookNotifier::class);
        self::assertInstanceOf(WebhookNotifier::class, $notifier);

        $notifier->notifyAll([self::trigger('a1', 'http://169.254.169.254/hook/secret-token?key=secret-key')]);

        $written = (string) file_get_contents($log);
        self::assertStringContainsString('169.254.169.254', $written);
        self::assertStringContainsString('TransportException', $written);
        self::assertStringNotContainsString('secret-', $written);
    }

    private static function trigger(string $id, string $webhookUrl = 'https://example.test/hook', string $firedAt = '2026-01-02T03:04:05+00:00'): AlertTrigger
    {
        $alert = new AlertView($id, Pair::BTC_USD, AlertCondition::Above, 60000.0, $webhookUrl, new \DateTimeImmutable(), new \DateTimeImmutable('+1 day'), false);

        return new AlertTrigger($alert, 65000.5, new \DateTimeImmutable($firedAt));
    }
}
