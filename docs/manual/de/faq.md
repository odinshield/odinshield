<!--
SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net

SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Häufige Fragen (FAQ)

Antworten auf Fragen, die in der täglichen Arbeit mit OdinShield immer wieder auftauchen.

<div class="manual-feature-grid">
    <div class="manual-feature-card">
        <h4>Schwachstellen</h4>
        <p>Fragen zu Sichtbarkeit, Status-Workflow und Risiko-Bewertung.</p>
    </div>
    <div class="manual-feature-card">
        <h4>Inventar</h4>
        <p>Fragen zu Software-Anlage, Reviews und Nachfolgerversionen.</p>
    </div>
    <div class="manual-feature-card">
        <h4>CSAF-Importe</h4>
        <p>Fragen zur Automatisierung und zum Abgleich.</p>
    </div>
    <div class="manual-feature-card">
        <h4>Allgemeines</h4>
        <p>Fragen zu Lizenz, Fremdkomponenten und Software-Stückliste.</p>
    </div>
</div>

## Schwachstellen & Workflow

<details>
    <summary>Warum sehe ich diese Schwachstelle plötzlich nicht mehr?</summary>
    <div>
        Mögliche Gründe:
        <ul>
            <li>Sie sind nicht mehr verantwortlich (jemand anderes wurde zugewiesen).</li>
            <li>Sie wurden aus einer Nutzergruppe entfernt.</li>
            <li>Die Schwachstelle wurde <strong>geschlossen</strong>, und Ihre Liste filtert auf <strong>Aktiv</strong> – etwa weil Sie über eine Dashboard-Karte gekommen sind. Ohne gesetzten Filter zeigt die Liste alle Status. Wählen Sie im Statusfilter <strong>Alle Status</strong>, <strong>Inaktiv</strong> oder <strong>Geschlossen</strong>.</li>
        </ul>
    </div>
</details>

<details>
    <summary>Warum kann ich eine Schwachstelle nicht schließen?</summary>
    <div>
        Das endgültige Schließen ist dem <strong>ISB</strong> vorbehalten (Vier-Augen-Prinzip). Setzen Sie den Status auf <strong>Behoben</strong> und bitten Sie Ihren ISB um Abnahme.
    </div>
</details>

<details>
    <summary>Warum kann ich eine Schwachstelle nicht löschen?</summary>
    <div>
        Löschen ist wie das Schließen dem <strong>ISB</strong> vorbehalten. Trifft ein Befund auf eine Asset-Gruppe nicht zu, setzen Sie das Vorkommen auf <strong>Nicht betroffen</strong>, statt die Gruppe zu entfernen (siehe <a href="schwachstellen">Schwachstellen verwalten</a>). Einen echten Fehleintrag lässt der ISB löschen.
    </div>
</details>

<details>
    <summary>Der Import meldet „Sicherheitspatch verfügbar" – warum steht die Schwachstelle noch auf Offen?</summary>
    <div>
        Weil der Import den Status nie selbst ändert. Er hinterlässt den Hinweis und das Kennzeichen, die Bestätigung, dass der Patch eingespielt ist, bleibt bei Ihnen. Setzen Sie das Vorkommen auf <strong>Behoben</strong>, sobald das Update aktiv ist.
    </div>
</details>

<details>
    <summary>Muss ich jedes Vorkommen einzeln bearbeiten?</summary>
    <div>
        Im Normalfall ja: Jedes Vorkommen ist eine eigene Instanz in einer Asset-Gruppe. Die Behebung kann pro Gruppe unterschiedlich aussehen (z. B. Patch vs. Konfigurationsänderung).
        Als <strong>ISB</strong> setzen Sie alle noch nicht erledigten Vorkommen einer oder mehrerer Schwachstellen in einem Schritt auf denselben Status. Nutzen Sie dazu die Sammelaktion <strong>Status setzen</strong> in der Schwachstellenliste. Zur Wahl stehen <strong>Behoben</strong>, <strong>Risiko akzeptiert</strong> und <strong>Zurückgestellt</strong>; die Schwachstelle wird damit geschlossen bzw. zurückgestellt (siehe <a href="schwachstellen#sammelaktion-mehrere-schwachstellen-auf-einmal">Sammelaktion</a>).
    </div>
</details>

## Inventar & Software

<details>
    <summary>Warum kann ich keine neue Software anlegen?</summary>
    <div>
        Die Anlage von Software ist Software-Ownern und ISBs vorbehalten. Als Verantwortlicher einer bestehenden Software dürfen Sie diese jedoch bearbeiten.
    </div>
</details>

<details id="nachfolgerversion">
    <summary>Was passiert beim Anlegen einer Nachfolgerversion?</summary>
    <div>
        OdinShield fragt Sie pro Asset-Gruppe, ob diese auf der alten Version bleibt oder zur neuen migriert wird. So entsteht eine lückenlose Historie.
        Die alte Version lassen Sie aktiv oder setzen sie inaktiv. Ihr <strong>Ende der Sicherheitsupdates</strong> bleibt dabei unverändert – der Versionswechsel bei Ihnen beendet die Updates des Herstellers nicht.
    </div>
