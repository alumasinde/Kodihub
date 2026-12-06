<?php

declare(strict_types=1);

namespace App\Shared\Lookups;

/** One row of a lookup table. */
final class LookupRow
{
    /** @param array<string, int|null> $extra Parent links, e.g. ['kind_id' => 1]. */
    public function __construct(
        public readonly int $id,
        public readonly string $code,
        public readonly string $label,
        public readonly int $sortOrder,
        public readonly bool $isActive,
        public readonly array $extra = [],
    ) {
    }

    public function extra(string $column): ?int
    {
        return $this->extra[$column] ?? null;
    }

    /**
     * Plain array form for the cache (JSON-safe, no objects).
     *
     * @return array{id: int, code: string, label: string, sort_order: int, is_active: bool, extra: array<string, int|null>}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'label' => $this->label,
            'sort_order' => $this->sortOrder,
            'is_active' => $this->isActive,
            'extra' => $this->extra,
        ];
    }

    /** @param array<string, mixed> $row A database row or a cached toArray(). */
    public static function fromArray(array $row): self
    {
        $extra = [];
        if (is_array($row['extra'] ?? null)) {
            foreach ($row['extra'] as $column => $value) {
                $extra[(string) $column] = is_numeric($value) ? (int) $value : null;
            }
        }

        return new self(
            is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0,
            is_string($row['code'] ?? null) ? $row['code'] : '',
            is_string($row['label'] ?? null) ? $row['label'] : '',
            is_numeric($row['sort_order'] ?? null) ? (int) $row['sort_order'] : 0,
            (bool) ($row['is_active'] ?? true),
            $extra,
        );
    }
}
