<?php

declare(strict_types=1);

/**
 * Stores a background event as JSON and rebuilds it through its constructor, by parameter name.
 *
 * Nothing but the named event and its envelope is ever built, so stored text cannot summon
 * another class. A parameter added later with a default keeps older text readable; a stored
 * field the event no longer has is left behind. A parameter marked #[Sensitive] is encrypted
 * before it is stored, and without a cipher such an event is refused, never stored in the clear.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\EventOutbox;

use BackedEnum;
use DateTimeImmutable;
use JsonException;
use PHPdot\Container\Attribute\Binds;
use PHPdot\Container\Attribute\Singleton;
use PHPdot\Contracts\Crypt\CipherInterface;
use PHPdot\Contracts\Event\AsyncEventInterface;
use PHPdot\Contracts\Event\Envelope;
use PHPdot\Contracts\Event\EventSerializerInterface;
use PHPdot\Contracts\Event\Sensitive;
use PHPdot\EventOutbox\Exception\UnstorableEventException;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;
use Throwable;

#[Singleton]
#[Binds(EventSerializerInterface::class)]
final readonly class EventSerializer implements EventSerializerInterface
{
    private const string PURPOSE = 'event-outbox.sensitive';

    private const array BUILTIN = ['string', 'int', 'float', 'bool', 'array'];

    /**
     * @param ContainerInterface|null $container Yields the cipher that encrypts #[Sensitive] parameters; with none bound, events that have any are refused. It has no default because a container leaves a defaulted parameter alone
     */
    public function __construct(
        private ContainerInterface|null $container,
    ) {}

    /**
     * @throws UnstorableEventException
     */
    public function serialize(AsyncEventInterface $event): string
    {
        $values = get_object_vars($event);
        $data = [];

        foreach ($this->parameters($event::class) as $parameter) {
            $name = $parameter->getName();
            $data[$name] = $this->stored($event::class, $parameter, $values[$name] ?? null);
        }

        try {
            return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        } catch (JsonException $failure) {
            throw UnstorableEventException::shape($event::class, $failure->getMessage());
        }
    }

    /**
     * @throws UnstorableEventException
     */
    public function deserialize(string $class, string $payload): AsyncEventInterface
    {
        if (!class_exists($class) || !is_subclass_of($class, AsyncEventInterface::class)) {
            throw UnstorableEventException::payload($class, 'the class is not a background event');
        }

        $stored = json_decode($payload, true);

        if (!is_array($stored)) {
            throw UnstorableEventException::payload($class, 'it holds no object');
        }

        $arguments = [];

        foreach ($this->parameters($class) as $parameter) {
            $name = $parameter->getName();

            if (!array_key_exists($name, $stored)) {
                if (!$parameter->isOptional()) {
                    throw UnstorableEventException::payload($class, "its {$name} is missing");
                }

                continue;
            }

            $arguments[$name] = $this->revived($class, $parameter, $stored[$name]);
        }

        try {
            return new $class(...$arguments);
        } catch (Throwable $failure) {
            throw UnstorableEventException::payload($class, $failure->getMessage(), $failure);
        }
    }

    /**
     * @throws UnstorableEventException
     */
    public function validate(string $class): void
    {
        $this->parameters($class);
    }

    /**
     * The constructor parameters of a class that can be stored, having checked that it can.
     *
     * @param string $class
     *
     * @throws UnstorableEventException
     *
     * @return list<ReflectionParameter>
     */
    private function parameters(string $class): array
    {
        if (!class_exists($class) || !is_subclass_of($class, AsyncEventInterface::class)) {
            throw UnstorableEventException::shape($class, 'it is not a class that implements AsyncEventInterface');
        }

        $reflection = new ReflectionClass($class);
        $constructor = $reflection->getConstructor();

        if ($constructor === null || !$reflection->isInstantiable()) {
            throw UnstorableEventException::shape($class, 'it has no public constructor to rebuild it through');
        }

        foreach ($constructor->getParameters() as $parameter) {
            $name = $parameter->getName();
            $type = $parameter->getType();

            if ($parameter->isVariadic() || !$type instanceof ReflectionNamedType || !$this->storable($type->getName())) {
                throw UnstorableEventException::shape(
                    $class,
                    "its parameter '{$name}' must be a string, int, float, bool, array, backed enum, Envelope or DateTimeImmutable",
                );
            }

            if (!$reflection->hasProperty($name) || !$reflection->getProperty($name)->isPublic()) {
                throw UnstorableEventException::shape($class, "its parameter '{$name}' is not a public property of the same name");
            }

            if (!$this->sensitive($parameter)) {
                continue;
            }

            if ($type->getName() !== 'string') {
                throw UnstorableEventException::shape($class, "its parameter '{$name}' is #[Sensitive] and must be a string");
            }

            if ($this->cipher() === null) {
                throw UnstorableEventException::shape($class, "its parameter '{$name}' is #[Sensitive] and no cipher is bound to encrypt it");
            }
        }

        return $constructor->getParameters();
    }

    private function storable(string $type): bool
    {
        return in_array($type, self::BUILTIN, true)
            || $type === Envelope::class
            || $type === DateTimeImmutable::class
            || is_subclass_of($type, BackedEnum::class);
    }

    private function sensitive(ReflectionParameter $parameter): bool
    {
        return $parameter->getAttributes(Sensitive::class) !== [];
    }

    /**
     * A parameter's value as JSON can hold it.
     *
     * @param string $class
     * @param ReflectionParameter $parameter
     * @param mixed $value
     *
     * @throws UnstorableEventException
     *
     * @return mixed
     */
    private function stored(string $class, ReflectionParameter $parameter, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        if ($this->sensitive($parameter) && is_string($value)) {
            $cipher = $this->cipher() ?? throw UnstorableEventException::shape($class, "its parameter '{$parameter->getName()}' is #[Sensitive] and no cipher is bound to encrypt it");

            return base64_encode($cipher->encrypt($value, self::PURPOSE));
        }

        if ($value instanceof Envelope) {
            return get_object_vars($value);
        }

        if ($value instanceof DateTimeImmutable) {
            return $value->format('Y-m-d\TH:i:s.uP');
        }

        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if (is_array($value) && !$this->plain($value)) {
            throw UnstorableEventException::shape($class, "its '{$parameter->getName()}' holds something other than strings, numbers, booleans, nulls and arrays of them");
        }

        return $value;
    }

    /**
     * @param array<mixed> $values
     */
    private function plain(array $values): bool
    {
        foreach ($values as $value) {
            if (is_array($value) ? !$this->plain($value) : ($value !== null && !is_scalar($value))) {
                return false;
            }
        }

        return true;
    }

    /**
     * A stored value as the parameter's type, refusing anything that is not that type.
     *
     * @param string $class
     * @param ReflectionParameter $parameter
     * @param mixed $value
     *
     * @throws UnstorableEventException
     *
     * @return mixed
     */
    private function revived(string $class, ReflectionParameter $parameter, mixed $value): mixed
    {
        $type = $parameter->getType();
        $name = $type instanceof ReflectionNamedType ? $type->getName() : '';
        $mismatch = UnstorableEventException::payload($class, "its {$parameter->getName()} is not " . ($name === Envelope::class ? 'an envelope' : $name));

        if ($value === null) {
            return $parameter->allowsNull() ? null : throw $mismatch;
        }

        if ($this->sensitive($parameter)) {
            $sealed = is_string($value) ? base64_decode($value, true) : false;

            $cipher = $this->cipher();

            if ($sealed === false || $cipher === null) {
                throw $mismatch;
            }

            try {
                return $cipher->decrypt($sealed, self::PURPOSE);
            } catch (Throwable $failure) {
                throw UnstorableEventException::payload($class, "its {$parameter->getName()} does not decrypt", $failure);
            }
        }

        if ($name === Envelope::class) {
            return $this->envelope($value) ?? throw $mismatch;
        }

        if ($name === DateTimeImmutable::class) {
            try {
                return is_string($value) ? new DateTimeImmutable($value) : throw $mismatch;
            } catch (UnstorableEventException $refused) {
                throw $refused;
            } catch (Throwable) {
                throw $mismatch;
            }
        }

        if (is_subclass_of($name, BackedEnum::class)) {
            try {
                return (is_string($value) || is_int($value) ? $name::tryFrom($value) : null) ?? throw $mismatch;
            } catch (UnstorableEventException $refused) {
                throw $refused;
            } catch (Throwable) {
                throw $mismatch;
            }
        }

        return match (true) {
            $name === 'string' && is_string($value),
            $name === 'int' && is_int($value),
            $name === 'bool' && is_bool($value),
            $name === 'array' && is_array($value) => $value,
            $name === 'float' && (is_float($value) || is_int($value)) => (float) $value,
            default => throw $mismatch,
        };
    }

    private function envelope(mixed $stored): Envelope|null
    {
        if (!is_array($stored)) {
            return null;
        }

        $eventId = $stored['event_id'] ?? null;
        $occurredAt = $stored['occurred_at'] ?? null;
        $workspaceId = $stored['workspace_id'] ?? null;
        $actorId = $stored['actor_id'] ?? null;
        $traceparent = $stored['traceparent'] ?? null;

        if (!is_string($eventId) || !is_string($occurredAt) || !is_string($traceparent)
            || ($workspaceId !== null && !is_string($workspaceId))
            || ($actorId !== null && !is_string($actorId))) {
            return null;
        }

        return new Envelope($eventId, $occurredAt, $workspaceId, $actorId, $traceparent);
    }

    private function cipher(): CipherInterface|null
    {
        if ($this->container === null || !$this->container->has(CipherInterface::class)) {
            return null;
        }

        $cipher = $this->container->get(CipherInterface::class);

        return $cipher instanceof CipherInterface ? $cipher : null;
    }
}
