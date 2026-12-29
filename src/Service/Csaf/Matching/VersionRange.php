<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Service\Csaf\Matching;

/**
 * The set of versions an advisory names as affected, parsed from a CSAF branch name (#134, D5).
 *
 * Accepted shapes, in this order:
 *  1. canonical `vers:<scheme>/<constraint>|<constraint>…` (CSAF 2.0 §3.1.4.2, Siemens,
 *     Schneider); a constraint without comparator is equality;
 *  2. a "vers-like specifier": comparator tokens such as `<7.6.4`, `>= V3.1.6 < V3.1.7`,
 *     `All versions < V3.0.29` (BSI, SICK, Schneider) — joined by `|`, `,`, `and` or whitespace;
 *  3. a single version (`7.6.3`, `core 1.28.3`, `V2.9`) → the prefix interval of that version;
 *  4. `*` or an empty string → ALL versions.
 * Dates (`2026-10-19`) are versions too.
 *
 * The answer is three-valued (#353, after `csaf-rs/vers-like-specifier`): contained, not
 * contained, or undetermined. Undetermined is a range that cannot be read — no version token, a
 * `vers` constraint that does not parse, or prose with range words or several versions and no
 * comparator ("1.6.0 up to 1.21.0"). It is never guessed: fail-open by decision (D5), it matches
 * every inventory version, and `parseFailure` carries the raw text so the reason is visible in the
 * Advisory tab ({@see MatchReason::AdvisoryUnparseable}) and the log.
 *
 * Internally a range is a list of intervals; `vers` allows several disjoint ones
 * (`>=1.0|<1.5|>=2.0|<2.5`). Constraints are sorted by version and paired the way the vers
 * specification prescribes: a lower bound opens an interval, the next upper bound closes it.
 */
