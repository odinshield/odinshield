<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Service\Csaf\Lifecycle;

use App\Entity\Software;
use App\Entity\SoftwareEolHint;
use App\Repository\SoftwareEolHintRepository;
use App\Service\Csaf\Dto\CsafAdvisory;
use App\Service\Csaf\Dto\CsafProduct;
use App\Service\Csaf\Matching\InventoryMatcher;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Turns a CSAF `no_fix_planned` remediation into a "possibly no more security updates" hint at the
 * matched software (#415). Three conditions, all required:
 *
 *  1. the remediation's category is `no_fix_planned` (products from `product_ids` and `group_ids`);
 *  2. one of its products matches an inventory software — keys **and** version, as for a
 *     vulnerability ({@see InventoryMatcher::match()});
 *  3. its `details` or the product's name match one of `app.csaf.eol_hint_patterns` — a bare
 *     "Currently no fix is planned" (Siemens) is no end of support.
 *
 * Runs for every document the upserter sees, before its severity threshold and regardless of the
 * software's asset groups: an "obsolete" in a low-rated advisory is the same signal. Never writes
 * `Software::$eolDate`, never touches a status.
 */
final readonly class EolHintRecorder
{
    private InventoryMatcher $matcher;

    /**
     * @param list<string> $patterns case-insensitive PCRE fragments without delimiters
     */
    public function __construct(
        private SoftwareEolHintRepository $hints,
        private EntityManagerInterface $em,
        private LoggerInterface $logger,
        #[Autowire('%app.csaf.eol_hint_patterns%')]
        private array $patterns = [],
    ) {
        // The upserter matches the same products and logs their near-misses already.
        $this->matcher = new InventoryMatcher(new NullLogger());
    }

    /**
     * @param list<Software> $inventory the matchable inventory the upserter was handed
     *
     * @return int hints created
     */
    public function record(CsafAdvisory $advisory, array $inventory): int
    {
        if ([] === $inventory || [] === $this->patterns) {
            return 0;
        }

        $created = 0;
        $seen = [];
        foreach ($advisory->vulnerabilities as $cv) {
            foreach ($cv->remediations as $remediation) {
                if ('no_fix_planned' !== $remediation->category || [] === $remediation->productIds) {
                    continue;
                }
                $products = array_values(array_filter(
                    array_map(static fn (string $id): ?CsafProduct => $advisory->productsById[$id] ?? null, $remediation->productIds),
                ));
                foreach ($this->matcher->match($products, $inventory)->hits as $hit) {
                    $software = $hit->software;
                    if (isset($seen[$software->getId()])
                        || (!$this->pointsToEndOfSupport($remediation->details) && !$this->pointsToEndOfSupport($hit->product->name))) {
                        continue;
                    }
                    $seen[$software->getId()] = true;
                    $created += $this->upsert($software, $advisory, $remediation->details, $cv->cve);
                }
            }
        }

        return $created;
    }

    private function upsert(Software $software, CsafAdvisory $advisory, string $quote, ?string $cve): int
    {
        $existing = $this->hints->findOneForDocument($software, $advisory->providerKey, $advisory->documentId);
        if (null !== $existing) {
            $existing->updateFromDocument($advisory->version, $quote, $cve, $advisory->sourceUrl);

            return 0;
        }

        $this->em->persist(new SoftwareEolHint($software, $advisory->providerKey, $advisory->documentId, $advisory->version, $quote, $cve, $advisory->sourceUrl));
        $this->logger->info('CSAF no_fix_planned points to an end of support — hint recorded at the software', [
            'provider' => $advisory->providerKey,
            'docId' => $advisory->documentId,
            'software' => $software->getName().' '.$software->getVersion(),
        ]);

        return 1;
    }

    private function pointsToEndOfSupport(string $text): bool
    {
        foreach ($this->patterns as $pattern) {
            if (1 === @preg_match('~'.str_replace('~', '\~', $pattern).'~iu', $text)) {
                return true;
            }
        }

        return false;
    }
}
