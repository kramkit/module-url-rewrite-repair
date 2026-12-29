<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Console;

use InvalidArgumentException;
use KramKit\UrlRewriteRepair\Model\Audit;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class AuditCommand extends Command
{
    public function __construct(private readonly Audit $audit)
    {
        parent::__construct('kramkit:rewrite:audit');
    }

    protected function configure(): void
    {
        $this->setDescription('Check one page of direct URLs or redirects in a store view.')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Active store view code')
            ->addOption('type', null, InputOption::VALUE_REQUIRED, 'product, category or redirect', 'product')
            ->addOption('after', null, InputOption::VALUE_REQUIRED, 'Exclusive entity or rewrite ID cursor', '0')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Records per page (1–100)', '25')
            ->addOption('fail-on-findings', null, InputOption::VALUE_NONE, 'Exit with status 3 for a nonempty result');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $store = (string) $input->getOption('store');
        $type = (string) $input->getOption('type');
        try {
            $after = $input->getOption('after');
            $limit = $input->getOption('limit');
            if (!ctype_digit($after) || !ctype_digit($limit)) {
                throw new InvalidArgumentException('Use decimal integers for --after and --limit.');
            }
            $report = $this->audit->scan($store, $type, (int) $after, (int) $limit);
        } catch (InvalidArgumentException $error) {
            $output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);
            return self::INVALID;
        }
        $output->writeln(json_encode(
            ['store' => $store, 'type' => $type, 'after' => (int) $after] + $report,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
        ), OutputInterface::OUTPUT_RAW);
        return $input->getOption('fail-on-findings') && $report['findings'] ? 3 : self::SUCCESS;
    }
}
