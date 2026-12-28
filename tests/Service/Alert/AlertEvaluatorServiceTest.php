<?php

namespace App\Tests\Service\Alert;

use App\Dto\AggregatedPrice;
use App\Dto\AlertTrigger;
use App\Dto\AlertView;
use App\Enum\AlertCondition;
use App\Enum\Pair;
use App\Service\Alert\AlertEvaluatorService;
use App\Service\Alert\AlertRepository;
use App\Service\Alert\WebhookNotifier;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Psr\Log\NullLogger;

final class AlertEvaluatorServiceTest extends TestCase
{
    private function priceAt(float $median, Pair $pair = Pair::BTC_USD): AggregatedPrice
    {
        return new AggregatedPrice($pair, $median, [], new \DateTimeImmutable());
    }

    private function alert(AlertCondition $condition, float $threshold, bool $fired, string $id = 'a1'): AlertView
    {
        return new AlertView($id, Pair::BTC_USD, $condition, $threshold, 'https://example.test/hook', new \DateTimeImmutable(), new \DateTimeImmutable('+1 day'), $fired);
    }

    public function testClaimsAndNotifiesWhenConditionFirstCrosses(): void
    {
        $alert = $this->alert(AlertCondition::Above, 60000.0, fired: false);
        $price = $this->priceAt(65000.0);

        $repo = $this->createMock(AlertRepository::class);
        $repo->method('findByPair')->willReturn([$alert]);
        $repo->expects(self::once())->method('claimDelivery')->with('a1')->willReturn('token');
        $repo->expects(self::once())->method('confirmDelivery')->with('a1', 'token');
        $repo->expects(self::never())->method('releaseDelivery');

        $notifier = $this->createMock(WebhookNotifier::class);
        $notifier->expects(self::once())->method('notifyAll')
            ->with([new AlertTrigger($alert, 65000.0, $price->updatedAt)])
            ->willReturn(['a1' => true]);

        (new AlertEvaluatorService($repo, $notifier, new NullLogger()))->evaluate([$price]);
    }

    public function testReleasesTheClaimWhenDeliveryFailsSoTheNextPollRetries(): void
    {
        $alert = $this->alert(AlertCondition::Above, 60000.0, fired: false);

        $repo = $this->createMock(AlertRepository::class);
        $repo->method('findByPair')->willReturn([$alert]);
        $repo->method('claimDelivery')->willReturn('token');
        $repo->expects(self::once())->method('releaseDelivery')->with('a1', 'token');
        $repo->expects(self::never())->method('confirmDelivery');

        $notifier = $this->createStub(WebhookNotifier::class);
        $notifier->method('notifyAll')->willReturn(['a1' => false]);

        (new AlertEvaluatorService($repo, $notifier, new NullLogger()))->evaluate([$this->priceAt(65000.0)]);
    }

    public function testReleasesTheClaimWhenSendingIsInterrupted(): void
    {
        $alert = $this->alert(AlertCondition::Above, 60000.0, fired: false);

        $repo = $this->createMock(AlertRepository::class);
        $repo->method('findByPair')->willReturn([$alert]);
        $repo->method('claimDelivery')->willReturn('token');
        $repo->expects(self::once())->method('releaseDelivery')->with('a1', 'token');
        $repo->expects(self::never())->method('confirmDelivery');

        $notifier = $this->createStub(WebhookNotifier::class);
        $notifier->method('notifyAll')->willThrowException(new \RuntimeException('interrupted'));

        $this->expectException(\RuntimeException::class);

        (new AlertEvaluatorService($repo, $notifier, new NullLogger()))->evaluate([$this->priceAt(65000.0)]);
    }

    public function testAPriceReturningWhileTheWebhookIsInFlightLeavesTheAlertArmed(): void
    {
        $redis = new Client($_ENV['REDIS_URL']);
        $redis->flushdb();
        $repo = new AlertRepository($redis);
        $repo->save('a1', Pair::BTC_USD, AlertCondition::Above, 60000.0, 'https://example.test/hook', new \DateTimeImmutable(), new \DateTimeImmutable('+1 day'), '8.8.4.40');

        $secondRun = new AlertEvaluatorService($repo, $this->createStub(WebhookNotifier::class), new NullLogger());
        $notifier = $this->createStub(WebhookNotifier::class);
        $notifier->method('notifyAll')->willReturnCallback(function () use ($secondRun): array {
            $secondRun->evaluate([$this->priceAt(55000.0)]);

            return ['a1' => true];
        });

        (new AlertEvaluatorService($repo, $notifier, new NullLogger()))->evaluate([$this->priceAt(65000.0)]);

        self::assertFalse($repo->get('a1')->fired);
        $redis->flushdb();
    }

