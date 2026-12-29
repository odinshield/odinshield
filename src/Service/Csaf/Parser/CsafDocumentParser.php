<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Service\Csaf\Parser;

use App\Enum\CsafDocumentStatus;
use App\Service\Csaf\Dto\CsafAdvisory;
use App\Service\Csaf\Dto\CsafProduct;
use App\Service\Csaf\Dto\CsafRemediation;
use App\Service\Csaf\Dto\CsafVulnerability;
use App\Service\Csaf\Exception\CsafParseException;
use App\Service\Csaf\Matching\CpeTokenParser;
use App\Service\Csaf\Matching\KeyNormaliser;
use App\Service\Csaf\Matching\VersionRange;

/**
 * Parses a CSAF 2.0/2.1 JSON document into a flat DTO graph.
 *
 * It reads and does not decide: `tracking.status` travels on the DTO and the runner skips drafts
 * (#443 — skipping in here dropped `interim` documents unseen).
 */
final class CsafDocumentParser
{
    /**
     * 2.1 is accepted although OASIS has it only as Committee Specification (`cs01`) and BSI
     * TR-03191 §3 binds vendors to OASIS Standard versions (#357): rejecting it would drop an
     * early adopter's advisories outright, and the fields read here are the same in both. When a
     * provider ships 2.1, check `metrics` (CVSS v4) and the new product statuses (#356).
     */
    private const array SUPPORTED_VERSIONS = ['2.0', '2.1'];

    /** Relationship categories whose joined product is matched (#352, #449). */
    private const array RESOLVED_RELATIONSHIPS = ['installed_on', 'installed_with', 'external_component_of'];

    public function __construct(
        private readonly CpeTokenParser $cpeTokenParser = new CpeTokenParser(),
    ) {
    }

    /**
     * @param array<string, mixed>|string $raw
     */
    public function parse(string $providerKey, string $providerDisplayName, array|string $raw, ?string $sourceUrl = null): CsafAdvisory
    {
        $data = \is_string($raw) ? $this->decode($raw) : $raw;

        $document = $data['document'] ?? null;
        if (!\is_array($document)) {
            throw new CsafParseException('CSAF document missing "document" root.');
        }

        $csafVersion = (string) ($document['csaf_version'] ?? '');
        if (!\in_array($csafVersion, self::SUPPORTED_VERSIONS, true)) {
            throw new CsafParseException(\sprintf('Unsupported CSAF version "%s".', $csafVersion));
        }

        $tracking = $document['tracking'] ?? [];
        // #443: read, not decided — the runner skips drafts. A missing or unknown status is a
        // schema violation like a missing tracking.id.
        $rawStatus = (string) ($tracking['status'] ?? '');
        $status = CsafDocumentStatus::tryFrom($rawStatus)
            ?? throw new CsafParseException(\sprintf('CSAF document has no valid tracking.status ("%s").', $rawStatus));

        $docId = (string) ($tracking['id'] ?? '');
        $version = (string) ($tracking['version'] ?? '');
        $title = (string) ($document['title'] ?? $docId);
        if ('' === $docId || '' === $version) {
            throw new CsafParseException('CSAF document missing tracking.id or tracking.version.');
        }

        $initialReleaseDate = $this->parseDate((string) ($tracking['initial_release_date'] ?? ''));
        $currentReleaseDate = $this->parseDate((string) ($tracking['current_release_date'] ?? ($tracking['initial_release_date'] ?? '')));

        $lastContentChangeAt = $this->extractLastContentChange($tracking, $currentReleaseDate);

        $aggregateSeverityLabel = null;
        $aggregate = $document['aggregate_severity'] ?? null;
        if (\is_array($aggregate) && isset($aggregate['text']) && \is_string($aggregate['text']) && '' !== $aggregate['text']) {
            $aggregateSeverityLabel = $aggregate['text'];
        }

        $documentNotes = $this->extractDocumentNotes($document['notes'] ?? []);

        $productsById = $this->flattenProductTree($data['product_tree'] ?? []);
        $vulnerabilities = $this->parseVulnerabilities($data['vulnerabilities'] ?? [], $this->productGroups($data['product_tree'] ?? []));

        return new CsafAdvisory(
            providerKey: $providerKey,
            providerDisplayName: $providerDisplayName,
            documentId: $docId,
            version: $version,
            title: $title,
            initialReleaseDate: $initialReleaseDate,
            currentReleaseDate: $currentReleaseDate,
            productsById: $productsById,
            vulnerabilities: $vulnerabilities,
            sourceUrl: $sourceUrl,
            aggregateSeverityLabel: $aggregateSeverityLabel,
            documentNotes: $documentNotes,
            lastContentChangeAt: $lastContentChangeAt,
            status: $status,
        );
    }

