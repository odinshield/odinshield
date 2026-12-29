<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Validator\Constraints;

use App\Entity\VulnerabilityOccurrence;
use App\Enum\VulnerabilityStatus;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

class OccurrenceStatusTimeframeValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof OccurrenceStatusTimeframe) {
            throw new UnexpectedTypeException($constraint, OccurrenceStatusTimeframe::class);
        }

        if (!$value instanceof VulnerabilityOccurrence) {
            throw new UnexpectedTypeException($value, VulnerabilityOccurrence::class);
        }

        $status = $value->getStatus();

        if ($status->requiresStatusUntil() && null === $value->getStatusUntil()) {
            $this->context->buildViolation(VulnerabilityStatus::Accepted === $status ? $constraint->acceptedUntilMessage : $constraint->deferredUntilMessage)
                ->atPath('statusUntil')
                ->addViolation();
        }

        if ($status->requiresStatusReason() && '' === trim($value->getStatusReason() ?? '')) {
            $this->context->buildViolation($constraint->reasonMessage)
                ->atPath('statusReason')
                ->addViolation();
        }
    }
}
