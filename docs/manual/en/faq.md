<!--
SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net

SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Frequently asked questions (FAQ)

Answers to common questions about your daily work with OdinShield.

<div class="manual-feature-grid">
    <div class="manual-feature-card">
        <h4>Vulnerabilities</h4>
        <p>Questions about visibility, status workflow, and risk assessment.</p>
    </div>
    <div class="manual-feature-card">
        <h4>Inventory</h4>
        <p>Questions about software creation, reviews, and successor versions.</p>
    </div>
    <div class="manual-feature-card">
        <h4>CSAF imports</h4>
        <p>Questions about automation and matching.</p>
    </div>
    <div class="manual-feature-card">
        <h4>General</h4>
        <p>Questions about the license, third-party components, and the software bill of materials.</p>
    </div>
</div>

## Vulnerabilities & workflow

<details>
    <summary>Why am I no longer seeing this vulnerability?</summary>
    <div>
        Possible reasons:
        <ul>
            <li>You are no longer responsible (someone else was assigned).</li>
            <li>You were removed from a user group.</li>
            <li>The vulnerability was <strong>closed</strong>, and your list is filtered by <strong>Active</strong> – for example because you opened it from a dashboard card. By default, the list shows all statuses. To see closed vulnerabilities, select <strong>All Statuses</strong>, <strong>Inactive</strong>, or <strong>Closed</strong> in the status filter.</li>
        </ul>
    </div>
</details>

<details>
    <summary>Why can't I close a vulnerability?</summary>
    <div>
        Final closing is reserved for the <strong>ISO</strong> (four-eyes principle). Set the status to <strong>Resolved</strong> and ask your ISO for approval.
    </div>
</details>

<details>
    <summary>Why can't I delete a vulnerability?</summary>
    <div>
        Deleting, like closing, is reserved for the <strong>ISO</strong>. If a finding does not apply to an asset group, set the occurrence to <strong>Not Affected</strong> instead of removing the group (see <a href="schwachstellen">Manage vulnerabilities</a>). A genuine mis-entry is deleted by the ISO.
    </div>
</details>

<details>
    <summary>The import says "Security patch available" – why is the vulnerability still Open?</summary>
    <div>
        Because the import never changes the status itself. It leaves the note and the flag; confirming that the patch is installed stays with you. Set the occurrence to <strong>Resolved</strong> once the update is live.
    </div>
</details>

<details>
    <summary>Do I have to handle each occurrence individually?</summary>
    <div>
        Usually yes: each occurrence is its own instance in an asset group. Remediation may look different per group (for example, a patch or a configuration change).
        As an <strong>ISO</strong>, you can set all occurrences that aren't done yet of one or more vulnerabilities to the same status in one step. Use the <strong>Set status</strong> bulk action in the vulnerability list. You choose <strong>Resolved</strong>, <strong>Risk Accepted</strong>, or <strong>Deferred</strong>, which closes or defers the vulnerability (see <a href="schwachstellen#bulk-action-several-vulnerabilities-at-once">Bulk action</a>).
    </div>
</details>

## Inventory & software

<details>
    <summary>Why can't I create new software?</summary>
    <div>
        Creating software is reserved for Software Owners and ISOs. As the person responsible for existing software, you may edit it.
    </div>
</details>

<details id="successor-version">
    <summary>What happens when I create a successor version?</summary>
    <div>
        OdinShield asks you per asset group whether it stays on the old version or migrates to the new one. This creates a seamless history.
        You keep the old version active or mark it inactive. Its <strong>end of security updates</strong> stays as it is – switching versions in-house does not end the vendor's updates.
    </div>
</details>

## Automation (CSAF)

<details>
    <summary>Why am I not receiving automatic vulnerabilities?</summary>
    <div>
        Check these five things:
        <ul>
            <li>The software's <strong>maintenance source</strong> is <strong>Import</strong>, and both software and vendor are <strong>Active</strong>.</li>
            <li>The software is assigned to at least one <strong>asset group</strong>.</li>
            <li><strong>Vendor Key</strong> and <strong>Product Key</strong> read the way advisories name the product – otherwise add an alias name.</li>
            <li>The advisory is rated at least <strong>Medium</strong> – lower-rated advisories are not imported.</li>
            <li>The advisory was published or updated <strong>after</strong> the software was added or corrected. The import does not check older advisories again on its own – your administration can catch up on them with <code>odinshield:csaf:rewind</code>.</li>
        </ul>
        A version without a leading number is never the cause: it matches every advisory. How the comparison works is described in <a href="inventar">Maintaining the inventory</a>.
    </div>
</details>

<details>
    <summary>Do I still need to maintain CPE IDs?</summary>
    <div>
        No. The CPE field is gone since version 2.2.0. When an advisory carries a CPE ID, OdinShield uses only its vendor and product part and compares it with your keys.
    </div>
</details>

