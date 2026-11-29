<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal;

use InvalidArgumentException;

use function array_is_list;
use function hash;
use function hash_final;
use function hash_hmac;
use function hash_init;
use function hash_update;
use function hex2bin;
use function is_array;
use function is_float;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function ksort;
use function preg_match;
use function preg_replace_callback;
use function strlen;
use function substr;

use const JSON_BIGINT_AS_STRING;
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

    /** Key of the object that stands for a JSON number whose text does not survive a PHP round trip. */
    public const NUMBER_TAG = '$n';

    /** A JSON string token (group 1 set when it is an object key) or a JSON number token. */
    private const JSON_TOKEN = '/"(?:[^"\\\\]|\\\\.)*"(\\s*:)?|-?(?:0|[1-9]\\d*)(?:\\.\\d+)?(?:[eE][+-]?\\d+)?/';

    /** Object keys that could be confused with the number tag (`$n`, `$$n`, …): one more `$` is prepended. */
    private const TAG_LIKE_KEY = '/\\A\\$+n\\z/';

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

    /**
     * Canonical form of a checkpoint / redaction entry: `@algo`, `@kind`, `@seq` plus `@<name>` for each of `$fields`
     * (`at`, `reason`, `actor`, `up_to`, `pruned_count`, `pruned`, `redacted_count`, `redacted`; nulls left out).
     *
     * @param array<string, int|string|null> $fields
     */
    public static function entry(int $chainSeq, string $kind, array $fields): string
    {
        $map = ['@algo' => SealAlgorithm::V1, '@kind' => $kind, '@seq' => (string) $chainSeq];
        foreach ($fields as $name => $value) {
            $map['@' . $name] = $value === null ? null : (string) $value;
        }

        return self::encodeMap($map);
    }

    /**
     * Digest of a set of chain positions: lowercase hex SHA-256 of `<seq>\n` for each, ascending.
     *
     * @param list<int> $chainSeqs ascending
     */
    public static function setDigest(array $chainSeqs): string
    {
        $context = hash_init('sha256');
        foreach ($chainSeqs as $seq) {
            hash_update($context, $seq . "\n");
        }

        return hash_final($context);
    }

    /**
     * Rewrites every JSON number whose text does not survive a PHP decode / encode round trip (integers beyond
     * PHP_INT_MAX, floats with more digits than a double keeps, `1.50`, `1e2`, …) as `{"$n":"<text>"}`, so no two
     * different numbers canonicalise to the same value. Object keys `$n`, `$$n`, … get one more `$`, so data can never
     * look like a tagged number. Other strings are left alone.
     */
    public static function tagNumbers(string $json): string
    {
        return (string) preg_replace_callback(self::JSON_TOKEN, static function (array $match): string {
            $token = $match[0];
            if ($token[0] === '"') {
                if (!isset($match[1])) {
                    return $token;
                }

                $key = json_decode(substr($token, 0, -strlen($match[1])));

                return is_string($key) && preg_match(self::TAG_LIKE_KEY, $key) === 1
                    ? json_encode('$' . $key, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . $match[1]
                    : $token;
            }

            $value = json_decode($token, false, 1, JSON_BIGINT_AS_STRING);
            $same  = (is_int($value) && (string) $value === $token) || (is_float($value) && json_encode($value, JSON_PRESERVE_ZERO_FRACTION) === $token);

            return $same ? $token : '{"' . self::NUMBER_TAG . '":"' . $token . '"}';
        }, $json);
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
