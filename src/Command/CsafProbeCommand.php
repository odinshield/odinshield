<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Command;

use App\Repository\CsafProviderStateRepository;
use App\Service\Csaf\Exception\CsafFetchException;
use App\Service\Csaf\Exception\CsafParseException;
use App\Service\Csaf\Probe\CsafProbe;
use App\Service\Csaf\Probe\ProbeReport;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Read-only measurement of CSAF sources through the import's own fetchers and parser (#446).
 *
 * Writes nothing to the database. `--save` keeps documents and a manifest on disk, `--dir`
 * measures such a saved state again, `--format=json` + `--diff` compare two runs — the
 * before/after measurement the importer rule asks for ahead of every parser or matcher change.
 */
#[AsCommand(
    name: 'odinshield:csaf:probe',
    description: 'Measure CSAF sources as the import reads them (read-only): stamps, status, integrity, parser results.',
)]
final readonly class CsafProbeCommand
{
    /** Frequency tables shown in the text output, in this order. */
    private const array TABLES = [
        'distribution', 'status', 'version_scheme', 'csaf_version', 'stamp_shape', 'stamp_vs_release',
        'release_date_fraction', 'hash', 'signature', 'branch_category', 'relationship_category',
        'remediation_category', 'identification_helper', 'range_unreadable', 'version_shape', 'vendor_token',
    ];

    public function __construct(
        private CsafProbe $probe,
        private CsafProviderStateRepository $stateRepository,
        #[Autowire('%app.csaf.ledger_retention_days%')]
        private int $retentionDays,
        #[Autowire('%app.csaf.max_documents_per_provider_run%')]
        private int $defaultLimit,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'Key of a registered provider (see odinshield:csaf:provider-list).')]
        ?string $provider = null,
        #[Option(name: 'metadata-url', description: 'Any provider by its provider-metadata.json URL.')]
        ?string $metadataUrl = null,
        #[Option(name: 'aggregator-url', description: 'Every provider and publisher an aggregator.json lists.')]
        ?string $aggregatorUrl = null,
        #[Option(description: 'Measure documents saved earlier with --save (offline, reproducible).')]
        ?string $dir = null,
        #[Option(description: 'Feed entries of the last N days (default: the ledger horizon).')]
        ?int $days = null,
        #[Option(description: 'Every feed entry, regardless of age.')]
        bool $all = false,
        #[Option(description: 'Documents read per source at most, newest first; 0 = all (default: the import budget).')]
        ?int $limit = null,
        #[Option(description: 'Keep the downloaded documents and a manifest per source in this directory.')]
        ?string $save = null,
        #[Option(name: 'no-integrity', description: 'Skip the hash and signature checks (fewer requests).')]
        bool $noIntegrity = false,
        #[Option(description: 'Output format: table or json.')]
        string $format = 'table',
        #[Option(description: 'Compare with a report saved earlier with --format=json.')]
        ?string $diff = null,
        #[Option(description: 'Rows shown per frequency table.')]
        int $top = 10,
    ): int {
        $sources = array_filter([$provider, $metadataUrl, $aggregatorUrl, $dir], static fn (?string $v): bool => null !== $v && '' !== $v);
        if (1 !== \count($sources)) {
            $io->error('Name exactly one source: a provider key, --metadata-url, --aggregator-url or --dir.');

            return Command::INVALID;
        }
        if (!\in_array($format, ['table', 'json'], true)) {
            $io->error('--format must be "table" or "json".');

            return Command::INVALID;
        }
        if (null !== $dir && null !== $save) {
            $io->error('--save cannot be combined with --dir; the directory already is a saved state.');

            return Command::INVALID;
        }

        $since = $all ? null : new \DateTimeImmutable('-'.($days ?? $this->retentionDays).' days');
        $limit ??= $this->defaultLimit;

        try {
            $reports = match (true) {
                null !== $dir => $this->probe->probeDirectory($dir),
                null !== $aggregatorUrl => $this->probe->probeAggregator($aggregatorUrl, $since, $limit, $save, !$noIntegrity),
                null !== $metadataUrl => [$this->probe->probeProvider($metadataUrl, $metadataUrl, $since, $limit, $save, !$noIntegrity)],
                default => $this->probeRegistered((string) $provider, $since, $limit, $save, !$noIntegrity),
            };
        } catch (CsafFetchException|CsafParseException|\RuntimeException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        if ([] === $reports) {
            $io->warning('Nothing to measure.');

            return Command::FAILURE;
        }

        $total = new ProbeReport('total', (string) reset($sources));
        foreach ($reports as $report) {
            $report->mergeInto($total);
        }

        $previous = null;
        if (null !== $diff) {
            $previous = json_decode((string) @file_get_contents($diff), true);
            if (!\is_array($previous) || !\is_array($previous['total'] ?? null)) {
                $io->error(\sprintf('%s is not a report saved with --format=json.', $diff));

                return Command::FAILURE;
            }
        }

        if ('json' === $format) {
            $out = [
                'generated_at' => (new \DateTimeImmutable())->format(\DATE_ATOM),
                'since' => $since?->format(\DATE_ATOM),
                'limit' => $limit,
                'sources' => array_map(static fn (ProbeReport $r): array => $r->toArray(), $reports),
                'total' => $total->toArray(),
            ];
            if (null !== $previous) {
                $out['diff'] = $this->diff(ProbeReport::fromArray($previous['total']), $total);
            }
            $io->writeln(json_encode($out, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));

            return Command::SUCCESS;
        }

        $this->render($io, $reports, $total, $top);
        if (null !== $previous) {
            $changes = $this->diff(ProbeReport::fromArray($previous['total']), $total);
            $io->section(\sprintf('Changes against %s', $diff));
            [] === $changes
                ? $io->text('No change.')
                : $io->table(['Figure', 'Before', 'After', 'Δ'], array_map(
                    static fn (string $key, array $c): array => [$key, $c['before'], $c['after'], \sprintf('%+d', $c['after'] - $c['before'])],
                    array_keys($changes),
                    $changes,
                ));
        }

        return Command::SUCCESS;
    }

    /**
     * @return list<ProbeReport>
     */
    private function probeRegistered(string $key, ?\DateTimeImmutable $since, int $limit, ?string $save, bool $checkIntegrity): array
    {
        $state = $this->stateRepository->find($key);
        if (null === $state) {
            throw new \RuntimeException(\sprintf('Unknown provider "%s" (see odinshield:csaf:provider-list).', $key));
        }

        return [$this->probe->probeProvider($state->getDisplayName(), $state->getProviderMetadataUrl(), $since, $limit, $save, $checkIntegrity)];
    }

    /**
     * @param list<ProbeReport> $reports
     */
    private function render(SymfonyStyle $io, array $reports, ProbeReport $total, int $top): void
    {
        $io->title('CSAF probe');
        $rows = [];
        foreach ([...$reports, $total] as $r) {
            $status = $r->table('status');
            $stamps = $r->table('stamp_vs_release');
            $rows[] = [
                $r->label,
                $r->counter('feed_entries'),
                $r->counter('documents_read'),
                \sprintf('%d/%d/%d', $status['draft'] ?? 0, $status['interim'] ?? 0, $status['final'] ?? 0),
                \sprintf('%d/%d', $stamps['equal'] ?? 0, array_sum($stamps)),
                \sprintf('%d/%d', $r->counter('products_range_unreadable'), $r->counter('products')),
                $r->counter('documents_without_affected_identity'),
                ($r->table('hash')['mismatch'] ?? 0).'/'.($r->table('signature')['invalid'] ?? 0),
                $r->counter('sources_failed') + $r->counter('feeds_failed') + $r->counter('documents_download_failed') + $r->counter('documents_parse_failed'),
            ];
        }
        $io->table(
            ['Source', 'Entries', 'Read', 'Draft/interim/final', 'Stamp = release', 'Unreadable ranges', 'No affected', 'Hash/sig bad', 'Errors'],
            $rows,
        );

        $io->section('Totals');
        $io->definitionList(...array_map(static fn (string $k, int $v): array => [$k => (string) $v], array_keys($total->counters()), $total->counters()));

        foreach (self::TABLES as $name) {
            $rows = $total->table($name, $top);
            if ([] === $rows) {
                continue;
            }
            $all = $total->table($name);
            $io->section(\sprintf('%s (%d distinct, %d total)', $name, \count($all), array_sum($all)));
            $io->table(['Value', 'Count'], array_map(static fn (string $k, int $v): array => [$k, $v], array_map('strval', array_keys($rows)), $rows));
        }

        foreach ($total->examples() as $name => $texts) {
            $io->section('Examples: '.$name);
            $io->listing($texts);
        }
    }

    /**
     * Every counter and table cell whose value changed.
     *
     * @return array<string, array{before: int, after: int}>
     */
    private function diff(ProbeReport $before, ProbeReport $after): array
    {
        $flatten = static function (ProbeReport $r): array {
            $flat = $r->counters();
            foreach ($r->tableNames() as $name) {
                foreach ($r->table($name) as $key => $value) {
                    $flat[$name.': '.$key] = $value;
                }
            }

            return $flat;
        };
        $a = $flatten($before);
        $b = $flatten($after);

        $changes = [];
        foreach (array_unique([...array_keys($a), ...array_keys($b)]) as $key) {
            if (($a[$key] ?? 0) !== ($b[$key] ?? 0)) {
                $changes[(string) $key] = ['before' => $a[$key] ?? 0, 'after' => $b[$key] ?? 0];
            }
        }
        ksort($changes);

        return $changes;
    }
}
