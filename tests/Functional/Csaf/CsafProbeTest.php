<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Tests\Functional\Csaf;

use App\Command\CsafProbeCommand;
use App\Repository\CsafProviderStateRepository;
use App\Service\Csaf\Fetcher\AggregatorExpander;
use App\Service\Csaf\Fetcher\ChangesCsvReader;
use App\Service\Csaf\Fetcher\ProviderMetadataFetcher;
use App\Service\Csaf\Fetcher\RolieFeedReader;
use App\Service\Csaf\Parser\CsafDocumentParser;
use App\Service\Csaf\Probe\CsafProbe;
use App\Service\Csaf\Signature\DocumentHashVerifier;
use App\Service\Csaf\Signature\OpenPgpSignatureVerifier;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * `odinshield:csaf:probe` (#446): measures a source through the import's fetchers and parser,
 * saves and replays the measured state, and writes nothing to the database.
 */
final class CsafProbeTest extends KernelTestCase
{
    private const string AGGREGATOR = 'https://agg.test/.well-known/csaf-aggregator/aggregator.json';
    private const string METADATA = 'https://prov.test/.well-known/csaf/provider-metadata.json';
    private const string FEED = 'https://prov.test/.well-known/csaf/white/feed.json';
    private const string DOC_FINAL = 'https://prov.test/.well-known/csaf/white/2026/final.json';
    private const string DOC_DRAFT = 'https://prov.test/.well-known/csaf/white/2026/draft.json';
    private const string DOC_GONE = 'https://prov.test/.well-known/csaf/white/2026/gone.json';

    private EntityManagerInterface $em;
    private string $saveDir;

    protected function setUp(): void
    {
        self::bootKernel();
        /** @var ManagerRegistry $registry */
        $registry = self::getContainer()->get('doctrine');
        /** @var EntityManagerInterface $em */
        $em = $registry->getManager();
        $this->em = $em;

        $schemaTool = new SchemaTool($this->em);
        $schemaTool->dropDatabase();
        $schemaTool->createSchema($this->em->getMetadataFactory()->getAllMetadata());

        $this->saveDir = sys_get_temp_dir().'/odinshield-probe-test-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        if (is_dir($this->saveDir)) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->saveDir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->saveDir);
        }
        parent::tearDown();
    }

    public function testMeasuresStampsStatusIntegrityAndParserResults(): void
    {
        $report = $this->probe()->probeProvider('Prov', self::METADATA, null, 0);

        self::assertSame(3, $report->counter('feed_entries'));
        self::assertSame(2, $report->counter('documents_read'));
        self::assertSame(1, $report->counter('documents_download_failed'));
        // assertEquals: a frequency table's order among equal counts is not defined.
        self::assertEquals(['final' => 1, 'draft' => 1], $report->table('status'));
        self::assertEquals(['equal' => 1, 'feed_later' => 1], $report->table('stamp_vs_release'));
        self::assertEquals(['midnight_berlin' => 1, 'full_hour' => 1], $report->table('stamp_shape'));
        self::assertEquals(['match' => 1, 'mismatch' => 1], $report->table('hash'));
        self::assertEquals(['no_keys' => 2], $report->table('signature'), 'The metadata declares no keys.');
        self::assertEquals(['integer' => 1, 'semver' => 1], $report->table('version_scheme'));
        self::assertEquals(['rolie WHITE' => 1], $report->table('distribution'));
        self::assertGreaterThan(0, $report->counter('products'));
        self::assertNotSame([], $report->table('vendor_token'));
        self::assertNotSame([], $report->table('branch_category'));
    }

    public function testLimitReadsTheNewestFirst(): void
    {
        $report = $this->probe()->probeProvider('Prov', self::METADATA, null, 1);

        self::assertSame(1, $report->counter('documents_read'));
        self::assertSame(2, $report->counter('documents_not_read'));
        self::assertSame(['draft' => 1], $report->table('status'), 'The draft carries the newest stamp.');
    }

    public function testSavedStateIsMeasuredAgainIdentically(): void
    {
        $online = $this->probe()->probeAggregator(self::AGGREGATOR, null, 0, $this->saveDir);
        self::assertCount(1, $online);

        $offline = $this->probe()->probeDirectory($this->saveDir);

        self::assertCount(1, $offline);
        self::assertSame($online[0]->toArray(), $offline[0]->toArray());
    }

    public function testCommandWritesNothingAndDiffsTwoRuns(): void
    {
        $this->probe()->probeProvider('Prov', self::METADATA, null, 0, $this->saveDir.'/prov');
        $before = $this->rowCounts();

        $tester = $this->commandTester();
        self::assertSame(Command::SUCCESS, $tester->execute(['--dir' => $this->saveDir, '--format' => 'json']));
        $json = $tester->getDisplay();
        $report = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($report);
        self::assertSame(2, $report['total']['counters']['documents_read'] ?? null);

        // A changed figure shows up in the diff, an unchanged run reports none.
        $report['total']['tables']['status']['draft'] = 5;
        file_put_contents($this->saveDir.'/before.json', json_encode($report, \JSON_THROW_ON_ERROR));
        $tester->execute(['--dir' => $this->saveDir.'/prov', '--diff' => $this->saveDir.'/before.json']);
        self::assertStringContainsString('status: draft', $tester->getDisplay());

        file_put_contents($this->saveDir.'/before.json', $json);
        $tester->execute(['--dir' => $this->saveDir.'/prov', '--diff' => $this->saveDir.'/before.json']);
        self::assertStringContainsString('No change.', $tester->getDisplay());

        self::assertSame($before, $this->rowCounts(), 'The probe writes nothing to the database.');
    }

    public function testExactlyOneSourceIsRequired(): void
    {
        $tester = $this->commandTester();

        self::assertSame(Command::INVALID, $tester->execute([]));
        self::assertSame(Command::INVALID, $tester->execute(['provider' => 'x', '--dir' => $this->saveDir]));
    }

    /**
     * @return array<string, int>
     */
    private function rowCounts(): array
    {
        /** @var Connection $connection */
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $counts = [];
        foreach (['csaf_provider_state', 'csaf_document_record', 'vulnerability', 'audit_log'] as $table) {
            if ($connection->createSchemaManager()->tablesExist([$table])) {
                $counts[$table] = (int) $connection->fetchOne('SELECT COUNT(*) FROM '.$table);
            }
        }

        return $counts;
    }

    private function commandTester(): CommandTester
    {
        /** @var CsafProviderStateRepository $repository */
        $repository = self::getContainer()->get(CsafProviderStateRepository::class);
        $application = new Application();
        $application->addCommand(new CsafProbeCommand($this->probe(), $repository, 90, 750));

        return new CommandTester($application->find('odinshield:csaf:probe'));
    }

    private function probe(): CsafProbe
    {
        $final = $this->fixture();
        $draft = $this->fixture();
        $draft['document']['tracking']['status'] = 'draft';
        $draft['document']['tracking']['version'] = '1.0.0';
        $draft['document']['tracking']['current_release_date'] = '2026-12-01T09:00:00.000Z';
        $finalJson = json_encode($final, \JSON_THROW_ON_ERROR);
        $draftJson = json_encode($draft, \JSON_THROW_ON_ERROR);

        $client = new MockHttpClient(static function (string $method, string $url) use ($finalJson, $draftJson): MockResponse {
            $json = static fn (array $data): MockResponse => new MockResponse(json_encode($data, \JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]);

            return match ($url) {
                self::AGGREGATOR => $json(['csaf_providers' => [['metadata' => ['url' => self::METADATA, 'publisher' => ['name' => 'Prov']]]]]),
                self::METADATA => $json(['distributions' => [['rolie' => ['feeds' => [['tlp_label' => 'WHITE', 'url' => self::FEED]]]]]]),
                self::FEED => $json(['feed' => ['entry' => [
                    // BSI shape (#313): midnight German time (22:00Z in summer), equal to the release date.
                    ['updated' => '2026-05-11T22:00:00Z', 'content' => ['src' => self::DOC_FINAL], 'link' => [['rel' => 'self', 'href' => self::DOC_FINAL]]],
                    // CERT@VDE shape: a planned full hour, here later than the release date.
                    ['updated' => '2026-12-01T10:00:00Z', 'content' => ['src' => self::DOC_DRAFT], 'link' => [['rel' => 'self', 'href' => self::DOC_DRAFT]]],
                    ['updated' => '2026-11-01T10:00:00Z', 'link' => [['rel' => 'self', 'href' => self::DOC_GONE]]],
                ]]]),
                self::DOC_FINAL => new MockResponse($finalJson),
                self::DOC_DRAFT => new MockResponse($draftJson),
                self::DOC_FINAL.'.sha512' => new MockResponse(hash('sha512', $finalJson).'  final.json'),
                self::DOC_DRAFT.'.sha512' => new MockResponse(hash('sha512', 'something else').'  draft.json'),
                default => new MockResponse('', ['http_code' => 404]),
            };
        });

        /** @var CsafProviderStateRepository $repository */
        $repository = self::getContainer()->get(CsafProviderStateRepository::class);
        $metadataFetcher = new ProviderMetadataFetcher($client, 30);

        return new CsafProbe(
            $metadataFetcher,
            new RolieFeedReader($client, 30),
            new ChangesCsvReader($client, 30),
            new AggregatorExpander($client, $repository, $this->em, new NullLogger(), 30),
            new CsafDocumentParser(),
            new DocumentHashVerifier($client, 30),
            new OpenPgpSignatureVerifier($client, $metadataFetcher, new NullLogger(), 30),
            $client,
            30,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function fixture(): array
    {
        $data = json_decode((string) file_get_contents(\dirname(__DIR__, 2).'/fixtures/csaf/bsi_version_range_example.json'), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }
}
