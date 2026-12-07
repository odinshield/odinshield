<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Tests\Functional;

use App\Entity\AssetGroup;
use App\Entity\AssetType;
use App\Entity\Software;
use App\Entity\User;
use App\Entity\UserGroup;
use App\Entity\Vendor;
use App\Entity\Vulnerability;
use App\Enum\MaintenanceSource;
use App\Enum\VulnerabilitySeverity;
use App\Enum\VulnerabilitySource;
use App\Enum\VulnerabilityStatus;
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
        self::assertStringContainsString('103 record(s) created', $first);

        $em = $this->em();
        $counts = $this->counts();
        self::assertSame(['users' => 6, 'vendors' => 18, 'software' => 20, 'groups' => 13, 'userGroups' => 4], $counts);

        // #365: aliases take part in matching and are set before the import; real EOL dates only.
        $fortios = $em->getRepository(Software::class)->findOneBy(['productKey' => 'fortios']);
        self::assertNotNull($fortios);
        self::assertSame(['FortiGate'], $fortios->getAliases());
        self::assertSame('2028-11-11', $fortios->getEolDate()?->format('Y-m-d'));

        $webteam = $em->getRepository(UserGroup::class)->findOneBy(['name' => 'Webteam']);
        self::assertNotNull($webteam);
        self::assertEqualsCanonicalizing(['Webanwendung', 'Kollaboration'], $webteam->getAssetTypes()->map(static fn (AssetType $t) => $t->getName())->toArray());
        self::assertSame(['j.beispiel'], $webteam->getUsers()->map(static fn (User $u) => $u->getUsername())->getValues());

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

    /**
     * #361: a team member without a bypass role sees the findings of the team's asset types — and
     * only those. l.muster owns no asset group on the Linux platform; the group is the only path.
     */
    public function testTeamMemberSeesTheFindingsOfTheTeamsAssetTypes(): void
    {
        $this->seed();
        $em = $this->em();
        $platform = $em->getRepository(AssetGroup::class)->findOneBy(['name' => 'Linux-Serverplattform']);
        $portal = $em->getRepository(AssetGroup::class)->findOneBy(['name' => 'Kundenportal']);
        $member = $em->getRepository(User::class)->findOneBy(['username' => 'l.muster']);
        self::assertNotNull($platform);
        self::assertNotNull($portal);
        self::assertNotNull($member);
        self::assertNotSame($member, $platform->getResponsibleUser());

        foreach (['Kernel-Lücke auf der Plattform' => $platform, 'Lücke im Kundenportal' => $portal] as $title => $group) {
            $vulnerability = (new Vulnerability())
                ->setTitle($title)
                ->setSeverity(VulnerabilitySeverity::High)
                ->setDiscoveredAt(new \DateTimeImmutable('2026-11-02'));
            $vulnerability->addAssetGroup($group);
            $em->persist($vulnerability);
        }
        $em->flush();

        $this->client->loginUser($member);
        $this->client->request('GET', '/vulnerability');
        self::assertResponseIsSuccessful();
        $page = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Kernel-Lücke auf der Plattform', $page);
        self::assertStringNotContainsString('Lücke im Kundenportal', $page);
    }

    /**
     * #365: after the import, findings are dated across the last 15 months and three fictional cases
     * carry a history in the names of the seeded people — backdated, and only once.
     */
    public function testStepAfterTheImportSpreadsDatesAndTellsThreeCases(): void
    {
        $this->seed();
        $em = $this->em();
        $imported = [
            'backlog' => ['Kundenportal', '-3 years'],
            'portal' => ['Kundenportal', '-2 months'],
            'erp' => ['Warenwirtschaft', '-3 months'],
            'firewall' => ['Perimeter-Firewall', '-40 days'],
            'fresh' => ['Kundenportal', 'yesterday'],
        ];
        $ids = array_fill_keys(array_keys($imported), 0);
        foreach ($imported as $key => [$groupName, $published]) {
            $group = $em->getRepository(AssetGroup::class)->findOneBy(['name' => $groupName]);
            self::assertNotNull($group);
            $vulnerability = (new Vulnerability())
                ->setTitle('Importiert: '.$key)
                ->setSeverity(VulnerabilitySeverity::High)
                ->setSource(VulnerabilitySource::Csaf)
                ->setDiscoveredAt(new \DateTimeImmutable($published.' midnight'));
            $vulnerability->addAssetGroup($group);
            $em->persist($vulnerability);
            $em->flush();
            $ids[$key] = $vulnerability->getId();
        }
        $em->clear();

        $first = $this->seed(['--after-import' => true]);
        self::assertStringContainsString('Step after the import done', $first);
        $find = function (int $id): Vulnerability {
            $vulnerability = $this->em()->find(Vulnerability::class, $id);
            self::assertNotNull($vulnerability);

            return $vulnerability;
        };

        $windowStart = new \DateTimeImmutable('today -15 months');
        $backlog = $find($ids['backlog'])->getCreatedAt();
        self::assertGreaterThanOrEqual($windowStart, $backlog);
        self::assertLessThan($windowStart->modify('+61 days'), $backlog);
        self::assertSame((new \DateTimeImmutable('-2 months'))->format('Y-m-d'), $find($ids['portal'])->getCreatedAt()->format('Y-m-d'));
        self::assertGreaterThanOrEqual(new \DateTimeImmutable('yesterday'), $find($ids['fresh'])->getCreatedAt());
        self::assertSame(VulnerabilityStatus::Open, $find($ids['fresh'])->getStatus(), 'Too young for a history.');

        $portal = $find($ids['portal']);
        self::assertSame(VulnerabilityStatus::Closed, $portal->getStatus());
        self::assertSame('j.beispiel', $portal->getResponsibleUser()?->getUserIdentifier());
        $handedOver = $portal->getCreatedAt()->modify('+2 days')->format('Y-m-d');
        self::assertStringContainsString('['.$handedOver.'] Erika Mustermann (e.mustermann): An das Webteam übergeben', (string) $portal->getRemediationComment());
        self::assertStringContainsString('Katrin Prüfer (k.pruefer): Behebung nachvollzogen', (string) $portal->getRemediationComment());
        foreach ($portal->getOccurrences() as $occurrence) {
            self::assertSame(VulnerabilityStatus::Resolved, $occurrence->getStatus());
        }
        self::assertSame(VulnerabilityStatus::Closed, $find($ids['erp'])->getStatus());
        $erpOccurrence = $find($ids['erp'])->getOccurrences()->first();
        self::assertNotFalse($erpOccurrence);
        self::assertSame(VulnerabilityStatus::Accepted, $erpOccurrence->getStatus());
        self::assertSame(VulnerabilityStatus::InProgress, $find($ids['firewall'])->getStatus());

        // The history is in the audit trail under the fictional names, at the time it "happened".
        $rows = $this->em()->getConnection()->fetchAllAssociative(
            'SELECT blame_user, created_at FROM vulnerability_audit WHERE object_id = ? ORDER BY id',
            [(string) $ids['portal']],
        );
        $authors = array_values(array_unique(array_filter(array_column($rows, 'blame_user'))));
        self::assertSame(['e.mustermann', 'j.beispiel', 'k.pruefer'], $authors);
        foreach ($rows as $row) {
            self::assertLessThan(new \DateTimeImmutable('-1 month'), new \DateTimeImmutable((string) $row['created_at']));
        }

        // …and the history tab tells it.
        $this->loginAsAdmin();
        $this->client->request('GET', '/vulnerability/'.$portal->getUuid());
        self::assertResponseIsSuccessful();
        $page = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('by k.pruefer', $page);
        self::assertStringContainsString('by j.beispiel', $page);
        self::assertStringContainsString('by e.mustermann', $page);

        $lockVersion = $portal->getLockVersion();
        $second = $this->seed(['--after-import' => true]);
        self::assertStringContainsString('0 change(s)', $second);
        self::assertSame($lockVersion, $find($ids['portal'])->getLockVersion());
    }

    /**
     * @param array<string, bool> $options
     */
    private function seed(array $options = []): string
    {
        $kernel = self::$kernel;
        self::assertNotNull($kernel);
        $tester = new CommandTester((new Application($kernel))->find('odinshield:demo:seed'));
        $tester->execute($options, ['interactive' => false]);
        $tester->assertCommandIsSuccessful();
        $this->em()->clear();

        return preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';
    }

    /**
     * @return array{users: int, vendors: int, software: int, groups: int, userGroups: int}
     */
    private function counts(): array
    {
        $em = $this->em();

        return [
            'users' => $em->getRepository(User::class)->count([]),
            'vendors' => $em->getRepository(Vendor::class)->count([]),
            'software' => $em->getRepository(Software::class)->count([]),
            'groups' => $em->getRepository(AssetGroup::class)->count([]),
            'userGroups' => $em->getRepository(UserGroup::class)->count([]),
        ];
    }

    private function em(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $em */
        $em = $this->client->getContainer()->get('doctrine')->getManager();

        return $em;
    }
}
