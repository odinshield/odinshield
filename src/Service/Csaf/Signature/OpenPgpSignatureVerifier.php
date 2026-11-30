<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Service\Csaf\Signature;

use App\Service\Csaf\Exception\CsafFetchException;
use App\Service\Csaf\Exception\CsafParseException;
use App\Service\Csaf\Fetcher\ProviderMetadataFetcher;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessExceptionInterface;
use Symfony\Component\Process\Process;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Checks a CSAF document's detached OpenPGP signature (`<url>.asc`, CSAF 2.0 requirement 19)
 * against the keys the provider metadata declares (#358).
 *
 * The cryptography is `sqv`, Sequoia's verify-only tool that Debian 13's apt verifies its own
 * repositories with — installed in every image, no new dependency (the Dockerfile asserts it).
 * Measured 2026-11-30: 14 of 15 providers publish keys, RSA except Stackable and Schneider
 * (EdDSA); `sqv` verified both and prints the *primary* key's fingerprint even when a subkey
 * signed, which is what the metadata states.
 *
 * Keys travel the same way as the documents — HTTPS, behind the outbound guard (SEC-021) — so a
 * valid signature adds that the document is the one the provider signed, wherever it was served.
 */
final readonly class OpenPgpSignatureVerifier
{
    public function __construct(
        private HttpClientInterface $httpClient,
        private ProviderMetadataFetcher $metadataFetcher,
        private LoggerInterface $logger,
        #[Autowire('%app.csaf.http_timeout_seconds%')]
        private int $timeoutSeconds = 30,
        private string $sqvBinary = 'sqv',
    ) {
    }

    /**
     * The provider's keys as a keyring, or null when there is nothing to verify with: `sqv`
     * missing, no keys declared (Innomic), or none downloadable. Logged, never thrown — a provider
     * without keys is still imported.
     */
    public function loadKeyring(string $providerKey, string $providerMetadataUrl): ?OpenPgpKeyring
    {
        if (!$this->isAvailable()) {
            $this->logger->warning('CSAF signature check skipped: "sqv" is not installed', ['providerKey' => $providerKey]);

            return null;
        }

        try {
            $keys = $this->metadataFetcher->fetchOpenPgpKeys($providerMetadataUrl);
        } catch (CsafFetchException|CsafParseException $e) {
            $this->logger->info('CSAF signature check skipped: provider metadata unreadable', ['providerKey' => $providerKey, 'error' => $e->getMessage()]);

            return null;
        }

        $armored = [];
        $fingerprints = [];
        foreach ($keys as $key) {
            try {
                $armored[] = $this->httpClient->request('GET', $key['url'], ['timeout' => $this->timeoutSeconds])->getContent();
            } catch (HttpExceptionInterface $e) {
                $this->logger->info('CSAF signing key not downloadable', ['providerKey' => $providerKey, 'url' => $key['url'], 'error' => $e->getMessage()]);
                continue;
            }
            if (null !== $key['fingerprint']) {
                $fingerprints[] = $key['fingerprint'];
            }
        }
        if ([] === $armored) {
            $this->logger->info('CSAF signature check skipped: the provider declares no downloadable OpenPGP key', ['providerKey' => $providerKey]);

            return null;
        }

        $path = $this->tempFile(implode("\n", $armored));

        return new OpenPgpKeyring($path, array_values(array_unique($fingerprints)));
    }

    /**
     * @return array{verdict: SignatureVerdict, detail: string}
     */
    public function verify(OpenPgpKeyring $keyring, string $documentUrl, string $document): array
    {
        try {
            $response = $this->httpClient->request('GET', $documentUrl.'.asc', ['timeout' => $this->timeoutSeconds]);
            $signature = 200 === $response->getStatusCode() ? $response->getContent() : null;
        } catch (HttpExceptionInterface) {
            $signature = null;
        }
        if (null === $signature || !str_contains($signature, 'BEGIN PGP SIGNATURE')) {
            return ['verdict' => SignatureVerdict::Unsigned, 'detail' => ''];
        }

        $signatureFile = $this->tempFile($signature);
        $documentFile = $this->tempFile($document);
        try {
            $process = new Process([$this->sqvBinary, '--keyring', $keyring->path, $signatureFile, $documentFile]);
            $process->setTimeout($this->timeoutSeconds);
            $process->run();
        } catch (ProcessExceptionInterface $e) {
            return ['verdict' => SignatureVerdict::Invalid, 'detail' => 'sqv failed: '.$e->getMessage()];
        } finally {
            unlink($signatureFile);
            unlink($documentFile);
        }

        if (!$process->isSuccessful()) {
            return ['verdict' => SignatureVerdict::Invalid, 'detail' => trim($process->getErrorOutput())];
        }
        foreach (preg_split('/\s+/', trim($process->getOutput())) ?: [] as $fingerprint) {
            if ('' !== $fingerprint && $keyring->declares($fingerprint)) {
                return ['verdict' => SignatureVerdict::Valid, 'detail' => $fingerprint];
            }
        }

        return ['verdict' => SignatureVerdict::Invalid, 'detail' => \sprintf('signed by %s, a key the provider metadata does not declare', trim($process->getOutput()))];
    }

    private function isAvailable(): bool
    {
        try {
            $process = new Process([$this->sqvBinary, '--version']);
            $process->setTimeout(10);
            $process->run();

            return $process->isSuccessful();
        } catch (ProcessExceptionInterface) {
            return false;
        }
    }

    private function tempFile(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'odinshield-csaf-');
        if (false === $path || false === file_put_contents($path, $content)) {
            throw new \RuntimeException('Cannot write a temporary file for the CSAF signature check.');
        }

        return $path;
    }
}
