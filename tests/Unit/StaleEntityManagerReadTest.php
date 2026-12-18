<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Guard for #398: no functional test may read through an entity manager it fetched before the
 * last KernelBrowser request.
 *
 * Since Symfony 8.2 the client resets the services between requests and the registry hands out a
 * new manager. A manager held from before still answers, but its repositories are bound to the
 * new one, so its clear() no longer empties what they read from: a second read can return the
 * entity as an earlier request left it, and an assertion that something stayed unchanged passes
 * whatever happened. Reads after a request go through AbstractWebTestCase::em().
 *
 * The check is per test method and token-based: a variable assigned from the container's manager
 * (or em()) counts as stale once a client request follows; reassigning it after the request makes
 * it current again. Writes (persist, flush, refresh) are not flagged — they belong to the manager
 * that holds the entities.
 */
final class StaleEntityManagerReadTest extends TestCase
{
    private const string FUNCTIONAL_DIR = __DIR__.'/../Functional';

    /** Calls on the client that handle a request and therefore reset the services. */
    private const array REQUEST_CALLS = ['request', 'submit', 'submitForm', 'followRedirect', 'click', 'clickLink', 'xmlHttpRequest', 'jsonRequest'];

    /** Reads that can return an entity an earlier request left in an identity map. */
    private const array READ_CALLS = ['getRepository', 'find', 'createQuery', 'createQueryBuilder', 'getReference'];

    public function testNoFunctionalTestReadsThroughAStaleEntityManager(): void
    {
        $findings = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::FUNCTIONAL_DIR, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || !str_ends_with($file->getFilename(), '.php')) {
                continue;
            }
            foreach ($this->staleReads((string) file_get_contents($file->getPathname())) as $finding) {
                $findings[] = $file->getFilename().':'.$finding;
            }
        }

        self::assertSame([], $findings, "Read after a request through a manager fetched before it — use \$this->em() (#398):\n".implode("\n", $findings));
    }

    public function testTheCheckFindsAReadAfterARequest(): void
    {
        $code = <<<'PHP'
            <?php
            function testX() {
                $em = $this->client->getContainer()->get('doctrine')->getManager();
                $this->client->request('GET', '/');
                $em->clear();
                $em->getRepository(Foo::class)->findOneBy([]);
            }
            PHP;

        self::assertSame(['testX:6 getRepository'], $this->staleReads($code));
    }

    public function testTheCheckAcceptsReadsBeforeARequestAndThroughAFreshManager(): void
    {
        $code = <<<'PHP'
            <?php
            function testX() {
                $em = $this->client->getContainer()->get('doctrine')->getManager();
                $em->getRepository(Foo::class)->findOneBy([]);
                $this->client->request('GET', '/');
                $this->em()->getRepository(Foo::class)->findOneBy([]);
                $em->flush();
                $em = $this->em();
                $em->getRepository(Foo::class)->findOneBy([]);
            }
            PHP;

        self::assertSame([], $this->staleReads($code));
    }

    /**
     * @return list<string> "method:line call" per stale read
     */
    private function staleReads(string $code): array
    {
        $tokens = token_get_all($code);
        $findings = [];
        $method = '';
        $requests = 0;
        /** @var array<string, int> $assignedAt request count at the time a manager variable was assigned */
        $assignedAt = [];

        foreach ($tokens as $i => $token) {
            if (!\is_array($token)) {
                continue;
            }

            if (\T_FUNCTION === $token[0]) {
                $method = $this->nextName($tokens, $i);
                $requests = 0;
                $assignedAt = [];

                continue;
            }

            if (\T_VARIABLE === $token[0] && $this->isManagerAssignment($tokens, $i)) {
                $assignedAt[$token[1]] = $requests;

                continue;
            }

            if (\T_STRING === $token[0] && \in_array($token[1], self::REQUEST_CALLS, true) && $this->isClientCall($tokens, $i)) {
                ++$requests;

                continue;
            }

            if (\T_VARIABLE === $token[0] && isset($assignedAt[$token[1]]) && $assignedAt[$token[1]] < $requests) {
                $call = $this->calledMethod($tokens, $i);
                if (null !== $call && \in_array($call, self::READ_CALLS, true)) {
                    $findings[] = \sprintf('%s:%d %s', $method, $token[2], $call);
                }
            }
        }

        return $findings;
    }

    /**
     * @param array<int, mixed> $tokens
     */
    private function nextName(array $tokens, int $i): string
    {
        for ($j = $i + 1, $n = \count($tokens); $j < $n; ++$j) {
            if (\is_array($tokens[$j]) && \T_STRING === $tokens[$j][0]) {
                return $tokens[$j][1];
            }
            if ('(' === $tokens[$j]) {
                break;
            }
        }

        return '{closure}';
    }

    /**
     * `$var = …getManager()…;`, `$var = $this->em();` or `$var = …(EntityManagerInterface::class)…;`.
     *
     * @param array<int, mixed> $tokens
     */
    private function isManagerAssignment(array $tokens, int $i): bool
    {
        $j = $this->skipWhitespace($tokens, $i + 1);
        if ('=' !== ($tokens[$j] ?? null)) {
            return false;
        }

        $statement = '';
        for ($n = \count($tokens); $j < $n && ';' !== $tokens[$j]; ++$j) {
            $statement .= \is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j];
        }

        return str_contains($statement, 'getManager()') || str_contains($statement, '$this->em()') || str_contains($statement, 'EntityManagerInterface::class');
    }

    /**
     * `$this->client->request(` or `$client->request(`.
     *
     * @param array<int, mixed> $tokens
     */
    private function isClientCall(array $tokens, int $i): bool
    {
        $arrow = $tokens[$i - 1] ?? null;
        $object = $tokens[$i - 2] ?? null;

        return \is_array($arrow) && \T_OBJECT_OPERATOR === $arrow[0]
            && \is_array($object) && \in_array($object[1], ['client', '$client'], true);
    }

    /**
     * The method called directly on the variable at $i, e.g. `getRepository` for `$em->getRepository(`.
     *
     * @param array<int, mixed> $tokens
     */
    private function calledMethod(array $tokens, int $i): ?string
    {
        $arrow = $tokens[$i + 1] ?? null;
        $name = $tokens[$i + 2] ?? null;

        if (\is_array($arrow) && \T_OBJECT_OPERATOR === $arrow[0] && \is_array($name) && \T_STRING === $name[0]) {
            return $name[1];
        }

        return null;
    }

    /**
     * @param array<int, mixed> $tokens
     */
    private function skipWhitespace(array $tokens, int $j): int
    {
        while (isset($tokens[$j]) && \is_array($tokens[$j]) && \T_WHITESPACE === $tokens[$j][0]) {
            ++$j;
        }

        return $j;
    }
}
