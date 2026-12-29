<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Tests\Unit\Service\Csaf\Matching;

use App\Service\Csaf\Matching\KeyNormaliser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class KeyNormaliserTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function normalisations(): iterable
    {
        yield 'already a key' => ['fortinet', 'fortinet'];
        yield 'branch name with company suffix' => ['SICK AG', 'sick_ag'];
        yield 'two words' => ['Red Hat', 'red_hat'];
        yield 'CPE 2.3 escape' => ['\\.net_framework', 'net_framework'];
        yield 'umlauts written out (#445)' => ['Müller & Söhne GmbH', 'mueller_soehne_gmbh'];
        yield 'capital umlaut and sharp s (#445)' => ['ÖLFLUSS', 'oelfluss'];
        yield 'other diacritics to the base letter (#445)' => ['Société Générale', 'societe_generale'];
        yield 'leading and trailing junk' => ['  --OPNsense--  ', 'opnsense'];
        yield 'empty' => ['', ''];
    }

    #[DataProvider('normalisations')]
    public function testNormalise(string $input, string $expected): void
    {
        self::assertSame($expected, KeyNormaliser::normalise($input));
    }

    /**
     * Vendor names as CERT@VDE, CISA and BSI publish them (#445, measured 2026-12-28).
     *
     * @return iterable<string, array{string, string}>
     */
    public static function vendorNormalisations(): iterable
    {
        yield 'WAGO GmbH & Co. KG' => ['WAGO GmbH & Co. KG', 'wago'];
        yield 'Phoenix Contact GmbH & Co. KG' => ['Phoenix Contact GmbH & Co. KG', 'phoenix_contact'];
        yield 'Trumpf SE + Co. KG' => ['Trumpf SE + Co. KG', 'trumpf'];
        yield 'Pepperl+Fuchs SE' => ['Pepperl+Fuchs SE', 'pepperl_fuchs'];
        yield 'Lantronix, Inc.' => ['Lantronix, Inc.', 'lantronix'];
        yield 'SICK AG' => ['SICK AG', 'sick'];
        yield 'Weidmüller Interface GmbH & Co. KG' => ['Weidmüller Interface GmbH & Co. KG', 'weidmueller_interface'];
        yield 'a legal form inside the name stays' => ['AG Software Systems', 'ag_software_systems'];
        yield 'not a legal form' => ['Beckhoff Automation', 'beckhoff_automation'];
        yield 'nothing but a legal form stays' => ['AG', 'ag'];
        yield 'Fr. Sauter AG keeps its prefix' => ['Fr. Sauter AG', 'fr_sauter'];
    }

    #[DataProvider('vendorNormalisations')]
    public function testNormaliseVendorCutsTheTrailingLegalForm(string $input, string $expected): void
    {
        self::assertSame($expected, KeyNormaliser::normaliseVendor($input));
    }

    public function testVendorEqualsIgnoresTheLegalFormButEqualsDoesNot(): void
    {
        self::assertTrue(KeyNormaliser::vendorEquals('wago', 'WAGO GmbH & Co. KG'));
        self::assertTrue(KeyNormaliser::vendorEquals('codesys_gmbh', 'CODESYS'));
        self::assertTrue(KeyNormaliser::vendorEquals('Weidmüller', 'weidmueller'));
        self::assertFalse(KeyNormaliser::vendorEquals('beckhoff', 'Beckhoff Automation'), 'only legal forms are cut');
        self::assertFalse(KeyNormaliser::equals('Solar SE', 'solar'), 'products keep their legal-form-like words');
        self::assertFalse(KeyNormaliser::vendorEquals('', 'GmbH'));
    }

    public function testPairsEqualBefore445StayEqual(): void
    {
        // A token stored by an import before #445 (`csafSources[].affected[]`, read by the recheck)
        // against today's inventory spelling.
        self::assertTrue(KeyNormaliser::vendorEquals('weidm_ller_interface_gmbh_co_kg', 'Weidmüller Interface'));
        self::assertTrue(KeyNormaliser::equals('m_ller_s_hne', 'Müller & Söhne'));
    }

    public function testVendorNearMissSkipsLegalFormVariants(): void
    {
        self::assertFalse(KeyNormaliser::vendorContainsEitherWay('wago', 'WAGO GmbH & Co. KG'), 'equal vendors are a match, not a near-miss');
        self::assertTrue(KeyNormaliser::vendorContainsEitherWay('beckhoff', 'Beckhoff Automation GmbH & Co. KG'));
        self::assertTrue(KeyNormaliser::containsEitherWay('sick', 'SICK AG'), 'products: still a near-miss');
    }

    public function testEqualsIgnoresSpellingButNotContent(): void
    {
        self::assertTrue(KeyNormaliser::equals('Fortinet', 'fortinet'));
        self::assertTrue(KeyNormaliser::equals('Open Source', 'open_source'));
        self::assertFalse(KeyNormaliser::equals('fortinet', 'fortinet_net'), 'containment is not equality');
        self::assertFalse(KeyNormaliser::equals('', ''), 'empty never matches — a missing key must not pair with a missing name');
    }

    public function testContainsEitherWayFlagsAliasCandidatesOnly(): void
    {
        self::assertTrue(KeyNormaliser::containsEitherWay('sick', 'SICK AG'));
        self::assertTrue(KeyNormaliser::containsEitherWay('SICK AG', 'sick'));
        self::assertTrue(KeyNormaliser::containsEitherWay('fortinet_net', 'fortinet'));
        self::assertFalse(KeyNormaliser::containsEitherWay('sick', 'sick'), 'equal tokens are a match, not a near-miss');
        self::assertFalse(KeyNormaliser::containsEitherWay('sick', 'sickle'), 'a substring inside a word is not a word match');
        self::assertFalse(KeyNormaliser::containsEitherWay('', 'sick'));
    }
}