    /**
     * Extract operator-relevant document-level notes (BSI puts the actual incident description here).
     *
     * Filters out two kinds of noise we don't want in the imported `description` field:
     *   - `legal_disclaimer` category: boilerplate that the BSI attaches to every advisory
     *   - any note titled "Produktbeschreibung" / "Product description": the software is already
     *     in our inventory, repeating what it is would just dilute the advisory's actual content
     *
     * @param array<int, array<string, mixed>>|mixed $notes
     *
     * @return list<array{title: string, text: string}>
     */
    private function extractDocumentNotes(mixed $notes): array
    {
        if (!\is_array($notes)) {
            return [];
        }

        $allowed = ['summary', 'description', 'general', 'details'];
        $titleBlocklist = ['produktbeschreibung', 'product description'];
        $out = [];
        foreach ($notes as $note) {
            if (!\is_array($note)) {
                continue;
            }
            $category = (string) ($note['category'] ?? '');
            if (!\in_array($category, $allowed, true)) {
                continue;
            }
            $text = (string) ($note['text'] ?? '');
            if ('' === $text) {
                continue;
            }
            $title = (string) ($note['title'] ?? $category);
            if (\in_array(strtolower(trim($title)), $titleBlocklist, true)) {
                continue;
            }
            $out[] = ['title' => $title, 'text' => $text];
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $raw): array
    {
        try {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($raw, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new CsafParseException('Malformed CSAF JSON: '.$e->getMessage(), 0, $e);
        }

        if (!\is_array($decoded)) {
            throw new CsafParseException('CSAF JSON root must be an object.');
        }

        return $decoded;
    }

    /**
     * Date of the last change that actually touched the advisory's content.
     *
     * #98: Red Hat rebuilds its whole document store daily and writes the rebuild into the
     * document — `current_release_date` and a fresh revision entry both carry the rebuild
     * timestamp, so the file's bytes (and therefore its ETag, which is the body's MD5) change
     * without anything substantive happening. Measured 2026-09-11: of 60 randomly sampled
     * documents that `changes.csv` reported as changed that day, **60 were pure rebuilds**.
     *
     * Red Hat labels the two cases itself in `revision_history`:
     *
     *     rev 2  2022-11-15  Last updated version      <- the real change
     *     rev 3  2026-09-11  Last generated version    <- the rebuild
     *
     * The heuristic is deliberately conservative, because "generated" is Red Hat's wording and
     * not something CSAF prescribes: it only kicks in when the history contains **both** a
     * generation entry and an older substantive one, and it can only ever move the date
     * backwards. Any provider whose history does not draw that distinction keeps
     * `current_release_date` unchanged and is therefore unaffected — no document can be filtered
     * away that would previously have been imported. `null` means "no distinction available" —
     * callers fall back to `current_release_date`.
     *
     * @param array<string, mixed>|mixed $tracking
     */
    private function extractLastContentChange(mixed $tracking, \DateTimeImmutable $fallback): ?\DateTimeImmutable
    {
        if (!\is_array($tracking) || !\is_array($history = $tracking['revision_history'] ?? null)) {
            return null;
        }

        $generated = [];
        $substantive = [];
        foreach ($history as $entry) {
            if (!\is_array($entry) || !\is_string($date = $entry['date'] ?? null) || '' === $date) {
                continue;
            }
            try {
                $parsed = new \DateTimeImmutable($date);
            } catch (\Exception) {
                continue;
            }
            $summary = mb_strtolower((string) ($entry['summary'] ?? ''));
            if (str_contains($summary, 'generated')) {
                $generated[] = $parsed;
            } else {
                $substantive[] = $parsed;
            }
        }

        if ([] === $generated || [] === $substantive) {
            return null;
        }

        $newest = max($substantive);

        return $newest < $fallback ? $newest : null;
    }

    private function parseDate(string $iso): \DateTimeImmutable
    {
        if ('' === $iso) {
            return new \DateTimeImmutable();
        }
        try {
            return new \DateTimeImmutable($iso);
        } catch (\Exception $e) {
            throw new CsafParseException('Invalid CSAF date: '.$iso, 0, $e);
        }
    }

    /**
     * Product identity and version per product id (#134).
     *
     * `branches` and `full_product_names` first, then the relationships of the categories in
     * {@see self::RESOLVED_RELATIONSHIPS} (#352, revising D9).
     *
     * @param array<string, mixed> $productTree
     *
     * @return array<string, CsafProduct>
     */
    private function flattenProductTree(array $productTree): array
    {
        $out = [];
        $this->collectFromFullProductNames($productTree['full_product_names'] ?? [], $out);
        $this->walkBranches($productTree['branches'] ?? [], ['vendor' => null, 'product' => null, 'version' => null], $out);
        $this->resolveRelationships($productTree['relationships'] ?? [], $out);

        return $out;
    }

    /**
     * BSI TR-03191 §4.4 has hardware and software listed separately and joined by a relationship
     * (usually `installed_on`); the vulnerabilities then name only the joined product. SICK and
     * Schneider do exactly that — measured 2026-11-30, 7 of 10 and 2 of 10 of their newest
     * advisories named their affected products *only* that way, and the import found nothing in
     * them. D9 had excluded relationships for Red Hat's package-on-platform model alone.
     *
     * `installed_on` / `installed_with`: the joined product takes the component's identity and
     * range (the firmware with `< 5.4.0`) plus, as a second identity, the platform with that same
     * range (the device, whose inventory version is its firmware).
     *
     * `external_component_of` (#449): a third-party part inside the platform — PHP or OpenSSL in a
     * router's firmware. What the inventory holds and the vendor fixes is the platform, so the
     * joined product *is* the platform: its identities and its own range (`FW < 5.0.72.105`), not
     * the component's (`PHP < 8.1.34`). The component gets no identity of its own: a vendor's
     * router advisory does not speak about a PHP someone runs elsewhere — that has its own
     * advisories. CERT@VDE 2026-12-28: 7 of 586 documents named their affected products only so.
     *
     * Relationships nest: Phoenix Contact joins PHP `external_component_of` a product that is
     * itself "FW installed_on TC ROUTER". A relationship whose reference another relationship
     * still has to produce waits for it, in further passes until nothing new appears; what is left
     * (a cycle) is dropped. Red Hat's `default_component_of` and `optional_component_of` stay
     * unresolved — package versions do not compare with a platform inventory (#320).
     *
     * @param array<int, array<string, mixed>>|mixed $relationships
     * @param array<string, CsafProduct>             $out
     */
    private function resolveRelationships(mixed $relationships, array &$out): void
    {
        if (!\is_array($relationships)) {
            return;
        }

        $pending = [];
        foreach ($relationships as $relationship) {
            if (!\is_array($relationship) || !\in_array($relationship['category'] ?? null, self::RESOLVED_RELATIONSHIPS, true)) {
                continue;
            }
            $joined = $relationship['full_product_name'] ?? null;
            $id = \is_array($joined) ? (string) ($joined['product_id'] ?? '') : '';
            // The first relationship producing an id wins, as before #449.
            if ('' !== $id && !isset($out[$id]) && !isset($pending[$id])) {
                $pending[$id] = [
                    'category' => (string) $relationship['category'],
                    'name' => (string) ($joined['name'] ?? $id),
                    'component' => (string) ($relationship['product_reference'] ?? ''),
                    'platform' => (string) ($relationship['relates_to_product_reference'] ?? ''),
                ];
            }
        }

        do {
            $progress = false;
            foreach ($pending as $id => $relationship) {
                // Siemens and Schneider number their products ("1", "2"): PHP turns such keys into ints.
                $id = (string) $id;
                // A reference another pending relationship will produce: wait for it.
                if (isset($pending[$relationship['component']]) || isset($pending[$relationship['platform']])) {
                    continue;
                }
                unset($pending[$id]);
                $progress = true;
                $product = 'external_component_of' === $relationship['category']
                    ? $this->containingPlatform($id, $relationship['name'], $out[$relationship['platform']] ?? null)
                    : $this->installedComponent($id, $relationship['name'], $out[$relationship['component']] ?? null, $out[$relationship['platform']] ?? null);
                if (null !== $product) {
                    $out[$id] = $product;
                }
            }
        } while ($progress && [] !== $pending);
    }

    private function installedComponent(string $id, string $name, ?CsafProduct $component, ?CsafProduct $platform): ?CsafProduct
    {
        if (null === $component) {
            return null;
        }

        return new CsafProduct(
            productId: $id,
            name: $name,
            vendorToken: $component->vendorToken,
            productToken: $component->productToken,
            range: $component->range,
            rawVersionText: $component->rawVersionText,
            cpe: $component->cpe,
            asPlatform: null === $platform ? null : new CsafProduct(
                productId: $id,
                name: $name,
                vendorToken: $platform->vendorToken,
                productToken: $platform->productToken,
                range: $component->range,
                rawVersionText: $component->rawVersionText,
                cpe: $platform->cpe,
            ),
        );
    }

    private function containingPlatform(string $id, string $name, ?CsafProduct $platform): ?CsafProduct
    {
        if (null === $platform) {
            return null;
        }

        return new CsafProduct(
            productId: $id,
            name: $name,
            vendorToken: $platform->vendorToken,
            productToken: $platform->productToken,
            range: $platform->range,
            rawVersionText: $platform->rawVersionText,
            cpe: $platform->cpe,
            asPlatform: null === $platform->asPlatform ? null : new CsafProduct(
                productId: $id,
                name: $name,
                vendorToken: $platform->asPlatform->vendorToken,
                productToken: $platform->asPlatform->productToken,
                range: $platform->asPlatform->range,
                rawVersionText: $platform->asPlatform->rawVersionText,
                cpe: $platform->asPlatform->cpe,
            ),
        );
    }

    /**
     * Top-level `full_product_names` have no branch context, so identity can only come from a
     * CPE. Entries without one are skipped — there is nothing to compare them against.
     *
     * @param array<int, array<string, mixed>>|mixed $nodes
     * @param array<string, CsafProduct>             $out
     */
    private function collectFromFullProductNames(mixed $nodes, array &$out): void
    {
        if (!\is_array($nodes)) {
            return;
        }
        foreach ($nodes as $node) {
            if (!\is_array($node)) {
                continue;
            }
            $id = (string) ($node['product_id'] ?? '');
            $cpe = $this->cpeFromIdentificationHelper($node['product_identification_helper'] ?? null);
            if ('' === $id || null === $cpe) {
                continue;
            }
            $product = $this->buildProduct($id, (string) ($node['name'] ?? $id), $cpe, null, null, null);
            if (null !== $product) {
                $out[$id] = $product;
            }
        }
    }

    /**
     * Walks the recursive `branches` tree carrying the nearest `vendor`, `product_name` /
     * `product_family` and `product_version` / `product_version_range` names down the path, and
     * emits one {@see CsafProduct} per node that carries a `product` payload.
     *
     * The version branch name is the source of the affected range: BSI writes `<7.6.4` there
     * (and attaches no CPE), SICK `<=2026.1.0`, Siemens the canonical `vers:intdot/>=3.1.6|<3.1.7`.
     * The former sibling-CPE heuristic — borrow the fixed sibling's CPE and wildcard its version —
     * is exactly what turned `<7.6.4` into "every FortiOS" (F1) and is gone.
     *
     * What a sibling CPE may still lend is its *identity*: every leaf in one sibling list sits
     * under the same product, so when the siblings' CPEs agree on one vendor/product pair, a leaf
     * without CPE takes that pair instead of the branch names. That keeps BSI's "Open Source" /
     * "OPNsense" range node on the same identity (`opnsense`/`opnsense`) as its fixed sibling
     * with `cpe:/a:opnsense:opnsense:26.1.8` — the version bound still comes from its own name.
     *
     * Checked against 72 current documents of all providers plus 60 BSI ones (#357, 2026-11-30):
     * 211 leaves took a sibling identity, none wrongly. Requiring the leaf's name to mention the
     * product would have broken four correct ones — renamed products such as "integrated Dell
     * Remote Access Controller" (`dell/idrac`) and "IBM Storage Scale" (`ibm/spectrum_scale`).
     *
     * @param array<int, array<string, mixed>>|mixed                              $branches
     * @param array{vendor: string|null, product: string|null, version: string|null} $context
     * @param array<string, CsafProduct>                                          $out
     */
    private function walkBranches(mixed $branches, array $context, array &$out): void
    {
        if (!\is_array($branches)) {
            return;
        }

        $siblingIdentity = $this->siblingIdentity($branches);

        foreach ($branches as $branch) {
            if (!\is_array($branch)) {
                continue;
            }
            $ctx = $context;
            $category = (string) ($branch['category'] ?? '');
            $name = trim((string) ($branch['name'] ?? ''));
            switch ($category) {
                case 'vendor':
                    $ctx['vendor'] = $name;
                    break;
                case 'product_name':
                case 'product_family':
                    $ctx['product'] = $name;
                    break;
                case 'product_version':
                case 'product_version_range':
                    $ctx['version'] = $name;
                    break;
            }

            $payload = $branch['product'] ?? null;
            if (\is_array($payload)) {
                $id = (string) ($payload['product_id'] ?? '');
                if ('' !== $id) {
                    $product = $this->buildProduct(
                        $id,
                        (string) ($payload['name'] ?? $id),
                        $this->cpeFromIdentificationHelper($payload['product_identification_helper'] ?? null),
                        $ctx['vendor'],
                        $ctx['product'],
                        $ctx['version'],
                        $siblingIdentity,
                    );
                    if (null !== $product) {
                        $out[$id] = $product;
                    }
                }
            }

            $this->walkBranches($branch['branches'] ?? [], $ctx, $out);
        }
    }

    /**
     * The one vendor/product pair the CPEs in a sibling list agree on, or null when the siblings
     * carry no CPE or disagree (a `product_name` list mixing several products).
     *
     * @param array<int, mixed> $branches
     *
     * @return array{vendor: string, product: string}|null
     */
    private function siblingIdentity(array $branches): ?array
    {
        $identity = null;
        foreach ($branches as $branch) {
            if (!\is_array($branch) || !\is_array($branch['product'] ?? null)) {
                continue;
            }
            $cpe = $this->cpeFromIdentificationHelper($branch['product']['product_identification_helper'] ?? null);
            $tokens = null === $cpe ? null : $this->cpeTokenParser->parseTokens($cpe);
            if (null === $tokens) {
                continue;
            }
            $pair = ['vendor' => $tokens['vendor'], 'product' => $tokens['product']];
            if (null === $identity) {
                $identity = $pair;
            } elseif ($identity !== $pair) {
                return null;
            }
        }

        return $identity;
    }

    /**
     * Identity: the leaf's own CPE tokens, else the pair its siblings' CPEs agree on, else the
     * normalised branch names. Range: the version branch name when there is one, otherwise the
     * CPE's version component, otherwise every version. Returns null only when nothing at all
     * identifies the product.
     *
     * @param array{vendor: string, product: string}|null $siblingIdentity
     */
    private function buildProduct(string $id, string $name, ?string $cpe, ?string $vendorName, ?string $productName, ?string $versionName, ?array $siblingIdentity = null): ?CsafProduct
    {
        $tokens = null === $cpe ? null : $this->cpeTokenParser->parseTokens($cpe);
        $vendorToken = $tokens['vendor'] ?? $siblingIdentity['vendor'] ?? KeyNormaliser::normalise((string) $vendorName);
        $productToken = $tokens['product'] ?? $siblingIdentity['product'] ?? KeyNormaliser::normalise((string) $productName);
        if ('' === $vendorToken && '' === $productToken) {
            return null;
        }

        if (null !== $versionName) {
            $raw = $versionName;
        } elseif (null !== $tokens && null !== $tokens['version']) {
            $raw = $tokens['version'];
        } else {
            $raw = '';
        }

        return new CsafProduct(
            productId: $id,
            name: $name,
            vendorToken: $vendorToken,
            productToken: $productToken,
            range: VersionRange::fromText($raw),
            rawVersionText: $raw,
            cpe: $cpe,
        );
    }

    private function cpeFromIdentificationHelper(mixed $helper): ?string
    {
        if (!\is_array($helper)) {
            return null;
        }
        $cpe = $helper['cpe'] ?? null;

        return \is_string($cpe) && '' !== $cpe ? $cpe : null;
    }

    /**
     * `known_affected`, `first_affected` and `last_affected` are the affected side (D8, #353).
     * `under_investigation` is carried separately: the upserter reports it fail-open with its own
     * reason (#353; BSI TR-03191 §4.5 has vendors publish exactly that status within 48 hours of a
     * BSI warning). `known_not_affected` is carried along only so the upserter
     * can flag a vendor's later correction on an existing entry (#57) — it never creates a row. `fixed`/`first_fixed` feed the
     * fix note. The former BSI "-fixed sibling" heuristic is gone: the fix version now comes from
     * the affected range's upper bound (`<7.6.4` → fixed from 7.6.4), which is what the document
     * actually states.
     *
     * @param array<int, array<string, mixed>>|mixed $vulnerabilities
     * @param array<string, list<string>>            $productGroups   group id → product ids
     *
     * @return list<CsafVulnerability>
     */
    private function parseVulnerabilities(mixed $vulnerabilities, array $productGroups = []): array
    {
        if (!\is_array($vulnerabilities)) {
            return [];
        }

        $out = [];
        foreach ($vulnerabilities as $v) {
            if (!\is_array($v)) {
                continue;
            }

            $cve = isset($v['cve']) ? (string) $v['cve'] : null;
            $title = isset($v['title']) ? (string) $v['title'] : null;

            $productStatus = \is_array($v['product_status'] ?? null) ? $v['product_status'] : [];
            $knownAffected = $this->stringList($productStatus['known_affected'] ?? []);
            $firstAffected = $this->stringList($productStatus['first_affected'] ?? []);
            $lastAffected = $this->stringList($productStatus['last_affected'] ?? []);
            $fixed = $this->stringList($productStatus['fixed'] ?? []);
            $firstFixed = $this->stringList($productStatus['first_fixed'] ?? []);
            $knownNotAffected = $this->stringList($productStatus['known_not_affected'] ?? []);
            $underInvestigation = $this->stringList($productStatus['under_investigation'] ?? []);

            // #353: `last_affected` is affected (CSAF 2.0 §3.2.3.9) — Open-Xchange and KUNBUS use it.
            $affectedIds = array_values(array_unique([...$knownAffected, ...$firstAffected, ...$lastAffected]));
            $fixedIds = array_values(array_unique([...$fixed, ...$firstFixed]));

            $cvssScore = $this->extractCvssScore($v['scores'] ?? []);

            $notes = $this->extractNotes($v['notes'] ?? [], ['description', 'summary', 'details']);
            $remediations = $this->extractRemediations($v['remediations'] ?? [], $productGroups);

            $out[] = new CsafVulnerability(
                cve: $cve,
                title: $title,
                cvssScore: $cvssScore,
                knownAffectedProductIds: $affectedIds,
                fixedProductIds: $fixedIds,
                notes: $notes,
                remediations: $remediations,
                knownNotAffectedProductIds: array_values(array_unique($knownNotAffected)),
                underInvestigationProductIds: array_values(array_diff(array_unique($underInvestigation), $affectedIds)),
            );
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $val): array
    {
        if (!\is_array($val)) {
            return [];
        }
        $out = [];
        foreach ($val as $item) {
            if (\is_string($item) && '' !== $item) {
                $out[] = $item;
            }
        }

        return $out;
    }

    /**
     * @param array<int, array<string, mixed>>|mixed $scores
     */
    private function extractCvssScore(mixed $scores): ?float
    {
        if (!\is_array($scores)) {
            return null;
        }

        // Audit L10: one vulnerability may carry several score entries (e.g. per product). Keep the
        // WORST (max) base score per version, not whichever happens to come last in the array.
        $v31 = null;
        $v30 = null;
        $v2 = null;
        foreach ($scores as $entry) {
            if (!\is_array($entry)) {
                continue;
            }
            // #356: CVSS v2 only as a fallback when no v3 score exists — its bands differ (no
            // Critical), but a v2-only advisory used to get no score at all and could fall under
            // the severity threshold unseen.
            if (\is_array($entry['cvss_v2'] ?? null) && is_numeric($score = $entry['cvss_v2']['baseScore'] ?? null)) {
                $v2 = null === $v2 ? (float) $score : max($v2, (float) $score);
            }
            if (isset($entry['cvss_v3_1']) && \is_array($entry['cvss_v3_1'])) {
                $score = $entry['cvss_v3_1']['baseScore'] ?? null;
                if (is_numeric($score)) {
                    $v31 = null === $v31 ? (float) $score : max($v31, (float) $score);
                }
            } elseif (isset($entry['cvss_v3']) && \is_array($entry['cvss_v3'])) {
                $version = (string) ($entry['cvss_v3']['version'] ?? '');
                $score = $entry['cvss_v3']['baseScore'] ?? null;
                if (is_numeric($score)) {
                    if ('3.1' === $version) {
                        $v31 = null === $v31 ? (float) $score : max($v31, (float) $score);
                    } else {
                        $v30 = null === $v30 ? (float) $score : max($v30, (float) $score);
                    }
                }
            } elseif (isset($entry['cvss_v3_0']) && \is_array($entry['cvss_v3_0'])) {
                $score = $entry['cvss_v3_0']['baseScore'] ?? null;
                if (is_numeric($score)) {
                    $v30 = null === $v30 ? (float) $score : max($v30, (float) $score);
                }
            }
        }

        return $v31 ?? $v30 ?? $v2;
    }

    /**
     * @param array<int, array<string, mixed>>|mixed $notes
     * @param list<string>                           $categories
     *
     * @return list<string>
     */
    private function extractNotes(mixed $notes, array $categories): array
    {
        if (!\is_array($notes)) {
            return [];
        }
        $out = [];
        foreach ($notes as $note) {
            if (!\is_array($note)) {
                continue;
            }
            $category = (string) ($note['category'] ?? '');
            if (!\in_array($category, $categories, true)) {
                continue;
            }
            $text = (string) ($note['text'] ?? '');
            if ('' !== $text) {
                $out[] = $text;
            }
        }

        return $out;
    }

    /**
     * CSAF 2.0 §3.2.3.11 remediations with their structure (#415): category, products, date, URL,
     * restart requirement. Without the category a bare details text loses the distinction between a
     * vendor patch, a workaround and "no fix planned". A remediation without details is dropped, as
     * before — it would be an empty line in the mitigation history.
     *
     * @param array<int, array<string, mixed>>|mixed $remediations
     * @param array<string, list<string>>            $productGroups group id → product ids
     *
     * @return list<CsafRemediation>
     */
    private function extractRemediations(mixed $remediations, array $productGroups = []): array
    {
        if (!\is_array($remediations)) {
            return [];
        }
        $out = [];
        foreach ($remediations as $rem) {
            if (!\is_array($rem)) {
                continue;
            }
            $details = trim((string) ($rem['details'] ?? ''));
            if ('' === $details) {
                continue;
            }
            $productIds = $this->stringList($rem['product_ids'] ?? []);
            foreach ($this->stringList($rem['group_ids'] ?? []) as $groupId) {
                array_push($productIds, ...($productGroups[$groupId] ?? []));
            }
            $date = trim((string) ($rem['date'] ?? ''));
            $url = trim((string) ($rem['url'] ?? ''));
            // CSAF 2.0 §3.2.3.11.11: restart_required is an object {category, details?} —
            // category=='none' means no restart, anything else (machine/service/parent/…) does.
            $restart = $rem['restart_required'] ?? null;
            $out[] = new CsafRemediation(
                category: (string) ($rem['category'] ?? ''),
                details: $details,
                productIds: array_values(array_unique($productIds)),
                date: '' !== $date ? $date : null,
                url: '' !== $url ? $url : null,
                restart: \is_array($restart) && isset($restart['category']) && \is_string($restart['category']) && 'none' !== $restart['category'] ? $restart['category'] : null,
            );
        }

        return $out;
    }

    /**
     * `product_tree.product_groups` (CSAF 2.0 §3.1.6): group id → member product ids.
     *
     * @param array<string, mixed>|mixed $productTree
     *
     * @return array<string, list<string>>
     */
    private function productGroups(mixed $productTree): array
    {
        $groups = \is_array($productTree) && \is_array($productTree['product_groups'] ?? null) ? $productTree['product_groups'] : [];
        $out = [];
        foreach ($groups as $group) {
            if (\is_array($group) && isset($group['group_id'])) {
                $out[(string) $group['group_id']] = $this->stringList($group['product_ids'] ?? []);
            }
        }

        return $out;
    }
}
