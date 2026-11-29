<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * Since 2.3: outcome of one verification run, for the host to store and show.
 *
 * `checkedFrom` is the first chain_seq looked at, `checkedTo` the last one (0 when nothing was checked); `headSeq` /
 * `headHash` describe the chain when the run started.
 *
 * @since 2.3.0
 */
final readonly class VerificationResult
{
    public function __construct(
        public bool $ok,
        public int $checkedFrom,
        public int $checkedTo,
        public int $rowsChecked,
        public int $headSeq,
        public string $headHash,
        public ?BrokenLink $firstBroken,
        public DateTimeImmutable $startedAt,
        public DateTimeImmutable $finishedAt,
    ) {
    }

    /**
     * @return array{ok: bool, checkedFrom: int, checkedTo: int, rowsChecked: int, headSeq: int, headHash: string, firstBroken: array{chainSeq: int, actionLogId: int|null, reason: string}|null, startedAt: string, finishedAt: string}
     */
    public function toArray(): array
    {
        return [
            'ok'          => $this->ok,
            'checkedFrom' => $this->checkedFrom,
            'checkedTo'   => $this->checkedTo,
            'rowsChecked' => $this->rowsChecked,
            'headSeq'     => $this->headSeq,
            'headHash'    => $this->headHash,
            'firstBroken' => $this->firstBroken?->toArray(),
            'startedAt'   => $this->startedAt->format(DateTimeInterface::ATOM),
            'finishedAt'  => $this->finishedAt->format(DateTimeInterface::ATOM),
        ];
    }
}
