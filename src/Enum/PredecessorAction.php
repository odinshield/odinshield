<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Enum;

/**
 * Lifecycle action applied to the predecessor `Software` row when a successor
 * is created. See PLAN §3 step 4.
 *
 * There is deliberately no "Mark EOL" (#390): `Software.eolDate` is the vendor's end of security
 * updates, and replacing a version in-house does not end them.
 */
enum PredecessorAction: string
{
    case Active = 'active';
    case Inactive = 'inactive';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Keep active',
            self::Inactive => 'Mark inactive',
        };
    }
}
