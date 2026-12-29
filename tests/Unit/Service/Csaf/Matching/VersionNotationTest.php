<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Tests\Unit\Service\Csaf\Matching;

use App\Service\Csaf\Matching\VersionNotation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VersionNotationTest extends TestCase
{
    /**
     * Branch names as the providers publish them (#444, measured 2026-12-28).
     *
     * @return iterable<string, array{string, string}>
     */
    public static function rewrites(): iterable
    {
        yield 'WAGO FW span' => ['FW16<=FW22', '>=16 <=22'];
        yield 'WAGO FW span with an exclusive end' => ['FW16<FW22', '>=16 <=22'];
        yield 'WAGO FW version' => ['FW11', '11'];
        yield 'WAGO FW bound' => ['<=FW10', '<=10'];
        yield 'Phoenix Contact FW with a space' => ['vers:generic/<=FW 25', 'vers:generic/<=25'];
        yield 'FW in a vers list' => ['vers:generic/>=FW1.0.0|<FW1.9.1', 'vers:generic/>=1.0.0|<1.9.1'];
        yield 'FW in lower case' => ['fw 11', '11'];
        yield 'WAGO firmware line in brackets stays' => ['01.04.07(FW4 Basic Controller)', '01.04.07(FW4 Basic Controller)'];
        yield 'WAGO patch' => ['FW22 Patch 1', '22'];
        yield 'WAGO patch glued' => ['<=FW18Patch2', '<=18'];
        yield 'WAGO patch after a comma under <' => ['<FW22, Patch 2', '<=22'];
        yield 'BSI service pack under <' => ['<6.3.0.7 SP 5', '<=6.3.0.7'];
        yield 'Phoenix Contact hardware revision' => ['FW1.30, HW 01', '1.30'];
        yield 'WAGO build number' => ['04.07.01 (70)', '04.07.01'];
        yield 'WAGO build number glued' => ['03.10.10(22)', '03.10.10'];
        yield 'WAGO build number under < in vers' => ['vers:semver/>=1.0.0|<4.10.0 (70)', 'vers:semver/>=1.0.0|<=4.10.0'];
        yield 'SMA .R' => ['10.01.18.R', '10.01.18'];
        yield 'WAGO .S1' => ['V1.2.1.S1', 'V1.2.1'];
        yield 'WAGO .S0 under < in vers' => ['vers:generic/<V1.0.6.S0', 'vers:generic/<=V1.0.6'];
        yield 'Welotec .r' => ['v2.3.0.r5542', 'v2.3.0'];
        yield 'Phoenix Contact trailing dot' => ['8.8.6.', '8.8.6'];
        yield '<= keeps its comparator' => ['<=04.07.01 (70)', '<=04.07.01'];
    }

    #[DataProvider('rewrites')]
    public function testRewritesTheMeasuredSpellings(string $text, string $expected): void
    {
        self::assertSame($expected, VersionNotation::normalise($text));
    }

    /**
     * Spellings without evidence of their meaning, and the ordinary ones, stay as they are.
     *
     * @return iterable<string, array{string}>
     */
    public static function untouched(): iterable
    {
        yield 'plain' => ['7.6.3'];
        yield 'vers' => ['vers:intdot/>=3.1.6|<3.1.7'];
        yield 'V prefix' => ['V2.9'];
        yield 'underscores' => ['V6_00_07'];
        yield 'letter glued to the version' => ['7.10a'];
        yield 'F is no firmware prefix' => ['<= F10017'];
        yield 'model number with SP' => ['FL SWITCH 2303-8SP1'];
        yield 'FW inside a word' => ['SFW11'];
    }

    #[DataProvider('untouched')]
    public function testLeavesOtherSpellingsAlone(string $text): void
    {
        self::assertSame($text, VersionNotation::normalise($text));
    }

    #[DataProvider('rewrites')]
    public function testIsIdempotent(string $text, string $expected): void
    {
        self::assertSame($expected, VersionNotation::normalise(VersionNotation::normalise($text)));
    }
}
