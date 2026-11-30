<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Service\Csaf\Signature;

/**
 * The outcome of checking one CSAF document's OpenPGP signature (#358).
 */
enum SignatureVerdict: string
{
    /** Signed by a key the provider metadata declares. */
    case Valid = 'valid';

    /** A signature exists but does not verify, or verifies with a key the metadata does not declare. */
    case Invalid = 'invalid';

    /** No signature file next to the document (Innomic signs nothing). */
    case Unsigned = 'unsigned';
}
