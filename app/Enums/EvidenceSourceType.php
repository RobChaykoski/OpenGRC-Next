<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * The kinds of source OpenGRC can collect machine evidence from.
 *
 * The list is deliberately explicit outside the connector registry: it is a
 * filter and a label, not a schema. Adding a connector adds a case here.
 */
enum EvidenceSourceType: string implements HasLabel
{
    case Patchmon = 'patchmon';
    case Wazuh = 'wazuh';
    case OpenMetadata = 'openmetadata';
    case Gophish = 'gophish';
    case MicrosoftGraph = 'microsoft_graph';
    case Defender = 'defender';
    case Nessus = 'nessus';
    case Stig = 'stig';
    case CrowdStrike = 'crowdstrike';
    case Prismor = 'prismor';
    case Pipelock = 'pipelock';
    case Posture = 'posture';
    case NetworkPosture = 'network_posture';
    case Opnsense = 'opnsense';
    case Sensor = 'sensor';
    case ReportManifest = 'report_manifest';
    case OpenCyberRange = 'opencyberrange';
    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::Patchmon => 'PatchMon',
            self::Wazuh => 'Wazuh',
            self::OpenMetadata => 'OpenMetadata',
            self::Gophish => 'Gophish',
            self::MicrosoftGraph => 'Microsoft Graph',
            self::Defender => 'Microsoft Defender',
            self::Nessus => 'Tenable Nessus',
            self::Stig => 'DISA STIG checklist',
            self::CrowdStrike => 'CrowdStrike',
            self::Prismor => 'Prismor',
            self::Pipelock => 'Pipelock',
            self::Posture => 'Posture inventory',
            self::NetworkPosture => 'Network posture',
            self::Opnsense => 'OPNsense',
            self::Sensor => 'Sensor summary',
            self::ReportManifest => 'Report manifest',
            self::OpenCyberRange => 'OpenCyberRange',
            self::Other => 'Other',
        };
    }
}
