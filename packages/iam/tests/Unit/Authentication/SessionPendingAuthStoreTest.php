<?php

declare(strict_types=1);

namespace PHPdot\Iam\Tests\Unit\Authentication;

use DateTimeImmutable;
use DateTimeInterface;
use PHPdot\Iam\Authentication\DefaultIdentityReconstructor;
use PHPdot\Iam\Authentication\PendingAuth;
use PHPdot\Iam\Authentication\Requirement;
use PHPdot\Iam\Authentication\RequirementSet;
use PHPdot\Iam\Authentication\SessionPendingAuthStore;
use PHPdot\Iam\Identities\Types\UserIdentity;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SessionPendingAuthStoreTest extends TestCase
{
    private const string WAITING = '0123456789abcdef0123456789abcdef';

    #[Test]
    public function putGetRoundTripsThePendingAuth(): void
    {
        $store = new SessionPendingAuthStore(new ArraySession(), new DefaultIdentityReconstructor());

        $pending = new PendingAuth(
            new UserIdentity('alice'),
            new RequirementSet([new Requirement('otp'), new Requirement('email')]),
            1,
            ['country' => 'JO'],
            id: self::WAITING,
        );
        $store->put($pending);

        $restored = $store->get();

        self::assertNotNull($restored);
        self::assertSame('user', $restored->identity->type());
        self::assertSame('alice', $restored->identity->id());
        self::assertSame(1, $restored->satisfied);
        self::assertSame('email', $restored->current()->factor, 'satisfied=1 ⇒ the cursor is on the second requirement');
        self::assertSame(['country' => 'JO'], $restored->attributes);
    }

    #[Test]
    public function theTriesSpentAreKeptAndAnUnreadableCountIsNoPendingSignIn(): void
    {
        $session = new ArraySession();
        $store = new SessionPendingAuthStore($session, new DefaultIdentityReconstructor());
        $store->put(new PendingAuth(new UserIdentity('alice'), new RequirementSet([new Requirement('otp')]), 0, tries: 3, id: self::WAITING));

        self::assertSame(3, $store->get()?->tries);

        foreach ([-1, '3', 2.5, []] as $unreadable) {
            $session->set('_pending_auth.tries', $unreadable);

            self::assertNull($store->get(), 'never read as tries not spent');
        }

        $session->remove('_pending_auth.tries');

        self::assertSame(0, self::pending($store)->tries, 'a sign-in begun before the count existed');

        $store->clear();

        self::assertFalse($session->has('_pending_auth.tries'));
    }

    #[Test]
    public function aRequirementKeepsItsAlternativesAndOneStoredWithoutThemReadsAsBefore(): void
    {
        $session = new ArraySession();
        $store = new SessionPendingAuthStore($session, new DefaultIdentityReconstructor());
        $store->put(new PendingAuth(new UserIdentity('alice'), new RequirementSet([Requirement::anyOf('totp', 'backup_code', 'passkey'), new Requirement('email', ['to' => 'inbox'])]), 0, id: self::WAITING));

        $restored = $store->get();

        self::assertSame(['totp', 'backup_code', 'passkey'], $restored?->requirements->at(0)->factors());
        self::assertSame(['email'], $restored->requirements->at(1)->factors());
        self::assertSame(['to' => 'inbox'], $restored->requirements->at(1)->params);

        $session->set('_pending_auth.requirements', [['factor' => 'otp', 'params' => []]]);

        self::assertSame(['otp'], $store->get()?->current()->factors(), 'a sign-in begun before alternatives existed');

        $store->put(new PendingAuth(new UserIdentity('alice'), new RequirementSet([Requirement::anyOf('totp', 'backup')->within(300), new Requirement('email')]), 0, id: self::WAITING));

        self::assertSame([300, null], [$store->get()?->requirements->at(0)->seconds, $store->get()?->requirements->at(1)->seconds]);

        foreach ([0, -1, '300', 2.5] as $unreadable) {
            $session->set('_pending_auth.requirements', [['factor' => 'otp', 'params' => [], 'seconds' => $unreadable]]);

            self::assertNull($store->get(), 'never read as a different wait');
        }

        foreach (['passkey', ['passkey', 7], ['otp'], ['passkey', '']] as $unreadable) {
            $session->set('_pending_auth.requirements', [['factor' => 'otp', 'params' => [], 'alternatives' => $unreadable]]);

            self::assertNull($store->get(), 'never read as a different requirement');
        }
    }

    #[Test]
    public function theAccountTheSignInBeganUnderIsKept(): void
    {
        $session = new ArraySession();
        $store = new SessionPendingAuthStore($session, new DefaultIdentityReconstructor());
        $store->put(new PendingAuth(new UserIdentity('alice'), new RequirementSet([new Requirement('otp')]), 0, account: 'account:ada@example.com', id: self::WAITING));

        self::assertSame('account:ada@example.com', $store->get()?->account);

        foreach ([7, ['account:bob@example.com']] as $unreadable) {
            $session->set('_pending_auth.account', $unreadable);

            self::assertNull($store->get());
        }

        $session->remove('_pending_auth.account');

        self::assertSame('', self::pending($store)->account, 'a sign-in begun before the account was kept');

        $store->clear();

        self::assertFalse($session->has('_pending_auth.account'));
    }

    #[Test]
    public function theWaitingSignInKeepsItsRandomId(): void
    {
        $session = new ArraySession();
        $store = new SessionPendingAuthStore($session, new DefaultIdentityReconstructor());
        $id = bin2hex(random_bytes(16));
        $store->put(new PendingAuth(new UserIdentity('alice'), new RequirementSet([new Requirement('otp')]), 0, id: $id));

        self::assertSame($id, $store->get()?->id);

        foreach (['short', str_repeat('Z', 32), 7] as $unreadable) {
            $session->set('_pending_auth.waiting', $unreadable);

            self::assertNull($store->get());
        }

        $session->remove('_pending_auth.waiting');

        self::assertNull($store->get(), 'a sign-in begun before ids were kept is not resumed: it would share one empty id');

        $store->clear();

        self::assertFalse($session->has('_pending_auth.waiting'));
    }

    #[Test]
    public function whenTheSignInBeganIsKeptToTheMicrosecond(): void
    {
        $session = new ArraySession();
        $store = new SessionPendingAuthStore($session, new DefaultIdentityReconstructor());
        $store->put(new PendingAuth(new UserIdentity('alice'), new RequirementSet([new Requirement('otp')]), 0, began: 1_800_000_000.123456, id: self::WAITING));

        self::assertSame(1_800_000_000.123456, $store->get()?->began);

        foreach (['soon', '-1.000000', '1e9', 1800000000.5, []] as $unreadable) {
            $session->set('_pending_auth.began', $unreadable);

            self::assertNull($store->get());
        }

        $session->remove('_pending_auth.began');

        self::assertSame(0.0, self::pending($store)->began, 'a sign-in begun before the time was kept: any cut-off ends it');

        $store->clear();

        self::assertFalse($session->has('_pending_auth.began'));
    }

    #[Test]
    public function whenTheSignInBeganSurvivesEveryWayASessionIsWritten(): void
    {
        $began = (float) '1800000000.123456';
        $precision = ini_get('serialize_precision');

        foreach (['-1', '17', '10'] as $setting) {
            ini_set('serialize_precision', $setting);

            foreach ([
                'json' => static fn(mixed $value): mixed => json_decode(json_encode($value, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR),
                'php' => static fn(mixed $value): mixed => unserialize(serialize($value), ['allowed_classes' => false]),
            ] as $name => $written) {
                $session = new ArraySession();
                $store = new SessionPendingAuthStore($session, new DefaultIdentityReconstructor());
                $store->put(new PendingAuth(new UserIdentity('alice'), new RequirementSet([new Requirement('otp')]), 0, began: $began, id: self::WAITING));
                $session->set('_pending_auth.began', $written($session->get('_pending_auth.began')));

                self::assertSame($began, $store->get()?->began, "{$name}, serialize_precision {$setting}");
            }
        }

        ini_set('serialize_precision', $precision === false ? '-1' : $precision);
    }

    #[Test]
    public function getIsNullWhenNothingIsStored(): void
    {
        $store = new SessionPendingAuthStore(new ArraySession(), new DefaultIdentityReconstructor());

        self::assertNull($store->get());
    }

    /**
     * The satisfied map is deliberately absent from the session, so the stored
     * shape is inconsistent and the store must answer null rather than
     * resurrect a half-written pending auth.
     */
    #[Test]
    public function getFailsClosedOnAMissingCursor(): void
    {
        $session = new ArraySession();
        $session->set('_pending_auth.id', 'alice');
        $session->set('_pending_auth.type', 'user');
        $session->set('_pending_auth.requirements', [['factor' => 'otp']]);

        $store = new SessionPendingAuthStore($session, new DefaultIdentityReconstructor());

        self::assertNull($store->get());
    }

    #[Test]
    public function getFailsClosedOnEmptyRequirements(): void
    {
        $session = new ArraySession();
        $session->set('_pending_auth.id', 'alice');
        $session->set('_pending_auth.type', 'user');
        $session->set('_pending_auth.requirements', []);
        $session->set('_pending_auth.satisfied', 0);

        $store = new SessionPendingAuthStore($session, new DefaultIdentityReconstructor());

        self::assertNull($store->get(), 'an empty requirement set is never a valid pending state');
    }

    #[Test]
    public function roundTripPreservesExpiryProvenFactorsAndSnapshot(): void
    {
        $store = new SessionPendingAuthStore(new ArraySession(), new DefaultIdentityReconstructor());
        $expires = new DateTimeImmutable('2026-01-01T00:05:00+00:00');
        $store->put(new PendingAuth(
            new UserIdentity('alice'),
            new RequirementSet([new Requirement('otp', ['length' => 6])]),
            0,
            ['country' => 'home'],
            $expires,
            ['password'],
            id: self::WAITING,
        ));

        $back = $store->get();

        self::assertNotNull($back);
        self::assertSame($expires->format(DateTimeInterface::ATOM), $back->expiresAt?->format(DateTimeInterface::ATOM));
        self::assertSame(['password'], $back->provenFactors);
        self::assertSame(['country' => 'home'], $back->attributes);
        self::assertSame('otp', $back->current()->factor);
        self::assertSame(['length' => 6], $back->current()->params);
    }

    #[Test]
    public function clearRemovesEveryPendingKey(): void
    {
        $session = new ArraySession();
        $session->set('_pending_auth.id', 'alice');
        $session->set('_pending_auth.type', 'user');

        (new SessionPendingAuthStore($session, new DefaultIdentityReconstructor()))->clear();

        self::assertFalse($session->has('_pending_auth.id'));
        self::assertFalse($session->has('_pending_auth.type'));
    }

    private static function pending(SessionPendingAuthStore $store): PendingAuth
    {
        $pending = $store->get();
        self::assertNotNull($pending);

        return $pending;
    }
}
