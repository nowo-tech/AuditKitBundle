<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal\Dbal;

use Doctrine\DBAL\Types\Type;

/**
 * Since 2.3: one configured field resolved against the action log mapping.
 *
 * @internal
 *
 * @since 2.3.0
 */
final readonly class SealedField
{
    public const PLAIN    = 'plain';
    public const KEYS     = 'keys';
    public const PERSONAL = 'personal';

    public function __construct(
        public string $name,
        public string $column,
        public string $kind,
        public ?Type $type,
    ) {
    }
}
