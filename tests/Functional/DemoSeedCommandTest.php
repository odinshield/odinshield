<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Tests\Functional;

use App\Entity\AssetGroup;
use App\Entity\Software;
use App\Entity\User;
use App\Entity\Vendor;
use App\Enum\MaintenanceSource;
use App\Repository\SoftwareRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * #343: odinshield:demo:seed fills an empty schema with demo reference data, creates nothing twice,
 * and leaves the published demo login to odinshield:user:add.
 */
final class DemoSeedCommandTest extends AbstractWebTestCase
{
    public function testFirstRunSeedsImportableInventoryAndSecondRunAddsNothing(): void
    {
        $first = $this->seed();
        self::assertStringContainsString('89 record(s) created', $first);

        $em = $this->em();
        $counts = $this->counts();
        self::assertSame(['users' => 5, 'vendors' => 18, 'software' => 20, 'groups' => 13], $counts);

        /** @var SoftwareRepository $softwareRepository */
        $softwareRepository = $em->getRepository(Software::class);
        self::assertCount(19, $softwareRepository->findAllImportMatchable(), 'Every real product must pass the import gate.');

        foreach ($em->getRepository(User::class)->findAll() as $user) {
            self::assertStringEndsWith('@example.org', $user->getEmail());
            self::assertNotContains(User::ROLE_ADMIN, $user->getRoles());
        }
        self::assertNull($em->getRepository(User::class)->findOneBy(['username' => 'odinshield']), 'The published login is not part of the seed.');

        $manual = $em->getRepository(Software::class)->findOneBy(['productKey' => 'zeiterfassung']);
        self::assertNotNull($manual);
        self::assertSame(MaintenanceSource::Manual, $manual->getMaintenanceSource());

        $portal = $em->getRepository(AssetGroup::class)->findOneBy(['name' => 'Kundenportal']);
        self::assertNotNull($portal);
        self::assertCount(3, $portal->getSoftware());

        $second = $this->seed();
        self::assertStringContainsString('0 record(s) created', $second);
        self::assertSame($counts, $this->counts());
    }

    private function seed(): string
    {
        $kernel = self::$kernel;
        self::assertNotNull($kernel);
        $tester = new CommandTester((new Application($kernel))->find('odinshield:demo:seed'));
        $tester->execute([], ['interactive' => false]);
        $tester->assertCommandIsSuccessful();
        $this->em()->clear();

        return preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';
    }

    /**
     * @return array{users: int, vendors: int, software: int, groups: int}
     */
    private function counts(): array
    {
        $em = $this->em();

        return [
            'users' => $em->getRepository(User::class)->count([]),
            'vendors' => $em->getRepository(Vendor::class)->count([]),
            'software' => $em->getRepository(Software::class)->count([]),
            'groups' => $em->getRepository(AssetGroup::class)->count([]),
        ];
    }

    private function em(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $em */
        $em = $this->client->getContainer()->get('doctrine')->getManager();

        return $em;
    }
}
