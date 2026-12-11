<?php

declare(strict_types=1);

/**
 * What every connection store must do, whichever way it keeps its rows.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\OAuth2\Client\Tests\Support;

use PHPdot\OAuth2\Client\Access\Connection;
use PHPdot\OAuth2\Client\Access\ConnectionStatus;
use PHPdot\OAuth2\Client\Contract\ConnectionStoreInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

abstract class ConnectionStoreContract extends TestCase
{
    protected const int NOW = 1_800_000_000;

    abstract protected function store(): ConnectionStoreInterface;

    /**
     * A second handle on the same rows, as another process would have.
     */
    abstract protected function another(): ConnectionStoreInterface;

    #[Test]
    public function aConnectionIsKeptAndFoundByItsIdItsOwnerAndItsAccount(): void
    {
        $store = $this->store();

        self::assertTrue($store->save(self::connection('c1'), self::NOW));
        self::assertTrue($store->save(self::connection('c2', account: 'acct-2'), self::NOW + 1));
        self::assertTrue($store->save(self::connection('c3', owner: 'owner-2'), self::NOW + 2));

        $found = $store->find('c1');

        self::assertNotNull($found);
        self::assertSame(['owner-1', 'storage', 'acct-1', ['files.read', 'files.write'], 'sealed-access', 'sealed-refresh', self::NOW + 3600], [$found->owner, $found->provider, $found->accountId, $found->scopes, $found->accessToken, $found->refreshToken, $found->expiresAt]);
        self::assertSame([ConnectionStatus::ACTIVE, 0, null, self::NOW], [$found->status, $found->leaseUntil, $found->lastError, $found->refreshedAt]);
        self::assertSame('c1', $store->identify('owner-1', 'storage', 'acct-1'));
        self::assertNull($store->identify('owner-1', 'storage', 'acct-9'));
        self::assertNull($store->find('c9'));
        self::assertSame(['c1', 'c2'], array_map(static fn(Connection $one): string => $one->id, $store->ownedBy('owner-1')), 'an owner may connect two accounts at one provider');
        self::assertSame(['c3'], array_map(static fn(Connection $one): string => $one->id, $store->ownedBy('owner-2', 'storage')));
        self::assertSame([], $store->ownedBy('owner-2', 'mail'));
    }

    #[Test]
    public function oneAccountOfOneOwnerIsOneConnection(): void
    {
        $store = $this->store();
        $store->save(self::connection('c1'), self::NOW);

        self::assertFalse($store->save(self::connection('c2'), self::NOW), 'the same owner, provider and account under another id');
        self::assertNull($store->find('c2'));
        self::assertFalse($this->another()->save(self::connection('c5'), self::NOW));
        self::assertTrue($store->save(new Connection('c1', 'owner-1', 'storage', 'acct-1', ['files.read'], 'sealed-again', null, null), self::NOW + 5), 'saved again under its own id');
        self::assertSame([['files.read'], 'sealed-again', null, null, self::NOW + 5], [$store->find('c1')?->scopes, $store->find('c1')?->accessToken, $store->find('c1')?->refreshToken, $store->find('c1')?->expiresAt, $store->find('c1')?->refreshedAt]);
    }

    #[Test]
    public function onlyAConnectionAboutToRunOutIsClaimedAndTheSoonestFirst(): void
    {
        $store = $this->store();
        $store->save(self::connection('later', account: 'a', expiresAt: self::NOW + 500), self::NOW);
        $store->save(self::connection('sooner', account: 'b', expiresAt: self::NOW + 100), self::NOW);
        $store->save(self::connection('far', account: 'c', expiresAt: self::NOW + 9000), self::NOW);
        $store->save(self::connection('endless', account: 'd', expiresAt: null), self::NOW);

        $sooner = $store->claim(self::NOW + 600, self::NOW + 120, self::NOW);
        self::assertSame('sooner', $sooner?->id);
        $later = $store->claim(self::NOW + 600, self::NOW + 120, self::NOW);
        self::assertSame('later', $later?->id);
        self::assertNull($store->claim(self::NOW + 600, self::NOW + 120, self::NOW), 'the others are far from running out, or never do');
    }

    #[Test]
    public function twoRefreshersNeverHoldTheSameConnection(): void
    {
        $first = $this->store();
        $second = $this->another();

        for ($i = 0; $i < 12; $i++) {
            $first->save(self::connection("c{$i}", account: "acct-{$i}", expiresAt: self::NOW + $i), self::NOW);
        }

        $claimed = [];

        for ($i = 0; $i < 12; $i++) {
            foreach ([$first, $second] as $store) {
                $one = $store->claim(self::NOW + 600, self::NOW + 120 + $i, self::NOW);

                if ($one !== null) {
                    $claimed[] = $one->id;
                }
            }
        }

        sort($claimed);
        $all = array_map(static fn(int $i): string => "c{$i}", range(0, 11));
        sort($all);

        self::assertSame($all, $claimed, 'each exactly once');
    }

    #[Test]
    public function aHeldConnectionIsClaimedAgainOnlyOnceItsLeaseIsOver(): void
    {
        $store = $this->store();
        $store->save(self::connection('c1', expiresAt: self::NOW + 60), self::NOW);

        self::assertSame(self::NOW + 120, $store->claim(self::NOW + 600, self::NOW + 120, self::NOW)?->leaseUntil);
        self::assertNull($this->another()->claim(self::NOW + 600, self::NOW + 150, self::NOW + 30));
        self::assertNull($store->claim(self::NOW + 720, self::NOW + 240, self::NOW + 120), 'the lease ends after its last second');
        self::assertSame('c1', $this->another()->claim(self::NOW + 721, self::NOW + 241, self::NOW + 121)?->id, 'the refresher that held it died');
    }

    #[Test]
    public function renewedTokensAreWrittenAndTheConnectionLetGoInOneStep(): void
    {
        $store = $this->store();
        $store->save(self::connection('c1', expiresAt: self::NOW + 60), self::NOW);
        $lease = self::NOW + 120;
        $store->claim(self::NOW + 600, $lease, self::NOW);

        self::assertTrue($store->refreshed('c1', $lease, 'sealed-access-2', 'sealed-refresh-2', self::NOW + 3600, self::NOW + 1));

        $after = $store->find('c1');

        self::assertSame(['sealed-access-2', 'sealed-refresh-2', self::NOW + 3600, 0, self::NOW + 1], [$after?->accessToken, $after?->refreshToken, $after?->expiresAt, $after?->leaseUntil, $after?->refreshedAt]);

        $store->claim(self::NOW + 9000, $lease + 5, self::NOW + 2);

        self::assertTrue($store->refreshed('c1', $lease + 5, 'sealed-access-3', null, self::NOW + 200, self::NOW + 3, self::NOW + 100));
        self::assertSame('sealed-refresh-2', $store->find('c1')?->refreshToken, 'a provider that returns no new refresh token leaves the kept one');
        self::assertNull($store->claim(self::NOW + 9000, $lease + 6, self::NOW + 100), 'left alone until the time it was given, though it is due');
        self::assertSame('c1', $store->claim(self::NOW + 9000, $lease + 7, self::NOW + 101)?->id);
    }

    #[Test]
    public function aRefresherThatLostItsLeaseWritesNothing(): void
    {
        $store = $this->store();
        $store->save(self::connection('c1', expiresAt: self::NOW + 60), self::NOW);
        $old = self::NOW + 120;
        $store->claim(self::NOW + 600, $old, self::NOW);
        $new = self::NOW + 400;
        $this->another()->claim(self::NOW + 800, $new, self::NOW + 200);

        self::assertFalse($store->refreshed('c1', $old, 'sealed-stale', 'sealed-stale-refresh', self::NOW + 3600, self::NOW + 201));
        self::assertFalse($store->failed('c1', $old, 'late', true, 0));
        self::assertSame(['sealed-access', 'sealed-refresh', ConnectionStatus::ACTIVE, $new], [$store->find('c1')?->accessToken, $store->find('c1')?->refreshToken, $store->find('c1')?->status, $store->find('c1')?->leaseUntil]);
    }

    #[Test]
    public function aPassingFailureLeavesTheConnectionAloneForAWhileAndABrokenOneForGood(): void
    {
        $store = $this->store();
        $store->save(self::connection('passing', account: 'a', expiresAt: self::NOW + 60), self::NOW);
        $store->save(self::connection('broken', account: 'b', expiresAt: self::NOW + 61), self::NOW);
        $lease = self::NOW + 120;

        self::assertSame('passing', $store->claim(self::NOW + 600, $lease, self::NOW)?->id);
        self::assertTrue($store->failed('passing', $lease, 'status 503', false, self::NOW + 300));
        self::assertSame('broken', $store->claim(self::NOW + 600, $lease, self::NOW)?->id);
        self::assertTrue($store->failed('broken', $lease, str_repeat('é', 900), true, 0));

        self::assertSame([ConnectionStatus::ACTIVE, 'status 503', self::NOW + 300], [$store->find('passing')?->status, $store->find('passing')?->lastError, $store->find('passing')?->leaseUntil]);
        self::assertSame(ConnectionStatus::BROKEN, $store->find('broken')?->status);
        self::assertNull($store->claim(self::NOW + 800, $lease + 1, self::NOW + 200));
        self::assertSame('passing', $store->claim(self::NOW + 900, $lease + 400, self::NOW + 301)?->id);
        self::assertSame('passing', $store->claim(self::NOW + 90000, $lease + 900, self::NOW + 600)?->id);
        self::assertNull($store->claim(self::NOW + 90000, $lease + 901, self::NOW + 600), 'a broken connection is never claimed, however long ago it ran out');
    }

    #[Test]
    public function aRevokedConnectionForgetsItsTokensAndConnectingAgainRevivesIt(): void
    {
        $store = $this->store();
        $store->save(self::connection('c1', expiresAt: self::NOW + 60), self::NOW);

        self::assertTrue($store->revoke('c1'));
        self::assertFalse($store->revoke('c1'));
        self::assertFalse($store->revoke('c9'));
        self::assertSame([ConnectionStatus::REVOKED, '', null, null], [$store->find('c1')?->status, $store->find('c1')?->accessToken, $store->find('c1')?->refreshToken, $store->find('c1')?->expiresAt]);
        self::assertNull($store->claim(self::NOW + 600, self::NOW + 120, self::NOW));
        self::assertTrue($store->save(self::connection('c1'), self::NOW + 10));
        self::assertSame([ConnectionStatus::ACTIVE, 'sealed-access'], [$store->find('c1')?->status, $store->find('c1')?->accessToken]);
    }

    protected static function connection(string $id, string $owner = 'owner-1', string $account = 'acct-1', int|null $expiresAt = self::NOW + 3600): Connection
    {
        return new Connection($id, $owner, 'storage', $account, ['files.read', 'files.write'], 'sealed-access', 'sealed-refresh', $expiresAt);
    }
}
