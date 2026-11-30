<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Service\Csaf\Signature;

/**
 * One provider's signing keys for one run (#358): a temporary keyring file for `sqv` and the
 * primary-key fingerprints the provider metadata declares. The file is removed when the object
 * goes out of scope, so a run leaves nothing behind.
 */
final class OpenPgpKeyring
{
    /**
     * @param list<string> $declaredFingerprints upper-case hex; empty = the metadata stated none,
     *                                           any key downloaded from it is accepted
     */
    public function __construct(
        public readonly string $path,
        public readonly array $declaredFingerprints,
    ) {
    }

    public function __destruct()
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    public function declares(string $fingerprint): bool
    {
        return [] === $this->declaredFingerprints || \in_array(strtoupper($fingerprint), $this->declaredFingerprints, true);
    }
}
