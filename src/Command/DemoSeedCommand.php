<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace App\Command;

use App\Entity\AssetGroup;
use App\Entity\AssetType;
use App\Entity\Software;
use App\Entity\User;
use App\Entity\UserGroup;
use App\Entity\Vendor;
use App\Entity\Vulnerability;
use App\Enum\AssetCriticality;
use App\Enum\AssetExposure;
use App\Enum\DataSensitivity;
use App\Enum\MaintenanceSource;
use App\Enum\VulnerabilitySource;
use App\Enum\VulnerabilityStatus;
use App\Repository\UserRepository;
use DH\Auditor\Auditor;
use DH\Auditor\User\User as AuditUser;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * #343: reference data for the public demo instance — fictional people and asset groups, but
 * software the CSAF import really finds. Vendor and product keys and the versions were taken from
 * BSI WID advisories (November 2026, read with CsafDocumentParser): every Import entry lies below a
 * fixed-from bound there, so the import attaches current advisories on its first run. Matching is
 * by keys and leading version only — there is no CPE field.
 *
 * Runs in every environment (the demo is prod), only ever adds and recognises everything it made
 * by name or key, so a second run creates nothing. The published demo account is deliberately not
 * created here: its password does not belong in the code (odinshield:user:add --password-stdin).
 *
 * #365: building the reference dump is seed → csaf:run --sync (until nothing is left) →
 * exploitation:run --sync → this command with --after-import → pg_dump. The second step dates the
 * findings across the last 15 months and adds three fictional case histories; it is idempotent too.
 */
#[AsCommand(
    name: 'odinshield:demo:seed',
    description: 'Seeds reference data for a demo instance: fictional users, teams and asset groups, importable software.',
)]
class DemoSeedCommand
{
    /** @var array<string, array{first: string, last: string, roles: list<string>}> */
    private const array USERS = [
        'e.mustermann' => ['first' => 'Erika', 'last' => 'Mustermann', 'roles' => [User::ROLE_SOFTWARE_OWNER]],
        'm.mustermann' => ['first' => 'Max', 'last' => 'Mustermann', 'roles' => [User::ROLE_HARDWARE_OWNER]],
        'j.beispiel' => ['first' => 'Julia', 'last' => 'Beispiel', 'roles' => []],
        't.platzhalter' => ['first' => 'Tom', 'last' => 'Platzhalter', 'roles' => []],
        'l.muster' => ['first' => 'Lena', 'last' => 'Muster', 'roles' => []],
        // #365: closing is an ISB act (4-eyes) — the fictional histories need one to sign off.
        'k.pruefer' => ['first' => 'Katrin', 'last' => 'Prüfer', 'roles' => [User::ROLE_ISB]],
    ];

    /** @var array<string, string> vendor key => display name */
    private const array VENDORS = [
        'elasticsearch' => 'Elastic',
        'fasterxml' => 'FasterXML',
        'fortinet' => 'Fortinet',
        'freedesktop' => 'freedesktop.org',
        'gitlab' => 'GitLab',
        'linux' => 'Linux',
        'mattermost' => 'Mattermost',
        'mozilla' => 'Mozilla',
        'nginx' => 'NGINX',
        'openssl' => 'OpenSSL',
        'opnsense' => 'OPNsense',
        'oracle' => 'Oracle',
        'php' => 'PHP',
        'postgresql' => 'PostgreSQL',
        'splunk' => 'Splunk',
        'vmware_tanzu' => 'VMware Tanzu',
        'wordpress' => 'WordPress',
        'beispiel_intern' => 'Beispiel GmbH (Eigenentwicklung)',
    ];

