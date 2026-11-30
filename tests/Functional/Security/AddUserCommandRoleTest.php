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
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * #343: odinshield:user:add grants any assignable role (the demo account is ISB, not admin) and
 * takes the password from STDIN, so it never has to appear on a command line.
 */
final class AddUserCommandRoleTest extends AbstractWebTestCase
{
    private const PASSWORD = 'Demo Pass 1! ';

    public function testRoleOptionAndPasswordFromStdinCreateAnIsbAccount(): void
    {
        $tester = $this->tester();
        // CommandTester appends PHP_EOL to every input — exactly what `echo` would send.
        $tester->setInputs([self::PASSWORD]);
        $tester->execute([
            'username' => 'odinshield',
            'first-name' => 'Demo',
            'last-name' => 'Konto',
            'email' => 'demo@example.org',
            '--role' => ['ROLE_ISB'],
            '--password-stdin' => true,
        ], ['interactive' => false]);
        $tester->assertCommandIsSuccessful();

        $user = $this->reload('odinshield');
        self::assertSame([User::ROLE_ISB, User::ROLE_USER], $user->getRoles());

        /** @var UserPasswordHasherInterface $hasher */
        $hasher = $this->client->getContainer()->get('security.user_password_hasher');
        self::assertTrue(
            $hasher->isPasswordValid($user, self::PASSWORD),
            'Only the trailing newline may be removed; the trailing space belongs to the passphrase (#239).',
        );
    }

    public function testAdminFlagStillWorksAndCombinesWithRole(): void
    {
        $tester = $this->tester();
        $tester->execute([
            'username' => 'boss',
            'first-name' => 'Erika',
            'last-name' => 'Beispiel',
            'email' => 'boss@example.org',
            'password' => 'Start0000!',
            '--admin' => true,
            '--role' => ['role_isb', 'ROLE_ADMIN'],
        ], ['interactive' => false]);
        $tester->assertCommandIsSuccessful();

        self::assertSame([User::ROLE_ISB, User::ROLE_ADMIN, User::ROLE_USER], $this->reload('boss')->getRoles());
    }

    public function testUnknownRoleIsRefused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unknown role "ROLE_USER"');

        try {
            $this->tester()->execute([
                'username' => 'nobody',
                'first-name' => 'No',
                'last-name' => 'Body',
                'email' => 'nobody@example.org',
                'password' => 'Start0000!',
                '--role' => ['ROLE_USER'],
            ], ['interactive' => false]);
        } finally {
            self::assertNull($this->find('nobody'), 'No account may be created with a refused role.');
        }
    }

    public function testPasswordArgumentAndStdinTogetherAreRefused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('not both');

        $tester = $this->tester();
        $tester->setInputs(['Start0000!']);
        $tester->execute([
            'username' => 'twice',
            'first-name' => 'Two',
            'last-name' => 'Ways',
            'email' => 'twice@example.org',
            'password' => 'Start0000!',
            '--password-stdin' => true,
        ], ['interactive' => false]);
    }

    public function testMissingPasswordWithoutStdinIsRefused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No password given');

        $this->tester()->execute([
            'username' => 'nopass',
            'first-name' => 'No',
            'last-name' => 'Pass',
            'email' => 'nopass@example.org',
        ], ['interactive' => false]);
    }

    private function tester(): CommandTester
    {
        $kernel = self::$kernel;
        self::assertNotNull($kernel);

        return new CommandTester((new Application($kernel))->find('odinshield:user:add'));
    }

    private function find(string $username): ?User
    {
        /** @var EntityManagerInterface $em */
        $em = $this->client->getContainer()->get('doctrine')->getManager();
        $em->clear();

        return $em->getRepository(User::class)->findOneBy(['username' => $username]);
    }

    private function reload(string $username): User
    {
        $user = $this->find($username);
        self::assertNotNull($user);

        return $user;
    }
}
