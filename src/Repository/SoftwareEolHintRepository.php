<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Repository;

use App\Entity\Software;
use App\Entity\SoftwareEolHint;
use App\Entity\User;
use App\Enum\SoftwareEolHintStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SoftwareEolHint>
 */
class SoftwareEolHintRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SoftwareEolHint::class);
    }

    public function findOneForDocument(Software $software, string $providerKey, string $documentId): ?SoftwareEolHint
    {
        return $this->findOneBy(['software' => $software, 'providerKey' => $providerKey, 'documentId' => $documentId]);
    }

    /**
     * Open hints of one software, newest first.
     *
     * @return list<SoftwareEolHint>
     */
    public function findOpenFor(Software $software): array
    {
        return $this->findBy(['software' => $software, 'status' => SoftwareEolHintStatus::Open], ['createdAt' => 'DESC']);
    }

    /**
     * Which of these software ids carry an open hint — one query for a whole list page.
     *
     * @param list<int> $softwareIds
     *
     * @return array<int, true> keyed by software id
     */
    public function softwareIdsWithOpenHint(array $softwareIds): array
    {
        if ([] === $softwareIds) {
            return [];
        }
        /** @var list<array{id: int}> $rows */
        $rows = $this->createQueryBuilder('h')
            ->select('IDENTITY(h.software) AS id')
            ->andWhere('h.software IN (:ids)')
            ->andWhere('h.status = :open')
            ->setParameter('ids', $softwareIds)
            ->setParameter('open', SoftwareEolHintStatus::Open)
            ->distinct()
            ->getQuery()
            ->getArrayResult();

        return array_fill_keys(array_map(static fn (array $r): int => (int) $r['id'], $rows), true);
    }

    /**
     * Active software with an open hint and no end-of-security-updates date yet — the dashboard
     * counts these apart from software with a date (#415). `$responsibleUser` narrows like
     * {@see SoftwareRepository::findEndOfSupportWithin()}.
     */
    public function countSoftwareWithOpenHint(?User $responsibleUser = null): int
    {
        $qb = $this->createQueryBuilder('h')
            ->select('COUNT(DISTINCT s.id)')
            ->join('h.software', 's')
            ->andWhere('h.status = :open')
            ->andWhere('s.active = true')
            ->andWhere('s.eolDate IS NULL')
            ->setParameter('open', SoftwareEolHintStatus::Open);

        if (null !== $responsibleUser) {
            $qb->andWhere('s.responsibleUser = :user')
                ->setParameter('user', $responsibleUser);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }
}