    /**
     * Keyed by a seed-internal id that ASSET_GROUPS refers to. `eolInDays` only on the fictional
     * in-house product: a real product's end of support must not be invented — `eol` is the
     * published date (endoflife.date, read 2026-12-04).
     *
     * #365: `aliases` are other names of the same product. They take part in matching, so they
     * live here, before the import. Checked against 53 BSI WID documents on FortiOS, MySQL and PHP
     * (2026-12-04): BSI names neither alias, so they add no hit; the look-alikes BSI does name
     * (FortiProxy, FortiManager, ZendPHP, nginx Plus, Firefox for ESR) are other products and must
     * never become aliases.
     *
     * @var array<string, array{vendor: string, name: string, productKey: string, version: string, source: MaintenanceSource, owner: string, eolInDays?: int, eol?: string, aliases?: list<string>}>
     */
    private const array SOFTWARE = [
        'nginx' => ['vendor' => 'nginx', 'name' => 'nginx', 'productKey' => 'nginx', 'version' => '1.28.0', 'source' => MaintenanceSource::Import, 'owner' => 'e.mustermann'],
        'openssl' => ['vendor' => 'openssl', 'name' => 'OpenSSL', 'productKey' => 'openssl', 'version' => '3.0.15', 'source' => MaintenanceSource::Import, 'owner' => 'e.mustermann'],
        'php' => ['vendor' => 'php', 'name' => 'PHP', 'productKey' => 'php', 'version' => '8.3.10', 'source' => MaintenanceSource::Import, 'owner' => 'e.mustermann', 'eol' => '2027-12-31'],
        'wordpress' => ['vendor' => 'wordpress', 'name' => 'WordPress', 'productKey' => 'wordpress', 'version' => '6.8.0', 'source' => MaintenanceSource::Import, 'owner' => 'j.beispiel'],
        'spring' => ['vendor' => 'vmware_tanzu', 'name' => 'Spring Framework', 'productKey' => 'spring_framework', 'version' => '6.1.0', 'source' => MaintenanceSource::Import, 'owner' => 'e.mustermann'],
        'jackson' => ['vendor' => 'fasterxml', 'name' => 'Jackson', 'productKey' => 'jackson', 'version' => '2.18.0', 'source' => MaintenanceSource::Import, 'owner' => 'e.mustermann'],
        'postgresql' => ['vendor' => 'postgresql', 'name' => 'PostgreSQL', 'productKey' => 'postgresql', 'version' => '16.4', 'source' => MaintenanceSource::Import, 'owner' => 't.platzhalter'],
        'mysql' => ['vendor' => 'oracle', 'name' => 'MySQL', 'productKey' => 'mysql', 'version' => '8.0.36', 'source' => MaintenanceSource::Import, 'owner' => 't.platzhalter', 'eol' => '2026-04-30', 'aliases' => ['MySQL Server']],
        'kernel' => ['vendor' => 'linux', 'name' => 'Linux Kernel', 'productKey' => 'linux_kernel', 'version' => '6.12', 'source' => MaintenanceSource::Import, 'owner' => 'm.mustermann'],
        // Debian and Ubuntu are left out on purpose: BSI names them mostly without a version, which
        // matches as "any version" and buried the demo under ~400 distribution advisories.
        'fortios' => ['vendor' => 'fortinet', 'name' => 'FortiOS', 'productKey' => 'fortios', 'version' => '7.4.8', 'source' => MaintenanceSource::Import, 'owner' => 'm.mustermann', 'eol' => '2028-11-11', 'aliases' => ['FortiGate']],
        'opnsense' => ['vendor' => 'opnsense', 'name' => 'OPNsense', 'productKey' => 'opnsense', 'version' => '26.7.2', 'source' => MaintenanceSource::Import, 'owner' => 'm.mustermann'],
        'systemd' => ['vendor' => 'freedesktop', 'name' => 'systemd', 'productKey' => 'systemd', 'version' => '257', 'source' => MaintenanceSource::Import, 'owner' => 'm.mustermann'],
        'gitlab' => ['vendor' => 'gitlab', 'name' => 'GitLab', 'productKey' => 'gitlab', 'version' => '19.2.0', 'source' => MaintenanceSource::Import, 'owner' => 'l.muster'],
        'elasticsearch' => ['vendor' => 'elasticsearch', 'name' => 'Elasticsearch', 'productKey' => 'elasticsearch', 'version' => '8.19.0', 'source' => MaintenanceSource::Import, 'owner' => 'l.muster'],
        'kibana' => ['vendor' => 'elasticsearch', 'name' => 'Kibana', 'productKey' => 'kibana', 'version' => '8.19.0', 'source' => MaintenanceSource::Import, 'owner' => 'l.muster'],
        'splunk' => ['vendor' => 'splunk', 'name' => 'Splunk Enterprise', 'productKey' => 'splunk', 'version' => '10.0.0', 'source' => MaintenanceSource::Import, 'owner' => 'l.muster'],
        'firefox' => ['vendor' => 'mozilla', 'name' => 'Firefox ESR', 'productKey' => 'firefox_esr', 'version' => '153.0', 'source' => MaintenanceSource::Import, 'owner' => 'j.beispiel'],
        'thunderbird' => ['vendor' => 'mozilla', 'name' => 'Thunderbird', 'productKey' => 'thunderbird', 'version' => '153.0', 'source' => MaintenanceSource::Import, 'owner' => 'j.beispiel'],
        'mattermost' => ['vendor' => 'mattermost', 'name' => 'Mattermost Server', 'productKey' => 'mattermost_server', 'version' => '11.7.0', 'source' => MaintenanceSource::Import, 'owner' => 'j.beispiel'],
        // Manual, never reviewed and near its end of support: fills the dashboard's review and EOS widgets.
        'zeiterfassung' => ['vendor' => 'beispiel_intern', 'name' => 'Zeiterfassung', 'productKey' => 'zeiterfassung', 'version' => '2.4', 'source' => MaintenanceSource::Manual, 'owner' => 'e.mustermann', 'eolInDays' => 60],
    ];

