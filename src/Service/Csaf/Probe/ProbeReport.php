<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Service\Csaf\Probe;

/**
 * What `odinshield:csaf:probe` measured for one source (#446): counters, frequency tables and a
 * few examples. Serialisable, so two runs can be compared (`--format=json`, `--diff`), and
 * mergeable into a total over several sources.
 *
 * Counter and table names are part of the JSON a later `--diff` reads — rename only with care.
 */
final class ProbeReport
{
    public const int EXAMPLES_KEPT = 10;

    /** @var array<string, int> */
    private array $counters = [];

    /** @var array<string, array<string, int>> */
    private array $tables = [];

    /** @var array<string, list<string>> */
    private array $examples = [];

    public function __construct(
        public readonly string $label,
        public readonly string $source,
    ) {
    }

    public function count(string $counter, int $by = 1): void
    {
        $this->counters[$counter] = ($this->counters[$counter] ?? 0) + $by;
    }

    public function max(string $counter, int $value): void
    {
        $this->counters[$counter] = max($this->counters[$counter] ?? 0, $value);
    }

    public function tally(string $table, string $key, int $by = 1): void
    {
        $this->tables[$table][$key] = ($this->tables[$table][$key] ?? 0) + $by;
    }

    public function example(string $name, string $text): void
    {
        if (\count($this->examples[$name] ?? []) < self::EXAMPLES_KEPT) {
            $this->examples[$name][] = $text;
        }
    }

    public function counter(string $counter): int
    {
        return $this->counters[$counter] ?? 0;
    }

    /**
     * @return array<string, int> most frequent first
     */
    public function table(string $table, ?int $top = null): array
    {
        $rows = $this->tables[$table] ?? [];
        arsort($rows);

        return null === $top ? $rows : \array_slice($rows, 0, $top, true);
    }

    /**
     * @return array<string, int>
     */
    public function counters(): array
    {
        ksort($this->counters);

        return $this->counters;
    }

    /**
     * @return list<string>
     */
    public function tableNames(): array
    {
        $names = array_keys($this->tables);
        sort($names);

        return $names;
    }

    /**
     * @return array<string, list<string>>
     */
    public function examples(): array
    {
        return $this->examples;
    }

    public function mergeInto(self $total): void
    {
        foreach ($this->counters as $counter => $value) {
            str_ends_with($counter, '_max') ? $total->max($counter, $value) : $total->count($counter, $value);
        }
        foreach ($this->tables as $table => $rows) {
            foreach ($rows as $key => $value) {
                $total->tally($table, (string) $key, $value);
            }
        }
        foreach ($this->examples as $name => $texts) {
            foreach ($texts as $text) {
                $total->example($name, $this->label.': '.$text);
            }
        }
    }

    /**
     * @return array{label: string, source: string, counters: array<string, int>, tables: array<string, array<string, int>>, examples: array<string, list<string>>}
     */
    public function toArray(): array
    {
        $tables = [];
        foreach ($this->tableNames() as $name) {
            $tables[$name] = $this->table($name);
        }

        return [
            'label' => $this->label,
            'source' => $this->source,
            'counters' => $this->counters(),
            'tables' => $tables,
            'examples' => $this->examples,
        ];
    }

    /**
     * @param array<string, mixed> $data one entry of a saved `--format=json` report
     */
    public static function fromArray(array $data): self
    {
        $report = new self((string) ($data['label'] ?? ''), (string) ($data['source'] ?? ''));
        foreach (\is_array($data['counters'] ?? null) ? $data['counters'] : [] as $counter => $value) {
            $report->count((string) $counter, (int) $value);
        }
        foreach (\is_array($data['tables'] ?? null) ? $data['tables'] : [] as $table => $rows) {
            foreach (\is_array($rows) ? $rows : [] as $key => $value) {
                $report->tally((string) $table, (string) $key, (int) $value);
            }
        }
        foreach (\is_array($data['examples'] ?? null) ? $data['examples'] : [] as $name => $texts) {
            foreach (\is_array($texts) ? $texts : [] as $text) {
                $report->example((string) $name, (string) $text);
            }
        }

        return $report;
    }
}
