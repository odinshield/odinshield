<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Tests\Functional;

use App\Entity\AssetGroup;
use App\Entity\AssetType;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

abstract class AbstractWebTestCase extends WebTestCase
{
    protected KernelBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = static::createClient();

        /** @var EntityManagerInterface $em */
        $em = $this->client->getContainer()->get('doctrine')->getManager();

        $schemaTool = new SchemaTool($em);
        $metadata = $em->getMetadataFactory()->getAllMetadata();

        $schemaTool->dropDatabase();
        $schemaTool->createSchema($metadata);
    }

    /**
     * The entity manager of the container that served the last request — fetch it anew for every
     * read after a request (#398). Since Symfony 8.2 the client resets the services between
     * requests and the registry hands out a new manager: one held from before still works, but
     * its getRepository() returns repositories bound to that new manager, so its clear() no longer
     * empties what they read from, and a second read can return the entity as an earlier request
     * left it. An assertion that something stayed unchanged then passes whatever happened.
     */
    protected function em(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $em */
        $em = $this->client->getContainer()->get('doctrine')->getManager();

        return $em;
    }

    protected function loginAsAdmin(): User
    {
        /** @var EntityManagerInterface $em */
        $em = $this->client->getContainer()->get('doctrine')->getManager();

        /** @var \Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface $hasher */
        $hasher = $this->client->getContainer()->get('security.user_password_hasher');

        $user = new User();
        $user->setUsername('testadmin');
        $user->setFirstName('Test');
        $user->setLastName('Admin');
        $user->setEmail('testadmin@example.com');
        $user->setPassword($hasher->hashPassword($user, 'TestPass123!'));
        $user->setIsActive(true);
        $user->setLocale('en');
        $user->setMustChangePassword(false);
        $user->setRoles([User::ROLE_ADMIN, User::ROLE_HARDWARE_OWNER, User::ROLE_ISB, User::ROLE_SOFTWARE_OWNER]);

        $em->persist($user);
        $em->flush();

        $this->client->loginUser($user);

        // Rate-limiter storage persists across test runs and is keyed by this fixed identifier —
        // reset the per-user action limiters so each test starts with a full budget instead of
        // accumulating into a 429. Mirrors PasswordChangeRateLimitTest::resetLimiter.
        $this->resetActionLimiters($user->getUserIdentifier());

        return $user;
    }

    protected function resetActionLimiters(string $userIdentifier): void
    {
        foreach (['limiter.delete_action_limiter', 'limiter.password_change_limiter'] as $service) {
            /** @var \Symfony\Component\RateLimiter\RateLimiterFactoryInterface $factory */
            $factory = $this->client->getContainer()->get($service);
            $factory->create($userIdentifier)->reset();
        }
    }

    protected function loginAsSoftwareOwner(): User
    {
        /** @var EntityManagerInterface $em */
        $em = $this->client->getContainer()->get('doctrine')->getManager();

        /** @var \Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface $hasher */
        $hasher = $this->client->getContainer()->get('security.user_password_hasher');

        $user = new User();
        $user->setUsername('testsoftwareowner');
        $user->setFirstName('Test');
        $user->setLastName('SoftwareOwner');
        $user->setEmail('testsoftwareowner@example.com');
        $user->setPassword($hasher->hashPassword($user, 'TestPass123!'));
        $user->setIsActive(true);
        $user->setLocale('en');
        $user->setMustChangePassword(false);
        $user->setRoles([User::ROLE_SOFTWARE_OWNER]);

        $em->persist($user);
        $em->flush();

        $this->client->loginUser($user);

        return $user;
    }

    protected function loginAsHardwareOwner(): User
    {
        /** @var EntityManagerInterface $em */
        $em = $this->client->getContainer()->get('doctrine')->getManager();

        /** @var \Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface $hasher */
        $hasher = $this->client->getContainer()->get('security.user_password_hasher');

        $user = new User();
        $user->setUsername('testowner');
        $user->setFirstName('Test');
        $user->setLastName('Owner');
        $user->setEmail('testowner@example.com');
        $user->setPassword($hasher->hashPassword($user, 'TestPass123!'));
        $user->setIsActive(true);
        $user->setLocale('en');
        $user->setMustChangePassword(false);
        $user->setRoles([User::ROLE_HARDWARE_OWNER]);

        $em->persist($user);
        $em->flush();

        $this->client->loginUser($user);

        return $user;
    }

    protected function createAssetGroup(): AssetGroup
    {
        /** @var EntityManagerInterface $em */
        $em = $this->client->getContainer()->get('doctrine')->getManager();

        $assetType = new AssetType();
        $assetType->setName('Web Application');
        $assetType->setActive(true);
        $em->persist($assetType);

        $assetGroup = new AssetGroup();
        $assetGroup->setName('Test Asset Group');
        $assetGroup->setAssetType($assetType);
        $assetGroup->setActive(true);
        $em->persist($assetGroup);

        $em->flush();

        return $assetGroup;
    }
}
