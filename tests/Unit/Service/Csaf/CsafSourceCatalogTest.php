<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Tests\Unit\Service\Csaf;

use App\Service\Csaf\CsafSourceCatalog;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * #414: the CSAF sources come from config/packages/csaf.yaml, not from the runner.
 */
final class CsafSourceCatalogTest extends TestCase
{
    public function testShippedConfigurationRegistersCertVdeDisabledAfterTheBsi(): void
    {
        $config = Yaml::parseFile(\dirname(__DIR__, 4).'/config/packages/csaf.yaml');
        self::assertIsArray($config);
        $catalog = new CsafSourceCatalog($config['parameters']['app.csaf.direct_providers'], $config['parameters']['app.csaf.aggregators']);

        self::assertSame(['bsi', 'certvde'], array_column($catalog->aggregators(), 'source'), 'BSI first — a provider on both lists keeps the BSI as origin.');
        self::assertSame([false, true], array_column($catalog->aggregators(), 'registerDisabled'));
        self::assertSame('https://aggregator.certvde.com/.well-known/csaf-aggregator/aggregator.json', $catalog->aggregators()[1]['url']);
        self::assertSame([['key' => 'bsi_wid', 'name' => 'BSI Warn- und Informationsdienst', 'url' => 'https://wid.cert-bund.de/.well-known/csaf/provider-metadata.json', 'source' => 'bsi']], $catalog->directProviders());
    }

    public function testNamesTheSourcesItKnows(): void
    {
        $catalog = new CsafSourceCatalog([], [['source' => 'certvde', 'name' => 'CERT@VDE', 'url' => 'https://a.test/x.json']]);

        self::assertSame('CERT@VDE', $catalog->name('certvde'));
        self::assertNull($catalog->name(CsafSourceCatalog::MANUAL));
        self::assertNull($catalog->name('gone'));
        self::assertNull($catalog->name(null));
        self::assertFalse($catalog->aggregators()[0]['registerDisabled'], 'Enabled unless said otherwise.');
    }

    public function testIncompleteEntryIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('app.csaf.aggregators[0] needs a non-empty "url"');

        new CsafSourceCatalog([], [['source' => 'x', 'name' => 'X']]);
    }
}
