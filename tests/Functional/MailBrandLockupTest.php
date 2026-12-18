<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Tests\Functional;

use App\Entity\User;
use App\Entity\Vulnerability;
use App\Enum\VulnerabilitySeverity;
use App\Enum\VulnerabilitySource;
use App\Enum\VulnerabilityStatus;
use App\Service\MailNotifier;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;

/**
 * #392 — both HTML mails carry the sidebar's lockup: the mark as an inline PNG referenced by
 * Content-ID (no SVG, no external link) and the name as text, so the header stays readable when
 * images are blocked.
 */
final class MailBrandLockupTest extends AbstractWebTestCase
{
    public function testAssignmentMailEmbedsTheMark(): void
    {
        $assignee = $this->user('assignee392');
        $vulnerability = new Vulnerability();
        $vulnerability->setTitle('Lockup check');
        $vulnerability->setSeverity(VulnerabilitySeverity::High);
        $vulnerability->setStatus(VulnerabilityStatus::Open);
        $vulnerability->setSource(VulnerabilitySource::Manual);
        $vulnerability->addAssetGroup($this->createAssetGroup());
        $vulnerability->setDiscoveredAt(new \DateTimeImmutable('2026-01-01'));
        $vulnerability->setResponsibleUser($assignee);
        $this->em()->persist($vulnerability);
        $this->em()->flush();

        $this->notifier()->notifyVulnerabilityAssigned($vulnerability, null);

        $this->assertLockup($this->sentMail());
    }

    public function testSecurityNoticeEmbedsTheMark(): void
    {
        $user = $this->user('notice392');

        $this->notifier()->notifyPasswordChanged($user, 'notice392@example.com');

        $this->assertLockup($this->sentMail());
    }

    private function assertLockup(Email $email): void
    {
        $inline = array_values(array_filter(
            $email->getAttachments(),
            static fn (DataPart $part) => 'image/png' === $part->getMediaType().'/'.$part->getMediaSubtype() && $part->hasContentId(),
        ));
        self::assertCount(1, $inline, 'exactly one inline PNG');
        self::assertSame('odinshield-mail.png', $inline[0]->getFilename());

        $html = (string) $email->getHtmlBody();
        self::assertStringContainsString('src="cid:'.$inline[0]->getContentId().'"', $html);
        self::assertStringNotContainsString('.svg', $html);
        // The name is text, readable with images blocked; "Shield" in the primary colour.
        self::assertMatchesRegularExpression('#Odin<span[^>]*color: ?\#066fd1[^>]*>Shield</span>#', $html);
    }

    private function notifier(): MailNotifier
    {
        /** @var MailNotifier $notifier */
        $notifier = static::getContainer()->get(MailNotifier::class);

        return $notifier;
    }

    private function sentMail(): Email
    {
        $this->assertEmailCount(1);
        $email = $this->getMailerMessage();
        self::assertInstanceOf(Email::class, $email);

        return $email;
    }

    private function user(string $username): User
    {
        $user = new User();
        $user->setUsername($username);
        $user->setFirstName(ucfirst($username));
        $user->setLastName('Test');
        $user->setEmail($username.'@example.com');
        $user->setPassword('unused');
        $user->setIsActive(true);
        $user->setLocale('de');
        $user->setMustChangePassword(false);
        $user->setEmailNotifications(true);
        $user->setRoles([]);
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }
}
