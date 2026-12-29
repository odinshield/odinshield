<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Export;

/**
 * CSV for spreadsheets: semicolon-separated, UTF-8 with BOM, every cell neutralised against
 * formula injection. Shared by the audit export (#64) and the vulnerability list export (#387).
 */
final class SafeCsv
{
    private const string DELIMITER = ';';

    /** Excel only recognises UTF-8 in a CSV when the file starts with a byte-order mark. */
    public const string BOM = "\u{FEFF}";

    /**
     * @param resource     $handle
     * @param list<string> $row
     */
    public static function put($handle, array $row): void
    {
        fputcsv($handle, array_map(self::neutralise(...), $row), self::DELIMITER, '"', '');
    }

    /**
     * SEC-017: A cell starting with `=`, `+`, `-` or `@` is a formula to a spreadsheet, and the
     * exported text is attacker-influenced (advisory titles, product names). Prefix those with an
     * apostrophe so the value is shown, never evaluated. OWASP adds a leading TAB and CR (#194);
     * and since some spreadsheets trim leading whitespace before parsing, a formula character
     * behind blanks or line breaks counts as well.
     */
    public static function neutralise(string $value): string
    {
        if ('' === $value) {
            return $value;
        }

        $firstVisible = ltrim($value, " \t\r\n");
        $triggers = str_contains("=+-@\t\r", $value[0])
            || ('' !== $firstVisible && str_contains('=+-@', $firstVisible[0]));

        return $triggers ? "'".$value : $value;
    }
}
