<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal\Command;

use Nowo\AuditKitBundle\Seal\AuditSealerInterface;
use Nowo\AuditKitBundle\Seal\SealLockedException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function sprintf;

/**
 * Since 2.3: seals pending action log rows (run it every minute). Exit 0 also when another run holds the lock.
 *
 * @since 2.3.0
 */
#[AsCommand(name: self::NAME, description: 'Seal pending action log rows into the hash chain')]
final class SealAuditChainCommand extends Command
{
    public const NAME = 'nowo:audit-kit:seal';

    /** Exit code of a run stopped by a conflict (EX_TEMPFAIL: try again later). */
    public const EXIT_CONFLICT = 75;

    public function __construct(private readonly AuditSealerInterface $sealer)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Seal at most this many rows');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io    = new SymfonyStyle($input, $output);
        $limit = $input->getOption('limit');
        if ($limit !== null && (int) $limit < 1) {
            $io->error('--limit must be at least 1.');

            return Command::INVALID;
        }

        try {
            $result = $this->sealer->seal($limit === null ? null : (int) $limit);
        } catch (SealLockedException $conflict) {
            $io->error(sprintf('%s: %s Run the command again in %d second(s).', $conflict->conflictCode(), $conflict->getMessage(), $conflict->retryAfterSeconds));

            return self::EXIT_CONFLICT;
        }

        if ($result->locked) {
            $io->note('Another sealing run holds the lock: nothing to do.');

            return Command::SUCCESS;
        }

        $io->success(sprintf('%d row(s) sealed; head chain_seq %d (%s).', $result->sealed, $result->headSeq, $result->headHash));

        return Command::SUCCESS;
    }
}
