<?php

declare(strict_types=1);

/**
 * Sign-in codes in one table of any database phpdot/database speaks. Rows are found by a
 * hash of the identity's type and id, so an id is matched exactly whatever the collation.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Iam\SignInCode;

use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Scoped;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Iam\Config\IamConfig;
use PHPdot\Iam\SignInCode\Contract\SignInCodeStoreInterface;

#[Scoped]
#[Binds(SignInCodeStoreInterface::class)]
final readonly class DatabaseSignInCodeStore implements SignInCodeStoreInterface
{
    private const string LIVING = 'consumed_at IS NULL AND superseded_at IS NULL AND expires_at > ?';

    private string $table;

    public function __construct(
        private DatabaseConnection $connection,
        IamConfig $config,
    ) {
        $this->table = $config->tablePrefix . 'signin_codes';
    }

    public function issue(string $identityId, string $identityType, string $marker, int $expiresAt, int $issuedAt): string
    {
        $id = bin2hex(random_bytes(16));
        $latest = $this->primary()->selectOne("SELECT MAX(issued_at) AS latest FROM {$this->table} WHERE identity_key = ?", [self::key($identityId, $identityType)])['latest'] ?? null;
        $issued = is_numeric($latest) ? max($issuedAt, (int) $latest + 1) : $issuedAt;

        $this->connection->affectingStatement(
            "INSERT INTO {$this->table} (id, identity_key, identity_id, identity_type, marker_hash, issued_at, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?)",
            [$id, self::key($identityId, $identityType), $identityId, $identityType, hash('sha256', $marker), $issued, $expiresAt],
        );

        return $id;
    }

    public function keepOnly(string $identityId, string $identityType, string $marker, string $codeId, int $now): void
    {
        $issued = $this->primary()->selectOne("SELECT issued_at FROM {$this->table} WHERE id = ?", [$codeId])['issued_at'] ?? null;

        $this->connection->affectingStatement(
            "UPDATE {$this->table} SET superseded_at = ? WHERE identity_key = ? AND marker_hash = ? AND (issued_at < ? OR (issued_at = ? AND id < ?)) AND consumed_at IS NULL AND superseded_at IS NULL",
            [$now, self::key($identityId, $identityType), hash('sha256', $marker), $issued, $issued, $codeId],
        );
    }

    public function drop(string $codeId, int $now): void
    {
        $this->connection->affectingStatement(
            "UPDATE {$this->table} SET superseded_at = ? WHERE id = ? AND consumed_at IS NULL AND superseded_at IS NULL",
            [$now, $codeId],
        );
    }

    public function waiting(string $identityId, string $identityType, string $marker, int $now): string|null
    {
        $latest = null;
        $issued = -1;

        foreach ($this->primary()->select(
            "SELECT id, issued_at FROM {$this->table} WHERE identity_key = ? AND marker_hash = ? AND " . self::LIVING . ' ORDER BY id',
            [self::key($identityId, $identityType), hash('sha256', $marker), $now],
        )->all() as $row) {
            $id = $row['id'] ?? null;
            $at = $row['issued_at'] ?? null;

            if (is_string($id) && is_numeric($at) && (int) $at >= $issued) {
                $issued = (int) $at;
                $latest = $id;
            }
        }

        return $latest;
    }

    public function lives(string $identityId, string $identityType, string $codeId, int $now): bool
    {
        return $this->primary()->selectOne(
            "SELECT id FROM {$this->table} WHERE id = ? AND identity_key = ? AND " . self::LIVING,
            [$codeId, self::key($identityId, $identityType), $now],
        ) !== null;
    }

    public function spend(string $identityId, string $identityType, string $codeId, int $now): bool
    {
        return $this->connection->affectingStatement(
            "UPDATE {$this->table} SET consumed_at = ? WHERE id = ? AND identity_key = ? AND " . self::LIVING,
            [$now, $codeId, self::key($identityId, $identityType), $now],
        ) === 1;
    }

    /**
     * The connection, with its next read on the primary: a replica may not have the newest code yet.
     */
    private function primary(): DatabaseConnection
    {
        $this->connection->forceWriteConnection();

        return $this->connection;
    }

    private static function key(string $identityId, string $identityType): string
    {
        return hash('sha256', $identityType . "\0" . $identityId);
    }
}