    /** @var array<string, string> asset type => description */
    private const array ASSET_TYPES = [
        'Webanwendung' => 'Von Kunden, Partnern oder Beschäftigten genutzte Webanwendungen und APIs.',
        'Server & Plattform' => 'Betriebssysteme, Server und Betriebsplattformen.',
        'Netzwerk & Sicherheit' => 'Firewalls und andere Netzkomponenten.',
        'Datenbank' => 'Relationale Datenbanken.',
        'Arbeitsplatz' => 'Software auf den Arbeitsplatzrechnern der Beschäftigten.',
        'Kollaboration' => 'Werkzeuge für Kommunikation und Zusammenarbeit.',
    ];

    /**
     * @var array<string, array{type: string, description: string, criticality: AssetCriticality, exposure: AssetExposure, sensitivity: DataSensitivity, owner: string, software: list<string>}>
     */
    private const array ASSET_GROUPS = [
        'Kundenportal' => ['type' => 'Webanwendung', 'description' => 'Selbstbedienungsportal für Kunden, aus dem Internet erreichbar.', 'criticality' => AssetCriticality::High, 'exposure' => AssetExposure::Internet, 'sensitivity' => DataSensitivity::Confidential, 'owner' => 'm.mustermann', 'software' => ['nginx', 'openssl', 'php']],
        'Unternehmenswebsite' => ['type' => 'Webanwendung', 'description' => 'Öffentliche Website mit Redaktionssystem.', 'criticality' => AssetCriticality::Low, 'exposure' => AssetExposure::Internet, 'sensitivity' => DataSensitivity::Public, 'owner' => 'j.beispiel', 'software' => ['wordpress', 'php', 'nginx']],
        'Partner-API' => ['type' => 'Webanwendung', 'description' => 'Schnittstelle für Bestellungen von Geschäftspartnern.', 'criticality' => AssetCriticality::High, 'exposure' => AssetExposure::Internet, 'sensitivity' => DataSensitivity::Confidential, 'owner' => 'e.mustermann', 'software' => ['spring', 'jackson', 'openssl']],
        'Zeiterfassung' => ['type' => 'Webanwendung', 'description' => 'Interne Eigenentwicklung zur Arbeitszeiterfassung.', 'criticality' => AssetCriticality::Low, 'exposure' => AssetExposure::Intranet, 'sensitivity' => DataSensitivity::Internal, 'owner' => 'e.mustermann', 'software' => ['zeiterfassung', 'php']],
        'Kundendatenbank' => ['type' => 'Datenbank', 'description' => 'Zentrale Datenbank mit personenbezogenen Kundendaten.', 'criticality' => AssetCriticality::Critical, 'exposure' => AssetExposure::Intranet, 'sensitivity' => DataSensitivity::Restricted, 'owner' => 't.platzhalter', 'software' => ['postgresql', 'kernel']],
        'Warenwirtschaft' => ['type' => 'Datenbank', 'description' => 'Datenbank der Warenwirtschaft.', 'criticality' => AssetCriticality::Medium, 'exposure' => AssetExposure::Intranet, 'sensitivity' => DataSensitivity::Internal, 'owner' => 't.platzhalter', 'software' => ['mysql', 'kernel']],
        'Linux-Serverplattform' => ['type' => 'Server & Plattform', 'description' => 'Virtualisierte Linux-Server im eigenen Rechenzentrum.', 'criticality' => AssetCriticality::High, 'exposure' => AssetExposure::Intranet, 'sensitivity' => DataSensitivity::Internal, 'owner' => 'm.mustermann', 'software' => ['kernel', 'systemd', 'openssl']],
        'Perimeter-Firewall' => ['type' => 'Netzwerk & Sicherheit', 'description' => 'Firewall-Cluster am Internetübergang der Zentrale.', 'criticality' => AssetCriticality::Critical, 'exposure' => AssetExposure::Internet, 'sensitivity' => DataSensitivity::Internal, 'owner' => 'm.mustermann', 'software' => ['fortios']],
        'Standort-Firewalls' => ['type' => 'Netzwerk & Sicherheit', 'description' => 'Firewalls der Außenstellen mit VPN zur Zentrale.', 'criticality' => AssetCriticality::High, 'exposure' => AssetExposure::Internet, 'sensitivity' => DataSensitivity::Internal, 'owner' => 'm.mustermann', 'software' => ['opnsense']],
        'CI/CD-Plattform' => ['type' => 'Server & Plattform', 'description' => 'Quellcodeverwaltung und Build-Pipelines.', 'criticality' => AssetCriticality::High, 'exposure' => AssetExposure::Intranet, 'sensitivity' => DataSensitivity::Confidential, 'owner' => 'l.muster', 'software' => ['gitlab']],
        'Protokollierung & SIEM' => ['type' => 'Server & Plattform', 'description' => 'Zentrale Protokollierung und Auswertung sicherheitsrelevanter Ereignisse.', 'criticality' => AssetCriticality::High, 'exposure' => AssetExposure::Isolated, 'sensitivity' => DataSensitivity::Confidential, 'owner' => 'l.muster', 'software' => ['elasticsearch', 'kibana', 'splunk']],
        'Büro-Arbeitsplätze' => ['type' => 'Arbeitsplatz', 'description' => 'Standardausstattung der Büroarbeitsplätze.', 'criticality' => AssetCriticality::Medium, 'exposure' => AssetExposure::Intranet, 'sensitivity' => DataSensitivity::Internal, 'owner' => 'm.mustermann', 'software' => ['firefox', 'thunderbird']],
        'Team-Chat' => ['type' => 'Kollaboration', 'description' => 'Interner Chat für Teams und Projekte.', 'criticality' => AssetCriticality::Medium, 'exposure' => AssetExposure::Intranet, 'sensitivity' => DataSensitivity::Internal, 'owner' => 'j.beispiel', 'software' => ['mattermost']],
    ];

