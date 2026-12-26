<?php

/**
 * IronCart_Scan — upload PII guard.
 *
 * The one place that decides what a finding's evidence may carry when it
 * leaves the store in an upload payload. Owner decisions, 2026-12-06
 * (IronCartLabs/IronCartM2#243):
 *
 *   - the module never uploads admin usernames, with no opt-in;
 *   - it uploads no value derived from a username either, hashes
 *     included; the admin audit (IC-014) reports counts and flags only.
 *
 * Three rules. The first two are applied by the payload builder through
 * {@see self::evidenceForUpload()}; the third is the upload runner's
 * last check on the finished payload.
 *
 *   1. In every finding, any key whose name, with case and punctuation
 *      ignored, contains `username` is REMOVED, at any depth. That
 *      covers `username` (IC-012), `usernames` (IC-011 / IC-013 /
 *      IC-014), `username_hashes` (IC-014) and any other spelling such
 *      as `admin_username`, `user_name` or `staleUsernameHash`. There
 *      are no exceptions.
 *   2. Findings of the checks in {@see self::COUNTS_ONLY_CHECKS} keep
 *      only their numbers and booleans. Strings and lists are dropped
 *      whatever they are called, because a derived value does not have
 *      to sit under a telling key name. IC-014 is on the list: it reads
 *      admin usernames and login addresses and computes hashes and IP
 *      prefixes from them. `UploadPiiGuardTest` fails if any other
 *      check starts reading usernames and hashing or encoding them
 *      without being added here.
 *   3. A payload that still carries a username key, one of
 *      {@see self::FORBIDDEN_KEYS}, or anything but numbers and
 *      booleans in a counts-only finding is REFUSED
 *      ({@see self::isClean()}).
 *
 * None of this touches the scan's local report: `--include-usernames`
 * still shows usernames there, and IC-014 still lists its hashes and IP
 * prefixes there. Whether hashes stay in the local report is undecided.
 *
 * There is no exception list, on purpose. Recon's later admin audit is
 * planned to carry a per-account keyed reference, computed on the store
 * from the numeric admin ID with a secret that never leaves the store
 * (IronCartLabs/IronCartM2#255). That is a different, future field: it
 * is not derived from a username, and nothing here lets it through
 * today (rule 2 drops every string in an IC-014 finding). #255 has to
 * add it deliberately, as a named field with its own test, not by
 * loosening rule 1 or by taking IC-014 off the counts-only list.
 *
 * Before this class the guard named `admin_username` while the checks
 * wrote `username` and `usernames`, so it never matched and
 * `--include-usernames --upload` sent plaintext usernames.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Check\Upload;

/**
 * Removes username-derived data from upload evidence and refuses payloads that still carry it.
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
     * Check IDs whose findings are uploaded as counts and flags only.
     * A finding belongs to a check when its ID equals the check ID or
     * extends it with a dot (`IC-014.new-admin`).
     *
     * @var list<string>
     */
    public const COUNTS_ONLY_CHECKS = [
        'IC-014',
    ];

    /**
     * Evidence keys that stay in the local report, by check ID. Not about
     * usernames: IC-061 names packages that could not be looked up, often
     * private ones installed from a branch, and anyone with the link to an
     * uploaded report can read its evidence.
     *
     * @var array<string,list<string>>
     */
    public const LOCAL_ONLY_KEYS = [
        'IC-061' => ['packages'],
    ];

    /**
     * Whether an array key names usernames or something made from them.
     */
    public static function isUsernameKey(string $key): bool
    {
        return str_contains((string) preg_replace('/[^a-z0-9]/', '', strtolower($key)), 'username');
    }

    /**
     * Whether a finding ID belongs to a counts-only check.
     */
    public static function isCountsOnlyCheck(string $checkId): bool
    {
        foreach (self::COUNTS_ONLY_CHECKS as $countsOnly) {
            if ($checkId === $countsOnly || str_starts_with($checkId, $countsOnly . '.')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The evidence of one finding as it may be uploaded (rules 1 and 2,
     * and {@see self::LOCAL_ONLY_KEYS}).
     */
    public static function evidenceForUpload(string $checkId, mixed $evidence): mixed
    {
        if (self::isCountsOnlyCheck($checkId)) {
            return self::countsAndFlags($evidence);
        }

        if (is_array($evidence)) {
            $evidence = array_diff_key($evidence, array_flip(self::LOCAL_ONLY_KEYS[$checkId] ?? []));
        }

        return self::withoutUsernames($evidence);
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
     * Keep only the numbers and booleans of an evidence array: counts,
     * thresholds and flags. Strings, lists and nested records are
     * dropped, and so is any username key.
     *
     * @return array<string,int|float|bool>
     */
    public static function countsAndFlags(mixed $evidence): array
    {
        if (!is_array($evidence)) {
            return [];
        }

        $out = [];
        foreach ($evidence as $key => $value) {
            if (!is_string($key) || self::isUsernameKey($key)) {
                continue;
            }
            if (is_int($value) || is_float($value) || is_bool($value)) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /**
     * True when the finished payload obeys all three rules.
     */
    public static function isClean(mixed $payload): bool
    {
        if (!self::hasNoPiiKey($payload)) {
            return false;
        }

        $findings = is_array($payload) ? ($payload['findings'] ?? []) : [];
        if (!is_array($findings)) {
            return false;
        }
        foreach ($findings as $finding) {
            if (!is_array($finding) || !self::isCountsOnlyCheck((string) ($finding['check_id'] ?? ''))) {
                continue;
            }
            $evidence = $finding['evidence'] ?? [];
            if ($evidence !== self::countsAndFlags($evidence)) {
                return false;
            }
        }

        return true;
    }

    /**
     * True when no key anywhere in the tree is a username key or one of
     * {@see self::FORBIDDEN_KEYS}.
     */
    private static function hasNoPiiKey(mixed $node): bool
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
            if (!self::hasNoPiiKey($value)) {
                return false;
            }
        }

        return true;
    }
}
