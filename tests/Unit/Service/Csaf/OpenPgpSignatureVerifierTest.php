<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Tests\Unit\Service\Csaf;

use App\Service\Csaf\Fetcher\ProviderMetadataFetcher;
use App\Service\Csaf\Signature\OpenPgpKeyring;
use App\Service\Csaf\Signature\OpenPgpSignatureVerifier;
use App\Service\Csaf\Signature\SignatureVerdict;
use App\Tests\Support\OpenPgpTestSigner;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * #358: the signature check end to end against the real `sqv`, with a synthetic Ed25519 key.
 */
final class OpenPgpSignatureVerifierTest extends TestCase
{
    private const string METADATA_URL = 'https://prov.test/.well-known/csaf/provider-metadata.json';
    private const string DOCUMENT_URL = 'https://prov.test/csaf/2026/doc-1.json';
    private const string DOCUMENT = '{"document":{"tracking":{"id":"DOC-1"}}}';

    private OpenPgpTestSigner $signer;

    protected function setUp(): void
    {
        $this->signer = new OpenPgpTestSigner();
    }

    public function testAValidSignatureByTheDeclaredKeyVerifies(): void
    {
        $verifier = $this->verifier($this->signer->armoredSignature(self::DOCUMENT));
        $keyring = $this->keyring($verifier);

        $result = $verifier->verify($keyring, self::DOCUMENT_URL, self::DOCUMENT);

        self::assertSame(SignatureVerdict::Valid, $result['verdict'], $result['detail']);
        self::assertSame($this->signer->fingerprint(), $result['detail']);
    }

    public function testAChangedDocumentDoesNotVerify(): void
    {
        $verifier = $this->verifier($this->signer->armoredSignature(self::DOCUMENT));

        self::assertSame(SignatureVerdict::Invalid, $verifier->verify($this->keyring($verifier), self::DOCUMENT_URL, self::DOCUMENT.' ')['verdict']);
    }

    public function testASignatureByAnUndeclaredKeyIsInvalid(): void
    {
        // The keyring holds the key, but the metadata declares another fingerprint.
        $verifier = $this->verifier($this->signer->armoredSignature(self::DOCUMENT), declaredFingerprint: str_repeat('AB', 20));

        $result = $verifier->verify($this->keyring($verifier), self::DOCUMENT_URL, self::DOCUMENT);

        self::assertSame(SignatureVerdict::Invalid, $result['verdict']);
        self::assertStringContainsString('does not declare', $result['detail']);
    }

    public function testAMissingSignatureFileIsUnsigned(): void
    {
        $verifier = $this->verifier(null);

        self::assertSame(SignatureVerdict::Unsigned, $verifier->verify($this->keyring($verifier), self::DOCUMENT_URL, self::DOCUMENT)['verdict']);
    }

    public function testAProviderWithoutKeysYieldsNoKeyring(): void
    {
        // Innomic publishes no public_openpgp_keys.
        $verifier = $this->verifier(null, withKeys: false);

        self::assertNull($verifier->loadKeyring('prov', self::METADATA_URL));
    }

    public function testWithoutSqvThereIsNoKeyringInsteadOfAnError(): void
    {
        self::assertNull($this->verifier(null, sqvBinary: 'sqv-not-installed')->loadKeyring('prov', self::METADATA_URL));
    }

    public function testTheKeyringFileIsRemovedWithTheKeyring(): void
    {
        $keyring = $this->keyring($this->verifier(null));
        $path = $keyring->path;
        self::assertFileExists($path);

        unset($keyring);

        self::assertFileDoesNotExist($path);
    }

    private function keyring(OpenPgpSignatureVerifier $verifier): OpenPgpKeyring
    {
        $keyring = $verifier->loadKeyring('prov', self::METADATA_URL);
        self::assertNotNull($keyring);

        return $keyring;
    }

    private function verifier(?string $signature, bool $withKeys = true, ?string $declaredFingerprint = null, string $sqvBinary = 'sqv'): OpenPgpSignatureVerifier
    {
        $certificate = $this->signer->armoredCertificate();
        // Fingerprints as providers write them: grouped, sometimes lower case.
        $fingerprint = strtolower(implode(' ', str_split($declaredFingerprint ?? $this->signer->fingerprint(), 4)));
        $client = new MockHttpClient(static function (string $method, string $url) use ($signature, $withKeys, $certificate, $fingerprint): MockResponse {
            return match ($url) {
                self::METADATA_URL => new MockResponse((string) json_encode($withKeys
                    ? ['public_openpgp_keys' => [['url' => 'https://prov.test/key.asc', 'fingerprint' => $fingerprint]]]
                    : [])),
                'https://prov.test/key.asc' => new MockResponse($certificate),
                self::DOCUMENT_URL.'.asc' => null === $signature ? new MockResponse('', ['http_code' => 404]) : new MockResponse($signature),
                default => new MockResponse('', ['http_code' => 404]),
            };
        });

        return new OpenPgpSignatureVerifier($client, new ProviderMetadataFetcher($client, 30), new NullLogger(), 30, $sqvBinary);
    }
}
