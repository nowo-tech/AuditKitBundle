<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal\Command;

use Nowo\AuditKitBundle\Seal\AuditChainVerifierInterface;
use Nowo\AuditKitBundle\Seal\BrokenLink;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function sprintf;

/**
 * Since 2.3: verifies the hash chain; exit 1 on the first broken row.
 *
 * @since 2.3.0
 */
#[AsCommand(name: self::NAME, description: 'Verify the action log hash chain (exit 1 on the first broken row)')]
final class VerifyAuditChainCommand extends Command
{
    public const NAME = 'nowo:audit-kit:verify';

    public function __construct(private readonly AuditChainVerifierInterface $verifier)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('from', null, InputOption::VALUE_REQUIRED, 'First chain_seq to check (default: after the latest checkpoint; 1 walks from genesis)')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Check at most this many rows');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io    = new SymfonyStyle($input, $output);
        $from  = $input->getOption('from');
        $limit = $input->getOption('limit');
        if (($from !== null && (int) $from < 1) || ($limit !== null && (int) $limit < 1)) {
            $io->error('--from and --limit must be at least 1.');

            return Command::INVALID;
        }

        $result = $this->verifier->verify($from === null ? null : (int) $from, $limit === null ? null : (int) $limit);
        if ($result->firstBroken instanceof BrokenLink) {
            $io->error(sprintf(
                'Broken at chain_seq %d (action log id %s): %s. Checked %d row(s) from %d.',
                $result->firstBroken->chainSeq,
                $result->firstBroken->actionLogId ?? '-',
                $result->firstBroken->reason->value,
                $result->rowsChecked,
                $result->checkedFrom,
            ));

            return Command::FAILURE;
        }

        $io->success(sprintf('%d row(s) verified (chain_seq %d to %d); head %d (%s).', $result->rowsChecked, $result->checkedFrom, $result->checkedTo, $result->headSeq, $result->headHash));

        return Command::SUCCESS;
    }
}
