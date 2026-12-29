<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Entity;

use App\Entity\Trait\HasEditedBy;
use App\Entity\Trait\HasTimestamps;
use App\Entity\Trait\HasUuid;
use App\Enum\SoftwareEolHintStatus;
use App\Repository\SoftwareEolHintRepository;
use DH\Auditor\Attribute\Auditable;
use Doctrine\ORM\Mapping as ORM;

/**
 * "Possibly no more security updates" at a software (#415): a CSAF advisory states `no_fix_planned`
 * for a product this software matched, in words that point to an end of support ("obsolete",
 * "end-of-life", …). A hint, never lifecycle truth — the source names no date, comes after the fact
 * and is ambiguous. The import creates it and never writes `Software::$eolDate`; a human confirms it
 * by setting the date or dismisses it with a reason.
 *
 * At most one per software and document; a later version of the document updates the quote of an
 * open hint and leaves a decided one alone.
 */
#[Auditable]
#[ORM\Entity(repositoryClass: SoftwareEolHintRepository::class)]
#[ORM\HasLifecycleCallbacks]
#[ORM\UniqueConstraint(name: 'uniq_software_eol_hint_document', columns: ['software_id', 'provider_key', 'document_id'])]
#[ORM\Index(name: 'idx_software_eol_hint_status', columns: ['status'])]
class SoftwareEolHint implements HasIdInterface
{
    use HasUuid;
    use HasTimestamps;
    use HasEditedBy;

    public const int QUOTE_MAX = 500;
    public const int DISMISS_REASON_MAX = 500;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private int $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Software $software;

    #[ORM\Column(length: 100)]
    private string $providerKey;

    #[ORM\Column(length: 255)]
    private string $documentId;

    #[ORM\Column(length: 50)]
    private string $documentVersion;

    /** The remediation's `details`, shortened — the words that triggered the hint. */
    #[ORM\Column(length: self::QUOTE_MAX)]
    private string $quote;

    #[ORM\Column(length: 50, nullable: true)]
    private ?string $cve;

    #[ORM\Column(length: 2048, nullable: true)]
    private ?string $sourceUrl;

    #[ORM\Column(length: 20, enumType: SoftwareEolHintStatus::class)]
    private SoftwareEolHintStatus $status = SoftwareEolHintStatus::Open;

    #[ORM\Column(length: self::DISMISS_REASON_MAX, nullable: true)]
    private ?string $dismissReason = null;

    public function __construct(Software $software, string $providerKey, string $documentId, string $documentVersion, string $quote, ?string $cve = null, ?string $sourceUrl = null)
    {
        $this->initUuid();
        $this->software = $software;
        $this->providerKey = $providerKey;
        $this->documentId = $documentId;
        $this->documentVersion = $documentVersion;
        $this->quote = mb_substr($quote, 0, self::QUOTE_MAX);
        $this->cve = $cve;
        $this->sourceUrl = $sourceUrl;
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getSoftware(): Software
    {
        return $this->software;
    }

    public function getProviderKey(): string
    {
        return $this->providerKey;
    }

    public function getDocumentId(): string
    {
        return $this->documentId;
    }

    public function getDocumentVersion(): string
    {
        return $this->documentVersion;
    }

    public function getQuote(): string
    {
        return $this->quote;
    }

    public function getCve(): ?string
    {
        return $this->cve;
    }

    public function getSourceUrl(): ?string
    {
        return $this->sourceUrl;
    }

    public function getStatus(): SoftwareEolHintStatus
    {
        return $this->status;
    }

    public function getDismissReason(): ?string
    {
        return $this->dismissReason;
    }

    public function isOpen(): bool
    {
        return SoftwareEolHintStatus::Open === $this->status;
    }

    /**
     * A later version of the same document. Only an open hint follows it — a decided one stays as
     * the human left it.
     */
    public function updateFromDocument(string $documentVersion, string $quote, ?string $cve, ?string $sourceUrl): void
    {
        if (!$this->isOpen()) {
            return;
        }
        $this->documentVersion = $documentVersion;
        $this->quote = mb_substr($quote, 0, self::QUOTE_MAX);
        $this->cve = $cve;
        $this->sourceUrl = $sourceUrl;
    }

    public function confirm(): void
    {
        $this->status = SoftwareEolHintStatus::Confirmed;
        $this->dismissReason = null;
    }

    public function dismiss(string $reason): void
    {
        $this->status = SoftwareEolHintStatus::Dismissed;
        $this->dismissReason = mb_substr($reason, 0, self::DISMISS_REASON_MAX);
    }
}
