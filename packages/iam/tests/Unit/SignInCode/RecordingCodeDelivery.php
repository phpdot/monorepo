<?php

declare(strict_types=1);

namespace PHPdot\Iam\Tests\Unit\SignInCode;

use Closure;
use PHPdot\Iam\SignInCode\Contract\CodeDeliveryInterface;
use RuntimeException;

final class RecordingCodeDelivery implements CodeDeliveryInterface
{
    /**
     * @var list<array{id: string, type: string, code: string, seconds: int}>
     */
    public array $mailed = [];

    /** @var (Closure(): void)|null */
    public Closure|null $asked = null;

    public bool $holds = false;

    public bool $breaks = false;

    public function deliver(string $identityId, string $identityType, string $codeId, int $seconds): bool
    {
        if ($this->asked !== null) {
            ($this->asked)();
        }

        if ($this->breaks) {
            throw new RuntimeException('the mail server is away');
        }

        if ($this->holds) {
            return false;
        }

        $this->mailed[] = ['id' => $identityId, 'type' => $identityType, 'code' => $codeId, 'seconds' => $seconds];

        return true;
    }
}
