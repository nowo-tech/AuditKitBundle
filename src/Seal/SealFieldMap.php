<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal;

/**
 * Since 2.3: which properties of the action log entity enter the canonical form, and how (`sealing.fields`).
 *
 * - plain: hashed as they are (normalised, see docs/SEALING.md);
 * - keys: JSON fields whose sorted top-level keys are hashed as a plain entry `<field>#keys`;
 * - personal: hashed only through `pii_digest`.
 *
 * Actor and subject are personal by default: their columns are `ON DELETE SET NULL`, so deleting a user rewrites the
 * rows (redact them first, {@see AuditRedactorInterface::redactInvolving()}).
 *
 * @since 2.3.0
 */
final readonly class SealFieldMap
{
    /** @var list<string> */
    public const DEFAULT_PLAIN = ['action', 'scope', 'correlationId', 'causedBy', 'createdAt'];

    /** @var list<string> */
    public const DEFAULT_KEYS = ['changes'];

    /** @var list<string> */
    public const DEFAULT_PERSONAL = ['actor', 'actorId', 'subject', 'subjectId', 'ipAddress', 'context', 'changes'];

    /**
     * @param list<string> $plain
     * @param list<string> $keys
     * @param list<string> $personal
     */
    public function __construct(
        public array $plain = self::DEFAULT_PLAIN,
        public array $keys = self::DEFAULT_KEYS,
        public array $personal = self::DEFAULT_PERSONAL,
    ) {
    }
}
