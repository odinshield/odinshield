<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Service\Csaf\Probe;

use App\Service\Csaf\Exception\CsafFetchException;
use App\Service\Csaf\Exception\CsafParseException;
use App\Service\Csaf\Fetcher\AggregatorExpander;
use App\Service\Csaf\Fetcher\ChangesCsvReader;
use App\Service\Csaf\Fetcher\ProviderMetadataFetcher;
use App\Service\Csaf\Fetcher\RolieFeedReader;
use App\Service\Csaf\Ledger\DocumentLedger;
use App\Service\Csaf\Parser\CsafDocumentParser;
use App\Service\Csaf\Signature\DocumentHashVerifier;
use App\Service\Csaf\Signature\OpenPgpSignatureVerifier;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Measures CSAF sources the way the import reads them, without importing (#446).
 *
 * Same fetchers, hash and signature checks and the same CsafDocumentParser as CsafImportRunner,
 * but no ledger, no upsert, no provider state — nothing is written to the database. What it
 * reports is what a parser or matcher change has to be measured against before it is committed
 * (rule `vulnerability-importers`), and what a new source looks like before it is switched on.
 *
 * `--save` keeps the downloaded documents plus a manifest per source; probeDirectory() measures
 * that same state again offline, so a before/after comparison does not depend on the providers
 * publishing nothing in between.
 */
final readonly class CsafProbe
{
    public const string MANIFEST = 'manifest.json';

    public function __construct(
        private ProviderMetadataFetcher $metadataFetcher,
        private RolieFeedReader $rolieFeedReader,
        private ChangesCsvReader $changesCsvReader,
        private AggregatorExpander $aggregatorExpander,
        private CsafDocumentParser $parser,
        private DocumentHashVerifier $hashVerifier,
        private OpenPgpSignatureVerifier $signatureVerifier,
        private HttpClientInterface $httpClient,
        #[Autowire('%app.csaf.http_timeout_seconds%')]
        private int $timeoutSeconds = 30,
    ) {
    }

    /**
     * @param int $limit documents read at most, newest first; 0 = all
     *
     * @return list<ProbeReport>
     */
    public function probeAggregator(string $aggregatorUrl, ?\DateTimeImmutable $since, int $limit, ?string $saveDir = null, bool $checkIntegrity = true): array
    {
        $reports = [];
        foreach ($this->aggregatorExpander->listProviders($aggregatorUrl) as ['metadataUrl' => $metadataUrl, 'displayName' => $displayName]) {
            $target = null === $saveDir ? null : $saveDir.'/'.$this->aggregatorExpander->slugifyHost($metadataUrl);
            $reports[] = $this->probeProvider($displayName, $metadataUrl, $since, $limit, $target, $checkIntegrity);
        }

        return $reports;
    }

    /**
     * @param int $limit documents read at most, newest first; 0 = all
     */
    public function probeProvider(string $label, string $metadataUrl, ?\DateTimeImmutable $since, int $limit, ?string $saveDir = null, bool $checkIntegrity = true): ProbeReport
    {
        $report = new ProbeReport($label, $metadataUrl);
        $report->count('sources');

        try {
            $feeds = $this->metadataFetcher->fetch($metadataUrl);
        } catch (CsafFetchException|CsafParseException $e) {
            $report->count('sources_failed');
            $report->example('source_errors', $e->getMessage());

            return $report;
        }

        /** @var array<string, \DateTimeImmutable> $entries newest stamp per URL */
        $entries = [];
        foreach ($feeds as $feed) {
            $report->tally('distribution', $feed['type'].('rolie' === $feed['type'] ? ' '.($feed['tlpLabel'] ?? '-') : ''));
            try {
                $read = 'directory' === $feed['type']
                    ? $this->changesCsvReader->readUpdatedSince($feed['url'], $since)
                    : $this->rolieFeedReader->readUpdatedSince($feed['url'], $since);
            } catch (CsafFetchException|CsafParseException $e) {
                $report->count('feeds_failed');
                $report->example('feed_errors', $feed['url'].': '.$e->getMessage());
                continue;
            }
            foreach ($read as $entry) {
                if (isset($entries[$entry['url']])) {
                    $report->count('feed_entries_duplicate');
                    if ($entry['updated'] <= $entries[$entry['url']]) {
                        continue;
                    }
                }
                $entries[$entry['url']] = $entry['updated'];
            }
        }
        if ([] === $feeds) {
            $report->count('sources_without_readable_distribution');
        }
        $report->count('feed_entries', \count($entries));

        arsort($entries);
        if ($limit > 0 && \count($entries) > $limit) {
            $report->count('documents_not_read', \count($entries) - $limit);
            $entries = \array_slice($entries, 0, $limit, true);
        }

        // The feed side as measured so far — replayed by probeDirectory().
        $manifest = ['feed' => $report->toArray(), 'documents' => []];

        $keyring = $checkIntegrity && [] !== $entries ? $this->signatureVerifier->loadKeyring($label, $metadataUrl) : null;
        foreach ($entries as $url => $updated) {
            $document = ['url' => $url, 'updated' => $updated->format(\DATE_ATOM), 'file' => null, 'error' => null, 'hash' => 'unchecked', 'signature' => 'unchecked'];
            try {
                $payload = $this->httpClient->request('GET', $url, ['timeout' => $this->timeoutSeconds, 'headers' => ['Accept' => 'application/json']])->getContent();
            } catch (HttpExceptionInterface $e) {
                $document['error'] = $e->getMessage();
                $manifest['documents'][] = $document;
                $this->recordDownloadFailure($report, $url, $e->getMessage());
                continue;
            }
            if ($checkIntegrity) {
                $document['hash'] = match ($this->hashVerifier->verify($url, $payload)['matches']) {
                    true => 'match',
                    false => 'mismatch',
                    null => 'none',
                };
                $document['signature'] = null === $keyring ? 'no_keys' : $this->signatureVerifier->verify($keyring, $url, $payload)['verdict']->value;
            }
            if (null !== $saveDir) {
                $document['file'] = 'docs/'.sha1($url).'.json';
                $this->write($saveDir.'/'.$document['file'], $payload);
            }
            $manifest['documents'][] = $document;
            $this->analyse($report, $url, $payload, $updated, $document['hash'], $document['signature']);
        }

        if (null !== $saveDir) {
            $this->write($saveDir.'/'.self::MANIFEST, json_encode(['label' => $label, 'source' => $metadataUrl] + $manifest, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));
        }

        return $report;
    }

    /**
     * Measures a state saved with `--save` again, offline: the directory itself or each of its
     * subdirectories holds a manifest.
     *
     * @return list<ProbeReport>
     */
    public function probeDirectory(string $dir): array
    {
        $manifests = is_file($dir.'/'.self::MANIFEST) ? [$dir.'/'.self::MANIFEST] : (glob($dir.'/*/'.self::MANIFEST) ?: []);
        sort($manifests);

        $reports = [];
        foreach ($manifests as $path) {
            $base = \dirname($path);
            $manifest = json_decode((string) file_get_contents($path), true, 512, \JSON_THROW_ON_ERROR);
            if (!\is_array($manifest) || !\is_array($manifest['feed'] ?? null)) {
                throw new \RuntimeException(\sprintf('%s is not a probe manifest.', $path));
            }
            $report = ProbeReport::fromArray($manifest['feed']);
            foreach (\is_array($manifest['documents'] ?? null) ? $manifest['documents'] : [] as $document) {
                $url = (string) ($document['url'] ?? '');
                if (null !== ($document['error'] ?? null) || !\is_string($document['file'] ?? null)) {
                    $this->recordDownloadFailure($report, $url, (string) ($document['error'] ?? 'not saved'));
                    continue;
                }
                $this->analyse(
                    $report,
                    $url,
                    (string) file_get_contents($base.'/'.$document['file']),
                    new \DateTimeImmutable((string) $document['updated']),
                    (string) ($document['hash'] ?? 'unchecked'),
                    (string) ($document['signature'] ?? 'unchecked'),
                );
            }
            $reports[] = $report;
        }

        return $reports;
    }

    private function recordDownloadFailure(ProbeReport $report, string $url, string $error): void
    {
        $report->count('documents_download_failed');
        $report->example('download_errors', $url.': '.$error);
    }

    private function analyse(ProbeReport $report, string $url, string $payload, \DateTimeImmutable $feedUpdated, string $hash, string $signature): void
    {
        $report->count('documents_read');
        $report->count('bytes_total', \strlen($payload));
        $report->max('bytes_max', \strlen($payload));
        $report->tally('hash', $hash);
        $report->tally('signature', $signature);
        if ('mismatch' === $hash || 'invalid' === $signature) {
            $report->example('integrity', \sprintf('%s: hash %s, signature %s', $url, $hash, $signature));
        }
        $report->tally('stamp_shape', $this->stampShape($feedUpdated));

        try {
            $raw = json_decode($payload, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $raw = null;
        }
        if (!\is_array($raw)) {
            $report->count('documents_parse_failed');
            $report->example('parse_errors', $url.': not a JSON object');

            return;
        }
        $this->analyseRaw($report, $url, $raw, $feedUpdated);

        try {
            $advisory = $this->parser->parse('probe', $report->label, $raw, $url);
        } catch (CsafParseException $e) {
            $report->count('documents_parse_failed');
            $report->example('parse_errors', $url.': '.$e->getMessage());

            return;
        }

        $affectedWithIdentity = false;
        foreach ($advisory->vulnerabilities as $vulnerability) {
            $report->count('vulnerabilities');
            if (null === $vulnerability->cvssScore) {
                $report->count('vulnerabilities_without_cvss');
            }
            foreach ($vulnerability->knownAffectedProductIds as $id) {
                $affectedWithIdentity = $affectedWithIdentity || (isset($advisory->productsById[$id]) && $advisory->productsById[$id]->hasIdentity());
            }
        }
        if (!$affectedWithIdentity) {
            $report->count('documents_without_affected_identity');
            $report->example('without_affected_identity', $advisory->documentId.' ('.$url.')');
        }

        foreach ($advisory->productsById as $product) {
            $report->count('products');
            if (!$product->hasIdentity()) {
                $report->count('products_without_identity');
            }
            if (null !== $product->cpe) {
                $report->count('products_with_cpe');
            }
            if (null !== $product->asPlatform) {
                $report->count('products_with_platform');
            }
            if (null !== $product->range->parseFailure) {
                $report->count('products_range_unreadable');
                $report->tally('range_unreadable', $product->range->parseFailure);
            } elseif ($product->range->isUnbounded()) {
                $report->count('products_range_unbounded');
            }
            $report->tally('version_shape', '' === $product->rawVersionText ? '(none)' : (string) preg_replace('/\d+/', 'N', $product->rawVersionText));
            $report->tally('vendor_token', '' === $product->vendorToken ? '(none)' : $product->vendorToken);
        }
    }

    /**
     * What the parser does not carry: tracking as written, the raw product tree categories.
     *
     * @param array<mixed> $raw
     */
    private function analyseRaw(ProbeReport $report, string $url, array $raw, \DateTimeImmutable $feedUpdated): void
    {
        $document = \is_array($raw['document'] ?? null) ? $raw['document'] : [];
        $tracking = \is_array($document['tracking'] ?? null) ? $document['tracking'] : [];

        $report->tally('csaf_version', \is_scalar($document['csaf_version'] ?? null) ? (string) $document['csaf_version'] : '(none)');
        $report->tally('status', \is_scalar($tracking['status'] ?? null) ? (string) $tracking['status'] : '(none)');
        $version = \is_scalar($tracking['version'] ?? null) ? (string) $tracking['version'] : '';
        $report->tally('version_scheme', match (true) {
            1 === preg_match('/^(0|[1-9]\d*)$/', $version) => 'integer',
            1 === preg_match('/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(-[0-9A-Za-z.-]+)?(\+[0-9A-Za-z.-]+)?$/', $version) => 'semver',
            '' === $version => '(none)',
            default => 'other',
        });

        $release = \is_string($tracking['current_release_date'] ?? null) ? $tracking['current_release_date'] : '';
        $report->tally('release_date_fraction', match (true) {
            1 !== preg_match('/T\d\d:\d\d:\d\d(\.(\d+))?/', $release, $m) => '(unreadable)',
            !isset($m[2]) => 'none',
            '' === trim($m[2], '0') => 'zero',
            default => 'nonzero',
        });
        try {
            $releaseAt = DocumentLedger::wholeSeconds(new \DateTimeImmutable($release));
            $relation = $feedUpdated <=> $releaseAt;
            $report->tally('stamp_vs_release', match ($relation) {
                0 => 'equal',
                -1 => 'feed_earlier',
                default => 'feed_later',
            });
            if (0 !== $relation) {
                $report->example('stamp_vs_release', \sprintf('%s: feed %s, current_release_date %s', $url, $feedUpdated->format(\DATE_ATOM), $release));
            }
        } catch (\Exception) {
            $report->tally('stamp_vs_release', '(unreadable)');
        }

        $this->walkBranches($report, $raw['product_tree']['branches'] ?? null);
        foreach (\is_array($raw['product_tree']['relationships'] ?? null) ? $raw['product_tree']['relationships'] : [] as $relationship) {
            $report->tally('relationship_category', \is_array($relationship) && \is_scalar($relationship['category'] ?? null) ? (string) $relationship['category'] : '(none)');
        }
        foreach (\is_array($raw['vulnerabilities'] ?? null) ? $raw['vulnerabilities'] : [] as $vulnerability) {
            foreach (\is_array($vulnerability) && \is_array($vulnerability['remediations'] ?? null) ? $vulnerability['remediations'] : [] as $remediation) {
                $report->tally('remediation_category', \is_array($remediation) && \is_scalar($remediation['category'] ?? null) ? (string) $remediation['category'] : '(none)');
            }
        }
    }

    private function walkBranches(ProbeReport $report, mixed $branches): void
    {
        if (!\is_array($branches)) {
            return;
        }
        foreach ($branches as $branch) {
            if (!\is_array($branch)) {
                continue;
            }
            $report->tally('branch_category', \is_scalar($branch['category'] ?? null) ? (string) $branch['category'] : '(none)');
            $helper = $branch['product']['product_identification_helper'] ?? null;
            foreach (\is_array($helper) ? array_keys($helper) : [] as $key) {
                $report->tally('identification_helper', (string) $key);
            }
            $this->walkBranches($report, $branch['branches'] ?? null);
        }
    }

    /**
     * BSI stamps midnight German time (#313), CERT@VDE planned full hours, CISA microseconds.
     */
    private function stampShape(\DateTimeImmutable $stamp): string
    {
        $utc = $stamp->setTimezone(new \DateTimeZone('UTC'));

        return match (true) {
            '00:00:00' === $utc->format('H:i:s') => 'midnight_utc',
            '00:00:00' === $stamp->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('H:i:s') => 'midnight_berlin',
            '00:00' === $utc->format('i:s') => 'full_hour',
            '00' === $utc->format('s') => 'full_minute',
            default => 'seconds',
        };
    }

    private function write(string $path, string $content): void
    {
        $dir = \dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0o775, true) && !is_dir($dir)) {
            throw new \RuntimeException(\sprintf('Cannot create %s.', $dir));
        }
        if (false === file_put_contents($path, $content)) {
            throw new \RuntimeException(\sprintf('Cannot write %s.', $path));
        }
    }
}
