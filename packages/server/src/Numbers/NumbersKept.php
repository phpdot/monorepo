<?php

declare(strict_types=1);

/**
 * The rounds of numbers in Redis: one list for each worker of each server and each hour, gone a day after its hour is
 * over.
 *
 * A key is written to within its hour only and told once when to end, at a moment that writing again does not move: a
 * key whose end is pushed on by every write never ends.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Server\Numbers;

use Redis;

final class NumbersKept
{
    public const string KEY_PREFIX = 'phpdot:numbers:';

    private const int HOUR = 3600;

    private const int KEPT = 86400;

    /**
     * @param array<string, mixed> $round
     */
    public static function keep(Redis $client, string $node, int $worker, array $round, int $now): void
    {
        $hour = intdiv($now, self::HOUR);
        $ends = ($hour + 1) * self::HOUR + self::KEPT;
        $key = self::key($hour, $node, $worker);
        $said = (string) json_encode($round, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        $batch = $client->pipeline();
        $batch->rPush($key, $said);
        $batch->expireAt($key, $ends);
        $batch->sAdd(self::workers($hour), $worker . ' ' . $node);
        $batch->expireAt(self::workers($hour), $ends);
        $batch->exec();
    }

    /**
     * Every round kept between two moments, by server and worker, the oldest first.
     *
     * @return list<array{node: string, worker: int, rounds: list<array<array-key, mixed>>}>
     */
    public static function between(Redis $client, int $from, int $to): array
    {
        $found = [];

        for ($hour = intdiv($from, self::HOUR); $hour <= intdiv($to, self::HOUR); $hour++) {
            $members = $client->sMembers(self::workers($hour));

            foreach (is_array($members) ? $members : [] as $member) {
                [$worker, $node] = explode(' ', $member, 2) + ['', ''];

                foreach (self::rounds($client, self::key($hour, $node, (int) $worker)) as $round) {
                    $at = $round['at'] ?? null;

                    if (is_numeric($at) && $at >= $from && $at <= $to) {
                        $found[$node][(int) $worker][] = $round;
                    }
                }
            }
        }

        ksort($found);
        $workers = [];

        foreach ($found as $node => $byWorker) {
            ksort($byWorker);

            foreach ($byWorker as $worker => $rounds) {
                $workers[] = ['node' => $node, 'worker' => $worker, 'rounds' => $rounds];
            }
        }

        return $workers;
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private static function rounds(Redis $client, string $key): array
    {
        $said = $client->lrange($key, 0, -1);
        $rounds = [];

        foreach (is_array($said) ? $said : [] as $line) {
            $round = is_string($line) ? json_decode($line, true) : null;

            if (is_array($round)) {
                $rounds[] = $round;
            }
        }

        return $rounds;
    }

    private static function key(int $hour, string $node, int $worker): string
    {
        return self::KEY_PREFIX . $hour . ':' . $worker . ':' . $node;
    }

    private static function workers(int $hour): string
    {
        return self::KEY_PREFIX . $hour;
    }
}
