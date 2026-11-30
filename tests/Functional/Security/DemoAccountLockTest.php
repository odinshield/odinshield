<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Tests\Functional\Security;

use App\Entity\User;
use App\Tests\Functional\AbstractWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * #343: with DEMO_LOCKED_USERNAME set, the shared demo account cannot change its own settings —
 * the page is read-only with a notice and a POST is refused server-side with 403.
 */
final class DemoAccountLockTest extends AbstractWebTestCase
{
    private const PASSWORD = 'DemoPass123!';
    private const ENV = 'DEMO_LOCKED_USERNAME';

    protected function setUp(): void
    {
        // Read through %env()% when the service is built, i.e. after the kernel boots in setUp().
        $this->setLockedUsername('OdinShield');
        parent::setUp();
    }

    protected function tearDown(): void
    {
        $this->setLockedUsername(null);
        parent::tearDown();
    }

    public function testSettingsPageIsReadOnlyWithNotice(): void
    {
        $this->login('odinshield');

        $crawler = $this->client->request('GET', '/settings');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.alert-info', 'Dieses Demo-Konto teilen sich alle Besucher');
        self::assertSame('disabled', $crawler->filter('#user_settings_email')->attr('disabled'));
        self::assertSame('disabled', $crawler->filter('#user_settings_plainPassword_first')->attr('disabled'));
        self::assertNotNull($crawler->filter('.form-footer button[type=submit]')->attr('disabled'));
    }

    public function testPostIsRefusedAndNothingChanges(): void
    {
        $user = $this->login('odinshield');
        $hash = $user->getPassword();

        $this->submitSettings([
            'email' => 'taken-over@example.org',
            'firstName' => 'Evil',
            'lastName' => 'Visitor',
            'locale' => 'en',
            'theme' => 'dark',
            'currentPassword' => self::PASSWORD,
            'plainPassword' => ['first' => 'NewPass456!', 'second' => 'NewPass456!'],
        ]);

        self::assertResponseStatusCodeSame(403);
        self::assertSelectorTextContains('.alert-info', 'Dieses Demo-Konto teilen sich alle Besucher');

        $reloaded = $this->reload('odinshield');
        self::assertSame('odinshield@example.org', $reloaded->getEmail());
        self::assertSame('Demo', $reloaded->getFirstName());
        self::assertSame('de', $reloaded->getLocale());
        self::assertSame($hash, $reloaded->getPassword());
    }

    public function testForcedPasswordChangeIsRefusedToo(): void
    {
        $user = $this->login('odinshield', mustChangePassword: true);
        $hash = $user->getPassword();

        $this->client->request('POST', '/change-password', [
            'change_password' => [
                '_token' => 'csrf-token',
                'plainPassword' => ['first' => 'NewPass456!', 'second' => 'NewPass456!'],
            ],
        ], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame($hash, $this->reload('odinshield')->getPassword());
    }

    public function testOtherAccountsKeepTheirSettings(): void
    {
        $this->login('erika');

        $this->submitSettings([
            'email' => 'erika@example.org',
            'firstName' => 'Erika',
            'lastName' => 'Beispiel',
            'locale' => 'en',
            'theme' => '',
            'currentPassword' => '',
            'plainPassword' => ['first' => '', 'second' => ''],
        ]);

        self::assertResponseRedirects('/settings');
        self::assertSame('en', $this->reload('erika')->getLocale());
    }

    public function testEmptyVariableLocksNobody(): void
    {
        $this->setLockedUsername('');
        self::ensureKernelShutdown();
        $this->client = static::createClient();

        $this->login('odinshield');

        $this->submitSettings([
            'email' => 'odinshield@example.org',
            'firstName' => 'Demo',
            'lastName' => 'Konto',
            'locale' => 'en',
            'theme' => '',
            'currentPassword' => '',
            'plainPassword' => ['first' => '', 'second' => ''],
        ]);

        self::assertResponseRedirects('/settings');
        self::assertSame('en', $this->reload('odinshield')->getLocale());
    }

    private function setLockedUsername(?string $value): void
    {
        if (null === $value) {
            unset($_ENV[self::ENV], $_SERVER[self::ENV]);
            putenv(self::ENV);

            return;
        }

        $_ENV[self::ENV] = $_SERVER[self::ENV] = $value;
        putenv(self::ENV.'='.$value);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function submitSettings(array $fields): void
    {
        // Same CSRF path as UserSettingsCurrentPasswordTest: placeholder token + same-origin header.
        $fields['_token'] = 'csrf-token';
        $fields['emailNotifications'] = '1';
        $this->client->request('POST', '/settings', ['user_settings' => $fields], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
    }

    private function login(string $username, bool $mustChangePassword = false): User
    {
        /** @var EntityManagerInterface $em */
        $em = $this->client->getContainer()->get('doctrine')->getManager();
        /** @var UserPasswordHasherInterface $hasher */
        $hasher = $this->client->getContainer()->get('security.user_password_hasher');

        $user = new User();
        $user->setUsername($username);
        $user->setFirstName('odinshield' === $username ? 'Demo' : 'Erika');
        $user->setLastName('odinshield' === $username ? 'Konto' : 'Beispiel');
        $user->setEmail($username.'@example.org');
        $user->setPassword($hasher->hashPassword($user, self::PASSWORD));
        $user->setIsActive(true);
        $user->setLocale('de');
        $user->setEmailNotifications(true);
        $user->setMustChangePassword($mustChangePassword);
        $user->setRoles([User::ROLE_ISB]);
        $em->persist($user);
        $em->flush();

        $this->client->loginUser($user);
        $this->resetActionLimiters($user->getUserIdentifier());

        return $user;
    }

    private function reload(string $username): User
    {
        /** @var EntityManagerInterface $em */
        $em = $this->client->getContainer()->get('doctrine')->getManager();
        $em->clear();

        $user = $em->getRepository(User::class)->findOneBy(['username' => $username]);
        self::assertNotNull($user);

        return $user;
    }
}