    /**
     * #361: teams that see the vulnerabilities of their asset types without a bypass role. Groups
     * hang on asset types, not asset groups — a new asset group joins its team through its type.
     *
     * @var array<string, array{description: string, types: list<string>, users: list<string>}>
     */
    private const array USER_GROUPS = [
        'Webteam' => ['description' => 'Betreut die Webanwendungen und die Werkzeuge für die Zusammenarbeit.', 'types' => ['Webanwendung', 'Kollaboration'], 'users' => ['j.beispiel']],
        'Datenbanken' => ['description' => 'Betreibt die relationalen Datenbanken.', 'types' => ['Datenbank'], 'users' => ['t.platzhalter']],
        'Plattform & SIEM' => ['description' => 'Betreibt Server, CI/CD und die zentrale Protokollierung.', 'types' => ['Server & Plattform'], 'users' => ['l.muster']],
        'Netzwerk' => ['description' => 'Betreibt Firewalls und Netzkomponenten.', 'types' => ['Netzwerk & Sicherheit'], 'users' => ['m.mustermann']],
    ];

    /**
     * #365: fictional case histories, told by the seeded people. Each takes the newest open
     * imported finding of its asset group that is old enough for all steps; `day` counts from its
     * creation date. `occurrence` sets every occurrence of the finding (#9 guard before terminal).
     *
     * @var list<array{group: string, steps: list<array{day: int, by: string, status: VulnerabilityStatus, occurrence?: VulnerabilityStatus, assignee?: string, comment?: string}>}>
     */
    private const array HISTORIES = [
        ['group' => 'Kundenportal', 'steps' => [
            ['day' => 2, 'by' => 'e.mustermann', 'status' => VulnerabilityStatus::InProgress, 'assignee' => 'j.beispiel', 'comment' => 'An das Webteam übergeben, Update für das nächste Wartungsfenster eingeplant.'],
            ['day' => 9, 'by' => 'j.beispiel', 'status' => VulnerabilityStatus::Resolved, 'occurrence' => VulnerabilityStatus::Resolved, 'comment' => 'Hersteller-Update im Wartungsfenster eingespielt, Dienst neu gestartet und Version geprüft.'],
            ['day' => 12, 'by' => 'k.pruefer', 'status' => VulnerabilityStatus::Closed, 'comment' => 'Behebung nachvollzogen, Fall geschlossen.'],
        ]],
        ['group' => 'Warenwirtschaft', 'steps' => [
            ['day' => 3, 'by' => 't.platzhalter', 'status' => VulnerabilityStatus::InProgress],
            ['day' => 10, 'by' => 't.platzhalter', 'status' => VulnerabilityStatus::Accepted, 'occurrence' => VulnerabilityStatus::Accepted, 'comment' => 'Kein Update mehr vor der Ablösung der Warenwirtschaft im Frühjahr. Die Datenbank ist nur aus dem internen Netz erreichbar, das Risiko wird bis dahin getragen.'],
            ['day' => 14, 'by' => 'k.pruefer', 'status' => VulnerabilityStatus::Closed, 'comment' => 'Risikoakzeptanz geprüft und gegengezeichnet.'],
        ]],
        ['group' => 'Perimeter-Firewall', 'steps' => [
            ['day' => 1, 'by' => 'm.mustermann', 'status' => VulnerabilityStatus::InProgress, 'comment' => 'Update auf die korrigierte FortiOS-Version für das Wartungsfenster am Wochenende beantragt.'],
        ]],
    ];