<details>
    <summary>Why was a vulnerability reported although my patch level is already newer?</summary>
    <div>
        Because the inventory usually keeps the version at major/minor level ("7.6") while the advisory states the bound at patch level ("below 7.6.4"). OdinShield reports it anyway – it would rather report once too often than miss one. In the <strong>Advisory</strong> tab, the text under <strong>Description from the source</strong> ends with the section <code>## Matched because</code> (English), which names the compared range. If your patch level is past that bound, set the occurrence to <strong>Not Affected</strong> or record the version with its patch level – see <a href="inventar">Maintaining the inventory</a>.
    </div>
</details>

<details>
    <summary>Where do the EPSS Score and "Actively exploited in the wild" come from?</summary>
    <div>
        From the original sources FIRST.org (EPSS) and CISA KEV, once a day for every vulnerability with a CVE ID that is not yet in a terminal status – including those entered by hand.
    </div>
</details>

<details id="import-status">
    <summary>What does the import status show, and what do "Auto-paused" and "Reads nothing" mean?</summary>
    <div>
        <p><strong>System → Import Status</strong> (administrator only) shows, per source of the automatic imports, when it last ran and last succeeded and which error occurred last. For every CSAF source the column <strong>Documents (7 days)</strong> shows how many advisories the feed listed in that time, how many were read and evaluated, and how many are still pending, failed or given up. Given-up documents expand to their address and error. The page is read-only.</p>
        <ul>
            <li><strong>Auto-paused:</strong> The source failed three times in a row, and OdinShield no longer polls it. ISOs and administrators receive an email and see a warning on the dashboard. Once the cause is fixed (usually network, proxy or a changed address at the provider), your system administration resumes the source with a console command: <code>odinshield:csaf:resume</code> for CSAF sources, <code>odinshield:exploitation:resume</code> for the EPSS and KEV enrichment.</li>
            <li><strong>Reads nothing:</strong> The feed lists advisories, but none of them was read. Every run still counts as successful, and new advisories do not arrive. Report it to your system administration. After the fix, the next run catches up on the advisories of the last 90 days by itself.</li>
            <li><strong>… read but pending again at once:</strong> after every run OdinShield checks that the advisories it read are stored as done. These are not and would be read again on every run. Report it to your system administration; the application log says "CSAF ledger does not settle".</li>
            <li><strong>… without a recognised affected product:</strong> advisories in which OdinShield could not recognise any affected product. For single advisories that is normal, for example when a vendor only reports "not affected". When it is most advisories of one source, the note turns yellow: OdinShield then probably does not understand that vendor's format. Report it to your system administration.</li>
            <li><strong>… does not match the provider's checksum</strong> or <strong>… with an invalid signature:</strong> OdinShield compares every advisory with the checksum and the digital signature the provider publishes for it. If either does not match, the advisory was changed after signing – at the provider or on the way. OdinShield still takes it over and reports it here. Check the affected entries against the advisory on the provider's website and inform your system administration; the application log lists the addresses.</li>
        </ul>
    </div>
</details>

<details id="csaf-sources">
    <summary>Where do the CSAF sources come from, and why are the CERT@VDE vendors disabled?</summary>
    <div>
        <p>On every import run OdinShield reads two directories of CSAF providers and adds new providers as sources by itself. Under <strong>System → Import Status</strong> (administrator only), every source shows its origin below its name and key.</p>
        <ul>
            <li><strong>Origin: BSI</strong> – the providers the BSI lists, such as Siemens, Schneider Electric, ABB and SICK, plus the BSI's own warning and information service. They are enabled right away – except Red Hat, which is also added disabled.</li>
            <li><strong>Origin: CERT@VDE</strong> – around 40 automation (OT) vendors, such as Phoenix Contact, WAGO, Beckhoff, Festo, Pilz and CODESYS. They are added <strong>disabled</strong>, because an installation usually needs only a few of them.</li>
            <li><strong>Origin: added by hand</strong> – sources your system administration created with <code>odinshield:csaf:provider-add</code>.</li>
        </ul>
        <p>The import status lists disabled sources collapsed below the active ones, behind <strong>Show … disabled sources</strong>.</p>
        <p>If products of a CERT@VDE vendor are in your inventory, ask your system administration to enable that source: <code>odinshield:csaf:provider-toggle enable &lt;key&gt;</code>. The source's first run catches up on the advisories of the last 90 days.</p>
    </div>
</details>

## General

<details id="legal">
    <summary>What is on the "Legal notices" page?</summary>
    <div>
        You reach the <strong>Legal notices</strong> page through the link in the footer. It states OdinShield's license (GNU AGPL v3) and the third-party components in use with their licenses. ISOs and administrators also find the software bill of materials (SBOM) of this installation there for download.
    </div>
</details>

## What's next

If a technical term is unclear, our lexicon will help you:

<div class="manual-next-action">
    <div class="manual-next-action-label">Recommended Next Step</div>
    <h3 class="manual-next-action-title">Glossary & Terms</h3>
    <p class="manual-next-action-text">Look up technical terms like CVE, EPSS, or effective risk in our glossary.</p>
    <a href="glossar" class="manual-next-action-button">
        To Chapter: Glossary
        <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14M12 5l7 7-7 7"/></svg>
    </a>
</div>
