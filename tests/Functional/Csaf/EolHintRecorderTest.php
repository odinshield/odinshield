<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Tests\Functional\Csaf;

use App\Entity\AssetGroup;
use App\Entity\AssetType;
use App\Entity\Software;
use App\Entity\SoftwareEolHint;
use App\Entity\Vendor;
use App\Entity\Vulnerability;
use App\Enum\MaintenanceSource;
use App\Enum\SoftwareEolHintStatus;
use App\Service\Csaf\Dto\CsafAdvisory;
use App\Service\Csaf\Parser\CsafDocumentParser;
use App\Service\Csaf\Upserter\VulnerabilityUpserter;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * #415: CSAF `no_fix_planned` → "possibly no more security updates" hint at the matched software,
 * through the real parser and upserter. Documents follow the shape of Phoenix Contact's
 * VDE-2026-098 (products named only through a product group).
 */
final class EolHintRecorderTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private VulnerabilityUpserter $upserter;
    private CsafDocumentParser $parser;

    protected function setUp(): void
    {
        self::bootKernel();
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get('doctrine')->getManager();
        $this->em = $em;
        /** @var VulnerabilityUpserter $upserter */
        $upserter = self::getContainer()->get(VulnerabilityUpserter::class);
        $this->upserter = $upserter;
        $this->parser = new CsafDocumentParser();

        $schemaTool = new SchemaTool($this->em);
        $schemaTool->dropDatabase();
        $schemaTool->createSchema($this->em->getMetadataFactory()->getAllMetadata());
    }

    public function testObsoleteProductLeavesOneOpenHintAndNoDate(): void
    {
        $software = $this->createSoftware('3.20', withAssetGroup: true);

        $this->upserter->upsertAdvisory($this->advisory('This product is obsolete. Therefore Phoenix Contact will not provide a fix.'), [$software]);
        $this->em->flush();

        $hints = $this->hints();
        self::assertCount(1, $hints);
        self::assertSame(SoftwareEolHintStatus::Open, $hints[0]->getStatus());
        self::assertSame($software->getId(), $hints[0]->getSoftware()->getId());
        self::assertSame('VDE-2026-098', $hints[0]->getDocumentId());
        self::assertSame('CVE-2026-0098', $hints[0]->getCve());
        self::assertStringStartsWith('This product is obsolete.', $hints[0]->getQuote());

        $this->em->clear();
        $reloaded = $this->em->find(Software::class, $software->getId());
        self::assertNotNull($reloaded);
        self::assertNull($reloaded->getEolDate(), 'the import never writes the end-of-security-updates date');

        $vulnerability = $this->em->getRepository(Vulnerability::class)->findOneBy(['cveId' => 'CVE-2026-0098']);
        self::assertNotNull($vulnerability);
        self::assertStringContainsString('[CVE-2026-0098] No fix planned: This product is obsolete.', (string) $vulnerability->getMitigation(), 'the mitigation history stays as before');
    }

    public function testCurrentlyNoFixIsPlannedLeavesNoHint(): void
    {
        $software = $this->createSoftware('3.20', withAssetGroup: true);

        $this->upserter->upsertAdvisory($this->advisory('Currently no fix is planned'), [$software]);
        $this->em->flush();

        self::assertSame([], $this->hints());
        self::assertNotNull($this->em->getRepository(Vulnerability::class)->findOneBy(['cveId' => 'CVE-2026-0098']), 'the vulnerability is imported as before');
    }

    public function testProductOutsideTheInventoryLeavesNoHint(): void
    {
        $other = $this->createSoftware('3.20', withAssetGroup: true, productKey: 'fl_switch_2000');

        $this->upserter->upsertAdvisory($this->advisory('This product is obsolete.'), [$other]);
        $this->em->flush();

        self::assertSame([], $this->hints());
    }

    public function testVersionOutsideTheRangeLeavesNoHint(): void
    {
        $software = $this->createSoftware('3.30', withAssetGroup: true);

        $this->upserter->upsertAdvisory($this->advisory('This product is obsolete.'), [$software]);
        $this->em->flush();

        self::assertSame([], $this->hints(), 'matched like a vulnerability: keys and version');
    }

    public function testHintNeedsNeitherAssetGroupNorSeverityThreshold(): void
    {
        $software = $this->createSoftware('3.20', withAssetGroup: false);

        $stats = $this->upserter->upsertAdvisory($this->advisory('End-of-life product, no further updates.', cvss: 2.0), [$software]);
        $this->em->flush();

        self::assertSame(0, $stats['imported'], 'below the threshold no vulnerability is created …');
        self::assertCount(1, $this->hints(), '… but the software still learns about the end of support');
    }

    public function testReimportKeepsOneHintAndADismissedOneStaysDismissed(): void
    {
        $software = $this->createSoftware('3.20', withAssetGroup: true);

        $this->upserter->upsertAdvisory($this->advisory('This product is obsolete.'), [$software]);
        $this->em->flush();
        $this->upserter->upsertAdvisory($this->advisory('This product is obsolete.'), [$software]);
        $this->em->flush();
        self::assertCount(1, $this->hints());

        $this->upserter->upsertAdvisory($this->advisory('This product is obsolete and was discontinued in 2024.', version: '1.1.0'), [$software]);
        $this->em->flush();
        $hint = $this->hints()[0];
        self::assertSame('1.1.0', $hint->getDocumentVersion(), 'an open hint follows a new version');
        self::assertStringContainsString('discontinued in 2024', $hint->getQuote());

        $hint->dismiss('Firmware 3.20 is covered by a support contract.');
        $this->em->flush();
        $this->upserter->upsertAdvisory($this->advisory('This product is obsolete.', version: '1.2.0'), [$software]);
        $this->em->flush();

        $hints = $this->hints();
        self::assertCount(1, $hints);
        self::assertSame(SoftwareEolHintStatus::Dismissed, $hints[0]->getStatus());
        self::assertSame('1.1.0', $hints[0]->getDocumentVersion(), 'a decided hint stays as the human left it');
    }

    /**
     * @return list<SoftwareEolHint>
     */
    private function hints(): array
    {
        return $this->em->getRepository(SoftwareEolHint::class)->findAll();
    }

    private function advisory(string $details, string $version = '1.0.0', float $cvss = 7.5): CsafAdvisory
    {
        $raw = (string) json_encode([
            'document' => [
                'csaf_version' => '2.0',
                'title' => 'Phoenix Contact: Vulnerability in FL SWITCH 1000',
                'category' => 'csaf_security_advisory',
                'distribution' => ['tlp' => ['label' => 'WHITE']],
                'tracking' => [
                    'id' => 'VDE-2026-098',
                    'version' => $version,
                    'status' => 'final',
                    'initial_release_date' => '2026-12-01T00:00:00Z',
                    'current_release_date' => '2026-12-01T00:00:00Z',
                ],
            ],
            'product_tree' => [
                'branches' => [[
                    'category' => 'vendor',
                    'name' => 'Phoenix Contact GmbH & Co. KG',
                    'branches' => [[
                        'category' => 'product_name',
                        'name' => 'FL SWITCH 1000',
                        'branches' => [[
                            'category' => 'product_version_range',
                            'name' => '<=3.20',
                            'product' => ['product_id' => 'CSAFPID-1', 'name' => 'FL SWITCH 1000 <=3.20'],
                        ]],
                    ]],
                ]],
                'product_groups' => [
                    ['group_id' => 'CSAFGID-1', 'product_ids' => ['CSAFPID-1']],
                ],
            ],
            'vulnerabilities' => [[
                'cve' => 'CVE-2026-0098',
                'product_status' => ['known_affected' => ['CSAFPID-1']],
                'scores' => [['products' => ['CSAFPID-1'], 'cvss_v3' => ['version' => '3.1', 'baseScore' => $cvss, 'baseSeverity' => 'HIGH', 'vectorString' => 'CVSS:3.1/AV:N/AC:L/PR:N/UI:N/S:U/C:H/I:N/A:N']]],
                'remediations' => [
                    ['category' => 'no_fix_planned', 'details' => $details, 'group_ids' => ['CSAFGID-1']],
                ],
            ]],
        ]);

        return $this->parser->parse('phoenixcontact_csaf_tp_certvde_com', 'Phoenix Contact', $raw, 'https://phoenixcontact.csaf-tp.certvde.com/vde-2026-098.json');
    }

    private function createSoftware(string $version, bool $withAssetGroup, string $productKey = 'fl_switch_1000'): Software
    {
        $vendor = $this->em->getRepository(Vendor::class)->findOneBy(['vendorKey' => 'phoenix_contact']);
        if (null === $vendor) {
            $vendor = new Vendor();
            $vendor->setName('Phoenix Contact');
            $vendor->setVendorKey('phoenix_contact');
            $this->em->persist($vendor);
        }

        $software = new Software();
        $software->setName('FL SWITCH');
        $software->setProductKey($productKey);
        $software->setVersion($version);
        $software->setVendor($vendor);
        $software->setMaintenanceSource(MaintenanceSource::Import);
        $this->em->persist($software);

        if ($withAssetGroup) {
            $assetType = new AssetType();
            $assetType->setName('Switch '.uniqid('', true));
            $assetType->setActive(true);
            $this->em->persist($assetType);

            $assetGroup = new AssetGroup();
            $assetGroup->setName('Netz '.uniqid('', true));
            $assetGroup->setAssetType($assetType);
            $assetGroup->setActive(true);
            $this->em->persist($assetGroup);
            $software->addAssetGroup($assetGroup);
        }

        $this->em->flush();

        return $software;
    }
}
