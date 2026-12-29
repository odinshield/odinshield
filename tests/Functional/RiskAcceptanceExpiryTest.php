<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Tests\Functional;

use App\Entity\AssetGroup;
use App\Entity\AssetType;
use App\Entity\User;
use App\Entity\Vulnerability;
use App\Entity\VulnerabilityOccurrence;
use App\Enum\VulnerabilitySeverity;
use App\Enum\VulnerabilitySource;
use App\Enum\VulnerabilityStatus;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Issue #386 — a risk acceptance is justified and time-limited, a deferral is time-limited, and
 * both come back for review on the dashboard. Nothing changes status when the date passes.
 */
final class RiskAcceptanceExpiryTest extends AbstractWebTestCase
{
    public function testAcceptanceWithoutDateOrReasonIsRefused(): void
    {
        $this->loginAsAdmin();
        $occurrence = $this->createOccurrence('Finding', null);

        $this->submitStatus($occurrence, VulnerabilityStatus::Accepted, '', '');

        $reloaded = $this->reload($occurrence);
        $this->assertSame(VulnerabilityStatus::Open, $reloaded->getStatus());
        $this->assertNull($reloaded->getStatusUntil());
    }

    public function testAcceptanceWithDateButWithoutReasonIsRefused(): void
    {
        $this->loginAsAdmin();
        $occurrence = $this->createOccurrence('Finding', null);

        $this->submitStatus($occurrence, VulnerabilityStatus::Accepted, '03/31/2027', '   ');

        $this->assertSame(VulnerabilityStatus::Open, $this->reload($occurrence)->getStatus());
    }

    public function testAcceptanceWithDateAndReasonIsStored(): void
    {
        $this->loginAsAdmin();
        $occurrence = $this->createOccurrence('Finding', null);

        $this->submitStatus($occurrence, VulnerabilityStatus::Accepted, '03/31/2027', 'Reachable from the internal network only.');

        $reloaded = $this->reload($occurrence);
        $this->assertSame(VulnerabilityStatus::Accepted, $reloaded->getStatus());
        $this->assertSame('2027-03-31', $reloaded->getStatusUntil()?->format('Y-m-d'));
        $this->assertSame('Reachable from the internal network only.', $reloaded->getStatusReason());
    }

    public function testDeferralNeedsADateButNoReason(): void
    {
        $this->loginAsAdmin();
        $occurrence = $this->createOccurrence('Finding', null);

        $this->submitStatus($occurrence, VulnerabilityStatus::Deferred, '', '');
        $this->assertSame(VulnerabilityStatus::Open, $this->reload($occurrence)->getStatus());

        $this->submitStatus($occurrence, VulnerabilityStatus::Deferred, '06/30/2027', '');
        $reloaded = $this->reload($occurrence);
        $this->assertSame(VulnerabilityStatus::Deferred, $reloaded->getStatus());
        $this->assertSame('2027-06-30', $reloaded->getStatusUntil()?->format('Y-m-d'));
    }

    public function testLeavingAcceptanceClearsDateAndReason(): void
    {
        $this->loginAsAdmin();
        $occurrence = $this->createOccurrence('Finding', null, VulnerabilityStatus::Accepted, '+10 days', 'Old reason');

        $this->submitStatus($occurrence, VulnerabilityStatus::InProgress, '03/31/2027', 'Ignored');

        $reloaded = $this->reload($occurrence);
        $this->assertSame(VulnerabilityStatus::InProgress, $reloaded->getStatus());
        $this->assertNull($reloaded->getStatusUntil());
        $this->assertNull($reloaded->getStatusReason());
    }

    /**
     * In the modal (Turbo stream) a missing field is fixed on the spot: the form comes back with
     * its error inside the still-open modal, the input is kept, the row is not replaced.
     */
    public function testInvalidSubmitInTheModalReRendersTheFormWithItsError(): void
    {
        $this->loginAsAdmin();
        $occurrence = $this->createOccurrence('Finding', null);

        $this->submitStatus($occurrence, VulnerabilityStatus::Accepted, '03/31/2027', '', stream: true);

        $this->assertResponseStatusCodeSame(422);
        $body = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('target="occurrenceStatusModalBody"', $body);
        $this->assertStringContainsString('A risk acceptance needs a reason.', $body);
        $this->assertStringContainsString('value="03/31/2027"', $body);
        $this->assertStringNotContainsString('occurrence-row-', $body);
    }

    public function testWidgetListsExpiredDueSoonAndUndatedButNotLaterOnes(): void
    {
        $this->loginAsAdmin();
        $this->createOccurrence('Expired Acceptance', null, VulnerabilityStatus::Accepted, '-3 days', 'r');
        $this->createOccurrence('Due Soon Deferral', null, VulnerabilityStatus::Deferred, '+10 days', null);
        $this->createOccurrence('Undated Legacy', null, VulnerabilityStatus::Accepted, null, null);
        $this->createOccurrence('Far Away Acceptance', null, VulnerabilityStatus::Accepted, '+90 days', 'r');
        $this->createOccurrence('Open Finding', null);

        $titles = $this->widgetTitles($this->client->request('GET', '/'));

        $this->assertSame(['Undated Legacy', 'Expired Acceptance', 'Due Soon Deferral'], $titles, 'Undated first, then by date; nothing beyond the window.');
    }

