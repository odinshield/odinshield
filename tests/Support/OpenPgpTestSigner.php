<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Tests\Support;

/**
 * A throw-away OpenPGP v4 Ed25519 key (RFC 4880 + the EdDSA draft, algorithm 22) built with
 * libsodium, for testing the signature check (#358) against the real `sqv`. The container has a
 * verifier but no signing tool, and real provider documents must not become test data.
 *
 * Only what `sqv` needs: a certificate (public key, user id, positive self-certification) and
 * detached binary signatures, both ASCII-armored as providers publish them.
 */
final class OpenPgpTestSigner
{
    /** Curve OID of Ed25519 for the legacy EdDSA algorithm. */
    private const string ED25519_OID = "\x2B\x06\x01\x04\x01\xDA\x47\x0F\x01";

    /** @var non-empty-string */
    private string $secretKey;
    private string $publicKeyBody;
    private int $created;

    public function __construct()
    {
        $pair = sodium_crypto_sign_keypair();
        $this->secretKey = sodium_crypto_sign_secretkey($pair);
        $this->created = time() - 86400;
        $this->publicKeyBody = "\x04".pack('N', $this->created)."\x16"
            .\chr(\strlen(self::ED25519_OID)).self::ED25519_OID
            .self::mpi("\x40".sodium_crypto_sign_publickey($pair));
    }

    public function fingerprint(): string
    {
        return strtoupper(sha1("\x99".pack('n', \strlen($this->publicKeyBody)).$this->publicKeyBody));
    }

    public function armoredCertificate(): string
    {
        $userId = 'OdinShield Test <test@example.test>';
        $hashedPrefix = "\x99".pack('n', \strlen($this->publicKeyBody)).$this->publicKeyBody
            ."\xB4".pack('N', \strlen($userId)).$userId;
        // Key flags: certify + sign. Bound at the key's creation, not "now": tests sign a document
        // first and fetch the certificate later, and sqv rejects a signature older than the binding
        // ("No binding signature at time …") whenever a second boundary falls in between (#377).
        $signature = $this->signaturePacket(0x13, $hashedPrefix, [[27, "\x03"]], $this->created);

        return self::armor('PUBLIC KEY BLOCK', self::packet(6, $this->publicKeyBody).self::packet(13, $userId).$signature);
    }

    public function armoredSignature(string $data): string
    {
        return self::armor('SIGNATURE', $this->signaturePacket(0x00, $data, [], time()));
    }

    /**
     * @param list<array{int, string}> $extraSubpackets
     */
    private function signaturePacket(int $type, string $signedData, array $extraSubpackets, int $createdAt): string
    {
        $fingerprint = (string) hex2bin($this->fingerprint());
        $subpackets = [[2, pack('N', $createdAt)], [33, "\x04".$fingerprint], ...$extraSubpackets];
        $hashed = '';
        foreach ($subpackets as [$subType, $subBody]) {
            $hashed .= pack('CC', \strlen($subBody) + 1, $subType).$subBody;
        }
        $head = "\x04".pack('C', $type)."\x16\x08".pack('n', \strlen($hashed)).$hashed;
        $digest = hash('sha256', $signedData.$head."\x04\xFF".pack('N', \strlen($head)), true);
        $sig = sodium_crypto_sign_detached($digest, $this->secretKey);
        $issuer = substr($fingerprint, -8);
        $unhashed = "\x09\x10".$issuer;

        return self::packet(2, $head.pack('n', \strlen($unhashed)).$unhashed.substr($digest, 0, 2)
            .self::mpi(substr($sig, 0, 32)).self::mpi(substr($sig, 32)));
    }

    private static function mpi(string $bytes): string
    {
        $bytes = ltrim($bytes, "\x00");
        $bits = '' === $bytes ? 0 : (\strlen($bytes) - 1) * 8 + \strlen(decbin(\ord($bytes[0])));

        return pack('n', $bits).$bytes;
    }

    private static function packet(int $tag, string $body): string
    {
        $length = \strlen($body);
        $header = $length < 192 ? pack('C', $length) : ($length < 8384
            ? pack('CC', (($length - 192) >> 8) + 192, ($length - 192) & 0xFF)
            : "\xFF".pack('N', $length));

        return pack('C', 0xC0 | $tag).$header.$body;
    }

    private static function armor(string $type, string $binary): string
    {
        $crc = 0xB704CE;
        foreach (str_split($binary) as $byte) {
            $crc ^= \ord($byte) << 16;
            for ($i = 0; $i < 8; ++$i) {
                $crc <<= 1;
                if ($crc & 0x1000000) {
                    $crc ^= 0x1864CFB;
                }
            }
        }
        $crc &= 0xFFFFFF;

        return "-----BEGIN PGP {$type}-----\n\n".chunk_split(base64_encode($binary), 64, "\n")
            .'='.base64_encode(substr(pack('N', $crc), 1))."\n-----END PGP {$type}-----\n";
    }
}
