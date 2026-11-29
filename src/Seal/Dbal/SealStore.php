<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal\Dbal;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\BooleanType;
use Doctrine\DBAL\Types\JsonType;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use InvalidArgumentException;
use JsonException;
use Nowo\AuditKitBundle\Seal\AuditCheckpoint;
use Nowo\AuditKitBundle\Seal\CanonicalForm;
use Nowo\AuditKitBundle\Seal\ChainAnchor;
use Nowo\AuditKitBundle\Seal\ChainHead;
use Nowo\AuditKitBundle\Seal\SealFieldMap;
use Nowo\AuditKitBundle\Seal\SealSchema;
use Psr\Clock\ClockInterface;

use function is_bool;
use function is_resource;
use function is_string;
use function json_decode;
use function preg_match;
use function sprintf;
use function str_starts_with;
use function stream_get_contents;
use function substr;

use const JSON_THROW_ON_ERROR;

/**
 * Since 2.3: shared DBAL access of the chain services (table resolution from the action log mapping, value
 * normalisation, head / checkpoint / anchor rows). Stateless: everything is resolved on each call.
 *
 * @internal
 *
 * @since 2.3.0
 */
final readonly class SealStore
{
    /** Time zone of every timestamp the chain stores. */
    public const TIME_ZONE = 'UTC';

    /**
     * @param class-string $entityClass
     */
    public function __construct(
        private ManagerRegistry $registry,
        private string $entityClass,
        private SealSchema $schema,
        private SealFieldMap $fields = new SealFieldMap(),
        private ?ClockInterface $clock = null,
    ) {
    }

    public function schema(): SealSchema
    {
        return $this->schema;
    }

    /** Resolves the action log table, its id / created_at / actor / subject columns and the sealed fields. */
    public function table(): ActionLogTable
    {
        $manager = $this->registry->getManagerForClass($this->entityClass);
        if (!$manager instanceof EntityManagerInterface) {
            throw new InvalidArgumentException(sprintf('No Doctrine ORM entity manager maps the action log class "%s".', $this->entityClass));
        }

        $metadata   = $manager->getClassMetadata($this->entityClass);
        $connection = $manager->getConnection();
        $platform   = $connection->getDatabasePlatform();
        $quotes     = $manager->getConfiguration()->getQuoteStrategy();
        $idField    = $metadata->getSingleIdentifierFieldName();

        $column = static function (string $name) use ($metadata, $quotes, $platform): ?array {
            if ($metadata->hasField($name)) {
                $type = $metadata->getTypeOfField($name);

                return [$quotes->getColumnName($name, $metadata, $platform), $type === null ? null : Type::getType($type)];
            }

            if ($metadata->hasAssociation($name) && $metadata->isSingleValuedAssociation($name)) {
                $joinColumn = $metadata->getSingleAssociationJoinColumnName($name);

                return [str_starts_with($joinColumn, '`') ? $platform->quoteSingleIdentifier(substr($joinColumn, 1, -1)) : $joinColumn, null];
            }

            return null;
        };

        $specs = [];
        foreach (['plain' => $this->fields->plain, 'keys' => $this->fields->keys, 'personal' => $this->fields->personal] as $kind => $names) {
            foreach ($names as $name) {
                if ($name === $idField) {
                    continue;
                }

                $resolved = $column($name);
                if ($resolved !== null) {
                    $specs[] = new SealedField($name, $resolved[0], $kind, $resolved[1]);
                }
            }
        }

        $createdAt = $column('createdAt');
        $actor     = $column('actor') ?? $column('actorId');
        $subject   = $column('subject') ?? $column('subjectId');

        return new ActionLogTable(
            $connection,
            $platform,
            $quotes->getTableName($metadata, $platform),
            $quotes->getColumnName($idField, $metadata, $platform),
            $createdAt[0] ?? null,
            $actor[0] ?? null,
            $subject[0] ?? null,
            $specs,
        );
    }

    /** The application clock, in its own time zone. */
    public function clockNow(): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($this->clock?->now() ?? new DateTimeImmutable());
    }

    /** Now in UTC, whole seconds (the chain's own timestamps). */
    public function now(): DateTimeImmutable
    {
        $now = $this->clock?->now() ?? new DateTimeImmutable();

        return (new DateTimeImmutable('@' . $now->getTimestamp()))->setTimezone(new DateTimeZone(self::TIME_ZONE));
    }

    /** Stored timestamp (UTC wall clock) as a value for a `datetime_immutable` parameter of the connection. */
    public static function timestampParameter(DateTimeImmutable $at, AbstractPlatform $platform): string
    {
        return $at->setTimezone(new DateTimeZone(self::TIME_ZONE))->format($platform->getDateTimeFormatString());
    }

    public static function readTimestamp(mixed $raw): ?DateTimeImmutable
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        return new DateTimeImmutable(substr((string) $raw, 0, 19), new DateTimeZone(self::TIME_ZONE));
    }

    /**
     * Normalised string of a database value for the canonical form (null stays null). See docs/SEALING.md.
     */
    public static function normalize(mixed $raw, ?Type $type, AbstractPlatform $platform): ?string
    {
        if ($raw === null) {
            return null;
        }

        if (is_resource($raw)) {
            $raw = (string) stream_get_contents($raw);
        }

        if ($type instanceof JsonType) {
            $decoded = self::decodeJson($raw);

            return $decoded === null ? (string) $raw : CanonicalForm::json($decoded['value']);
        }

        if ($type instanceof BooleanType) {
            $raw = (bool) $type->convertToPHPValue($raw, $platform);
        }

        if (is_bool($raw)) {
            return $raw ? '1' : '0';
        }

        if ($type instanceof Type && self::isTemporal($type)) {
            $value = $type->convertToPHPValue($raw, $platform);

            return $value instanceof DateTimeInterface ? $value->format('Y-m-d H:i:s.u') : (string) $raw;
        }

        return (string) $raw;
    }

    /** Canonical JSON entry of the top-level keys of a JSON column value (null when it has none). */
    public static function normalizeKeys(mixed $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        if (is_resource($raw)) {
            $raw = (string) stream_get_contents($raw);
        }

        $decoded = self::decodeJson($raw);

        return $decoded === null ? null : CanonicalForm::keys($decoded['value']);
    }

    /** The last sealed row (genesis when the chain is empty) and the highest sealed action log id. */
    public function head(Connection $connection): ChainHead
    {
        $row = $connection->fetchAssociative($connection->getDatabasePlatform()->modifyLimitQuery(
            'SELECT chain_seq, row_hash, action_log_id, sealed_at FROM ' . $this->schema->sealTable() . ' ORDER BY chain_seq DESC',
            1,
        ));

        if ($row === false) {
            return ChainHead::genesis();
        }

        return new ChainHead((int) $row['chain_seq'], (string) $row['row_hash'], (int) $row['action_log_id'], self::readTimestamp($row['sealed_at']));
    }

    public function highestSealedLogId(Connection $connection): ?int
    {
        $max = $connection->fetchOne('SELECT MAX(action_log_id) FROM ' . $this->schema->sealTable());

        return $max === null || $max === false ? null : (int) $max;
    }

    public function latestCheckpoint(Connection $connection): ?AuditCheckpoint
    {
        return $this->checkpoints($connection, 1)[0] ?? null;
    }

    /**
     * @return list<AuditCheckpoint>
     */
    public function checkpoints(Connection $connection, int $limit): array
    {
        $rows = $connection->fetchAllAssociative($connection->getDatabasePlatform()->modifyLimitQuery(
            'SELECT id, up_to_seq, head_hash, row_count, reason, actor, created_at FROM ' . $this->schema->checkpointTable() . ' ORDER BY id DESC',
            max(1, $limit),
        ));

        $checkpoints = [];
        foreach ($rows as $row) {
            $checkpoints[] = new AuditCheckpoint(
                (int) $row['id'],
                (int) $row['up_to_seq'],
                (string) $row['head_hash'],
                (int) $row['row_count'],
                (string) $row['reason'],
                $row['actor'] === null ? null : (string) $row['actor'],
                self::readTimestamp($row['created_at']) ?? $this->now(),
            );
        }

        return $checkpoints;
    }

    public function latestAnchor(Connection $connection, ?DateTimeImmutable $since = null): ?ChainAnchor
    {
        $sql    = 'SELECT head_seq, head_hash, row_count, algo, created_at, signature, key_id, signature_algorithm FROM ' . $this->schema->anchorTable();
        $params = [];
        if ($since instanceof DateTimeImmutable) {
            $sql .= ' WHERE created_at >= ?';
            $params[] = self::timestampParameter($since, $connection->getDatabasePlatform());
        }

        $row = $connection->fetchAssociative($connection->getDatabasePlatform()->modifyLimitQuery($sql . ' ORDER BY id DESC', 1), $params);
        if ($row === false) {
            return null;
        }

        return new ChainAnchor(
            (string) $row['algo'],
            (int) $row['head_seq'],
            (string) $row['head_hash'],
            (int) $row['row_count'],
            self::readTimestamp($row['created_at']) ?? $this->now(),
            $row['signature'] === null ? null : (string) $row['signature'],
            $row['key_id'] === null ? null : (string) $row['key_id'],
            $row['signature_algorithm'] === null ? null : (string) $row['signature_algorithm'],
        );
    }

    /**
     * @return array{value: mixed}|null
     */
    private static function decodeJson(mixed $raw): ?array
    {
        if (!is_string($raw)) {
            return ['value' => $raw];
        }

        try {
            return ['value' => json_decode($raw, true, 512, JSON_THROW_ON_ERROR)];
        } catch (JsonException) {
            return null;
        }
    }

    private static function isTemporal(Type $type): bool
    {
        return preg_match('/(Date|Time)[A-Za-z]*Type$/', $type::class) === 1;
    }
}
