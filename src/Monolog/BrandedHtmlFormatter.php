<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Monolog;

use Monolog\Formatter\HtmlFormatter;
use Monolog\Level;
use Monolog\LogRecord;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Puts the header of the user mails (#392) on top of the prod error mail (#431).
 *
 * Monolog's own title — white text on a bar in the level colour — looked like the
 * old mail header. This formatter prepends the lockup of
 * templates/email/_brand_lockup.html.twig, styled inline after email.css, and
 * keeps the level colour as a narrow mark beside the title, so CRITICAL and ERROR
 * still tell apart at a glance. Everything else is Monolog's markup unchanged.
 *
 * Deliberately plain PHP, without Twig: the error mail has to arrive exactly when
 * Twig is broken (#429 — every render failed, the error mail still came).
 *
 * The mark is referenced as `cid:odinshield-mail.png`; ErrorMailPrototype embeds
 * the file under that name. Both check the same path, so a missing PNG yields a
 * mail without the mark rather than a broken image or no mail.
 */
final class BrandedHtmlFormatter extends HtmlFormatter
{
    public const string MARK_FILE = 'templates/email/img/odinshield-mail.png';
    public const string MARK_CID = 'odinshield-mail.png';

    private const string PRIMARY = '#066fd1';
    private const string TEXT = '#1d273b';
    private const string BORDER = '#e6eaf0';
    private const string GROUND = '#f4f6fb';
    private const string FONT = 'Arial, Helvetica, sans-serif';

    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    public static function markPath(string $projectDir): string
    {
        return $projectDir.'/'.self::MARK_FILE;
    }

    public function format(LogRecord $record): string
    {
        return $this->wrap(parent::format($record));
    }

    public function formatBatch(array $records): string
    {
        $body = '';
        foreach ($records as $record) {
            $body .= parent::format($record);
        }

        return $this->wrap($body);
    }

    protected function addTitle(string $title, Level $level): string
    {
        $title = htmlspecialchars($title, \ENT_NOQUOTES, 'UTF-8');

        return '<h1 style="margin: 16px 0 8px; padding: 2px 0 2px 10px; border-left: 6px solid '.$this->getLevelColor($level).'; font-family: '.self::FONT.'; font-size: 16px; color: '.self::TEXT.';" class="monolog-output">'.$title.'</h1>';
    }

    private function wrap(string $records): string
    {
        return '<!DOCTYPE html>'
            .'<html lang="en"><head><meta charset="UTF-8">'
            .'<meta name="viewport" content="width=device-width, initial-scale=1.0">'
            .'<title>OdinShield</title></head>'
            .'<body style="margin: 0; padding: 0; background-color: '.self::GROUND.'; font-family: '.self::FONT.'; color: '.self::TEXT.';">'
            .'<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: '.self::GROUND.'; padding: 16px 0;">'
            .'<tr><td style="padding: 0 16px;">'
            .'<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #ffffff; border-radius: 6px;">'
            .'<tr><td style="background-color: #ffffff; padding: 20px 32px; border-top: 4px solid '.self::PRIMARY.'; border-bottom: 1px solid '.self::BORDER.'; border-radius: 6px 6px 0 0;">'
            .$this->lockup()
            .'</td></tr>'
            .'<tr><td style="padding: 8px 32px 24px;">'.$records.'</td></tr>'
            .'</table></td></tr></table></body></html>';
    }

    private function lockup(): string
    {
        $mark = is_readable(self::markPath($this->projectDir))
            ? '<td style="width: 40px; padding: 0 10px 0 0; vertical-align: middle;"><img src="cid:'.self::MARK_CID.'" alt="" width="40" height="40" style="display: block; border: 0;"></td>'
            : '';

        return '<table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>'
            .$mark
            .'<td style="font-family: '.self::FONT.'; font-size: 19px; font-weight: 700; color: '.self::TEXT.'; vertical-align: middle;">Odin<span style="color: '.self::PRIMARY.';">Shield</span></td>'
            .'</tr></table>';
    }
}
