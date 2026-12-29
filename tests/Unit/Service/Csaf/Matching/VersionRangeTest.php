<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Tests\Unit\Service\Csaf\Matching;

use App\Service\Csaf\Matching\ComparableVersion;
use App\Service\Csaf\Matching\VersionRange;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VersionRangeTest extends TestCase
{
    /**
     * Real strings as the providers publish them (measured 2026-09-11), plus the inventory
     * versions they must and must not meet.
     *
     * @return iterable<string, array{string, string, bool}>
     */
    public static function intersections(): iterable
    {
        // BSI vers-like, WID-SEC-W-2026-1492 — the case that motivated the redesign (F1).
        yield 'BSI <7.6.4 meets 7.6 (major/minor inventory, D1)' => ['<7.6.4', '7.6', true];
        yield 'BSI <7.6.4 meets 7.6.3' => ['<7.6.4', '7.6.3', true];
        yield 'BSI <7.6.4 does not meet 7.6.5' => ['<7.6.4', '7.6.5', false];
        yield 'BSI <7.6.4 does not meet 7.6.4 itself' => ['<7.6.4', '7.6.4', false];
        yield 'BSI <7.4.9 does not meet 7.6' => ['<7.4.9', '7.6', false];
        yield 'BSI <7.4.9 meets 7 (major-only inventory)' => ['<7.4.9', '7', true];
        yield 'BSI <=7.6.4 meets 7.6.4' => ['<=7.6.4', '7.6.4', true];
        // BSI with a leading component token (GStreamer).
        yield 'BSI "core <1.28.3" meets 1.28' => ['core <1.28.3', '1.28', true];
        yield 'BSI "core <1.28.3" does not meet 1.28.3' => ['core <1.28.3', '1.28.3', false];
        // SICK sca-2026-0013.
        yield 'SICK <=2026.1.0 meets 2026.1.0' => ['<=2026.1.0', '2026.1.0', true];
        yield 'SICK <=2026.1.0 meets 2026' => ['<=2026.1.0', '2026', true];
        yield 'SICK <=2026.1.0 does not meet 2026.1.1' => ['<=2026.1.0', '2026.1.1', false];
        // Siemens canonical vers, SSA-019113.
        yield 'Siemens vers:intdot/>=3.1.6|<3.1.7 meets 3.1.6' => ['vers:intdot/>=3.1.6|<3.1.7', '3.1.6', true];
        yield 'Siemens vers:intdot/>=3.1.6|<3.1.7 meets 3.1 (prefix)' => ['vers:intdot/>=3.1.6|<3.1.7', '3.1', true];
        yield 'Siemens vers:intdot/>=3.1.6|<3.1.7 does not meet 3.1.5' => ['vers:intdot/>=3.1.6|<3.1.7', '3.1.5', false];
        yield 'Siemens vers:intdot/>=3.1.6|<3.1.7 does not meet 3.1.7' => ['vers:intdot/>=3.1.6|<3.1.7', '3.1.7', false];
        yield 'Siemens vers:intdot/>=3.1.6 (open) meets 4.0' => ['vers:intdot/>=3.1.6', '4.0', true];
        yield 'Siemens vers:intdot/>=3.1.6 (open) does not meet 2.9' => ['vers:intdot/>=3.1.6', '2.9', false];
        // Siemens-style prose ranges.
        yield 'Siemens "All versions < V3.0.29" meets 3.0.28' => ['All versions < V3.0.29', '3.0.28', true];
        yield 'Siemens "All versions < V3.0.29" does not meet 3.0.29' => ['All versions < V3.0.29', '3.0.29', false];
        yield 'Siemens ">= V3.1.6 < V3.1.7" with spaces meets 3.1.6' => ['>= V3.1.6 < V3.1.7', '3.1.6', true];
        // Disjoint vers intervals.
        yield 'disjoint vers meets the second interval' => ['vers:intdot/>=1.0|<1.5|>=2.0|<2.5', '2.2', true];
        yield 'disjoint vers misses the gap' => ['vers:intdot/>=1.0|<1.5|>=2.0|<2.5', '1.7', false];
        // Single versions (product_version leaves).
        yield 'single 7.6.3 meets inventory 7.6 (D1)' => ['7.6.3', '7.6', true];
        yield 'single 7.6.3 meets inventory 7.6.3' => ['7.6.3', '7.6.3', true];
        yield 'single 7.6.3 does not meet 7.6.4' => ['7.6.3', '7.6.4', false];
        yield 'single "V2.9" meets 2.9.1' => ['V2.9', '2.9.1', true];
        yield 'single with word prefix "core 1.28.3"' => ['core 1.28.3', '1.28', true];
        yield 'model number is not a version' => ['SIMATIC S7-1500 CPU 1518 V2.9', '2.9', true];
        // #353, measured 2026-11-30.
        yield 'Schneider vers equality list meets its second version' => ['vers:intdot/1.0.0|1.0.1', '1.0.1', true];
        yield 'Schneider vers equality list misses a third version' => ['vers:intdot/1.0.0|1.0.1', '1.0.2', false];
        yield 'Schneider vers qualifier "<=2.9.1.0 FR" reads the number' => ['vers:generic/<=2.9.1.0 FR', '2.9.1.0', true];
        yield 'Schneider "<16.2 HF003" meets 16.2 itself' => ['vers:generic/<16.2 HF003', '16.2', true];
        yield 'Schneider "<16.2 HF003" does not meet 16.3' => ['vers:generic/<16.2 HF003', '16.3', false];
        yield 'KUNBUS Debian revision reads the upstream version' => ['6.18.51-revpi0-1+deb12+1', '6.18.51', true];
        yield 'SICK "1.6.0 up to 1.21.0" meets 1.10.0' => ['1.6.0 up to 1.21.0', '1.10.0', true];
        yield 'SICK "1.6.0 up to 1.21.0" meets its upper end' => ['1.6.0 up to 1.21.0', '1.21.0', true];
        yield 'SICK "1.6.0 up to 1.21.0" does not meet 1.22.0' => ['1.6.0 up to 1.21.0', '1.22.0', false];
        yield 'SICK "<=1.4" meets 1.4.2 (bound at its own precision)' => ['<=1.4', '1.4.2', true];
        yield 'SICK "<=1.4" does not meet 1.5' => ['<=1.4', '1.5', false];
        yield '"2.9.8 and prior" meets 2.9.0' => ['2.9.8 and prior', '2.9.0', true];
        yield '"2.9.8 and prior" does not meet 3.0' => ['2.9.8 and prior', '3.0', false];
        yield 'CISA date "<2026-10-19" meets an earlier date' => ['<2026-10-19', '2026-05-01', true];
        yield 'CISA date "<2026-10-19" does not meet a later date' => ['<2026-10-19', '2027-01-01', false];
        yield 'CISA "<=V6.80" meets 6.80.2' => ['<=V6.80', '6.80.2', true];
        // #444, CERT@VDE measured 2026-12-28: vendor spellings rewritten by VersionNotation.
        yield 'WAGO "<=FW10" meets inventory FW10' => ['<=FW10', 'FW10', true];
        yield 'WAGO "<=FW10" does not meet inventory FW11' => ['<=FW10', 'FW11', false];
        yield 'WAGO "FW16<=FW22" meets FW22' => ['FW16<=FW22', 'FW22', true];
        yield 'WAGO "FW16<=FW22" does not meet FW15' => ['FW16<=FW22', 'FW15', false];
        yield 'WAGO "FW16<FW22" meets FW22 (fix announced for a later update)' => ['FW16<FW22', '22', true];
        yield 'WAGO "04.07.01 (70)" meets 4.7.1' => ['04.07.01 (70)', '4.7.1', true];
        yield 'WAGO "04.07.01 (70)" does not meet 4.7.2' => ['04.07.01 (70)', '4.7.2', false];
        yield 'WAGO "<03.10.11 (70)" meets 3.10.11 itself' => ['<03.10.11 (70)', '3.10.11', true];
        yield 'WAGO "<03.10.11 (70)" does not meet 3.10.12' => ['<03.10.11 (70)', '3.10.12', false];
        yield 'WAGO "FW22 Patch 1" meets FW22, not version 1' => ['FW22 Patch 1', '22', true];
        yield 'WAGO "FW22 Patch 1" does not meet 1' => ['FW22 Patch 1', '1', false];
        yield 'WAGO vers "<V1.0.6.S0" still meets 1.0.6' => ['vers:generic/<V1.0.6.S0', '1.0.6', true];
        yield 'SMA "10.01.18.R" meets 10.1.18' => ['10.01.18.R', '10.1.18', true];
        yield 'Phoenix Contact "8.8.6." meets 8.8.6' => ['8.8.6.', '8.8.6', true];
        yield 'Phoenix Contact "8.8.6." does not meet 8.8.7' => ['8.8.6.', '8.8.7', false];
        yield 'Phoenix Contact "FW1.30, HW 05" meets 1.30' => ['FW1.30, HW 05', '1.30', true];
        yield 'Phoenix Contact "FW1.30, HW 05" does not meet version 5' => ['FW1.30, HW 05', '5', false];
        yield 'Phoenix Contact "<FW 1.7.3" meets 1.7.2' => ['<FW 1.7.3', '1.7.2', true];
        yield 'Phoenix Contact "<FW 1.7.3" does not meet 1.7.3' => ['<FW 1.7.3', '1.7.3', false];
        yield 'WAGO "01.04.07(FW4 Basic Controller)" still reads 1.4.7' => ['01.04.07(FW4 Basic Controller)', '1.4.7', true];
        // Unbounded.
        yield 'star meets everything' => ['*', '9.9', true];
        yield 'empty meets everything' => ['', '9.9', true];
        yield 'vers star meets everything' => ['vers:intdot/*', '1.0', true];
        yield 'garbage is fail-open' => ['latest firmware', '1.0', true];
    }

    #[DataProvider('intersections')]
    public function testIntersects(string $rangeText, string $inventory, bool $expected): void
    {
        $inv = ComparableVersion::fromString($inventory);
        self::assertNotNull($inv);
        self::assertSame($expected, VersionRange::fromText($rangeText)->intersects($inv), $rangeText.' vs '.$inventory);
    }

    public function testUnreadableTextIsFailOpenAndKeepsTheRawText(): void
    {
        $range = VersionRange::fromText('latest firmware');
        self::assertTrue($range->isUnbounded());
        self::assertSame('latest firmware', $range->parseFailure);
        self::assertStringContainsString('unreadable', $range->describe());
    }

    /**
     * #353: prose that is not one of the two readable phrasings is never guessed.
     *
     * @return iterable<string, array{string}>
     */
    public static function undetermined(): iterable
    {
        yield 'KUNBUS "Bookworm <= (03/2026)"' => ['Bookworm <= (03/2026)'];
        yield 'two versions without comparator' => ['1.2 and 1.4'];
        yield 'range word with one version' => ['versions before 3.1'];
        yield 'vers constraint without a version' => ['vers:generic/<=latest'];
        yield 'WAGO underscores (#444: no evidence of their reading)' => ['V6_00_07'];
        yield 'Endress+Hauser F number (#444)' => ['<= F10017'];
    }

    #[DataProvider('undetermined')]
    public function testProseRangesAreUndeterminedNotGuessed(string $rangeText): void
    {
        $range = VersionRange::fromText($rangeText);

        self::assertSame($rangeText, $range->parseFailure);
        self::assertTrue($range->isUnbounded(), 'Undetermined is fail-open (D5).');
    }

    public function testStatedWildcardIsNotAParseFailure(): void
    {
        self::assertNull(VersionRange::fromText('*')->parseFailure);
        self::assertNull(VersionRange::fromText('')->parseFailure);
        self::assertNull(VersionRange::fromText('vers:intdot/*')->parseFailure);
    }

    public function testDescribeRendersBounds(): void
    {
        self::assertSame('<7.6.4', VersionRange::fromText('<7.6.4')->describe());
        self::assertSame('>=3.1.6 <3.1.7', VersionRange::fromText('vers:intdot/>=3.1.6|<3.1.7')->describe());
        self::assertSame('>=7.6.3 <7.6.4', VersionRange::fromText('7.6.3')->describe());
        self::assertSame('all versions', VersionRange::fromText('*')->describe());
    }

    public function testFixedFromIsTheExclusiveUpperBoundOnly(): void
    {
        self::assertSame('7.6.4', (string) VersionRange::fromText('<7.6.4')->fixedFrom());
        self::assertSame('3.1.7', (string) VersionRange::fromText('vers:intdot/>=3.1.6|<3.1.7')->fixedFrom());
        self::assertNull(VersionRange::fromText('<=2026.1.0')->fixedFrom(), 'an inclusive bound says nothing about the fix');
        self::assertNull(VersionRange::fromText('>=3.1.6')->fixedFrom());
        self::assertNull(VersionRange::fromText('*')->fixedFrom());
    }

    public function testIsExactlyRequiresSegmentEquality(): void
    {
        $inv763 = ComparableVersion::fromString('7.6.3');
        $inv76 = ComparableVersion::fromString('7.6');
        self::assertNotNull($inv763);
        self::assertNotNull($inv76);
        self::assertTrue(VersionRange::fromText('7.6.3')->isExactly($inv763));
        self::assertFalse(VersionRange::fromText('7.6.3')->isExactly($inv76));
        self::assertFalse(VersionRange::fromText('<7.6.4')->isExactly($inv763));
    }
}
