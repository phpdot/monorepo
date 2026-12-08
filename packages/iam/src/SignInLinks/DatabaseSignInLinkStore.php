<?php

declare(strict_types=1);

/**
 * Sign-in links in a database table. An account has one owner through a unique key over its
 * provider and subject.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\SignInLinks;

use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Scoped;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Database\Exception\QueryException;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\SignInLinks\Contract\SignInLinkStoreInterface;

#[Scoped]
#[Binds(SignInLinkStoreInterface::class)]
final readonly class DatabaseSignInLinkStore implements SignInLinkStoreInterface
{
    private string $table;

    public function __construct(
        private DatabaseConnection $connection,
        IamConfig $config,
    ) {
        $this->table = $config->tablePrefix . 'signin_links';
    }

    public function owner(string $provider, string $subject): array|null
    {
        $row = $this->connection->selectOne("SELECT identity_id, identity_type FROM {$this->table} WHERE live_key = ?", [self::account($provider, $subject)]);
        $id = $row['identity_id'] ?? null;
        $type = $row['identity_type'] ?? null;

        return is_string($id) && is_string($type) ? ['id' => $id, 'type' => $type] : null;
    }

    public function attach(string $identityId, string $identityType, string $provider, string $subject, string|null $email, string $name, string|null $avatar, int $now): bool
    {
        if ($provider === '' || $subject === '' || $identityId === '') {
            return false;
        }

        try {
            $this->connection->affectingStatement(
                "INSERT INTO {$this->table} (id, identity_key, identity_id, identity_type, provider, subject, live_key, email, name, avatar, added_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [bin2hex(random_bytes(16)), hash('sha256', $identityType . "\0" . $identityId), $identityId, $identityType, $provider, $subject, self::account($provider, $subject), $email, $name, $avatar, $now],
            );
        } catch (QueryException $failure) {
            if ($this->owner($provider, $subject) === null) {
                throw $failure;
            }

            return false;
        }

        return true;
    }

    public function used(string $provider, string $subject, int $now): void
    {
        $this->connection->affectingStatement("UPDATE {$this->table} SET last_used_at = ? WHERE live_key = ?", [$now, self::account($provider, $subject)]);
    }

    public function held(string $identityId, string $identityType): array
    {
        $held = [];

        foreach ($this->connection->select(
            "SELECT provider, subject, email, name, avatar, added_at, last_used_at FROM {$this->table} WHERE identity_key = ? AND live_key IS NOT NULL ORDER BY added_at, provider, subject",
            [hash('sha256', $identityType . "\0" . $identityId)],
        )->all() as $row) {
            $provider = $row['provider'] ?? null;
            $subject = $row['subject'] ?? null;
            $email = $row['email'] ?? null;
            $name = $row['name'] ?? null;
            $avatar = $row['avatar'] ?? null;
            $added = $row['added_at'] ?? null;
            $used = $row['last_used_at'] ?? null;

            if (is_string($provider) && is_string($subject) && is_numeric($added)) {
                $held[] = new SignInLink($provider, $subject, is_string($email) ? $email : null, is_string($name) ? $name : '', is_string($avatar) ? $avatar : null, (int) $added, is_numeric($used) ? (int) $used : null);
            }
        }

        return $held;
    }

    private static function account(string $provider, string $subject): string
    {
        return hash('sha256', $provider . "\0" . $subject);
    }
}
