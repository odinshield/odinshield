<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Enum;

/**
 * How the CSAF import last handled one document of a provider's feed (issue #319, ledger).
 *
 * Evaluated by the upserter (#354 — until then all four ended as `processed`, which hid #352):
 * - Processed: at least one inventory entry matched (created, updated, noted or skipped for a
 *   missing asset group).
 * - NoMatch: affected products resolved, none of them is in the inventory — the normal case.
 * - NoAffected: the document names no affected product the parser could resolve. Normal for a
 *   VEX that only says "not affected"; a high share for one provider points at the parser (the
 *   SICK/Schneider `installed_on` products were exactly this).
 * - BelowThreshold: below `app.csaf.min_severity`.
 *
 * Not evaluated:
 * - Rebuild: re-published without a content change (same `tracking.version`, #355; or #98).
 * - Skipped: deliberately not imported (a draft; until #443 also every `interim` document).
 * - Failed: download or parse failed; retried until the attempt limit is reached.
 */
enum CsafDocumentOutcome: string
{
    case Processed = 'processed';
    case NoMatch = 'no_match';
    case NoAffected = 'no_affected';
    case BelowThreshold = 'below_threshold';
    case Rebuild = 'rebuild';
    case Skipped = 'skipped';
    case Failed = 'failed';

    /** The outcomes of a document the upserter evaluated — "ausgewertet" on /import-status. */
    public const array EVALUATED = [self::Processed, self::NoMatch, self::NoAffected, self::BelowThreshold];

    public function label(): string
    {
        return match ($this) {
            self::Processed => 'Processed',
            self::NoMatch => 'No inventory match',
            self::NoAffected => 'No affected product',
            self::BelowThreshold => 'Below severity threshold',
            self::Rebuild => 'Rebuild only',
            self::Skipped => 'Skipped',
            self::Failed => 'Failed',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Processed => 'success',
            self::NoMatch, self::BelowThreshold, self::Rebuild, self::Skipped => 'secondary',
            self::NoAffected => 'warning',
            self::Failed => 'danger',
        };
    }
}
