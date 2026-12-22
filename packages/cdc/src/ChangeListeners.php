<?php

declare(strict_types=1);

/**
 * The classes marked #[OnChange] under the configured folders (cdc.paths), or among the classes `optimize` kept, by
 * table. They are found and checked once, on first use; a listener the drain could never call correctly stops it
 * there.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Cdc;

use PHPdot\Attribute\Scanner;
use PHPdot\Cdc\Attribute\OnChange;
use PHPdot\Cdc\Config\CdcConfig;
use PHPdot\Cdc\Exception\InvalidListenerException;
use ReflectionMethod;
use ReflectionNamedType;

final class ChangeListeners
{
    private const array ACTIONS = ['insert', 'update', 'delete'];

    /**
     * @var array<string, list<ChangeListener>>|null
     */
    private array|null $byTable = null;

    /**
     * @param CdcConfig $config Names the folders where listeners live
     * @param list<class-string>|null $classes The listener classes `optimize` kept; null scans the folders
     */
    public function __construct(
        private readonly CdcConfig $config,
        private readonly null|array $classes = null,
    ) {}

    /**
     * The listeners of one change, in the order they were found.
     *
     * @param string $table schema.table
     * @param string $action insert, update or delete
     *
     * @throws InvalidListenerException
     *
     * @return list<class-string>
     */
    public function of(string $table, string $action): array
    {
        return $this->heard($table, $action, false);
    }

    /**
     * The listeners that hear one table's changes a batch at a time, for one action, in the order they were found.
     *
     * @param string $table schema.table
     * @param string $action insert, update or delete
     *
     * @throws InvalidListenerException
     *
     * @return list<class-string>
     */
    public function batchesOf(string $table, string $action): array
    {
        return $this->heard($table, $action, true);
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

        $registry = $this->classes === null ? new Scanner()->scan($this->config->paths) : new Scanner()->scanClasses($this->classes);

        foreach ($registry->findClassAttributes(OnChange::class) as $found) {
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

            $byTable[$mark->table][] = new ChangeListener(
                table: $mark->table,
                actions: $mark->actions,
                listener: $found->class,
                batch: self::takesABatch($found->class),
            );
        }

        ksort($byTable);

        return $this->byTable = $byTable;
    }

    /**
     * @return list<class-string>
     */
    private function heard(string $table, string $action, bool $batch): array
    {
        $listeners = [];

        foreach ($this->all()[$table] ?? [] as $entry) {
            if ($entry->batch === $batch && in_array($action, $entry->actions, true) && !in_array($entry->listener, $listeners, true)) {
                $listeners[] = $entry->listener;
            }
        }

        return $listeners;
    }

    /**
     * Whether the listener hears a batch at a time (its __invoke takes RowsChanged) or one change (RowChanged).
     *
     * @param class-string $listener
     *
     * @throws InvalidListenerException
     */
    private static function takesABatch(string $listener): bool
    {
        if (!method_exists($listener, '__invoke')) {
            throw InvalidListenerException::shape($listener);
        }

        $parameters = new ReflectionMethod($listener, '__invoke')->getParameters();
        $type = count($parameters) === 1 ? $parameters[0]->getType() : null;

        if (!$type instanceof ReflectionNamedType || !in_array($type->getName(), [RowChanged::class, RowsChanged::class], true)) {
            throw InvalidListenerException::shape($listener);
        }

        return $type->getName() === RowsChanged::class;
    }
}
