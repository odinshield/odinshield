<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Enum;

/**
 * State of a "possibly no more security updates" hint at a software (#415).
 *
 * - Open: the import found it, nobody has looked at it yet
 * - Confirmed: a human set the end-of-security-updates date on the software
 * - Dismissed: a human decided it does not apply (with a reason); the import never reopens it
 */
enum SoftwareEolHintStatus: string
{
    case Open = 'open';
    case Confirmed = 'confirmed';
    case Dismissed = 'dismissed';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Open',
            self::Confirmed => 'Confirmed',
            self::Dismissed => 'Dismissed',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Open => 'warning',
            self::Confirmed => 'success',
            self::Dismissed => 'secondary',
        };
    }
}
