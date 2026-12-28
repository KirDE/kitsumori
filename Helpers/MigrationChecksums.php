<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

final class MigrationChecksums
{
    // Only the inert replacement may ship. The original digest is valid in the ledger only.
    private const RETIRED = [
        '009_arm_one_off_eva_title.sql' => [
            'legacy' => 'e9a34920eb9707d1f291a20114eaeaa53ae121ab2a758e5285c5681a8d452e89',
            'current' => '083e2575392f2d390bd4b56764025fa4dbf443bdb9565dfc3e4e5ead193298d8',
        ],
        '010_backfill_community_chat_joined.sql' => [
            'legacy' => '9c3ffc2a3f8878aa3cffbbcf532e31fa8d0fdf8af50219935294db0524b239e4',
            'current' => '90a7fe3fbb553dffc8c8ede012ba3260abfa74ab02d22a77b5a20a8910dfa0e2',
        ],
    ];

    public static function verify(string $version, string $checksum, string|false $existing): void
    {
        $retired = self::RETIRED[$version] ?? null;
        if ($retired !== null && !hash_equals($retired['current'], $checksum)) {
            throw new \RuntimeException("Checksum mismatch for retired migration {$version}.");
        }
        if ($existing !== false && !self::historiesMatch($version, $existing, $checksum)) {
            throw new \RuntimeException("Checksum mismatch for applied migration {$version}.");
        }
    }

    public static function historiesMatch(string $version, string $left, string $right): bool
    {
        $retired = self::RETIRED[$version] ?? null;
        if ($retired === null) {
            return hash_equals($left, $right);
        }

        return in_array($left, $retired, true) && in_array($right, $retired, true);
    }
}
