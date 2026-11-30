<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Tests\Functional;

use App\Entity\UserGroup;
use App\Entity\Vulnerability;
use App\Enum\VulnerabilitySeverity;
use App\Enum\VulnerabilitySource;
use App\Enum\VulnerabilityStatus;
use App\EventListener\DeletedRecordEditListener;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostLoadEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\HttpFoundation\Session\Session;

/**
 * #260: a record deleted by someone else while its edit form is open ends on the list with a
 * warning — not on a 404, a 500 or a conflict banner that can never be resolved. Only
 * Vulnerability and UserGroup can be deleted in the UI, so only their edit routes are covered.
 *
 * Measured before the fix: deleted before submit → 404 (both); deleted between load and flush
 * → 500 from the occurrence foreign key (Vulnerability) or a conflict banner whose re-save
 * 404s (UserGroup).
 */
final class EditDeletedRecordTest extends AbstractWebTestCase
{
    public function testVulnerabilityDeletedBetweenOpenAndSubmit(): void
    {
        $this->loginAsAdmin();
        $em = $this->entityManager();
        $vuln = $this->seedVulnerability($em);

        $crawler = $this->client->request('GET', '/vulnerability/'.$vuln->getUuid().'/edit');
        $this->assertResponseIsSuccessful();
        $form = $crawler->selectButton('Update')->form(['vulnerability[title]' => 'Lost Input']);

        $em->getConnection()->executeStatement('DELETE FROM vulnerability WHERE id = ?', [$vuln->getId()]);

        $this->client->submit($form);

        $this->assertRedirectsToListWithWarning('/vulnerability');
    }

    public function testVulnerabilityDeletedBetweenLoadAndFlush(): void
    {
        $this->client->disableReboot();
        $this->loginAsAdmin();
        $em = $this->entityManager();
        $vuln = $this->seedVulnerability($em);

        $crawler = $this->client->request('GET', '/vulnerability/'.$vuln->getUuid().'/edit');
        $this->assertResponseIsSuccessful();
        $form = $crawler->selectButton('Update')->form(['vulnerability[title]' => 'Lost Input']);

        $this->deleteOnLoad($em, Vulnerability::class, 'vulnerability', (int) $vuln->getId());
        $this->client->submit($form);

        $this->assertRedirectsToListWithWarning('/vulnerability');
    }

    public function testUserGroupDeletedBetweenOpenAndSubmit(): void
    {
        $this->loginAsAdmin();
        $em = $this->entityManager();
        $group = $this->seedUserGroup($em);

        $crawler = $this->client->request('GET', '/user-group/'.$group->getUuid().'/edit');
        $this->assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="user_group"]')->form(['user_group[name]' => 'Lost Input']);

        $em->getConnection()->executeStatement('DELETE FROM user_group WHERE id = ?', [$group->getId()]);

        $this->client->submit($form);

        $this->assertRedirectsToListWithWarning('/user-group');
    }

    public function testUserGroupDeletedBetweenLoadAndFlush(): void
    {
        $this->client->disableReboot();
        $this->loginAsAdmin();
        $em = $this->entityManager();
        $group = $this->seedUserGroup($em);

        $crawler = $this->client->request('GET', '/user-group/'.$group->getUuid().'/edit');
        $this->assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="user_group"]')->form(['user_group[name]' => 'Lost Input']);

        $this->deleteOnLoad($em, UserGroup::class, 'user_group', (int) $group->getId());
        $this->client->submit($form);

        $this->assertRedirectsToListWithWarning('/user-group');
    }

    public function testOpeningEditOfDeletedRecordRedirectsToo(): void
    {
        $this->loginAsAdmin();
        $em = $this->entityManager();
        $vuln = $this->seedVulnerability($em);
        $uuid = (string) $vuln->getUuid();
        $em->getConnection()->executeStatement('DELETE FROM vulnerability WHERE id = ?', [$vuln->getId()]);

        // A stale list still links to the edit page.
        $this->client->request('GET', '/vulnerability/'.$uuid.'/edit');

        $this->assertRedirectsToListWithWarning('/vulnerability');
    }

    public function testShowOfDeletedRecordStays404(): void
    {
        $this->loginAsAdmin();
        $em = $this->entityManager();
        $vuln = $this->seedVulnerability($em);
        $uuid = (string) $vuln->getUuid();
        $em->getConnection()->executeStatement('DELETE FROM vulnerability WHERE id = ?', [$vuln->getId()]);

        $this->client->request('GET', '/vulnerability/'.$uuid);

        $this->assertResponseStatusCodeSame(404);
    }

    private function assertRedirectsToListWithWarning(string $listPath): void
    {
        $this->assertResponseStatusCodeSame(303);
        // The controller paths keep the list parameters, the listener sends a bare list URL.
        $location = (string) $this->client->getResponse()->headers->get('Location');
        $this->assertSame($listPath, parse_url($location, \PHP_URL_PATH));

        $session = $this->client->getRequest()->getSession();
        $this->assertInstanceOf(Session::class, $session);
        $this->assertSame([DeletedRecordEditListener::FLASH], $session->getFlashBag()->peek('warning'));
    }

    private function entityManager(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $em */
        $em = $this->client->getContainer()->get('doctrine')->getManager();

        return $em;
    }

    /**
     * Deletes the row the moment the controller loads it, so its flush finds no row — the
     * same trick as VulnerabilityBulkCloseTest::testBulkCloseIsolatesLockConflict, with a
     * DELETE instead of a version bump.
     *
     * @param class-string $class
     */
    private function deleteOnLoad(EntityManagerInterface $em, string $class, string $table, int $id): void
    {
        $listener = new class ($class, $table, $id, $em->getConnection()) {
            private bool $done = false;

            /**
             * @param class-string $class
             */
            public function __construct(private string $class, private string $table, private int $id, private Connection $connection)
            {
            }

            public function postLoad(PostLoadEventArgs $args): void
            {
                $entity = $args->getObject();
                if (!$this->done && $entity instanceof $this->class && method_exists($entity, 'getId') && $entity->getId() === $this->id) {
                    $this->done = true;
                    $this->connection->executeStatement(sprintf('DELETE FROM %s WHERE id = ?', $this->table), [$this->id]);
                }
            }
        };
        $em->getEventManager()->addEventListener([Events::postLoad], $listener);
    }

    private function seedVulnerability(EntityManagerInterface $em): Vulnerability
    {
        $vuln = new Vulnerability();
        $vuln->setTitle('Original Title');
        $vuln->setSeverity(VulnerabilitySeverity::High);
        $vuln->setStatus(VulnerabilityStatus::Open);
        $vuln->setSource(VulnerabilitySource::Manual);
        $vuln->addAssetGroup($this->createAssetGroup());
        $vuln->setDiscoveredAt(new \DateTimeImmutable('2026-01-01'));

        $em->persist($vuln);
        $em->flush();

        return $vuln;
    }

    private function seedUserGroup(EntityManagerInterface $em): UserGroup
    {
        $group = new UserGroup();
        $group->setName('Doomed Group');
        $em->persist($group);
        $em->flush();

        return $group;
    }
}