    public function testWidgetFlagsAnAcceptedRiskThatIsNowActivelyExploited(): void
    {
        $this->loginAsAdmin();
        $occurrence = $this->createOccurrence('Exploited Acceptance', null, VulnerabilityStatus::Accepted, '+5 days', 'r');
        $occurrence->getVulnerability()->setIsActivelyExploited(true);
        $this->em()->flush();

        $crawler = $this->client->request('GET', '/');

        $item = $crawler->filter('#status-review li');
        $this->assertCount(1, $item);
        $this->assertStringContainsString('Actively exploited', $item->text());
    }

    public function testOwnersSeeOnlyTheirOwnAndNothingWhenTheyHaveNone(): void
    {
        $owner = $this->loginAsSoftwareOwner();
        $this->createOccurrence('Mine', $owner, VulnerabilityStatus::Accepted, '-1 day', 'r');
        $this->createOccurrence('Someone Elses', null, VulnerabilityStatus::Accepted, '-1 day', 'r');

        $this->assertSame(['Mine'], $this->widgetTitles($this->client->request('GET', '/')));

        $this->em()->createQuery('UPDATE App\Entity\Vulnerability v SET v.responsibleUser = NULL')->execute();
        $crawler = $this->client->request('GET', '/');
        $this->assertCount(0, $crawler->filter('#status-review'), 'No widget without own entries.');
    }

    public function testIsbSeesTheWidgetEvenWhenEmpty(): void
    {
        $this->loginAsAdmin();

        $crawler = $this->client->request('GET', '/');

        $this->assertCount(1, $crawler->filter('#status-review'));
        $this->assertStringContainsString('No risk acceptance or deferral runs out soon.', $crawler->filter('#status-review')->text());
    }

    private function submitStatus(VulnerabilityOccurrence $occurrence, VulnerabilityStatus $status, string $until, string $reason, bool $stream = false): void
    {
        $vulnUuid = $occurrence->getVulnerability()->getUuid();
        $crawler = $this->client->request('GET', '/vulnerability/'.$vulnUuid.'/occurrence/'.$occurrence->getUuid().'/edit');
        $this->assertResponseIsSuccessful();

        $form = $crawler->filter('form:not([action="/logout"])')->form([
            'vulnerability_occurrence_status[status]' => $status->value,
            'vulnerability_occurrence_status[statusUntil]' => $until,
            'vulnerability_occurrence_status[statusReason]' => $reason,
        ]);
        $this->client->submit($form, [], $stream ? ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html'] : []);
    }

    private function reload(VulnerabilityOccurrence $occurrence): VulnerabilityOccurrence
    {
        $this->em()->clear();
        $reloaded = $this->em()->getRepository(VulnerabilityOccurrence::class)->findOneBy(['uuid' => $occurrence->getUuid()]);
        $this->assertNotNull($reloaded);

        return $reloaded;
    }

    private function createOccurrence(string $title, ?User $responsible, VulnerabilityStatus $status = VulnerabilityStatus::Open, ?string $until = null, ?string $reason = null): VulnerabilityOccurrence
    {
        $em = $this->em();

        $assetType = new AssetType();
        $assetType->setName('Type '.$title);
        $assetType->setActive(true);
        $em->persist($assetType);

        $assetGroup = new AssetGroup();
        $assetGroup->setName('Group '.$title);
        $assetGroup->setAssetType($assetType);
        $assetGroup->setActive(true);
        $em->persist($assetGroup);

        $vuln = new Vulnerability();
        $vuln->setTitle($title);
        $vuln->setSeverity(VulnerabilitySeverity::High);
        $vuln->setStatus(VulnerabilityStatus::Open);
        $vuln->setSource(VulnerabilitySource::Manual);
        $vuln->setDiscoveredAt(new \DateTimeImmutable('2026-01-01'));
        $vuln->setResponsibleUser($responsible);
        $vuln->addAssetGroup($assetGroup);

        $occurrence = $vuln->getOccurrences()->first();
        $this->assertInstanceOf(VulnerabilityOccurrence::class, $occurrence);
        $occurrence->setStatus($status);
        $occurrence->setStatusUntil(null !== $until ? new \DateTimeImmutable('today '.$until) : null);
        $occurrence->setStatusReason($reason);

        $em->persist($vuln);
        $em->flush();

        return $occurrence;
    }

    /**
     * @return list<string>
     */
    private function widgetTitles(Crawler $crawler): array
    {
        return $crawler->filter('#status-review .status-review-title')->each(static fn (Crawler $node) => trim($node->text()));
    }
}
