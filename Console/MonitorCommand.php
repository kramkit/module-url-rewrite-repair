<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Console;

use DomainException;
use InvalidArgumentException;
use KramKit\UrlRewriteRepair\Model\Monitoring\History;
use KramKit\UrlRewriteRepair\Model\Monitoring\Queue;
use KramKit\UrlRewriteRepair\Model\Monitoring\Worker;
use KramKit\UrlRewriteRepair\Model\StoreScope;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class MonitorCommand extends Command
{
    public function __construct(
        private readonly StoreScope $scope,
        private readonly Queue $queue,
        private readonly Worker $worker,
        private readonly History $history
    ) {
        parent::__construct('kramkit:rewrite:monitor');
    }

    protected function configure(): void
    {
        $this->setDescription('Queue a product URL audit, advance pending work or show store progress.')
            ->addArgument('action', InputArgument::REQUIRED, 'queue, work or status')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Active store view code')
            ->addOption('cron', null, InputOption::VALUE_NONE, 'Include shared monitor job timestamps with status')
            ->addOption('pages', null, InputOption::VALUE_REQUIRED, 'Work budget of 1 to 100 pages');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $code = (string) $input->getOption('store');
            $action = $input->getArgument('action');
            $budget = $input->getOption('pages');
            $cron = (bool) $input->getOption('cron');
            if ($cron && $action !== 'status') {
                throw new InvalidArgumentException('Only status accepts --cron.');
            }
            if (!in_array($action, ['queue', 'work', 'status'], true)
                || ($budget !== null && ($action !== 'work' || !preg_match('/^(?:[1-9][0-9]?|100)$/D', $budget)))
            ) {
                throw new InvalidArgumentException('Use queue, status or work. Only work accepts --pages from 1 to 100.');
            }
            $id = (int) $this->scope->resolve($code)->getId();
            $status = 'status';
            if ($action === 'queue') {
                if (!$this->queue->enabled($id)) {
                    throw new DomainException('Enable URL monitoring for this store view first.');
                }
                $this->queue->request($id);
                $status = 'queued';
            } elseif ($action === 'work') {
                for ($i = 0; $i < (int) ($budget ?? 1); ++$i) {
                    $status = $this->worker->step($code);
                    if (!in_array($status, ['scanning', 'resolving'], true)) {
                        break;
                    }
                }
            }
            $report = $this->history->progress($code, $cron);
            $report = ['store' => $code, 'status' => $status] + $report;
            $exit = in_array($status, ['busy', 'paused', 'superseded'], true) ? self::INVALID : self::SUCCESS;
        } catch (DomainException | InvalidArgumentException $error) {
            $report = ['status' => 'blocked', 'message' => $error->getMessage()];
            $exit = self::INVALID;
        } catch (Throwable $error) {
            $report = ['status' => 'error', 'message' => 'Check the monitoring tables, cron logs and store configuration.'];
            $exit = self::FAILURE;
        }
        $output->writeln(json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), OutputInterface::OUTPUT_RAW);
        return $exit;
    }
}
