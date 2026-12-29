<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Enum;

/**
 * `document.tracking.status` of a CSAF document (CSAF 2.0 §3.2.1.12.5).
 *
 * - Draft: "a pre-release, intended for issuing party's internal use only, or possibly used
 *   externally when the party is seeking feedback" — not imported.
 * - Interim: published; "the issuing party expects rapid updates" — imported (#443). Until 2.5.0
 *   it was skipped together with drafts, which hid 52 of 90 Siemens advisories on one instance.
 * - Final: published; "the content is unlikely to change" — imported.
 *
 * The parser only reads the status; the runner decides with {@see isPublished()}.
 */
enum CsafDocumentStatus: string
{
    case Draft = 'draft';
    case Interim = 'interim';
    case Final = 'final';

    public function isPublished(): bool
    {
        return self::Draft !== $this;
    }

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Interim => 'Interim',
            self::Final => 'Final',
        };
    }
}
