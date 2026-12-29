<?php
declare(strict_types=1);

namespace KramKit\UrlRewriteRepair\Console;

use DomainException;
use InvalidArgumentException;
use KramKit\UrlRewriteRepair\Model\Repair;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class RepairCommand extends Command
{
    public function __construct(private readonly Repair $repair)
    {
        parent::__construct('kramkit:rewrite:repair');
    }

    protected function configure(): void
    {
        $this->setDescription('Preview a missing product rewrite or undo. Apply with the matching confirmation.')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Active store view code')
            ->addOption('product', null, InputOption::VALUE_REQUIRED, 'Product ID to restore')
            ->addOption('undo', null, InputOption::VALUE_REQUIRED, 'Repair ID to undo')
            ->addOption('history', null, InputOption::VALUE_NONE, 'Show the last 100 operations in this store')
            ->addOption('confirm', null, InputOption::VALUE_REQUIRED, 'Confirmation digest from the preview');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $store = (string) $input->getOption('store');
        $product = $input->getOption('product');
        $undo = $input->getOption('undo');
        $confirm = $input->getOption('confirm');
        $history = $input->getOption('history');
        try {
            if ($history && $product === null && $undo === null && $confirm === null) {
                $result = ['store' => $store, 'history' => $this->repair->history($store)];
            } elseif (!$history && ($product === null) !== ($undo === null) && ctype_digit($product ?? $undo)) {
                $action = $product !== null ? 'insert' : 'undo';
                $result = $this->repair->run($store, $action, (int) ($product ?? $undo), $confirm);
            } else {
                throw new InvalidArgumentException('Choose --product=ID, --undo=ID or --history alone.');
            }
            $status = isset($result['warning']) ? self::FAILURE : self::SUCCESS;
        } catch (InvalidArgumentException|DomainException $error) {
            $result = ['status' => 'blocked', 'message' => $error->getMessage()];
            $status = self::INVALID;
        }
        $output->writeln(json_encode(
            $result,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
        ), OutputInterface::OUTPUT_RAW);
        return $status;
    }
}
