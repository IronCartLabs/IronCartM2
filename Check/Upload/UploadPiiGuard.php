<?php

/**
 * IronCart_Scan — upload PII guard.
 *
 * The one place that decides which keys may leave the store in an upload
 * payload. Owner decision, 2026-12-06 (IronCartLabs/IronCartM2#243): the
 * module never uploads admin usernames. There is no opt-in.
 *
 * Two rules, both applied at any nesting depth and case-insensitively:
 *
 *   - Username keys are REMOVED from finding evidence before the payload
 *     is built ({@see self::withoutUsernames()}). A key is a username key
 *     when its name, with punctuation dropped, contains `username`. That
 *     covers the keys the checks write today (`username` in IC-012,
 *     `usernames` in IC-011 / IC-013 / IC-014) and any future spelling
 *     such as `admin_username`, `user_name` or `staleUsernames`. The
 *     scan's local report is not touched: `--include-usernames` still
 *     shows usernames there.
 *   - A payload that still carries a username key, or one of
 *     {@see self::FORBIDDEN_KEYS}, is REFUSED ({@see self::isClean()}).
 *     The upload runner calls this on the finished payload, so a key
 *     that slips past the builder stops the upload instead of leaving.
 *
 * Before this class the guard named `admin_username` while the checks
 * wrote `username` and `usernames`, so it never matched and
 * `--include-usernames --upload` sent plaintext usernames.
 *
 * {@see self::HASHED_USERNAME_KEYS} is the only exception: IC-014's
 * truncated SHA-256 hashes, which were uploaded before and still are.
 * `UploadPiiGuardTest` scans every check's source and fails if a check
 * writes a username-shaped key that this guard would let through.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Check\Upload;

/**
 * Removes username keys from upload evidence and refuses payloads that carry PII keys.
 */
final class UploadPiiGuard
{
    /**
     * Keys a payload must never contain. Lower-case, matched exactly.
     * A payload holding one is refused, not repaired: no check should
     * ever write these, so their presence is a bug.
     *
     * @var list<string>
     */
    public const FORBIDDEN_KEYS = [
        'admin_email',
        'operator_email',
        'admin_user_email',
    ];

    /**
     * Username-shaped keys that are allowed through because they hold
     * hashes, not usernames. Lower-case, matched exactly.
     *
     * @var list<string>
     */
    public const HASHED_USERNAME_KEYS = [
        'username_hashes',
    ];

    /**
     * Whether an array key names plaintext usernames.
     */
    public static function isUsernameKey(string $key): bool
    {
        $key = strtolower($key);
        if (in_array($key, self::HASHED_USERNAME_KEYS, true)) {
            return false;
        }

        return str_contains((string) preg_replace('/[^a-z0-9]/', '', $key), 'username');
    }

    /**
     * Return a copy of an evidence tree with every username key removed.
     * Lists keep their order and their other fields.
     */
    public static function withoutUsernames(mixed $node): mixed
    {
        if (!is_array($node)) {
            return $node;
        }

        $out = [];
        foreach ($node as $key => $value) {
            if (is_string($key) && self::isUsernameKey($key)) {
                continue;
            }
            $out[$key] = self::withoutUsernames($value);
        }

        return $out;
    }

    /**
     * True when no key anywhere in the tree is a username key or one of
     * {@see self::FORBIDDEN_KEYS}.
     */
    public static function isClean(mixed $node): bool
    {
        if (!is_array($node)) {
            return true;
        }

        foreach ($node as $key => $value) {
            if (is_string($key) && self::isUsernameKey($key)) {
                return false;
            }
            if (is_string($key) && in_array(strtolower($key), self::FORBIDDEN_KEYS, true)) {
                return false;
            }
            if (!self::isClean($value)) {
                return false;
            }
        }

        return true;
    }
}
