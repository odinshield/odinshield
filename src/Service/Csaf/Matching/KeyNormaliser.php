<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Service\Csaf\Matching;

/**
 * Normalises identity tokens so that the inventory's `vendorKey`/`productKey`, CPE vendor/product
 * components and free-text CSAF branch names ("SICK AG", "Open Source") can be compared for
 * equality (#134, D7).
 *
 * Rule: lowercase, German umlauts written out (`ü` → `ue`, `ß` → `ss`) and other diacritics reduced
 * to their base letter (#445), every run of non-alphanumerics becomes a single `_`, leading/trailing
 * `_` trimmed. "Weidmüller" → `weidmueller`, "Red Hat" → `red_hat`, `cpe:2.3` escape `\.net` → `net`.
 *
 * Vendors additionally lose a trailing legal form (#445): "WAGO GmbH & Co. KG" → `wago`, "SICK AG"
 * → `sick`. Products keep it — a product "… SE" is a product name. Measured 2026-12-28 over the
 * vendor names of 4.683 documents (CERT@VDE, BSI, CISA, Siemens, Schneider, SICK, ABB, KUNBUS,
 * Nozomi): 16 pairs collapse, each the same vendor (`wago`/`wago_gmbh_co_kg`,
 * `codesys`/`codesys_gmbh`, `lantronix`/`lantronix_inc` …), no two different vendors.
 *
 * Nothing stores a token in this form; both sides are normalised when compared. A pair equal under
 * the rule before #445 stays equal ({@see legacy()}): an alias written `weidm_ller` as a workaround
 * keeps matching, so the change only adds matches.
 */
final class KeyNormaliser
{
    /**
     * Legal forms cut from the end of a vendor key, as whole `_` words, repeatedly
     * (`gmbh_co_kg`). List from #445, checked against the measured vendor names.
     */
    private const array LEGAL_FORMS = [
        'gmbh', 'co', 'kg', 'ag', 'se', 'kgaa', 'mbh', 'ug', 'inc', 'ltd', 'llc', 'corp', 'corporation',
        'sa', 'sas', 'spa', 'bv', 'nv', 'ab', 'oy', 'as',
    ];

    private const array UMLAUTS = ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss'];

    private static ?\Transliterator $latin = null;

    public static function normalise(string $value): string
    {
        $lower = mb_strtolower(trim($value));
        if (1 === preg_match('/[^\x00-\x7F]/', $lower)) {
            $lower = strtr($lower, self::UMLAUTS);
            self::$latin ??= \Transliterator::create('Any-Latin; Latin-ASCII');
            $lower = (string) self::$latin?->transliterate($lower);
        }
        $collapsed = (string) preg_replace('/[^a-z0-9]+/', '_', $lower);

        return trim($collapsed, '_');
    }

    /**
     * {@see normalise()} plus the trailing legal form cut off; a key that would become empty stays
     * as it is (a vendor called "AG").
     */
    public static function normaliseVendor(string $value): string
    {
        return self::withoutLegalForm(self::normalise($value));
    }

    /**
     * Equality after normalisation. Empty strings never match anything — a missing key must not
     * pair with a missing branch name.
     */
    public static function equals(string $a, string $b): bool
    {
        return self::same(self::normalise($a), self::normalise($b)) || self::same(self::legacy($a), self::legacy($b));
    }

    /**
     * Equality of two vendor keys: legal forms do not count.
     */
    public static function vendorEquals(string $a, string $b): bool
    {
        return self::same(self::normaliseVendor($a), self::normaliseVendor($b))
            || self::same(self::withoutLegalForm(self::legacy($a)), self::withoutLegalForm(self::legacy($b)));
    }

    /**
     * Near-miss detection for the alias log (D7): one normalised token contains the other as a
     * whole `_`-delimited word sequence ("sick" ⊂ "sick_ag"). Deliberately NOT used for matching —
     * only for a notice that suggests an alias.
     */
    public static function containsEitherWay(string $a, string $b): bool
    {
        return !self::equals($a, $b) && self::contains(self::normalise($a), self::normalise($b));
    }

    /**
     * {@see containsEitherWay()} for vendor keys: "wago" and "WAGO GmbH & Co. KG" are equal, no
     * near-miss; "beckhoff" and "Beckhoff Automation" still are one.
     */
    public static function vendorContainsEitherWay(string $a, string $b): bool
    {
        return !self::vendorEquals($a, $b) && self::contains(self::normaliseVendor($a), self::normaliseVendor($b));
    }

    /**
     * The rule before #445: `[^a-z0-9]` after lowercasing, so `ü` was a separator (`weidm_ller`).
     */
    private static function legacy(string $value): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '_', mb_strtolower(trim($value))), '_');
    }

    private static function withoutLegalForm(string $normalised): string
    {
        $words = explode('_', $normalised);
        while (\count($words) > 1 && \in_array($words[\count($words) - 1], self::LEGAL_FORMS, true)) {
            array_pop($words);
        }

        return implode('_', $words);
    }

    private static function same(string $na, string $nb): bool
    {
        return '' !== $na && $na === $nb;
    }

    private static function contains(string $na, string $nb): bool
    {
        if ('' === $na || '' === $nb || $na === $nb) {
            return false;
        }
        [$short, $long] = \strlen($na) <= \strlen($nb) ? [$na, $nb] : [$nb, $na];

        return 1 === preg_match('/(^|_)'.preg_quote($short, '/').'(_|$)/', $long);
    }
}
