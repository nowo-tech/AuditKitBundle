<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal;

use InvalidArgumentException;

use function array_is_list;
use function hash;
use function hash_hmac;
use function hex2bin;
use function is_array;
use function json_encode;
use function ksort;
use function strlen;

use const JSON_PRESERVE_ZERO_FRACTION;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const SORT_STRING;

/**
 * Since 2.3: canonical form `v1` of a sealed row (see docs/SEALING.md). Pure functions, no state.
 *
 * A field map (name => normalised string value) is encoded as the concatenation, in byte order of the names
 * (`strcmp`), of `<byte length of name>:<name><byte length of value>:<value>` for every non-null value. Null values are
 * left out, so adding a nullable column to the sealed fields does not change the hash of older rows.
 *
 * - `row_hash = lowercase hex SHA-256(prev_hash ‖ canonical row)`, `prev_hash` as its 64 hex characters;
 * - the canonical row is the map of the plain fields plus `@algo` (`v1`), `@seq` (chain_seq), `@id` (action log id)
 *   and `@pii` (the pii_digest, left out when there is none);
 * - `pii_digest = lowercase hex HMAC-SHA-256(key = the 32 salt bytes, message = encoded map of the personal fields)`.
 *
 * @since 2.3.0
 */
final class CanonicalForm
{
    /** Name of the canonical entry that carries the top-level keys of a JSON field (`changes#keys`). */
    public const KEYS_SUFFIX = '#keys';

    /**
     * @param array<string, string|null> $fields
     */
    public static function encodeMap(array $fields): string
    {
        ksort($fields, SORT_STRING);
        $encoded = '';
        foreach ($fields as $name => $value) {
            if ($value === null) {
                continue;
            }

            $name = (string) $name;
            $encoded .= strlen($name) . ':' . $name . strlen($value) . ':' . $value;
        }

        return $encoded;
    }

    /**
     * @param array<string, string|null> $plain normalised plain fields (keys entries included)
     */
    public static function row(int $chainSeq, int $actionLogId, array $plain, ?string $piiDigest): string
    {
        $plain['@algo'] = SealAlgorithm::V1;
        $plain['@seq']  = (string) $chainSeq;
        $plain['@id']   = (string) $actionLogId;
        $plain['@pii']  = $piiDigest;

        return self::encodeMap($plain);
    }

    public static function rowHash(string $prevHash, string $canonicalRow): string
    {
        return hash('sha256', $prevHash . $canonicalRow);
    }

    /**
     * @param string $saltHex 64 lowercase hex characters
     * @param array<string, string|null> $personal normalised personal fields
     */
    public static function piiDigest(string $saltHex, array $personal): string
    {
        $salt = strlen($saltHex) === SealAlgorithm::SALT_BYTES * 2 ? @hex2bin($saltHex) : false;
        if ($salt === false) {
            throw new InvalidArgumentException('The row salt must be 64 hexadecimal characters.');
        }

        return hash_hmac('sha256', self::encodeMap($personal), $salt);
    }

    /**
     * Canonical JSON: object keys sorted recursively (lists keep their order), slashes and Unicode unescaped, floats
     * keep their fraction.
     */
    public static function json(mixed $value): string
    {
        return json_encode(self::sortKeys($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    /**
     * The sorted top-level keys of a decoded JSON object as a canonical JSON list (null for anything but a non-empty
     * object).
     */
    public static function keys(mixed $value): ?string
    {
        if (!is_array($value) || $value === [] || array_is_list($value)) {
            return null;
        }

        $keys = array_map(strval(...), array_keys($value));
        sort($keys, SORT_STRING);

        return self::json($keys);
    }

    private static function sortKeys(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::sortKeys(...), $value);
    }
}
