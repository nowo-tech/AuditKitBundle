<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal\Dbal;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Nowo\AuditKitBundle\Seal\CanonicalForm;

/**
 * Since 2.3: the action log table as the chain sees it, and the canonical maps of one fetched row.
 *
 * Rows are fetched with the id aliased `nowo_log_id` and each sealed field aliased `nowo_f<index>`.
 *
 * @internal
 *
 * @since 2.3.0
 */
final readonly class ActionLogTable
{
    public const ID_ALIAS = 'nowo_log_id';

    /**
     * @param list<SealedField> $fields
     */
    public function __construct(
        public Connection $connection,
        public AbstractPlatform $platform,
        public string $table,
        public string $idColumn,
        public ?string $createdAtColumn,
        public ?string $actorColumn,
        public ?string $subjectColumn,
        public array $fields,
    ) {
    }

    /** `l.<id> AS nowo_log_id, l.<col> AS nowo_f0, …` for a query that aliases the log table `l`. */
    public function selectList(): string
    {
        $select = 'l.' . $this->idColumn . ' AS ' . self::ID_ALIAS;
        foreach ($this->fields as $index => $field) {
            $select .= ', l.' . $field->column . ' AS nowo_f' . $index;
        }

        return $select;
    }

    public function hasPersonalFields(): bool
    {
        foreach ($this->fields as $field) {
            if ($field->kind === SealedField::PERSONAL) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{0: array<string, string|null>, 1: array<string, string|null>} plain (keys entries included) and personal maps
     */
    public function maps(array $row): array
    {
        $plain    = [];
        $personal = [];
        foreach ($this->fields as $index => $field) {
            $raw = $row['nowo_f' . $index] ?? null;
            if ($field->kind === SealedField::KEYS) {
                $plain[$field->name . CanonicalForm::KEYS_SUFFIX] = SealStore::normalizeKeys($raw);
            } elseif ($field->kind === SealedField::PERSONAL) {
                $personal[$field->name] = SealStore::normalize($raw, $field->type, $this->platform);
            } else {
                $plain[$field->name] = SealStore::normalize($raw, $field->type, $this->platform);
            }
        }

        return [$plain, $personal];
    }
}
