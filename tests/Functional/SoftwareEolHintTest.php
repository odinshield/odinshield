<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Tests\Functional;

use App\Entity\Software;
use App\Entity\SoftwareEolHint;
use App\Entity\Vendor;
use App\Enum\MaintenanceSource;
use App\Enum\SoftwareEolHintStatus;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * #415: the "possibly no more security updates" hint in the UI — badge in list and detail, the
 * dashboard row apart from dated software, "Verwerfen" behind SOFTWARE_MODIFY + CSRF, and the
 * date set in the software form confirming it.
 */
final class SoftwareEolHintTest extends AbstractWebTestCase
{
    use InteractsWithLiveComponents;

    public function testDetailListAndDashboardShowTheOpenHint(): void
    {
        [$software, $hint] = $this->persistSoftwareWithHint();
        $this->loginAsSoftwareOwner();

        $crawler = $this->client->request('GET', '/software/'.$software->getUuid());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('This product is obsolete.', $crawler->filter('.alert-warning')->text());
        self::assertCount(1, $crawler->filter('form[action$="/eol-hint/'.$hint->getUuid().'/dismiss"]'));

        $crawler = $this->client->request('GET', '/software');
        self::assertCount(1, $crawler->filter('td .badge.bg-yellow-lt'), 'list badge');

        $crawler = $this->client->request('GET', '/');
        self::assertStringContainsString('(1)', $crawler->filter('.card')->reduce(static fn ($c) => str_contains($c->text(), 'EolApp'))->text());
    }

    public function testSoftwareWithADateShowsNoHint(): void
    {
        [$software] = $this->persistSoftwareWithHint();
        $software->setEolDate(new \DateTimeImmutable('2027-06-30'));
        $this->em()->flush();
        $this->loginAsSoftwareOwner();

        $crawler = $this->client->request('GET', '/software/'.$software->getUuid());

        self::assertCount(0, $crawler->filter('form[action*="/eol-hint/"]'));
    }

    public function testDismissNeedsAReasonAndStaysDismissed(): void
    {
        [$software, $hint] = $this->persistSoftwareWithHint();
        $this->loginAsSoftwareOwner();
        $crawler = $this->client->request('GET', '/software/'.$software->getUuid());
        $form = $crawler->filter('form[action$="/eol-hint/'.$hint->getUuid().'/dismiss"]')->form();

        $this->client->submit($form, ['reason' => '   ']);
        self::assertResponseRedirects();
        self::assertSame(SoftwareEolHintStatus::Open, $this->reload($hint)->getStatus(), 'no reason, no decision');

        $this->client->submit($form, ['reason' => 'Support contract until 2028.']);
        self::assertResponseRedirects();
        self::assertStringStartsWith('/software/'.$software->getUuid(), (string) $this->client->getResponse()->headers->get('Location'));
        $reloaded = $this->reload($hint);
        self::assertSame(SoftwareEolHintStatus::Dismissed, $reloaded->getStatus());
        self::assertSame('Support contract until 2028.', $reloaded->getDismissReason());
        self::assertNull($this->em()->find(Software::class, $software->getId())?->getEolDate(), 'dismissing never writes a date');
    }

    public function testDismissRequiresSoftwareModify(): void
    {
        [$software, $hint] = $this->persistSoftwareWithHint();
        $this->loginAsHardwareOwner();

        $this->client->request('POST', '/software/'.$software->getUuid().'/eol-hint/'.$hint->getUuid().'/dismiss', ['reason' => 'x', '_token' => 'x']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(SoftwareEolHintStatus::Open, $this->reload($hint)->getStatus());
    }

    public function testDismissRejectsAForeignToken(): void
    {
        [$software, $hint] = $this->persistSoftwareWithHint();
        $this->loginAsSoftwareOwner();

        $this->client->request('POST', '/software/'.$software->getUuid().'/eol-hint/'.$hint->getUuid().'/dismiss', ['reason' => 'x', '_token' => 'forged']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(SoftwareEolHintStatus::Open, $this->reload($hint)->getStatus());
    }

    public function testDismissIsAudited(): void
    {
        [$software, $hint] = $this->persistSoftwareWithHint();
        $this->loginAsSoftwareOwner();
        $crawler = $this->client->request('GET', '/software/'.$software->getUuid());
        $this->client->submit($crawler->filter('form[action$="/eol-hint/'.$hint->getUuid().'/dismiss"]')->form(), ['reason' => 'Not our firmware line.']);

        $diffs = (string) $this->em()->getConnection()->fetchOne(
            "SELECT diffs FROM software_eol_hint_audit WHERE object_id = :id AND type = 'update' ORDER BY id DESC LIMIT 1",
            ['id' => (string) $hint->getId()],
        );
        self::assertStringContainsString('dismissed', $diffs);
        self::assertStringContainsString('Not our firmware line.', $diffs);
    }

    public function testSettingTheDateInTheFormConfirmsTheHint(): void
    {
        [$software, $hint] = $this->persistSoftwareWithHint();
        $this->loginAsSoftwareOwner();

        $component = $this->createLiveComponent('SoftwareForm', ['initialFormData' => $software, 'isNew' => false, 'returnParams' => []], $this->client);
        $component->submitForm(['software' => $this->formValues($software, '12/31/2026')], 'save');

        self::assertSame(SoftwareEolHintStatus::Confirmed, $this->reload($hint)->getStatus());
    }

    public function testSavingWithoutADateLeavesTheHintOpen(): void
    {
        [$software, $hint] = $this->persistSoftwareWithHint();
        $this->loginAsSoftwareOwner();

        $component = $this->createLiveComponent('SoftwareForm', ['initialFormData' => $software, 'isNew' => false, 'returnParams' => []], $this->client);
        $component->submitForm(['software' => $this->formValues($software, '')], 'save');

        self::assertSame(SoftwareEolHintStatus::Open, $this->reload($hint)->getStatus(), 'saving without a date decides nothing');
    }

    /**
     * @return array<string, string>
     */
    private function formValues(Software $software, string $eolDate): array
    {
        return [
            'name' => $software->getName(),
            'vendor' => (string) $software->getVendor()->getId(),
            'productKey' => $software->getProductKey(),
            'version' => $software->getVersion(),
            'eolDate' => $eolDate,
            'maintenanceSource' => 'import',
        ];
    }

    /**
     * @return array{Software, SoftwareEolHint}
     */
    private function persistSoftwareWithHint(): array
    {
        $vendor = new Vendor();
        $vendor->setName('Phoenix Contact');
        $vendor->setVendorKey('phoenix_contact');
        $vendor->setActive(true);
        $this->em()->persist($vendor);

        $software = new Software();
        $software->setName('EolApp');
        $software->setProductKey('fl_switch_1000');
        $software->setVersion('3.20');
        $software->setVendor($vendor);
        $software->setActive(true);
        $software->setMaintenanceSource(MaintenanceSource::Import);
        $this->em()->persist($software);

        $hint = new SoftwareEolHint($software, 'phoenixcontact_csaf_tp_certvde_com', 'VDE-2026-098', '1.0.0', 'This product is obsolete.', 'CVE-2026-0098', 'https://example.test/vde-2026-098.json');
        $this->em()->persist($hint);
        $this->em()->flush();

        return [$software, $hint];
    }

    private function reload(SoftwareEolHint $hint): SoftwareEolHint
    {
        $this->em()->clear();
        $fresh = $this->em()->find(SoftwareEolHint::class, $hint->getId());
        self::assertNotNull($fresh);

        return $fresh;
    }
}
