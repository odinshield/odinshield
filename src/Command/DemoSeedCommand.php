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
use App\Entity\Vendor;
use App\Enum\AssetCriticality;
use App\Enum\AssetExposure;
use App\Enum\DataSensitivity;
use App\Enum\MaintenanceSource;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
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
 */
#[AsCommand(
    name: 'odinshield:demo:seed',
    description: 'Seeds reference data for a demo instance: fictional users and asset groups, importable software.',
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
     * in-house product: a real product's end of support must not be invented.
     *
     * @var array<string, array{vendor: string, name: string, productKey: string, version: string, source: MaintenanceSource, owner: string, eolInDays?: int}>
     */
    private const array SOFTWARE = [
        'nginx' => ['vendor' => 'nginx', 'name' => 'nginx', 'productKey' => 'nginx', 'version' => '1.28.0', 'source' => MaintenanceSource::Import, 'owner' => 'e.mustermann'],
        'openssl' => ['vendor' => 'openssl', 'name' => 'OpenSSL', 'productKey' => 'openssl', 'version' => '3.0.15', 'source' => MaintenanceSource::Import, 'owner' => 'e.mustermann'],
        'php' => ['vendor' => 'php', 'name' => 'PHP', 'productKey' => 'php', 'version' => '8.3.10', 'source' => MaintenanceSource::Import, 'owner' => 'e.mustermann'],
        'wordpress' => ['vendor' => 'wordpress', 'name' => 'WordPress', 'productKey' => 'wordpress', 'version' => '6.8.0', 'source' => MaintenanceSource::Import, 'owner' => 'j.beispiel'],
        'spring' => ['vendor' => 'vmware_tanzu', 'name' => 'Spring Framework', 'productKey' => 'spring_framework', 'version' => '6.1.0', 'source' => MaintenanceSource::Import, 'owner' => 'e.mustermann'],
        'jackson' => ['vendor' => 'fasterxml', 'name' => 'Jackson', 'productKey' => 'jackson', 'version' => '2.18.0', 'source' => MaintenanceSource::Import, 'owner' => 'e.mustermann'],
        'postgresql' => ['vendor' => 'postgresql', 'name' => 'PostgreSQL', 'productKey' => 'postgresql', 'version' => '16.4', 'source' => MaintenanceSource::Import, 'owner' => 't.platzhalter'],
        'mysql' => ['vendor' => 'oracle', 'name' => 'MySQL', 'productKey' => 'mysql', 'version' => '8.0.36', 'source' => MaintenanceSource::Import, 'owner' => 't.platzhalter'],
        'kernel' => ['vendor' => 'linux', 'name' => 'Linux Kernel', 'productKey' => 'linux_kernel', 'version' => '6.12', 'source' => MaintenanceSource::Import, 'owner' => 'm.mustermann'],
        // Debian and Ubuntu are left out on purpose: BSI names them mostly without a version, which
        // matches as "any version" and buried the demo under ~400 distribution advisories.
        'fortios' => ['vendor' => 'fortinet', 'name' => 'FortiOS', 'productKey' => 'fortios', 'version' => '7.4.8', 'source' => MaintenanceSource::Import, 'owner' => 'm.mustermann'],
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

    /** @var array<string, array{created: int, existing: int}> */
    private array $stats = [];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserRepository $userRepository,
        private readonly UserPasswordHasherInterface $passwordHasher,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $io->title('Seeding demo reference data');
        $this->stats = [];

        $users = $this->seedUsers();
        $vendors = $this->seedVendors();
        $software = $this->seedSoftware($vendors, $users);
        $this->seedAssetGroups($this->seedAssetTypes(), $software, $users);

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

    private function count(string $kind, bool $created): void
    {
        $this->stats[$kind] ??= ['created' => 0, 'existing' => 0];
        ++$this->stats[$kind][$created ? 'created' : 'existing'];
    }
}
