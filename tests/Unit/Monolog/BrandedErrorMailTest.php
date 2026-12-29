<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Tests\Unit\Monolog;

use App\Monolog\BrandedHtmlFormatter;
use App\Monolog\ErrorMailPrototype;
use App\Monolog\InstanceProcessor;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Monolog\Handler\MailerHandler;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\Yaml\Yaml;

/**
 * The prod error mail carries the header of the user mails (#431).
 *
 * The chain is built from plain objects, without a kernel and without Twig — the
 * mail has to arrive when Twig is broken (#429), so nothing here may need it.
 */
final class BrandedErrorMailTest extends TestCase
{
    private const string FROM = 'OdinShield <noreply@odinshield.test>';
    private const string TO = 'ops@odinshield.test';

    public function testErrorMailCarriesTheLockupWithTheEmbeddedMark(): void
    {
        $email = $this->sendBatch(\dirname(__DIR__, 3), [
            $this->record(Level::Info, 'CSAF document skipped'),
            $this->record(Level::Critical, 'Uncaught PHP Exception RuntimeException: "boom"'),
        ]);

        self::assertSame('[OdinShield q.odinshield.test] CRITICAL: Uncaught PHP Exception RuntimeException: "boom"', $email->getSubject());
        self::assertSame('noreply@odinshield.test', $email->getFrom()[0]->getAddress());
        self::assertSame('OdinShield', $email->getFrom()[0]->getName());
        self::assertSame(self::TO, $email->getTo()[0]->toString());

        $html = (string) $email->getHtmlBody();
        self::assertSame(1, substr_count($html, '<!DOCTYPE html>'), 'One document per mail, not one per record.');
        self::assertStringContainsString('border-top: 4px solid #066fd1', $html);
        self::assertStringContainsString('Odin<span style="color: #066fd1;">Shield</span>', $html);
        self::assertStringContainsString('src="cid:'.BrandedHtmlFormatter::MARK_CID.'"', $html);
        self::assertStringNotContainsString('color: #ffffff;padding: 5px;', $html, 'Monolog\'s white-on-colour title looked like the old header.');
        self::assertStringContainsString('border-left: 6px solid #DC3545', $html, 'CRITICAL keeps its level colour as a mark.');
        self::assertStringContainsString('border-left: 6px solid #28A745', $html, 'INFO keeps its level colour as a mark.');
        self::assertStringContainsString('q.odinshield.test', $html, 'The instance stays in the body (#144).');

        $attachments = $email->getAttachments();
        self::assertCount(1, $attachments);
        self::assertSame(BrandedHtmlFormatter::MARK_CID, $attachments[0]->getFilename());
        self::assertSame('inline', $attachments[0]->getDisposition());
        self::assertSame('image/png', $attachments[0]->getMediaType().'/'.$attachments[0]->getMediaSubtype());

        // Symfony Mime swaps the name for a generated Content-ID when the body is assembled.
        $raw = $email->toString();
        self::assertMatchesRegularExpression('/Content-ID: <([^>]+)>/', $raw);
        self::assertStringNotContainsString('cid:'.BrandedHtmlFormatter::MARK_CID.'"', quoted_printable_decode($raw));
    }

    public function testMissingMarkYieldsAMailWithoutImage(): void
    {
        $email = $this->sendBatch(sys_get_temp_dir().'/odinshield-no-such-project', [
            $this->record(Level::Error, 'CSAF provider failed'),
        ]);

        $html = (string) $email->getHtmlBody();
        self::assertStringNotContainsString('<img', $html);
        self::assertStringContainsString('Odin<span style="color: #066fd1;">Shield</span>', $html);
        self::assertSame([], $email->getAttachments());
        self::assertSame('[OdinShield q.odinshield.test] ERROR: CSAF provider failed', $email->getSubject());
    }

    public function testSingleRecordIsAWholeDocumentToo(): void
    {
        $html = (new BrandedHtmlFormatter(\dirname(__DIR__, 3)))->format($this->record(Level::Error, 'x'));

        self::assertStringStartsWith('<!DOCTYPE html>', $html);
        self::assertStringEndsWith('</html>', $html);
    }

    public function testMarkFileExists(): void
    {
        self::assertFileIsReadable(BrandedHtmlFormatter::markPath(\dirname(__DIR__, 3)));
    }

    public function testProdHandlerUsesPrototypeAndFormatter(): void
    {
        $config = Yaml::parseFile(\dirname(__DIR__, 3).'/config/packages/monolog.yaml');
        $handler = \is_array($config) ? ($config['when@prod']['monolog']['handlers']['symfony_mailer'] ?? null) : null;
        self::assertIsArray($handler);

        self::assertSame(ErrorMailPrototype::class, $handler['email_prototype'] ?? null);
        self::assertSame(BrandedHtmlFormatter::class, $handler['formatter'] ?? null);
        self::assertArrayNotHasKey('subject', $handler, 'The bundle ignores subject once a prototype is set.');
    }

    /**
     * @param list<LogRecord> $records
     */
    private function sendBatch(string $projectDir, array $records): Email
    {
        $mailer = new class () implements MailerInterface {
            public ?RawMessage $sent = null;

            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                $this->sent = $message;
            }
        };

        $handler = new MailerHandler($mailer, new ErrorMailPrototype(self::FROM, self::TO, $projectDir));
        $handler->setFormatter(new BrandedHtmlFormatter($projectDir));
        $handler->pushProcessor(new InstanceProcessor('https://q.odinshield.test'));
        $handler->handleBatch($records);

        self::assertInstanceOf(Email::class, $mailer->sent);

        return $mailer->sent;
    }

    private function record(Level $level, string $message): LogRecord
    {
        return new LogRecord(new \DateTimeImmutable(), 'app', $level, $message);
    }
}
