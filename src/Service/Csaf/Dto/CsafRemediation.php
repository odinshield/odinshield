<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Service\Csaf\Dto;

/**
 * One CSAF 2.0 §3.2.3.11 remediation (#415): category, the products it applies to and its text.
 * Measured 2026-12-28 over 586 CERT@VDE documents: `vendor_fix` 2.623, `mitigation` 1.546,
 * `none_available` 188, `no_fix_planned` 69, `workaround` 8.
 */
final readonly class CsafRemediation
{
    /**
     * @param list<string> $productIds `product_ids` plus the members of every `group_ids` entry
     *                                 (`product_tree.product_groups`); Festo and Phoenix Contact
     *                                 name their products almost only by group
     * @param string|null  $restart    `restart_required.category` when a restart is needed
     *                                 (anything but `none`)
     */
    public function __construct(
        public string $category,
        public string $details,
        public array $productIds = [],
        public ?string $date = null,
        public ?string $url = null,
        public ?string $restart = null,
    ) {
    }

    /**
     * The line written into the mitigation history:
     * `<Category>: <details>[ (available <date>)][ — <url>][ [Restart: <kind>]]`. English labels keep
     * the field neutral when advisories arrive in German (BSI) and English (Siemens, CISA).
     */
    public function historyLine(): string
    {
        $label = $this->categoryLabel();
        $line = '' !== $label ? $label.': '.$this->details : $this->details;
        if (null !== $this->date) {
            $line .= ' (available '.$this->date.')';
        }
        if (null !== $this->url) {
            $line .= ' — '.$this->url;
        }
        if (null !== $this->restart) {
            $line .= ' [Restart: '.$this->restart.']';
        }

        return $line;
    }

    private function categoryLabel(): string
    {
        return match ($this->category) {
            'vendor_fix' => 'Vendor Fix',
            'mitigation' => 'Mitigation',
            'workaround' => 'Workaround',
            'optional_patch' => 'Optional Patch',
            'none_available' => 'No Fix Available',
            '' => '',
            default => ucfirst(str_replace('_', ' ', $this->category)),
        };
    }
}
