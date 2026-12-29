<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Monolog;

use Monolog\LogRecord;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mime\Email;

/**
 * Builds the message of the prod error mail (#431), the `email_prototype` of the
 * `symfony_mailer` handler.
 *
 * Carries sender, recipient and subject — with a prototype the bundle ignores
 * `from_email`/`to_email`/`subject` — and embeds the mark that
 * BrandedHtmlFormatter references by CID. Called once per mail rather than
 * cloned from one message built at boot, so a PNG that goes missing in a running
 * worker yields a mail without the mark instead of a failed send.
 *
 * The subject is a Monolog LineFormatter format, filled in by the handler from
 * the highest record; `extra.instance` comes from InstanceProcessor (#144).
 */
final readonly class ErrorMailPrototype
{
    public const string SUBJECT = '[OdinShield %extra.instance%] %level_name%: %message%';

    public function __construct(
        #[Autowire('%env(MAILER_SENDER)%')]
        private string $from,
        #[Autowire('%env(MONOLOG_ERROR_TO)%')]
        private string $to,
        #[Autowire('%kernel.project_dir%')]
        private string $projectDir,
    ) {
    }

    /**
     * @param list<LogRecord> $records
     */
    public function __invoke(string $content, array $records): Email
    {
        $email = (new Email())
            ->from($this->from)
            ->to($this->to)
            ->subject(self::SUBJECT);

        $mark = BrandedHtmlFormatter::markPath($this->projectDir);
        if (is_readable($mark)) {
            $email->embedFromPath($mark, BrandedHtmlFormatter::MARK_CID, 'image/png');
        }

        return $email;
    }
}
