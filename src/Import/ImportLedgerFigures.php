<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Import;

/**
 * Read volume of one CSAF provider from the document ledger (issue #319) — what makes a silent
 * loss visible. Under the old fetch window, #313 lost nearly every BSI advisory for weeks while
 * every run reported success; with these figures it would have shown on the first day as "the feed
 * listed 400 entries this week, the import handled none".
 */
final readonly class ImportLedgerFigures
{
    /** Below this many evaluated documents a share says nothing. */
    private const int NO_AFFECTED_MIN_SAMPLE = 5;

    /**
     * @param int|null $recentFeedEntries entries the feeds listed in the recent window, as of the last
     *                                    successful run; null before the first ledger run
     * @param int      $noAffectedRecently of the evaluated documents, those naming no affected product
     *                                     the parser could resolve (#354) — a high share points at
     *                                     the parser, as with the `installed_on` products (#352)
     * @param int|null $pending           documents still pending after the last successful run
     * @param int      $unsettled         handled by the last run, yet pending when read back (#354)
     * @param int      $hashMismatches    downloaded by the last run, not matching their published hash (#358)
     * @param int      $signatureFailures downloaded by the last run, with an OpenPGP signature that does not verify (#358)
     * @param list<array{url: string, lastError: ?string, handledAt: \DateTimeImmutable}> $givenUpDocuments the newest give-ups, at most a handful
     */
    public function __construct(
        public ?int $recentFeedEntries,
        public int $handledRecently,
        public int $processedRecently,
        public int $noAffectedRecently,
        public ?int $pending,
        public int $unsettled,
        public int $hashMismatches,
        public int $signatureFailures,
        public int $failing,
        public int $givenUp,
        public array $givenUpDocuments,
    ) {
    }

    /**
     * Most evaluated documents name no affected product the parser understood. Some VEX-only
     * providers legitimately look like this (Stackable), so it is a hint, not an error.
     */
    public function mostlyNoAffected(): bool
    {
        return $this->processedRecently >= self::NO_AFFECTED_MIN_SAMPLE && $this->noAffectedRecently * 2 > $this->processedRecently;
    }

    /**
     * The feeds listed entries in the recent window, but the import handled none of them — the
     * shape of #313. Only meaningful for a provider that is enabled; the caller decides that.
     */
    public function readsNothing(): bool
    {
        return null !== $this->recentFeedEntries && $this->recentFeedEntries > 0 && 0 === $this->handledRecently;
    }
}