</details>

## Automatisierung (CSAF)

<details>
    <summary>Warum erhalte ich keine automatischen Schwachstellen?</summary>
    <div>
        Prüfen Sie diese fünf Punkte:
        <ul>
            <li>Die <strong>Pflege-Quelle</strong> der Software steht auf <strong>Import</strong>, Software und Hersteller sind <strong>Aktiv</strong>.</li>
            <li>Die Software ist mindestens einer <strong>Asset-Gruppe</strong> zugeordnet.</li>
            <li><strong>Vendor-Key</strong> und <strong>Product-Key</strong> lauten so, wie Advisories das Produkt nennen – sonst hilft ein Alias-Name.</li>
            <li>Die Meldung ist mindestens mit <strong>Mittel</strong> bewertet – niedriger bewertete Meldungen werden nicht importiert.</li>
            <li>Die Meldung ist <strong>nach</strong> dem Anlegen oder Korrigieren der Software erschienen oder aktualisiert worden. Ältere Meldungen prüft der Import nicht von selbst erneut – Ihre Administration kann sie mit <code>odinshield:csaf:rewind</code> nachholen.</li>
        </ul>
        Eine Version ohne führende Zahl ist nie die Ursache: sie trifft jede Meldung. Wie der Abgleich arbeitet, beschreibt das Kapitel <a href="inventar">Inventar pflegen</a>.
    </div>
</details>

<details>
    <summary>Muss ich noch CPE-IDs pflegen?</summary>
    <div>
        Nein. Das Feld CPE gibt es seit Version 2.2.0 nicht mehr. Trägt eine Meldung eine CPE-ID, nutzt OdinShield daraus nur den Hersteller- und Produkt-Anteil und vergleicht ihn mit Ihren Keys.
    </div>
</details>

<details>
    <summary>Warum wurde eine Schwachstelle gemeldet, obwohl mein Patch-Stand schon neuer ist?</summary>
    <div>
        Weil das Inventar die Version meist nur auf Major/Minor-Ebene führt („7.6"), das Advisory die Grenze aber auf Patch-Ebene nennt („unterhalb 7.6.4"). OdinShield meldet in diesem Fall bewusst – lieber einmal zu viel. Im Reiter <strong>Advisory</strong> endet der Text unter <strong>Beschreibung aus der Quelle</strong> mit dem Abschnitt <code>## Matched because</code> (englisch), der den verglichenen Bereich nennt. Liegt Ihr Patch-Stand darüber, setzen Sie das Vorkommen auf <strong>Nicht betroffen</strong> oder pflegen Sie die Version mit Patch-Stand – siehe <a href="inventar">Inventar pflegen</a>.
    </div>
</details>

<details>
    <summary>Woher kommen EPSS-Score und „Wird aktiv ausgenutzt"?</summary>
    <div>
        Aus den Originalquellen FIRST.org (EPSS) und CISA KEV, einmal täglich für jede noch nicht abgeschlossene Schwachstelle mit CVE-ID – auch für von Hand erfasste.
    </div>
</details>

