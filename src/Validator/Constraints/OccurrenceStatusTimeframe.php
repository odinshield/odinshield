<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Validator\Constraints;

use Symfony\Component\Validator\Constraint;

/**
 * #386: a risk acceptance needs "valid until" and a reason, a deferral needs "deferred until".
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class OccurrenceStatusTimeframe extends Constraint
{
    public string $acceptedUntilMessage = 'vulnerability.occurrence.status_until.required_accepted';
    public string $deferredUntilMessage = 'vulnerability.occurrence.status_until.required_deferred';
    public string $reasonMessage = 'vulnerability.occurrence.status_reason.required';

    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }
}
