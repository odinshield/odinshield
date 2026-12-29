<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Service\Csaf\Signature;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * #358: a CSAF document against the hash file next to it (CSAF 2.0 requirement 18: the URL plus
 * `.sha512`, else `.sha256`). Shared by the import and `odinshield:csaf:probe` (#446).
 */
final readonly class DocumentHashVerifier
{
    public function __construct(
        private HttpClientInterface $httpClient,
        #[Autowire('%app.csaf.http_timeout_seconds%')]
        private int $timeoutSeconds = 30,
    ) {
    }

    /**
     * `matches` true = matches, false = differs, null = no hash file readable (not required of
     * every provider; a failing hash request is no document failure). Measured 2026-11-30: all 11
     * providers publish `.sha512` (Red Hat only `.sha256`), all matched.
     *
     * @return array{matches: bool|null, algorithm: string|null}
     */
    public function verify(string $documentUrl, string $payload): array
    {
        foreach (['sha512', 'sha256'] as $algorithm) {
            try {
                $response = $this->httpClient->request('GET', $documentUrl.'.'.$algorithm, ['timeout' => $this->timeoutSeconds]);
                if (200 !== $response->getStatusCode()) {
                    continue;
                }
                // "<hex>  <file name>" (sha512sum format) or the bare hex digest.
                $expected = strtolower((string) strtok(trim($response->getContent()), " \t\r\n"));
            } catch (HttpExceptionInterface) {
                continue;
            }
            if (1 !== preg_match('/^[0-9a-f]+$/', $expected) || \strlen($expected) !== \strlen(hash($algorithm, ''))) {
                continue;
            }

            return ['matches' => hash_equals($expected, hash($algorithm, $payload)), 'algorithm' => $algorithm];
        }

        return ['matches' => null, 'algorithm' => null];
    }
}
