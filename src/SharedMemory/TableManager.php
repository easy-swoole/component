<?php

declare(strict_types=1);

namespace EasySwoole\Component\SharedMemory;

use EasySwoole\Component\Singleton;
use RuntimeException;
use Swoole\Table;

class TableManager
{
    use Singleton;

    /** @var array<int|string, Table> */
    private array $tables = [];

    /** @param array<string, array{type:int, size?:int}> $columns */
    public function add(int|string $name, array $columns, int $size = 1024): void
    {
        if (isset($this->tables[$name])) {
            return;
        }
        $table = new Table($size);
        foreach ($columns as $column => $definition) {
            if (!$table->column($column, $definition['type'], $definition['size'] ?? 0)) {
                throw new RuntimeException("Failed to define column {$column} on table {$name}");
            }
        }
        if (!$table->create()) {
            throw new RuntimeException("Failed to create table {$name}");
        }
        $this->tables[$name] = $table;
    }

    public function get(int|string $name): ?Table
    {
        return $this->tables[$name] ?? null;
    }

    public function del(int|string $name): void
    {
        if (isset($this->tables[$name])) {
            $this->tables[$name]->destroy();
            unset($this->tables[$name]);
        }
    }
}
