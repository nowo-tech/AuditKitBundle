<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal\Command;

use InvalidArgumentException;
use JsonException;
use Nowo\AuditKitBundle\Seal\AuditChainReaderInterface;
use Nowo\AuditKitBundle\Seal\AuditChainVerifierInterface;
use Nowo\AuditKitBundle\Seal\BrokenLink;
use Nowo\AuditKitBundle\Seal\ChainAnchor;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function file_get_contents;
use function is_array;
use function is_file;
use function is_string;
use function json_decode;
use function sprintf;

use const JSON_THROW_ON_ERROR;

/**
 * Since 2.3: verifies the hash chain; exit 1 on the first broken row. Since 2.4.0: exit {@see self::INACTIVE} (3) with
 * a warning while the chain is switched off (`sealing.active` false), unless `--allow-inactive`.
 *
 * @since 2.3.0
 */
#[AsCommand(name: self::NAME, description: 'Verify the action log hash chain (exit 1 on the first broken row, 3 while sealing is inactive)')]
final class VerifyAuditChainCommand extends Command
{
    public const NAME = 'nowo:audit-kit:verify';

    /** Since 2.4.0: exit code while the chain is inactive (nothing was verified). */
    public const INACTIVE = 3;

    public const INACTIVE_WARNING = 'Sealing is inactive (nowo_audit_kit.sealing.active is false): nothing was verified.';

    public function __construct(
        private readonly AuditChainVerifierInterface $verifier,
        private readonly ?AuditChainReaderInterface $reader = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('from', null, InputOption::VALUE_REQUIRED, 'First chain_seq to check (default: after the latest checkpoint; 1 walks from genesis)')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Check at most this many rows')
            ->addOption('anchor', null, InputOption::VALUE_REQUIRED, 'Check this anchor JSON file (nowo:audit-kit:anchor output) against the chain instead')
            ->addOption('allow-inactive', null, InputOption::VALUE_NONE, 'Exit 0 (still with a warning) while sealing is inactive, instead of 3');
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

        $anchorFile = $input->getOption('anchor');
        if (is_string($anchorFile)) {
            return $this->verifyAnchorFile($io, $anchorFile, $input->getOption('allow-inactive') === true);
        }

        $result = $this->verifier->verify($from === null ? null : (int) $from, $limit === null ? null : (int) $limit);
        if ($this->reader?->enabled() === false) {
            return $this->inactive($io, $input->getOption('allow-inactive') === true);
        }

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

    private function verifyAnchorFile(SymfonyStyle $io, string $file, bool $allowInactive): int
    {
        $json = is_file($file) ? file_get_contents($file) : false;
        try {
            $data   = json_decode($json === false ? '' : $json, true, 16, JSON_THROW_ON_ERROR);
            $anchor = ChainAnchor::fromArray(is_array($data) ? $data : []);
        } catch (JsonException|InvalidArgumentException $invalid) {
            $io->error(sprintf('%s is not a readable anchor file: %s', $file, $invalid->getMessage()));

            return Command::INVALID;
        }

        $result = $this->verifier->verifyAnchor($anchor);
        if ($this->reader?->enabled() === false) {
            return $this->inactive($io, $allowInactive);
        }

        if ($result->firstBroken instanceof BrokenLink) {
            $io->error(sprintf('Anchor at chain_seq %d does not match the chain: %s.', $anchor->headSeq, $result->firstBroken->reason->value));

            return Command::FAILURE;
        }

        $io->success(sprintf('Anchor at chain_seq %d (%s) matches the chain; head %d.', $anchor->headSeq, $anchor->headHash, $result->headSeq));

        return Command::SUCCESS;
    }

    /** ZES-AK-L1: a monitoring job keyed on the exit code must not go green while nothing is checked. */
    private function inactive(SymfonyStyle $io, bool $allowInactive): int
    {
        $io->warning(self::INACTIVE_WARNING);

        return $allowInactive ? Command::SUCCESS : self::INACTIVE;
    }
}