final readonly class VersionRange
{
    /** One version token: a date (`2026-10-19`, CISA, #353) or dotted digits. */
    private const string VERSION = '(\d{4}-\d{2}-\d{2}|\d+(?:\.\d+)*)';

    /** Matches one comparator + version token; `V`/`v` prefixes and inner spaces are tolerated. */
    private const string CONSTRAINT_PATTERN = '/(<=|>=|==|!=|<|>|=)\s*[vV]?\s*'.self::VERSION.'/';

    /**
     * One `vers` constraint (#353): the comparator is optional and then means equality. Group 3 is
     * whatever follows the numeric version — a pre-release/build part (`-5620`) or a qualifier
     * Schneider writes after a space (`<=2.9.1.0 FR`, `<16.2 HF003`).
     */
    private const string VERS_CONSTRAINT_PATTERN = '/^(<=|>=|!=|<|>|=)?\s*[vV]?\s*'.self::VERSION.'(.*)$/';

    /** "1.6.0 up to 1.21.0" (SICK): both ends included (#353). */
    private const string PROSE_SPAN_PATTERN = '/^\s*[vV]?'.self::VERSION.'\s+(?:up\s+to|to|through|thru|bis)\s+[vV]?'.self::VERSION.'\s*$/i';

    /** "2.9.8 and prior" / "3.0 and later" (#353). */
    private const string PROSE_OPEN_PATTERN = '/^\s*[vV]?'.self::VERSION.'\s+(?:and|or|&)\s+(prior|earlier|older|below|later|newer|above)\s*$/i';

    /** A `V`-prefixed version word (`V2.9`): the strongest signal when a product name also carries model numbers. */
    private const string PREFIXED_VERSION_PATTERN = '/(?<![A-Za-z0-9.\-])[vV]'.self::VERSION.'(?![A-Za-z0-9.])/';

    /**
     * A bare version word: not glued to a letter/digit/dot/dash/plus/tilde on the left (the parts
     * of a Debian revision such as `6.18.51-revpi0-1+deb12+1` are no versions of their own), not to
     * a letter/digit/dot on the right.
     */
    private const string BARE_VERSION_PATTERN = '/(?<![A-Za-z0-9.\-+~])'.self::VERSION.'(?![A-Za-z0-9.])/';

    /**
     * Words that turn a lone version into a range nobody wrote down as one (#353): "1.6.0 up to
     * 1.21.0" (SICK), "2.9.8 and prior". Not conformant (CSAF 2.0 §3.1.2.3.2, TR-03191 §4.4) — read
     * as unreadable rather than as the one version that happens to come first.
     */
    private const string RANGE_WORDS_PATTERN = '/\b(up\s+to|through|thru|until|prior|earlier|before|later|newer|older|above|below|bis|ab)\b/i';

    /**
     * @param list<array{lower: ComparableVersion|null, lowerInclusive: bool, upper: ComparableVersion|null, upperInclusive: bool}> $intervals empty = every version
     */
    private function __construct(
        public array $intervals,
        public string $raw,
        public ?string $parseFailure,
    ) {
    }

    public static function all(string $raw = '*'): self
    {
        return new self([], $raw, null);
    }

    public static function fromText(?string $text): self
    {
        $raw = trim((string) $text);
        if ('' === $raw || '*' === $raw) {
            return self::all($raw);
        }

        // #444: vendor spellings (`FW11`, `04.07.01 (70)`) first; `raw` keeps the published text.
        $text = VersionNotation::normalise($raw);

        if (1 === preg_match('~^vers:[^/]*/(.*)$~i', $text, $m)) {
            $body = trim($m[1]);
            if ('' === $body || '*' === $body) {
                return self::all($raw);
            }

            return self::fromVers($body, $raw);
        }

        $body = str_replace(['≤', '≥'], ['<=', '>='], $text);

        if (preg_match_all(self::CONSTRAINT_PATTERN, $body, $matches, \PREG_SET_ORDER) > 0) {
            $constraints = [];
            foreach ($matches as $match) {
                $constraints[] = ['op' => $match[1], 'version' => ComparableVersion::fromString($match[2])];
            }
            $intervals = self::pair($constraints);
            if ([] !== $intervals) {
                return new self($intervals, $raw, null);
            }
        }

        // #353: no comparator, but a range in prose. The two unambiguous phrasings are read; any
        // other prose with range words or several versions is unreadable. Taking the first version
        // as a single one turned "1.6.0 up to 1.21.0" into 1.6.0 alone and missed every version in
        // between, silently.
        if (1 === preg_match(self::PROSE_SPAN_PATTERN, $body, $m)) {
            $intervals = self::pair([
                ['op' => '>=', 'version' => ComparableVersion::fromString($m[1])],
                ['op' => '<=', 'version' => ComparableVersion::fromString($m[2])],
            ]);
            if ([] !== $intervals) {
                return new self($intervals, $raw, null);
            }
        }
        if (1 === preg_match(self::PROSE_OPEN_PATTERN, $body, $m)) {
            $downwards = \in_array(strtolower($m[2]), ['prior', 'earlier', 'older', 'below'], true);
            $intervals = self::pair([['op' => $downwards ? '<=' : '>=', 'version' => ComparableVersion::fromString($m[1])]]);
            if ([] !== $intervals) {
                return new self($intervals, $raw, null);
            }
        }
        if (1 === preg_match(self::RANGE_WORDS_PATTERN, $body) || preg_match_all(self::BARE_VERSION_PATTERN, $body) > 1) {
            return new self([], $raw, $raw);
        }

        foreach ([self::PREFIXED_VERSION_PATTERN, self::BARE_VERSION_PATTERN] as $pattern) {
            if (1 === preg_match($pattern, $body, $m)) {
                $version = ComparableVersion::fromString($m[1]);
                if (null !== $version) {
                    return self::single($version, $raw);
                }
            }
        }

        return new self([], $raw, $raw);
    }

    /**
     * The canonical form (CSAF 2.0 §3.1.4.2 → purl `vers`): constraints joined by `|`, each an
     * optional comparator and a version; without a comparator the constraint is equality (#353 —
     * Schneider's `vers:intdot/1.0.0|1.0.1` lists two versions, the shape of the example in the
     * standard). One constraint that does not read makes the whole range unreadable: dropping it
     * would narrow the range silently.
     *
     * The numeric version decides; what follows it is not compared. An exclusive upper bound with
     * such a rest becomes inclusive: `<16.2 HF003` lies above 16.2, so 16.2 itself is affected —
     * read as `<16.2` it was not.
     */
    private static function fromVers(string $body, string $raw): self
    {
        $constraints = [];
        foreach (explode('|', $body) as $part) {
            if (1 !== preg_match(self::VERS_CONSTRAINT_PATTERN, trim($part), $m)) {
                return new self([], $raw, $raw);
            }
            $op = '' !== $m[1] ? $m[1] : '=';
            if ('<' === $op && '' !== trim($m[3])) {
                $op = '<=';
            }
            $constraints[] = ['op' => $op, 'version' => ComparableVersion::fromString($m[2])];
        }
        $intervals = self::pair($constraints);

        return [] === $intervals ? new self([], $raw, $raw) : new self($intervals, $raw, null);
    }

    /**
     * A single stated version, read as its prefix interval: advisory `7.6.3` meets inventory
     * `7.6` and inventory `7.6.3`, but not `7.6.4`.
     */
    public static function single(ComparableVersion $version, ?string $raw = null): self
    {
        return new self([[
            'lower' => $version,
            'lowerInclusive' => true,
            'upper' => $version->prefixUpperBound(),
            'upperInclusive' => false,
        ]], $raw ?? (string) $version, null);
    }

    /**
     * @param list<array{op: string, version: ComparableVersion|null}> $constraints
     *
     * @return list<array{lower: ComparableVersion|null, lowerInclusive: bool, upper: ComparableVersion|null, upperInclusive: bool}>
     */
    private static function pair(array $constraints): array
    {
        $usable = array_values(array_filter($constraints, static fn (array $c) => null !== $c['version'] && '!=' !== $c['op']));
        usort($usable, static fn (array $a, array $b) => $a['version']->compareTo($b['version']));

        $intervals = [];
        $open = null;
        foreach ($usable as $c) {
            /** @var ComparableVersion $v */
            $v = $c['version'];
            switch ($c['op']) {
                case '>':
                case '>=':
                    if (null !== $open) {
                        $intervals[] = ['lower' => $open['version'], 'lowerInclusive' => '>=' === $open['op'], 'upper' => null, 'upperInclusive' => false];
                    }
                    $open = $c;
                    break;
                case '<':
                case '<=':
                    $intervals[] = [
                        'lower' => $open['version'] ?? null,
                        'lowerInclusive' => null !== $open && '>=' === $open['op'],
                        'upper' => $v,
                        'upperInclusive' => '<=' === $c['op'],
                    ];
                    $open = null;
                    break;
                default: // '=' / '=='
                    $intervals[] = ['lower' => $v, 'lowerInclusive' => true, 'upper' => $v->prefixUpperBound(), 'upperInclusive' => false];
            }
        }
        if (null !== $open) {
            $intervals[] = ['lower' => $open['version'], 'lowerInclusive' => '>=' === $open['op'], 'upper' => null, 'upperInclusive' => false];
        }

        return $intervals;
    }

    /**
     * True when every version is covered — either stated so (`*`) or because nothing could be
     * read (see {@see $parseFailure}).
     */
    public function isUnbounded(): bool
    {
        return [] === $this->intervals;
    }

    /**
     * Does the inventory's prefix interval overlap any interval of this range?
     *
     * Inventory `7.6` is [7.6, 7.7). Advisory `<7.6.4` is (-∞, 7.6.4): they overlap → affected.
     * Advisory `<=1.4` is (-∞, 1.5): inventory 1.4.2 is affected.
     * Advisory `<7.4.9` does not reach 7.6 → not affected. Inventory `7.6.5` is [7.6.5, 7.6.6)
     * and lies past `<7.6.4` → not affected.
     */
    public function intersects(ComparableVersion $inventory): bool
    {
        if ([] === $this->intervals) {
            return true;
        }
        $invLower = $inventory;
        $invUpper = $inventory->prefixUpperBound(); // exclusive

        foreach ($this->intervals as $interval) {
            // The advisory's lower bound must lie below the inventory's exclusive upper bound.
            if (null !== $interval['lower'] && $interval['lower']->compareTo($invUpper) >= 0) {
                continue;
            }
            // The advisory's upper bound must lie above the inventory's lower bound. An inclusive
            // bound covers its prefix interval (#353): `<=1.4` reaches 1.4.2, just as a stated
            // `1.4` (single()) and `=1.4` do — the precision of the bound is the vendor's, and
            // reading it as 1.4.0 would miss every patch release of the named line.
            if (null !== $interval['upper']) {
                $upper = $interval['upperInclusive'] ? $interval['upper']->prefixUpperBound() : $interval['upper'];
                if ($upper->compareTo($invLower) <= 0) {
                    continue;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * Is the range exactly one stated version equal to the inventory version (segment for segment)?
     */
    public function isExactly(ComparableVersion $inventory): bool
    {
        if (1 !== \count($this->intervals)) {
            return false;
        }
        $i = $this->intervals[0];

        return null !== $i['lower'] && null !== $i['upper']
            && $i['lowerInclusive'] && !$i['upperInclusive']
            && $i['lower']->equals($inventory)
            && $i['upper']->equals($inventory->prefixUpperBound());
    }

    /**
     * The smallest version the advisory reports as no longer affected, if the range has an
     * exclusive upper bound: `<7.6.4` → 7.6.4. Feeds the "fixed from …" note. Null for inclusive
     * upper bounds (`<=2026.1.0` says nothing about what is fixed) and open ranges.
     */
    public function fixedFrom(): ?ComparableVersion
    {
        $best = null;
        foreach ($this->intervals as $interval) {
            if (null === $interval['upper'] || $interval['upperInclusive']) {
                continue;
            }
            if (null === $best || $interval['upper']->compareTo($best) > 0) {
                $best = $interval['upper'];
            }
        }

        return $best;
    }

    /**
     * Human-readable form for logs, the Advisory tab and the recheck report.
     */
    public function describe(): string
    {
        if (null !== $this->parseFailure) {
            return \sprintf('all versions (unreadable: "%s")', $this->parseFailure);
        }
        if ([] === $this->intervals) {
            return 'all versions';
        }
        $parts = [];
        foreach ($this->intervals as $i) {
            $bits = [];
            if (null !== $i['lower']) {
                $bits[] = ($i['lowerInclusive'] ? '>=' : '>').$i['lower'];
            }
            if (null !== $i['upper']) {
                $bits[] = ($i['upperInclusive'] ? '<=' : '<').$i['upper'];
            }
            $parts[] = implode(' ', $bits);
        }

        return implode(' | ', $parts);
    }
}
