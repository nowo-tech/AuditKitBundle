<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal\Command;

use Nowo\AuditKitBundle\Seal\AuditChainAnchorInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * Since 2.3: writes (or returns) today's head anchor and prints it as JSON.
 *
 * @since 2.3.0
 */
#[AsCommand(name: self::NAME, description: 'Write today\'s hash chain head anchor and print it as JSON')]
final class AnchorAuditChainCommand extends Command
{
    public const NAME = 'nowo:audit-kit:anchor';

    public function __construct(private readonly AuditChainAnchorInterface $anchor)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('force', null, InputOption::VALUE_NONE, 'Write a new anchor even when today already has one');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $anchor = $this->anchor->anchor($input->getOption('force') === true);
        $output->writeln(json_encode($anchor->toArray(), JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        return Command::SUCCESS;
    }
}