    public function testAnOlderPriceEvaluatedDuringADeliveryDoesNotVoidIt(): void
    {
        $redis = new Client($_ENV['REDIS_URL']);
        $redis->flushdb();
        $repo = new AlertRepository($redis);
        $repo->save('a1', Pair::BTC_USD, AlertCondition::Above, 60000.0, 'https://example.test/hook', new \DateTimeImmutable(), new \DateTimeImmutable('+1 day'), '8.8.4.40');

        $older = new AggregatedPrice(Pair::BTC_USD, 55000.0, [], new \DateTimeImmutable('-1 minute'));
        $olderRun = new AlertEvaluatorService($repo, $this->createStub(WebhookNotifier::class), new NullLogger());
        $notifier = $this->createStub(WebhookNotifier::class);
        $notifier->method('notifyAll')->willReturnCallback(function () use ($olderRun, $older): array {
            $olderRun->evaluate([$older]);

            return ['a1' => true];
        });

        (new AlertEvaluatorService($repo, $notifier, new NullLogger()))->evaluate([$this->priceAt(65000.0)]);

        self::assertTrue($repo->get('a1')->fired);
        $olderRun->evaluate([$older]);
        self::assertTrue($repo->get('a1')->fired);
        $redis->flushdb();
    }

    public function testDoesNotNotifyWhenAnotherRunAlreadyClaimedTheAlert(): void
    {
        $alert = $this->alert(AlertCondition::Above, 60000.0, fired: false);

        $repo = $this->createMock(AlertRepository::class);
        $repo->method('findByPair')->willReturn([$alert]);
        $repo->method('claimDelivery')->willReturn(null);
        $repo->expects(self::never())->method('confirmDelivery');
        $repo->expects(self::never())->method('releaseDelivery');

        $notifier = $this->createMock(WebhookNotifier::class);
        $notifier->expects(self::never())->method('notifyAll');

        (new AlertEvaluatorService($repo, $notifier, new NullLogger()))->evaluate([$this->priceAt(65000.0)]);
    }

    public function testDoesNotFireWhenConditionNotCrossed(): void
    {
        $alert = $this->alert(AlertCondition::Above, 60000.0, fired: false);

        $repo = $this->createMock(AlertRepository::class);
        $repo->method('findByPair')->willReturn([$alert]);
        $repo->expects(self::never())->method('claimDelivery');
        $repo->expects(self::once())->method('rearm')->with('a1');

        $notifier = $this->createMock(WebhookNotifier::class);
        $notifier->expects(self::never())->method('notifyAll');

        (new AlertEvaluatorService($repo, $notifier, new NullLogger()))->evaluate([$this->priceAt(55000.0)]);
    }

    public function testDoesNotReFireWhileStillCrossed(): void
    {
        $alert = $this->alert(AlertCondition::Above, 60000.0, fired: true);

        $repo = $this->createMock(AlertRepository::class);
        $repo->method('findByPair')->willReturn([$alert]);
        $repo->expects(self::never())->method('claimDelivery');
        $repo->expects(self::never())->method('rearm');

        $notifier = $this->createMock(WebhookNotifier::class);
        $notifier->expects(self::never())->method('notifyAll');

        (new AlertEvaluatorService($repo, $notifier, new NullLogger()))->evaluate([$this->priceAt(70000.0)]);
    }

    public function testRearmsWithoutNotifyingWhenPriceCrossesBack(): void
    {
        $alert = $this->alert(AlertCondition::Above, 60000.0, fired: true);

        $repo = $this->createMock(AlertRepository::class);
        $repo->method('findByPair')->willReturn([$alert]);
        $repo->expects(self::once())->method('rearm')->with('a1');

        $notifier = $this->createMock(WebhookNotifier::class);
        $notifier->expects(self::never())->method('notifyAll');

        (new AlertEvaluatorService($repo, $notifier, new NullLogger()))->evaluate([$this->priceAt(50000.0)]);
    }

    public function testSendsEveryCrossedAlertOfThePollInOneBatch(): void
    {
        $btc = $this->alert(AlertCondition::Above, 60000.0, fired: false, id: 'btc');
        $eth = new AlertView('eth', Pair::ETH_USD, AlertCondition::Below, 3000.0, 'https://example.test/hook', new \DateTimeImmutable(), new \DateTimeImmutable('+1 day'), false);
        $btcPrice = $this->priceAt(65000.0);
        $ethPrice = $this->priceAt(2500.0, Pair::ETH_USD);

        $repo = $this->createStub(AlertRepository::class);
        $repo->method('findByPair')->willReturnCallback(fn (Pair $pair) => Pair::BTC_USD === $pair ? [$btc] : [$eth]);
        $repo->method('claimDelivery')->willReturn('token');

        $notifier = $this->createMock(WebhookNotifier::class);
        $notifier->expects(self::once())->method('notifyAll')
            ->with([new AlertTrigger($btc, 65000.0, $btcPrice->updatedAt), new AlertTrigger($eth, 2500.0, $ethPrice->updatedAt)])
            ->willReturn(['btc' => true, 'eth' => true]);

        (new AlertEvaluatorService($repo, $notifier, new NullLogger()))->evaluate([$btcPrice, $ethPrice]);
    }
}
