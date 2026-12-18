<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Twig throws when it builds its loader and a configured path does not exist, so every
 * render fails — pages, the error page and the worker's mails. 2.4.0 shipped `@images` under
 * assets/, which the prod image excludes; tests ran where assets/ exists and passed.
 */
final class TwigPathsInProdImageTest extends TestCase
{
    private const string PROJECT_ROOT = __DIR__.'/../..';

    public function testNoTwigPathLiesInAPathTheProdImageExcludes(): void
    {
        $excludes = $this->prodImageExcludes();
        self::assertContains('assets', $excludes, 'Parsing the prod stage of the Dockerfile found no --exclude=assets — adjust this test.');

        foreach ($this->twigPaths() as $path) {
            self::assertDirectoryExists(self::PROJECT_ROOT.'/'.$path, sprintf('Twig path "%s" does not exist.', $path));

            foreach ($excludes as $exclude) {
                self::assertFalse(
                    $path === $exclude || str_starts_with($path, $exclude.'/'),
                    sprintf('Twig path "%s" lies in "%s", which the prod image excludes (Dockerfile, stage frankenphp_prod).', $path, $exclude),
                );
            }
        }
    }

    /**
     * @return list<string>
     */
    private function twigPaths(): array
    {
        $config = Yaml::parseFile(self::PROJECT_ROOT.'/config/packages/twig.yaml');
        self::assertIsArray($config);
        $paths = $config['twig']['paths'] ?? [];
        self::assertIsArray($paths);

        $relative = [];
        foreach (array_keys($paths) as $path) {
            $relative[] = trim(str_replace('%kernel.project_dir%', '', (string) $path), '/');
        }

        return $relative;
    }

    /**
     * @return list<string>
     */
    private function prodImageExcludes(): array
    {
        $dockerfile = (string) file_get_contents(self::PROJECT_ROOT.'/Dockerfile');
        $parts = preg_split('/^FROM .* AS frankenphp_prod$/m', $dockerfile, 2);
        self::assertIsArray($parts);
        self::assertCount(2, $parts, 'Dockerfile has no stage "frankenphp_prod".');
        // The prod stage ends where the next stage begins.
        $stage = (string) preg_replace('/^FROM .*/ms', '', $parts[1]);

        preg_match_all('/--exclude=(\S+)/', $stage, $matches);

        return array_map(static fn (string $exclude): string => trim($exclude, '/'), $matches[1]);
    }
}
