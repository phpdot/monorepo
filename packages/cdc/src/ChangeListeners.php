<?php

declare(strict_types=1);

/**
 * The classes marked #[OnChange] under the given directories, by table. They are found and
 * checked once, on first use; a listener the drain could never call correctly stops it there.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc;

use PHPdot\Attribute\Scanner;
use PHPdot\Cdc\Attribute\OnChange;
use PHPdot\Cdc\Exception\InvalidListenerException;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionUnionType;

final class ChangeListeners
{
    private const array ACTIONS = ['insert', 'update', 'delete'];

    /**
     * @var array<string, list<ChangeListener>>|null
     */
    private array|null $byTable = null;

    /**
     * @param list<string> $directories Where listeners live
     */
    public function __construct(
        private readonly array $directories,
    ) {}

    /**
     * The listeners of one change, in the order they were found.
     *
     * @param string $table schema.table
     * @param string $action insert, update or delete
     * @param bool $late Whether the change is told late
     *
     * @throws InvalidListenerException
     *
     * @return list<class-string>
     */
    public function of(string $table, string $action, bool $late): array
    {
        $listeners = [];

        foreach ($this->all()[$table] ?? [] as $entry) {
            if (($late ? $entry->late : $entry->inTime) && in_array($action, $entry->actions, true) && !in_array($entry->listener, $listeners, true)) {
                $listeners[] = $entry->listener;
            }
        }

        return $listeners;
    }

    /**
     * Every listener, by table.
     *
     * @throws InvalidListenerException
     *
     * @return array<string, list<ChangeListener>>
     */
    public function all(): array
    {
        if ($this->byTable !== null) {
            return $this->byTable;
        }

        $byTable = [];

        foreach (new Scanner()->scan($this->directories)->findClassAttributes(OnChange::class) as $found) {
            $mark = $found->instance;

            if (!$mark instanceof OnChange || !class_exists($found->class)) {
                continue;
            }

            if (preg_match('/^[^.\s]+\.[^.\s]+$/D', $mark->table) !== 1) {
                throw InvalidListenerException::table($found->class, $mark->table);
            }

            if ($mark->actions === [] || array_diff($mark->actions, self::ACTIONS) !== []) {
                throw InvalidListenerException::actions($found->class, $mark->table);
            }

            $accepts = self::accepts($found->class);

            $byTable[$mark->table][] = new ChangeListener(
                table: $mark->table,
                actions: $mark->actions,
                listener: $found->class,
                inTime: in_array(RowChanged::class, $accepts, true),
                late: in_array(RowLate::class, $accepts, true),
            );
        }

        ksort($byTable);

        return $this->byTable = $byTable;
    }

    /**
     * @param class-string $listener
     *
     * @throws InvalidListenerException
     *
     * @return list<string>
     */
    private static function accepts(string $listener): array
    {
        if (!method_exists($listener, '__invoke')) {
            throw InvalidListenerException::shape($listener);
        }

        $parameters = new ReflectionMethod($listener, '__invoke')->getParameters();
        $type = count($parameters) === 1 ? $parameters[0]->getType() : null;

        $names = match (true) {
            $type instanceof ReflectionNamedType => [$type->getName()],
            $type instanceof ReflectionUnionType => array_map(
                static fn(mixed $one): string => $one instanceof ReflectionNamedType ? $one->getName() : '',
                $type->getTypes(),
            ),
            default => [],
        };

        if ($names === [] || array_diff($names, [RowChanged::class, RowLate::class]) !== []) {
            throw InvalidListenerException::shape($listener);
        }

        return array_values($names);
    }
}
