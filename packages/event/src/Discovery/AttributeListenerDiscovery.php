<?php

declare(strict_types=1);

/**
 * The discovery the #[Listener] attribute always promised: scan directories
 * with phpdot/attribute, read every class-level Listener attribute (they are
 * repeatable — one handler may listen to many events), and answer the
 * ListenerEntry list the provider loads. Fail-loud: a declared event
 * that is not a class is an error naming the listener, never a silent
 * listener that never fires.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Event\Discovery;

use PHPdot\Attribute\Registry;
use PHPdot\Attribute\Scanner;
use PHPdot\Contracts\Event\AsyncEventInterface;
use PHPdot\Event\Attribute\Listener;
use PHPdot\Event\Contract\ListenerDiscoveryInterface;
use PHPdot\Event\DTO\ListenerEntry;
use PHPdot\Event\Exception\EventException;
use PHPdot\Event\Exception\ListenerException;
use ReflectionMethod;
use ReflectionNamedType;

final class AttributeListenerDiscovery implements ListenerDiscoveryInterface
{
    /**
     * @param list<string> $directories Application directories to scan
     * @param list<class-string> $classes The installed packages' classes marked #[Listener], from the manifest
     */
    public function __construct(
        private readonly array $directories,
        private readonly array $classes = [],
    ) {}

    /**
     * Discover every listener entry in the scanned directories.
     *
     * @throws EventException When a directory does not exist
     * @throws ListenerException When a listener is declared wrongly
     *
     * @return list<ListenerEntry>
     */
    public function discover(): array
    {
        foreach ($this->directories as $directory) {
            if (!is_dir($directory)) {
                throw new EventException("The listener directory '{$directory}' does not exist");
            }
        }

        $entries = [];

        $found = $this->registry()->findClassAttributes(Listener::class);

        if ($this->classes !== []) {
            $found = [...$found, ...(new Scanner())->scanClasses($this->classes)->findClassAttributes(Listener::class)];
        }

        foreach ($found as $result) {
            $listener = $result->instance;

            if (!$listener instanceof Listener) {
                continue;
            }

            if (!class_exists($listener->event) && !interface_exists($listener->event)) {
                throw ListenerException::unknownEvent($listener->event, $result->class);
            }

            if ($listener->priority < 0 || $listener->priority > 10) {
                throw ListenerException::invalidPriority($listener->event, $result->class, $listener->priority);
            }

            if (!$this->receives($result->class, $listener->event)) {
                throw ListenerException::shapeMismatch($result->class, $listener->event);
            }

            if ($listener->async && !is_a($listener->event, AsyncEventInterface::class, true)) {
                throw ListenerException::notAsyncEvent($listener->event, $result->class);
            }

            if ($listener->delay < 0 || $listener->attempts < 1) {
                throw ListenerException::invalidRetry($listener->event, $result->class);
            }

            $entries[] = new ListenerEntry(
                eventClass: $listener->event,
                handlerClass: $result->class,
                order: $listener->order,
                async: $listener->async,
                priority: $listener->priority,
                delay: $listener->delay,
                attempts: $listener->attempts,
            );
        }

        return $entries;
    }

    /**
     * The typed-listener law: the handler's __invoke must declare exactly one
     * parameter accepting the event — the event class itself, a parent, an
     * interface, or an untyped parameter. A handler that cannot receive its
     * event is an error, never a listener that silently never fires or a
     * catch-all behind an untyped door.
     *
     * @param string $handlerClass The listener class
     * @param string $eventClass The declared event
     *
     * @return bool
     */
    private function receives(string $handlerClass, string $eventClass): bool
    {
        if (!method_exists($handlerClass, '__invoke')) {
            return false;
        }

        $parameters = (new ReflectionMethod($handlerClass, '__invoke'))->getParameters();

        if (count($parameters) !== 1) {
            return false;
        }

        $type = $parameters[0]->getType();

        if (!$type instanceof ReflectionNamedType) {
            return true;
        }

        $parameterType = $type->getName();

        if ($parameterType === $eventClass || is_subclass_of($eventClass, $parameterType)) {
            return true;
        }

        $implements = class_implements($eventClass);

        return is_array($implements) && interface_exists($parameterType) && in_array($parameterType, $implements, true);
    }

    /**
     * The scan registry over the configured directories.
     *
     * @return Registry
     */
    private function registry(): Registry
    {
        return (new Scanner())->scan($this->directories);
    }
}
