<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Service\Csaf;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Where CSAF providers come from (#414): providers registered directly (the BSI itself) and the
 * aggregators whose lists register the rest — both from `config/packages/csaf.yaml`, no longer
 * fixed in the runner.
 *
 * Every entry names a `source`, stored on each provider it registers
 * (`csaf_provider_state.source`) and shown on /import-status and in `provider-list`, so an admin
 * sees which list a provider came from. `register_disabled` starts an aggregator's new providers
 * switched off: CERT@VDE lists 42 OT sources, of which an installation needs the few whose
 * products it runs — the admin enables those with `odinshield:csaf:provider-toggle`.
 */
final readonly class CsafSourceCatalog
{
    /** Stored on providers registered with `odinshield:csaf:provider-add`. */
    public const string MANUAL = 'manual';

    /** @var list<array{key: string, name: string, url: string, source: string}> */
    private array $directProviders;

    /** @var list<array{source: string, name: string, url: string, registerDisabled: bool}> */
    private array $aggregators;

    /** @var array<string, string> source => display name */
    private array $names;

    /**
     * @param array<mixed> $directProviders `app.csaf.direct_providers`
     * @param array<mixed> $aggregators     `app.csaf.aggregators`
     */
    public function __construct(
        #[Autowire('%app.csaf.direct_providers%')]
        array $directProviders,
        #[Autowire('%app.csaf.aggregators%')]
        array $aggregators,
    ) {
        $names = [];
        $parsedAggregators = [];
        foreach ($aggregators as $i => $entry) {
            $source = self::field($entry, 'source', 'aggregators', $i);
            $parsedAggregators[] = [
                'source' => $source,
                'name' => $names[$source] = self::field($entry, 'name', 'aggregators', $i),
                'url' => self::field($entry, 'url', 'aggregators', $i),
                'registerDisabled' => \is_array($entry) && true === ($entry['register_disabled'] ?? false),
            ];
        }

        $parsedProviders = [];
        foreach ($directProviders as $i => $entry) {
            $parsedProviders[] = [
                'key' => self::field($entry, 'key', 'direct_providers', $i),
                'name' => self::field($entry, 'name', 'direct_providers', $i),
                'url' => self::field($entry, 'url', 'direct_providers', $i),
                'source' => self::field($entry, 'source', 'direct_providers', $i),
            ];
        }

        $this->aggregators = $parsedAggregators;
        $this->directProviders = $parsedProviders;
        $this->names = $names;
    }

    /**
     * @return list<array{key: string, name: string, url: string, source: string}>
     */
    public function directProviders(): array
    {
        return $this->directProviders;
    }

    /**
     * In configured order — a provider listed by two aggregators is registered by the first.
     *
     * @return list<array{source: string, name: string, url: string, registerDisabled: bool}>
     */
    public function aggregators(): array
    {
        return $this->aggregators;
    }

    /**
     * Display name of a source ("BSI", "CERT@VDE"); null for `manual`, an unknown or no source —
     * the caller words those itself.
     */
    public function name(?string $source): ?string
    {
        return null === $source ? null : ($this->names[$source] ?? null);
    }

    private static function field(mixed $entry, string $field, string $list, int|string $index): string
    {
        $value = \is_array($entry) ? ($entry[$field] ?? null) : null;
        if (!\is_string($value) || '' === trim($value)) {
            throw new \InvalidArgumentException(\sprintf('app.csaf.%s[%s] needs a non-empty "%s".', $list, $index, $field));
        }

        return $value;
    }
}
