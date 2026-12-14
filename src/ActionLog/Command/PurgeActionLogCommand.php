<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\ActionLog\Command;

use DateTimeImmutable;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\AuditKitBundle\ActionLog\AbstractActionLog;
use Nowo\AuditKitBundle\ActionLog\AbstractIdActionLog;
use Nowo\AuditKitBundle\ActionLog\ActionLogRepository;
use Nowo\AuditKitBundle\Seal\AuditCheckpointWriterInterface;
use Nowo\AuditKitBundle\Seal\SealLockedException;
use Nowo\AuditKitBundle\Settings\AuditKitConfig;
use Nowo\AuditKitBundle\Settings\AuditKitConfigProviderInterface;
use Nowo\TransactionDoctrine\ConflictCode;
use Nowo\TransactionDoctrine\WriteUnit\ConcurrencyConflict;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function is_array;
use function sprintf;

/**
 * Deletes action log rows older than N days, in keyset batches.
 *
 * Without `--action`, only the configured `nowo_audit_kit.action_log.purge.actions` are purged (e.g. page views,
 * keeping audit rows). `--all-actions` purges every action; with no action list and no flag the command refuses.
 */
#[AsCommand(name: self::NAME, description: 'Delete action log rows older than N days (configured actions by default)')]
final class PurgeActionLogCommand extends Command
{
    public const NAME = 'nowo:audit-kit:action-log:purge';

    /** Since 1.17: exit code of a run stopped by a lock conflict (EX_TEMPFAIL: try again later). */
    public const EXIT_CONFLICT = 75;

    /** Since 2.3: reason of the hash-chain checkpoint written before a purge. */
    public const CHECKPOINT_REASON = 'retention_purge';

    /**
     * @param class-string<AbstractActionLog>|class-string<AbstractIdActionLog> $entityClass
     * @param list<string> $defaultActions
     */
    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly string $entityClass,
        private readonly array $defaultActions = [],
        private readonly int $defaultDays = 90,
        private readonly int $batchSize = ActionLogRepository::DEFAULT_BATCH_SIZE,
        private readonly ?ClockInterface $clock = null,
        private readonly ?AuditCheckpointWriterInterface $checkpoints = null,
        private readonly ?AuditKitConfigProviderInterface $settings = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('older-than-days', null, InputOption::VALUE_REQUIRED, 'Keep rows from the last N days (default: the configured retention, read on every run)')
            ->addOption('action', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Action to purge (repeatable); defaults to the configured purge actions')
            ->addOption('all-actions', null, InputOption::VALUE_NONE, 'Purge every action (ignores the configured list)')
            ->addOption('batch-size', null, InputOption::VALUE_REQUIRED, 'Rows deleted per batch (default: the configured batch size, read on every run)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        // REQ-RUNTIME-004: the defaults come from the settings port on every run (never from the container build).
        $settings  = $this->settings?->current() ?? new AuditKitConfig($this->defaultDays, $this->batchSize);
        $days      = $input->getOption('older-than-days');
        $days      = $days === null ? $settings->purgeOlderThanDays : (int) $days;
        $batchSize = $input->getOption('batch-size');
        $batchSize = $batchSize === null ? $settings->purgeBatchSize : (int) $batchSize;
        if ($days === null) {
            // Fails closed: the command deletes data, so an invalid or unavailable retention never falls back to a default.
            $io->error('The configured action log retention is not valid (a whole number of days, at least 1): nothing was deleted. Fix the setting or pass --older-than-days.');

            return Command::INVALID;
        }
        if ($days < 1 || $batchSize < 1) {
            $io->error('--older-than-days and --batch-size must be at least 1.');

            return Command::INVALID;
        }

        $actions = null;
        if ($input->getOption('all-actions') !== true) {
            $option  = $input->getOption('action');
            $actions = is_array($option) && $option !== [] ? array_values(array_map(strval(...), $option)) : $this->defaultActions;
            if ($actions === []) {
                $io->error('No action to purge: pass --action=<key> (repeatable), configure nowo_audit_kit.action_log.purge.actions, or use --all-actions.');

                return Command::INVALID;
            }
        }

        $repository = $this->registry->getRepository($this->entityClass);
        if (!$repository instanceof ActionLogRepository) {
            $repository = new ActionLogRepository($this->registry, $this->entityClass);
        }

        // REQ-DI-001: the cutoff comes from the injected PSR-20 clock (the bundle wires the app clock service).
        $now     = $this->clock?->now() ?? new DateTimeImmutable();
        $cutoff  = $now->modify(sprintf('-%d days', $days));
        $deleted = 0;
        try {
            if ($this->checkpoints instanceof AuditCheckpointWriterInterface) {
                // Since 2.3: with sealing on, a checkpoint at the chain head first, under the seal lock (none when
                // nothing is deleted).
                // @igor-ignore - checkpoint() only calls the closure while it holds the lock; it never keeps it.
                $this->checkpoints->checkpoint(self::CHECKPOINT_REASON, null, static function (callable $keepAlive) use ($repository, $cutoff, $actions, $batchSize, &$deleted): int {
                    // @igor-ignore - purgeBefore() only calls the callback between batches; it never keeps it.
                    return $deleted = $repository->purgeBefore($cutoff, $actions, $batchSize, static function () use ($keepAlive): void {
                        $keepAlive();
                    });
                });
            } else {
                $deleted = $repository->purgeBefore($cutoff, $actions, $batchSize);
            }
        } catch (SealLockedException $locked) {
            $io->error(sprintf('%s: %s Run the command again in %d second(s) or later.', $locked->conflictCode(), $locked->getMessage(), $locked->retryAfterSeconds));

            return self::EXIT_CONFLICT;
        } catch (ConcurrencyConflict $conflict) {
            $code = ConflictCode::forFailure($conflict);
            $io->error(sprintf(
                '%s: the action log purge met a database lock conflict (%s). %s',
                $code->value,
                $conflict->kind->value,
                $code->retrySafe()
                    ? sprintf('Nothing was deleted: run the command again in %d second(s) or later.', $conflict->retryAfterSeconds() ?? 1)
                    : 'Some rows were already deleted and stay deleted: run the command again to delete the rest.',
            ));

            return self::EXIT_CONFLICT;
        }
        $io->success(sprintf(
            'Action log: %d row(s) older than %d days purged (%s).',
            $deleted,
            $days,
            $actions === null ? 'all actions' : implode(', ', $actions),
        ));

        return Command::SUCCESS;
    }
}