    /** @var array<string, array{created: int, existing: int}> */
    private array $stats = [];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserRepository $userRepository,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly Auditor $auditor,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Run the step after the CSAF import instead: spread creation dates, add fictional case histories.')]
        bool $afterImport = false,
    ): int {
        if ($afterImport) {
            return $this->afterImport($io);
        }

        $io->title('Seeding demo reference data');
        $this->stats = [];

        $users = $this->seedUsers();
        $vendors = $this->seedVendors();
        $software = $this->seedSoftware($vendors, $users);
        $types = $this->seedAssetTypes();
        $this->seedAssetGroups($types, $software, $users);
        $this->seedUserGroups($types, $users);

        $this->entityManager->flush();

        $io->table(['', 'created', 'existing'], array_map(
            static fn (string $kind, array $counts): array => [$kind, $counts['created'], $counts['existing']],
            array_keys($this->stats),
            $this->stats,
        ));
        $io->success(\sprintf('Demo data ready: %d record(s) created. Create the demo login with odinshield:user:add (not part of this seed).', array_sum(array_column($this->stats, 'created'))));

        return Command::SUCCESS;
    }

    /**
     * @return array<string, User>
     */
    private function seedUsers(): array
    {
        $users = [];
        foreach (self::USERS as $username => $data) {
            $user = $this->userRepository->findOneByUsernameCaseInsensitive($username);
            $this->count('Users', null === $user);
            if (null === $user) {
                $user = new User();
                $user->setUsername($username);
                $user->setFirstName($data['first']);
                $user->setLastName($data['last']);
                $user->setEmail($username.'@example.org');
                // Nobody may log in as a seeded person: a random password that is never shown or stored.
                $user->setPassword($this->passwordHasher->hashPassword($user, bin2hex(random_bytes(32))));
                $user->setIsActive(true);
                $user->setLocale('de');
                $user->setMustChangePassword(false);
                $user->setRoles($data['roles']);
                $this->entityManager->persist($user);
            }
            $users[$username] = $user;
        }

        return $users;
    }

    /**
     * @return array<string, Vendor>
     */
    private function seedVendors(): array
    {
        $vendors = [];
        foreach (self::VENDORS as $key => $name) {
            $vendor = $this->entityManager->getRepository(Vendor::class)->findOneBy(['vendorKey' => $key]);
            $this->count('Vendors', null === $vendor);
            if (null === $vendor) {
                $vendor = (new Vendor())->setName($name)->setVendorKey($key)->setActive(true);
                $this->entityManager->persist($vendor);
            }
            $vendors[$key] = $vendor;
        }

        return $vendors;
    }

    /**
     * @param array<string, Vendor> $vendors
     * @param array<string, User>   $users
     *
     * @return array<string, Software>
     */
    private function seedSoftware(array $vendors, array $users): array
    {
        $software = [];
        foreach (self::SOFTWARE as $id => $data) {
            $vendor = $vendors[$data['vendor']];
            // A vendor created in this run has no id yet and so cannot own existing software.
            $item = $this->entityManager->getUnitOfWork()->isScheduledForInsert($vendor)
                ? null
                : $this->entityManager->getRepository(Software::class)->findOneBy(['vendor' => $vendor, 'productKey' => $data['productKey'], 'version' => $data['version']]);
            $this->count('Software', null === $item);
            if (null === $item) {
                $item = (new Software())
                    ->setVendor($vendor)
                    ->setName($data['name'])
                    ->setProductKey($data['productKey'])
                    ->setVersion($data['version'])
                    ->setMaintenanceSource($data['source'])
                    ->setResponsibleUser($users[$data['owner']])
                    ->setActive(true);
                if (isset($data['eolInDays'])) {
                    $item->setEolDate(new \DateTimeImmutable(\sprintf('today +%d days', $data['eolInDays'])));
                }
                if (isset($data['eol'])) {
                    $item->setEolDate(new \DateTimeImmutable($data['eol']));
                }
                $item->setAliases($data['aliases'] ?? null);
                $this->entityManager->persist($item);
            }
            $software[$id] = $item;
        }

        return $software;
    }

    /**
     * @return array<string, AssetType>
     */
    private function seedAssetTypes(): array
    {
        $types = [];
        foreach (self::ASSET_TYPES as $name => $description) {
            $type = $this->entityManager->getRepository(AssetType::class)->findOneBy(['name' => $name]);
            $this->count('Asset types', null === $type);
            if (null === $type) {
                $type = (new AssetType())->setName($name)->setDescription($description)->setActive(true);
                $this->entityManager->persist($type);
            }
            $types[$name] = $type;
        }

        return $types;
    }

    /**
     * @param array<string, AssetType> $types
     * @param array<string, Software>  $software
     * @param array<string, User>      $users
     */
    private function seedAssetGroups(array $types, array $software, array $users): void
    {
        foreach (self::ASSET_GROUPS as $name => $data) {
            $group = $this->entityManager->getRepository(AssetGroup::class)->findOneBy(['name' => $name]);
            $this->count('Asset groups', null === $group);
            if (null === $group) {
                $group = (new AssetGroup())
                    ->setName($name)
                    ->setDescription($data['description'])
                    ->setAssetType($types[$data['type']])
                    ->setCriticality($data['criticality'])
                    ->setExposure($data['exposure'])
                    ->setDataSensitivity($data['sensitivity'])
                    ->setResponsibleUser($users[$data['owner']])
                    ->setActive(true);
                $this->entityManager->persist($group);
            }

            foreach ($data['software'] as $id) {
                $linked = $group->getSoftware()->contains($software[$id]);
                $this->count('Software ↔ asset group links', !$linked);
                $group->addSoftware($software[$id]);
            }
        }
    }

    /**
     * @param array<string, AssetType> $types
     * @param array<string, User>      $users
     */
    private function seedUserGroups(array $types, array $users): void
    {
        foreach (self::USER_GROUPS as $name => $data) {
            $group = $this->entityManager->getRepository(UserGroup::class)->findOneBy(['name' => $name]);
            $this->count('User groups', null === $group);
            if (null === $group) {
                $group = (new UserGroup())->setName($name)->setDescription($data['description']);
                $this->entityManager->persist($group);
            }

            foreach ($data['types'] as $type) {
                $this->count('User group links', !$group->getAssetTypes()->contains($types[$type]));
                $group->addAssetType($types[$type]);
            }
            foreach ($data['users'] as $username) {
                $this->count('User group links', !$group->getUsers()->contains($users[$username]));
                $group->addUser($users[$username]);
            }
        }
    }

    /**
     * #365: runs after `csaf:run --sync` and `exploitation:run --sync`, before `pg_dump`. Only for the
     * demo — nothing calls it on its own. Plain SQL where history must not be rewritten into the
     * audit trail; the fictional histories go through the entities so dh/auditor writes them itself.
     */
    private function afterImport(SymfonyStyle $io): int
    {
        $io->title('Demo: step after the import');
        $this->stats = [];

        $users = [];
        foreach (array_keys(self::USERS) as $username) {
            $user = $this->userRepository->findOneByUsernameCaseInsensitive($username);
            if (null === $user) {
                $io->error(\sprintf('User "%s" is missing — run odinshield:demo:seed first.', $username));

                return Command::FAILURE;
            }
            $users[$username] = $user;
        }

        $this->spreadCreationDates();
        foreach (self::HISTORIES as $history) {
            $this->playHistory($io, $history, $users);
        }

        $io->table(['', 'changed', 'unchanged'], array_map(
            static fn (string $kind, array $counts): array => [$kind, $counts['created'], $counts['existing']],
            array_keys($this->stats),
            $this->stats,
        ));
        $io->success(\sprintf('Step after the import done: %d change(s).', array_sum(array_column($this->stats, 'created'))));

        return Command::SUCCESS;
    }

    /**
     * The dashboard counts findings per month of `created_at`, and the import creates all of them on
     * the day the dump is built. A finding published within the last 15 months is dated to its
     * advisory; the older backlog is spread over the first two months of that window, as if it had
     * been taken over when the tool went live. Only rows more than a day younger than their target
     * move, so a second run changes nothing.
     */
    private function spreadCreationDates(): void
    {
        $connection = $this->entityManager->getConnection();
        $moved = (int) $connection->executeStatement(<<<'SQL'
            WITH target AS (
                SELECT id, LEAST(
                    CASE WHEN discovered_at >= CAST(:window_start AS timestamp) THEN discovered_at
                         ELSE CAST(:window_start AS timestamp) + make_interval(days => (id * 7) % 60) END
                    + make_interval(mins => 480 + (id * 37) % 540),
                    CAST(:now AS timestamp)) AS created
                FROM vulnerability
            )
            UPDATE vulnerability v SET created_at = t.created, updated_at = t.created
            FROM target t
            WHERE v.id = t.id AND v.created_at > t.created + INTERVAL '1 day'
            SQL, [
            'window_start' => (new \DateTimeImmutable('today -15 months'))->format('Y-m-d H:i:s'),
            'now' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);
        $total = (int) $connection->fetchOne('SELECT COUNT(*) FROM vulnerability');
        $this->stats['Creation dates'] = ['created' => $moved, 'existing' => $total - $moved];

        // What the import wrote on the build day belongs to the moved creation date as well.
        $connection->executeStatement(<<<'SQL'
            UPDATE vulnerability_occurrence o SET created_at = v.created_at, updated_at = v.created_at
            FROM vulnerability v
            WHERE o.vulnerability_id = v.id AND o.created_at > v.created_at + INTERVAL '1 day'
            SQL);
        $connection->executeStatement(<<<'SQL'
            UPDATE vulnerability_audit a SET created_at = v.created_at
            FROM vulnerability v
            WHERE a.object_id = CAST(v.id AS varchar) AND a.blame_user IS NULL AND a.created_at > v.created_at + INTERVAL '1 day'
            SQL);
        $connection->executeStatement(<<<'SQL'
            UPDATE vulnerability_occurrence_audit a SET created_at = o.created_at
            FROM vulnerability_occurrence o
            WHERE a.object_id = CAST(o.id AS varchar) AND a.blame_user IS NULL AND a.created_at > o.created_at + INTERVAL '1 day'
            SQL);
    }

    /**
     * @param array{group: string, steps: list<array{day: int, by: string, status: VulnerabilityStatus, occurrence?: VulnerabilityStatus, assignee?: string, comment?: string}>} $history
     * @param array<string, User>                                                                                                                                                 $users
     */
    private function playHistory(SymfonyStyle $io, array $history, array $users): void
    {
        $connection = $this->entityManager->getConnection();
        $kind = 'Case histories';
        $first = $history['steps'][0]['by'];

        // Seeded people never log in, so an audit row in their name can only stem from this step.
        $done = $connection->fetchOne(<<<'SQL'
            SELECT 1 FROM vulnerability_audit a
            JOIN vulnerability_occurrence o ON a.object_id = CAST(o.vulnerability_id AS varchar)
            JOIN asset_group g ON g.id = o.asset_group_id
            WHERE a.blame_user = :by AND g.name = :group
            LIMIT 1
            SQL, ['by' => $first, 'group' => $history['group']]);
        if (false !== $done) {
            $this->count($kind, false);

            return;
        }

        $lastDay = max(0, ...array_column($history['steps'], 'day'));
        $id = $connection->fetchOne(<<<'SQL'
            SELECT v.id FROM vulnerability v
            JOIN vulnerability_occurrence o ON o.vulnerability_id = v.id
            JOIN asset_group g ON g.id = o.asset_group_id
            WHERE g.name = :group AND v.source = :source AND v.status = :status AND v.created_at <= CAST(:latest AS timestamp)
            ORDER BY v.created_at DESC, v.id
            LIMIT 1
            SQL, [
            'group' => $history['group'],
            'source' => VulnerabilitySource::Csaf->value,
            'status' => VulnerabilityStatus::Open->value,
            'latest' => (new \DateTimeImmutable(\sprintf('-%d days', $lastDay + 2)))->format('Y-m-d H:i:s'),
        ]);
        $vulnerability = false === $id ? null : $this->entityManager->find(Vulnerability::class, (int) $id);
        if (null === $vulnerability) {
            $io->warning(\sprintf('No open imported finding in "%s" old enough for its history — skipped.', $history['group']));

            return;
        }

        $configuration = $this->auditor->getConfiguration();
        $previousProvider = $configuration->getUserProvider();
        $start = $vulnerability->getCreatedAt();
        $at = $start;
        try {
            foreach ($history['steps'] as $index => $step) {
                $at = $start->modify(\sprintf('+%d days', $step['day']))->setTime(9 + $index, 15 * $index);
                $this->playStep($vulnerability, $step, $users, $at);
            }
        } finally {
            if (null !== $previousProvider) {
                $configuration->setUserProvider($previousProvider);
            }
        }

        // The entities stamp "now"; the case happened at its own pace.
        $connection->executeStatement('UPDATE vulnerability SET updated_at = CAST(:at AS timestamp) WHERE id = :id', ['at' => $at->format('Y-m-d H:i:s'), 'id' => $vulnerability->getId()]);
        $connection->executeStatement('UPDATE vulnerability_occurrence SET updated_at = CAST(:at AS timestamp) WHERE vulnerability_id = :id', ['at' => $at->format('Y-m-d H:i:s'), 'id' => $vulnerability->getId()]);
        $this->count($kind, true);
    }

    /**
     * @param array{day: int, by: string, status: VulnerabilityStatus, occurrence?: VulnerabilityStatus, assignee?: string, comment?: string} $step
     * @param array<string, User>                                                                                                             $users
     */
    private function playStep(Vulnerability $vulnerability, array $step, array $users, \DateTimeImmutable $at): void
    {
        $connection = $this->entityManager->getConnection();
        $author = $users[$step['by']];
        $this->auditor->getConfiguration()->setUserProvider(
            static fn (): AuditUser => new AuditUser((string) $author->getId(), $author->getUserIdentifier()),
        );
        $lastVulnerabilityAudit = (int) $connection->fetchOne('SELECT COALESCE(MAX(id), 0) FROM vulnerability_audit');
        $lastOccurrenceAudit = (int) $connection->fetchOne('SELECT COALESCE(MAX(id), 0) FROM vulnerability_occurrence_audit');

        if (isset($step['occurrence'])) {
            foreach ($vulnerability->getOccurrences() as $occurrence) {
                $occurrence->setStatus($step['occurrence']);
                $occurrence->setResolvedAt($step['occurrence']->isRemediationOutcome() ? $at : null);
            }
        }
        $vulnerability->setStatus($step['status']);
        if ($step['status']->isRemediationOutcome() && null === $vulnerability->getResolvedAt()) {
            $vulnerability->setResolvedAt($at);
        }
        if (isset($step['assignee'])) {
            $vulnerability->setResponsibleUser($users[$step['assignee']]);
        }
        if (isset($step['comment'])) {
            // Same shape as a comment written in the app (VulnerabilityController::appendRemediationComment).
            $entry = \sprintf('[%s] %s (%s): %s', $at->format('Y-m-d'), $author->getFullName(), $author->getUserIdentifier(), $step['comment']);
            $existing = $vulnerability->getRemediationComment();
            $vulnerability->setRemediationComment(null !== $existing && '' !== trim($existing) ? $existing."\n\n".$entry : $entry);
        }
        $this->entityManager->flush();

        $stamp = ['at' => $at->format('Y-m-d H:i:s')];
        $connection->executeStatement('UPDATE vulnerability_audit SET created_at = CAST(:at AS timestamp) WHERE id > :after', $stamp + ['after' => $lastVulnerabilityAudit]);
        $connection->executeStatement('UPDATE vulnerability_occurrence_audit SET created_at = CAST(:at AS timestamp) WHERE id > :after', $stamp + ['after' => $lastOccurrenceAudit]);
    }

    private function count(string $kind, bool $created): void
    {
        $this->stats[$kind] ??= ['created' => 0, 'existing' => 0];
        ++$this->stats[$kind][$created ? 'created' : 'existing'];
    }
}
