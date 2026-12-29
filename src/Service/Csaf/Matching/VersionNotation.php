<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Service\Csaf\Matching;

/**
 * Vendor spellings of a version, rewritten before the grammar of {@see VersionRange} and
 * {@see ComparableVersion} reads them (#444).
 *
 * Two ordered lists, each rule measured with `odinshield:csaf:probe` against saved documents
 * (28.12.2026: CERT@VDE 586, BSI 3.696, CISA 233, Siemens 88, ABB 32, SICK 19, Nozomi 18,
 * Schneider 10, KUNBUS 1); the figures are version branches a rule rewrites. The lists live in
 * code, not in configuration: one wrong rule turns the matching of a whole vendor. A spelling no
 * rule covers stays as it is and, if the grammar cannot read it either, fail-open (D5). Every rule
 * is idempotent, so a text may pass through here more than once.
 *
 * Not covered on purpose (too few or no evidence of their meaning): `V6_00_07`, `7.10a`,
 * `<= F10017`, `v.1.4.0`.
 */
final class VersionNotation
{
    /**
     * Plain rewrites, applied first and in this order: pattern → replacement.
     *
     * @var list<array{string, string}>
     */
    private const array REWRITES = [
        // `FW16<=FW22` (WAGO, 6): a span without a variable, both ends affected. `FW16<FW22` is read
        // the same: its only document (VDE-2022-004, 2022-03-09) announces the fix for a later
        // update, so FW22 — then the latest — is affected as well.
        ['/^\s*FW\s*(\d+(?:\.\d+)*)\s*<=?\s*FW\s*(\d+(?:\.\d+)*)\s*$/i', '>=$1 <=$2'],
        // `FW11`, `<=FW10`, `vers:generic/<=FW 25` (WAGO 95, Phoenix Contact 32, Endress+Hauser 11):
        // the firmware prefix, read like `V` — only where a version token starts. WAGO names the
        // firmware line in brackets after the version (`01.04.07(FW4 Basic Controller)`,
        // `03.10.11 (FW22 Patch 2)`); stripped there, it became a second version.
        ['/(?<=^|[\s<>=|\/,])FW\s*(?=\d)/i', ''],
        // `FW1.30, HW 01` (Phoenix Contact, 4): a hardware revision, no version. Before #444 it read
        // as version 1.
        ['/(?<=\d),\s*HW\s*\d+\s*$/', ''],
        // `8.8.6.`, `2023.6.` (Phoenix Contact 4, Trumpf 4, JUMO 2, Endress+Hauser 1, BSI 1): a dot
        // after the last segment.
        ['/(?<=\d)\.(?=[\s|]|$)/', ''],
    ];

    /**
     * Qualifiers after the version, dropped next. The number decides, as in a `vers` constraint
     * (#353): an exclusive upper bound with a qualifier becomes inclusive — `<V1.0.6.S0` lies above
     * 1.0.6, so 1.0.6 itself is affected.
     *
     * @var list<string> the qualifier, as a pattern fragment
     */
    private const array QUALIFIERS = [
        // `FW22 Patch 1`, `<=FW18Patch2`, `<FW22, Patch 2`, `<6.3.0.7 SP 5` (BSI 82, WAGO 11,
        // Pepperl+Fuchs 2): a patch of the named release. Before #444 `FW22 Patch 1` read as
        // version 1. `SP` only after a space — `FL SWITCH 2303-8SP1` is a model.
        '(?:\s*,?\s*Patch|,?\s+SP)\s*\d+(?=[\s|]|$)',
        // `04.07.01 (70)`, `03.10.10(22)` (WAGO 71), Cisco `<10.3(10)` (BSI 26), Phoenix Contact 1:
        // a build or maintenance number.
        '\s*\(\d+\)',
        // `V1.2.1.S1` (WAGO 40), `vers:intdot/<13.0.1.R` (Siemens 5), `10.01.18.R` (SMA 4, BSI 4),
        // `v2.3.0.r5542` (Welotec 2).
        '\.(?:R|r\d+|S\d+)(?=[\s|]|$)',
    ];

    public static function normalise(string $text): string
    {
        foreach (self::REWRITES as [$pattern, $replacement]) {
            $text = (string) preg_replace($pattern, $replacement, $text);
        }
        foreach (self::QUALIFIERS as $qualifier) {
            $text = (string) preg_replace_callback(
                '/(<(?!=)\s*)?(?<![\d.])([vV]?\s*\d+(?:\.\d+)*)'.$qualifier.'/',
                static fn (array $m): string => ('' !== $m[1] ? '<=' : '').$m[2],
                $text,
            );
        }

        return $text;
    }
}
