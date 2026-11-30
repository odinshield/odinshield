<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * #343: the public demo shares one published account between all visitors. Whoever changes its
 * password, e-mail or profile locks everyone else out (or switches their language) until the next
 * reset, so that account's own settings are read-only. DEMO_LOCKED_USERNAME names it; empty or
 * unset (every installation except the demo) locks nothing.
 *
 * An admin can still edit the account in user management — the operator is not the threat here.
 */
final readonly class DemoAccountLock
{
    private string $lockedUsername;

    public function __construct(
        #[Autowire('%app.demo.locked_username%')]
        string $lockedUsername,
    ) {
        // Stored usernames are lowercased (#140), so compare the same way.
        $this->lockedUsername = mb_strtolower(trim($lockedUsername));
    }

    public function isLocked(UserInterface $user): bool
    {
        return '' !== $this->lockedUsername && $this->lockedUsername === $user->getUserIdentifier();
    }
}