<details id="importstatus">
    <summary>Was zeigt der Importstatus, und was bedeuten „Automatisch pausiert“ und „Liest nichts“?</summary>
    <div>
        <p>Unter <strong>Systemverwaltung → Importstatus</strong> (nur Administrator) sehen Sie je Quelle der automatischen Importe, wann sie zuletzt lief und erfolgreich war und welcher Fehler zuletzt auftrat. Für jede CSAF-Quelle zeigt die Spalte <strong>Dokumente (7 Tage)</strong>, wie viele Meldungen der Feed in dieser Zeit gelistet hat, wie viele gelesen und ausgewertet wurden und wie viele noch offen, fehlgeschlagen oder aufgegeben sind. Aufgegebene Dokumente lassen sich mit Adresse und Fehler aufklappen. Die Seite ist nur zum Lesen.</p>
        <ul>
            <li><strong>Automatisch pausiert:</strong> Die Quelle ist dreimal hintereinander fehlgeschlagen, OdinShield fragt sie nicht mehr ab. ISB und Administratoren erhalten dazu eine E-Mail und sehen einen Warnhinweis auf dem Dashboard. Ist die Ursache behoben (meist Netz, Proxy oder eine geänderte Adresse beim Anbieter), setzt Ihre Systemverwaltung die Quelle per Konsolenbefehl fort: <code>odinshield:csaf:resume</code> für CSAF-Quellen, <code>odinshield:exploitation:resume</code> für die Anreicherung mit EPSS und KEV.</li>
            <li><strong>Liest nichts:</strong> Der Feed listet Meldungen, aber keine davon wurde gelesen. Jeder Lauf gilt trotzdem als erfolgreich, und neue Meldungen kommen nicht an. Melden Sie das Ihrer Systemverwaltung. Nach der Korrektur holt der nächste Lauf die Meldungen der letzten 90 Tage von selbst nach.</li>
            <li><strong>… gelesen, aber gleich wieder offen:</strong> OdinShield prüft nach jedem Lauf, ob die gelesenen Meldungen als erledigt gespeichert sind. Diese hier wären es nicht und würden bei jedem Lauf erneut gelesen. Melden Sie das Ihrer Systemverwaltung; im Anwendungsprotokoll steht dazu „CSAF ledger does not settle“.</li>
            <li><strong>… ohne erkanntes betroffenes Produkt:</strong> Meldungen, in denen OdinShield kein betroffenes Produkt erkennen konnte. Bei einzelnen Meldungen ist das normal, etwa wenn ein Hersteller nur „nicht betroffen“ meldet. Ist es die Mehrzahl der Meldungen einer Quelle, erscheint der Hinweis in Gelb: Dann versteht OdinShield vermutlich das Format dieses Herstellers nicht. Melden Sie das Ihrer Systemverwaltung.</li>
            <li><strong>… passt nicht zur Prüfsumme</strong> oder <strong>… mit ungültiger Signatur:</strong> OdinShield vergleicht jede Meldung mit der Prüfsumme und der digitalen Signatur, die der Anbieter dazu veröffentlicht. Passt eines davon nicht, wurde die Meldung nach dem Signieren verändert – beim Anbieter oder auf dem Weg. OdinShield übernimmt sie trotzdem und meldet das hier. Prüfen Sie die betroffenen Einträge mit der Meldung auf der Website des Anbieters und informieren Sie Ihre Systemverwaltung; im Anwendungsprotokoll stehen die Adressen.</li>
        </ul>
    </div>
</details>

<details id="csaf-quellen">
    <summary>Woher kommen die CSAF-Quellen, und warum sind die CERT@VDE-Hersteller deaktiviert?</summary>
    <div>
        <p>OdinShield liest bei jedem Importlauf zwei Verzeichnisse von CSAF-Anbietern und trägt neue Anbieter selbst als Quelle ein. Unter <strong>Systemverwaltung → Importstatus</strong> (nur Administrator) steht bei jeder Quelle unter Name und Schlüssel, woher sie stammt.</p>
        <ul>
            <li><strong>Herkunft: BSI</strong> – Die vom BSI gelisteten Anbieter, etwa Siemens, Schneider Electric, ABB und SICK, dazu der Warn- und Informationsdienst des BSI selbst. Sie sind sofort aktiv – bis auf Red Hat, das ebenfalls deaktiviert eingetragen wird.</li>
            <li><strong>Herkunft: CERT@VDE</strong> – Rund 40 Hersteller aus der Automatisierungstechnik, etwa Phoenix Contact, WAGO, Beckhoff, Festo, Pilz und CODESYS. Sie werden <strong>deaktiviert</strong> eingetragen, denn eine Installation braucht meist nur wenige davon.</li>
            <li><strong>Herkunft: von Hand eingetragen</strong> – Quellen, die Ihre Systemverwaltung mit <code>odinshield:csaf:provider-add</code> angelegt hat.</li>
        </ul>
        <p>Deaktivierte Quellen zeigt der Importstatus zugeklappt unter den aktiven, hinter <strong>… deaktivierte Quellen anzeigen</strong>.</p>
        <p>Stehen Produkte eines CERT@VDE-Herstellers in Ihrem Inventar, bitten Sie Ihre Systemverwaltung, diese Quelle einzuschalten: <code>odinshield:csaf:provider-toggle enable &lt;Schlüssel&gt;</code>. Der erste Lauf dieser Quelle holt die Meldungen der letzten 90 Tage nach.</p>
    </div>
</details>

## Allgemeines

<details id="rechtliches">
    <summary>Was steht auf der Seite „Rechtliches“?</summary>
    <div>
        Die Seite <strong>Rechtliches</strong> erreichen Sie über den Link in der Fußzeile. Sie nennt die Lizenz von OdinShield (GNU AGPL v3) und die eingesetzten Fremdkomponenten mit ihren Lizenzen. ISB und Administratoren finden dort zusätzlich die Software-Stückliste (SBOM) dieser Installation zum Herunterladen.
    </div>
</details>

## Wie geht's weiter?

Sollte ein Fachbegriff unklar sein, hilft Ihnen unser Lexikon weiter:

<div class="manual-next-action">
    <div class="manual-next-action-label">Empfohlener nächster Schritt</div>
    <h3 class="manual-next-action-title">Glossar & Fachbegriffe</h3>
    <p class="manual-next-action-text">Schlagen Sie technische Begriffe wie CVE, EPSS oder effektives Risiko in unserem Glossar nach.</p>
    <a href="glossar" class="manual-next-action-button">
        Zum Kapitel: Glossar
        <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14M12 5l7 7-7 7"/></svg>
    </a>
</div>
