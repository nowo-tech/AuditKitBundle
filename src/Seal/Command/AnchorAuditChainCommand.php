<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal\Command;

use Nowo\AuditKitBundle\Seal\AuditChainAnchorInterface;
use Nowo\AuditKitBundle\Seal\AuditChainReaderInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * Since 2.3: writes (or returns) today's head anchor and prints it as JSON. Since 2.4.0: while the chain is switched
 * off (`sealing.active` false) it prints a warning on stderr and no anchor, and exits {@see self::INACTIVE} (3), unless
 * `--allow-inactive` (then the unsigned genesis anchor is printed and the exit code is 0).
 *
 * @since 2.3.0
 */
#[AsCommand(name: self::NAME, description: 'Write today\'s hash chain head anchor and print it as JSON (exit 3 while sealing is inactive)')]
final class AnchorAuditChainCommand extends Command
{
    public const NAME = 'nowo:audit-kit:anchor';

    /** Since 2.4.0: exit code while the chain is inactive (nothing was anchored). */
    public const INACTIVE = 3;

    public const INACTIVE_WARNING = 'Sealing is inactive (nowo_audit_kit.sealing.active is false): nothing was anchored.';

    public function __construct(
        private readonly AuditChainAnchorInterface $anchor,
        private readonly ?AuditChainReaderInterface $reader = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('force', null, InputOption::VALUE_NONE, 'Write a new anchor even when today already has one')
            ->addOption('allow-inactive', null, InputOption::VALUE_NONE, 'Exit 0 and print the (meaningless) genesis anchor while sealing is inactive, instead of exit 3');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $anchor = $this->anchor->anchor($input->getOption('force') === true);
        if ($this->reader?->enabled() === false) {
            // ZES-AK-L1: an external anchoring job (WORM upload) must not store a meaningless anchor without a signal.
            ($output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output)->writeln('<comment>[WARNING] ' . self::INACTIVE_WARNING . '</comment>');
            if ($input->getOption('allow-inactive') !== true) {
                return self::INACTIVE;
            }
        }

        $output->writeln(json_encode($anchor->toArray(), JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        return Command::SUCCESS;
    }
}
