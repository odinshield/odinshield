<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Tests\Functional\Software;

use App\Entity\Software;
use App\Entity\Vendor;
use App\Repository\SoftwareRepository;
use App\Tests\Functional\AbstractWebTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * #390: `Software.eolDate` is the end of security updates, stored as a calendar day; the dashboard
 * widget reads it unchanged, and `odinshield:software:eol-check` finds the dates the removed
 * successor action "Mark EOL" wrote.
 */
final class SoftwareEolDateTest extends AbstractWebTestCase
{
    private ?Vendor $vendor = null;

    public function testEolDateIsStoredAsCalendarDay(): void
    {
        $software = $this->software('timed', new \DateTimeImmutable('2026-11-13 23:41:07'));
        $this->em()->flush();
        $id = $software->getId();
        $this->em()->clear();

        $reloaded = $this->em()->find(Software::class, $id);
        self::assertNotNull($reloaded);
        self::assertSame('2026-11-13 00:00:00', $reloaded->getEolDate()?->format('Y-m-d H:i:s'));
    }

    public function testWidgetWindowHoldsPastDatesAndDayNinetyButNotDayNinetyOne(): void
    {
        $this->software('past', new \DateTimeImmutable('today -10 days'));
        $this->software('day90', new \DateTimeImmutable('today +90 days'));
        $this->software('day91', new \DateTimeImmutable('today +91 days'));
        $this->software('retired', new \DateTimeImmutable('today -10 days'))->setActive(false);
        $this->software('open', null);
        $this->em()->flush();
        $this->em()->clear();

        /** @var SoftwareRepository $repository */
        $repository = $this->em()->getRepository(Software::class);
        $names = array_map(
            static fn (Software $s) => $s->getName(),
            $repository->findEndOfSupportWithin(new \DateInterval('P90D')),
        );

        self::assertSame(['past', 'day90'], $names);
    }

    public function testEolCheckListsOnlyDatesOnTheSupersededDay(): void
    {
        $this->software('from_action', new \DateTimeImmutable('2026-11-13'))
            ->setSupersededAt(new \DateTimeImmutable('2026-11-13 23:41:07'));
        $this->software('vendor_date', new \DateTimeImmutable('2028-11-11'))
            ->setSupersededAt(new \DateTimeImmutable('2026-11-13 23:41:07'));
        $this->software('day_after', new \DateTimeImmutable('2026-11-12'))
            ->setSupersededAt(new \DateTimeImmutable('2026-11-13 00:00:00'));
        $this->software('not_superseded', new \DateTimeImmutable('2026-11-13'));
        $this->em()->flush();

        $display = $this->eolCheck();

        self::assertStringContainsString('from_action', $display);
        self::assertStringNotContainsString('vendor_date', $display);
        self::assertStringNotContainsString('day_after', $display);
        self::assertStringNotContainsString('not_superseded', $display);
        self::assertStringContainsString('Nothing was changed', $display);
    }

    public function testEolCheckReportsNothingWithoutCandidates(): void
    {
        $this->software('vendor_date', new \DateTimeImmutable('2028-11-11'))
            ->setSupersededAt(new \DateTimeImmutable('2026-11-13 23:41:07'));
        $this->em()->flush();

        self::assertStringContainsString('No software has its end of security updates on the day it was superseded', $this->eolCheck());
    }

    private function software(string $name, ?\DateTimeImmutable $eolDate): Software
    {
        $em = $this->em();

        if (null === $this->vendor) {
            $this->vendor = new Vendor();
            $this->vendor->setName('Acme');
            $this->vendor->setVendorKey('acme');
            $this->vendor->setActive(true);
            $em->persist($this->vendor);
        }

        $software = new Software();
        $software->setName($name);
        $software->setProductKey($name);
        $software->setVersion('1.0');
        $software->setVendor($this->vendor);
        $software->setActive(true);
        $software->setEolDate($eolDate);
        $em->persist($software);

        return $software;
    }

    private function eolCheck(): string
    {
        $kernel = self::$kernel;
        self::assertNotNull($kernel);
        $tester = new CommandTester((new Application($kernel))->find('odinshield:software:eol-check'));
        $tester->execute([], ['interactive' => false]);
        $tester->assertCommandIsSuccessful();

        return preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';
    }
}
