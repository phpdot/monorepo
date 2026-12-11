<?php

declare(strict_types=1);

namespace PHPdot\Iam\Tests\Unit\SignInCode;

use PHPdot\Contracts\Security\Secret;
use PHPdot\Iam\SignInCode\Contract\CodeDeliveryInterface;
use RuntimeException;

final class RecordingCodeDelivery implements CodeDeliveryInterface
{
    /**
     * @var list<array{id: string, type: string, code: Secret, seconds: int}>
     */
    public array $mailed = [];

    public bool $holds = false;

    public bool $breaks = false;

    public function deliver(string $identityId, string $identityType, Secret $code, int $seconds): bool
    {
        if ($this->breaks) {
            throw new RuntimeException('the mail server is away');
        }

        if ($this->holds) {
            return false;
        }

        $this->mailed[] = ['id' => $identityId, 'type' => $identityType, 'code' => $code, 'seconds' => $seconds];

        return true;
    }
}
