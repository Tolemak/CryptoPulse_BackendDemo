<?php

namespace App\Command;

use App\Service\Alert\AlertEvaluatorService;
use App\Service\Price\PriceRefreshService;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:poll-prices',
    description: 'Fetches current prices from every configured exchange, caches the aggregate, and evaluates alerts. Meant to run on a schedule (cron).',
)]
final class PollPricesCommand extends Command
{
    private const int LOCK_WAIT_SECONDS = 60;

    public function __construct(
        private readonly PriceRefreshService $refresh,
        private readonly AlertEvaluatorService $alerts,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $refreshed = $this->refresh->refreshAll(self::LOCK_WAIT_SECONDS);
        if (null === $refreshed) {
            $io->warning('Another refresh is still running, skipping this run.');

            return Command::SUCCESS;
        }

        if ([] === $refreshed->prices) {
            $this->logger->error('No pair could be refreshed.');

            return Command::FAILURE;
        }

        foreach ($refreshed->prices as $price) {
            $io->writeln(sprintf(
                '%s: %.2f (from %d exchange(s))',
                $price->pair->value,
                $price->median,
                count($price->breakdown),
            ));
        }

        $this->alerts->evaluate($refreshed->prices);

        return $refreshed->stored ? Command::SUCCESS : Command::FAILURE;
    }
}
