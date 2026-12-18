<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Audit;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\Mapping\MappingException;

/**
 * Puts the fields of an audit diff in the entity's mapping order (#396).
 *
 * The audit tables store diffs as JSONB, which keeps no key order — a diff comes back sorted by
 * key length. The provider writes the fields in Doctrine's changeset order: metadata keys such as
 * `@source` first, then mapped fields, then associations, each in declaration order. Sorting by
 * the same order restores what the timeline and the CSV export showed before the switch (measured
 * on every stored insert/update diff when it was introduced).
 *
 * Keys the mapping does not know (removed fields, the source/target pair of an association diff,
 * the summary of a removal) stay after the mapped ones in the order they arrive.
 */
final class AuditDiffOrder
{
    /** @var array<string, array<string, int>> mapping position per field, per entity class */
    private array $ranks = [];

    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * @param class-string|null       $entityClass
     * @param array<array-key, mixed> $diffs
     *
     * @return array<array-key, mixed>
     */
    public function sort(?string $entityClass, array $diffs): array
    {
        if (null === $entityClass || \count($diffs) < 2) {
            return $diffs;
        }

        $ranks = $this->ranks($entityClass);
        $arrival = array_flip(array_map(strval(...), array_keys($diffs)));
        $position = static function (int|string $key) use ($ranks, $arrival): array {
            $key = (string) $key;
            if (str_starts_with($key, '@')) {
                return [0, $arrival[$key]];
            }

            return isset($ranks[$key]) ? [1, $ranks[$key]] : [2, $arrival[$key]];
        };

        uksort($diffs, static fn (int|string $a, int|string $b): int => $position($a) <=> $position($b));

        return $diffs;
    }

    /**
     * @param class-string $entityClass
     *
     * @return array<string, int>
     */
    private function ranks(string $entityClass): array
    {
        if (isset($this->ranks[$entityClass])) {
            return $this->ranks[$entityClass];
        }

        try {
            $metadata = $this->em->getClassMetadata($entityClass);
            $ranks = array_flip([...$metadata->getFieldNames(), ...$metadata->getAssociationNames()]);
        } catch (MappingException|\ReflectionException) {
            $ranks = [];
        }

        return $this->ranks[$entityClass] = $ranks;
    }
}
