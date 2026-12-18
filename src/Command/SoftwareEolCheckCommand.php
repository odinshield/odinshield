<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Command;

use App\Entity\Software;
use App\Repository\SoftwareRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'odinshield:software:eol-check',
    description: 'Read-only: list software whose end of security updates was probably set by the removed successor action "Mark EOL" (#390).',
)]
final class SoftwareEolCheckCommand
{
    public function __construct(
        private readonly SoftwareRepository $softwareRepository,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $io->title('End of security updates set by the successor action (read-only)');

        $rows = $this->softwareRepository->findEolDateFromSuccessorAction();
        if ([] === $rows) {
            $io->success('No software has its end of security updates on the day it was superseded.');

            return Command::SUCCESS;
        }

        $io->table(
            ['uuid', 'vendor', 'name', 'version', 'end of security updates', 'superseded at'],
            array_map(static fn (Software $s) => [
                (string) $s->getUuid(),
                $s->getVendor()->getName(),
                $s->getName(),
                $s->getVersion(),
                $s->getEolDate()?->format('Y-m-d') ?? '',
                $s->getSupersededAt()?->format('Y-m-d H:i') ?? '',
            ], $rows),
        );
        $io->note([
            'Until #390 the successor action "Mark EOL" wrote the day of the version change into this field. That day says nothing about the vendor\'s security updates.',
            'Nothing was changed. Check each date against the vendor\'s published end of security updates and correct or clear it in the software form.',
        ]);

        return Command::SUCCESS;
    }
}
