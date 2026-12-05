<?php

namespace Database\Seeders;

use App\Enums\EffortLevel;
use App\Enums\ImpactLevel;
use App\Enums\PracticeStatus;
use App\Models\LanguageLayer;
use App\Models\Practice;
use Illuminate\Database\Seeder;

/**
 * The first plain-language practice catalogue.
 *
 * These are drafts. A practice becomes active only through the publishing gate,
 * so the content here is written to pass it rather than bypass it.
 */
class PracticeSeeder extends Seeder
{
    public function run(): void
    {
        foreach ($this->practices() as $definition) {
            $practice = Practice::query()->updateOrCreate(
                ['slug' => $definition['slug']],
                [
                    'code' => $definition['code'],
                    'name' => $definition['name'],
                    'category' => $definition['category'],
                    'status' => PracticeStatus::Draft,
                    'effort' => $definition['effort'],
                    'impact' => $definition['impact'],
                ],
            );

            foreach ($definition['layers'] as $layer => $content) {
                $practice->languageContents()->updateOrCreate(
                    [
                        'language_layer_id' => LanguageLayer::idFor($layer),
                        'locale' => 'en',
                    ],
                    [
                        'title' => $content['title'],
                        'description' => $content['description'] ?? null,
                        'content' => $content['content'],
                    ],
                );
            }

            foreach ($definition['metrics'] as $metric) {
                $practice->metrics()->updateOrCreate(['metric_key' => $metric]);
            }
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function practices(): array
    {
        return [
            [
                'code' => 'PRAC-001',
                'slug' => 'protect-employee-accounts',
                'name' => 'Protect employee accounts',
                'category' => 'protect-accounts',
                'effort' => EffortLevel::Low,
                'impact' => ImpactLevel::VeryHigh,
                'metrics' => ['identity.mfa_coverage'],
                'layers' => [
                    'business' => [
                        'title' => 'Protect employee accounts',
                        'description' => 'Prevent someone from using a stolen password to reach company systems.',
                        'content' => [
                            'risk' => 'An attacker could sign in as an employee and read email or customer records.',
                            'impact' => 'Customer information and daily operations could be exposed.',
                        ],
                    ],
                    'operational' => [
                        'title' => 'Require a second sign-in step',
                        'description' => 'Give every employee a second check when they sign in.',
                        'content' => [
                            'actions' => [
                                'Enable Multi-Factor Authentication (MFA) for all employee accounts.',
                                'Require MFA for administrators and remote access.',
                                'Review dormant accounts and remove access that is no longer needed.',
                                'Test sign-in with a normal employee account.',
                            ],
                            'proof_examples' => [
                                'Microsoft Entra MFA report showing enrolled users.',
                                'Conditional Access policy export.',
                                'Authentication policy screenshot with the policy name visible.',
                            ],
                            'estimated_effort' => '30-60 minutes',
                            'estimated_time' => '30-60 minutes',
                        ],
                    ],
                    'technical' => [
                        'title' => 'Identity provider configuration',
                        'description' => 'The technical settings behind the practice.',
                        'content' => [
                            'technologies' => ['Microsoft Entra ID', 'Conditional Access', 'TOTP', 'FIDO2'],
                            'configuration_requirements' => ['MFA required for all users', 'Administrators use phishing-resistant methods'],
                        ],
                    ],
                    'compliance' => [
                        'title' => 'Access control requirements',
                        'description' => 'Where this practice supports a framework requirement.',
                        'content' => [
                            'controls' => ['SOC 2 CC6.3', 'ISO 27001 A.5.17', 'NIST PR.AA', 'CIS Control 6'],
                        ],
                    ],
                ],
            ],
            [
                'code' => 'PRAC-002',
                'slug' => 'keep-systems-updated',
                'name' => 'Keep systems updated',
                'category' => 'keep-systems-updated',
                'effort' => EffortLevel::Medium,
                'impact' => ImpactLevel::VeryHigh,
                'metrics' => ['patching.pending'],
                'layers' => [
                    'business' => [
                        'title' => 'Keep systems updated',
                        'description' => 'Install security updates before attackers can use a known weakness.',
                        'content' => [
                            'risk' => 'An attacker could use an old vulnerability to take over a server or workstation.',
                            'impact' => 'A small unpatched gap can become a full network compromise.',
                        ],
                    ],
                    'operational' => [
                        'title' => 'Install security updates',
                        'description' => 'Patch servers, workstations and cloud systems on a known schedule.',
                        'content' => [
                            'actions' => [
                                'Review the list of systems with pending security updates.',
                                'Install critical updates on internet-facing systems first.',
                                'Set a monthly patch window for the rest of the estate.',
                                'Verify that each device reports a successful patch run.',
                            ],
                            'proof_examples' => [
                                'PatchMon compliance report for the current month.',
                                'Wazuh vulnerability report.',
                                'Intune device compliance export.',
                            ],
                            'estimated_effort' => '2-4 hours',
                            'estimated_time' => '2-4 hours',
                        ],
                    ],
                    'technical' => [
                        'title' => 'Patch management configuration',
                        'description' => 'The tools and settings that keep the estate current.',
                        'content' => [
                            'technologies' => ['PatchMon', 'Wazuh', 'Microsoft Intune'],
                            'configuration_requirements' => ['Automatic security updates', 'Reboot policy', 'Patch compliance reporting'],
                        ],
                    ],
                    'compliance' => [
                        'title' => 'Vulnerability and patch requirements',
                        'description' => 'Where this practice supports a framework requirement.',
                        'content' => [
                            'controls' => ['SOC 2 CC7.1', 'ISO 27001 A.8.8', 'NIST PR.IP', 'CIS Control 7'],
                        ],
                    ],
                ],
            ],
            [
                'code' => 'PRAC-003',
                'slug' => 'know-what-technology-we-have',
                'name' => 'Know what technology we have',
                'category' => 'protect-devices',
                'effort' => EffortLevel::Medium,
                'impact' => ImpactLevel::High,
                'metrics' => ['assets.coverage'],
                'layers' => [
                    'business' => [
                        'title' => 'Know what technology we have',
                        'description' => 'Keep a current list of the devices, applications and cloud services the business relies on.',
                        'content' => [
                            'risk' => 'A device nobody tracks can be missed by every security control.',
                            'impact' => 'Unknown systems are the easiest place for an attacker to stay hidden.',
                        ],
                    ],
                    'operational' => [
                        'title' => 'Maintain the asset list',
                        'description' => 'Keep the inventory complete enough to act on.',
                        'content' => [
                            'actions' => [
                                'Record every laptop, server, cloud service and business application.',
                                'Assign an owner to each important system.',
                                'Review the list for missing or stale entries each month.',
                                'Connect monitoring tools so unmanaged devices are visible.',
                            ],
                            'proof_examples' => [
                                'Asset inventory export with owners and last-seen dates.',
                                'Wazuh agent inventory.',
                                'Discovery scan coverage report.',
                            ],
                            'estimated_effort' => '1-2 hours',
                            'estimated_time' => '1-2 hours',
                        ],
                    ],
                    'technical' => [
                        'title' => 'Inventory sources',
                        'description' => 'The systems that feed the inventory.',
                        'content' => [
                            'technologies' => ['Wazuh', 'PatchMon', 'Discovery'],
                            'configuration_requirements' => ['Agent enrolment', 'Discovery credentials', 'Ownership field'],
                        ],
                    ],
                    'compliance' => [
                        'title' => 'Asset management requirements',
                        'description' => 'Where this practice supports a framework requirement.',
                        'content' => [
                            'controls' => ['SOC 2 CC1', 'ISO 27001 A.5.9', 'NIST ID.AM', 'CIS Control 1'],
                        ],
                    ],
                ],
            ],
            [
                'code' => 'PRAC-004',
                'slug' => 'back-up-critical-systems',
                'name' => 'Back up critical systems',
                'category' => 'recover-from-disruptions',
                'effort' => EffortLevel::Medium,
                'impact' => ImpactLevel::VeryHigh,
                'metrics' => ['recovery.backup_success'],
                'layers' => [
                    'business' => [
                        'title' => 'Back up critical systems',
                        'description' => 'Keep a recent copy of the information and systems the business needs to recover.',
                        'content' => [
                            'risk' => 'Ransomware, hardware failure or a mistake could erase the only copy of important data.',
                            'impact' => 'The business could lose customer records or stop operating for days.',
                        ],
                    ],
                    'operational' => [
                        'title' => 'Run and test backups',
                        'description' => 'Back up critical systems and prove they can be restored.',
                        'content' => [
                            'actions' => [
                                'Back up critical servers, databases and cloud data every day.',
                                'Store one copy away from the production environment.',
                                'Test restoring a file and a full system each quarter.',
                                'Record the result and fix any failed restore.',
                            ],
                            'proof_examples' => [
                                'Backup success report for the last seven days.',
                                'Restore test record with the date and result.',
                                'Backup schedule configuration.',
                            ],
                            'estimated_effort' => '2-4 hours',
                            'estimated_time' => '2-4 hours',
                        ],
                    ],
                    'technical' => [
                        'title' => 'Backup configuration',
                        'description' => 'The technical controls behind recovery.',
                        'content' => [
                            'technologies' => ['Backup service', 'Object storage', 'Database snapshots'],
                            'configuration_requirements' => ['Daily schedule', 'Off-site copy', 'Restore test procedure'],
                        ],
                    ],
                    'compliance' => [
                        'title' => 'Recovery requirements',
                        'description' => 'Where this practice supports a framework requirement.',
                        'content' => [
                            'controls' => ['SOC 2 A1.2', 'ISO 27001 A.8.13', 'NIST PR.DS', 'CIS Control 11'],
                        ],
                    ],
                ],
            ],
            [
                'code' => 'PRAC-005',
                'slug' => 'record-important-security-activity',
                'name' => 'Record important security activity',
                'category' => 'detect-threats',
                'effort' => EffortLevel::Medium,
                'impact' => ImpactLevel::High,
                'metrics' => ['detection.log_coverage'],
                'layers' => [
                    'business' => [
                        'title' => 'Record important security activity',
                        'description' => 'Keep records that help the team spot and investigate a security problem.',
                        'content' => [
                            'risk' => 'Without records, an incident can go unnoticed or cannot be explained.',
                            'impact' => 'Response takes longer and the business cannot show what happened.',
                        ],
                    ],
                    'operational' => [
                        'title' => 'Collect and review logs',
                        'description' => 'Send important logs to one place and look at the alerts.',
                        'content' => [
                            'actions' => [
                                'Collect sign-in, endpoint and firewall logs from critical systems.',
                                'Send the logs to the monitoring platform.',
                                'Review high-severity alerts every business day.',
                                'Keep logs long enough for an investigation.',
                            ],
                            'proof_examples' => [
                                'Wazuh dashboard showing recent events.',
                                'SIEM report with alert volume and review dates.',
                                'Log retention configuration.',
                            ],
                            'estimated_effort' => '2-4 hours',
                            'estimated_time' => '2-4 hours',
                        ],
                    ],
                    'technical' => [
                        'title' => 'Logging configuration',
                        'description' => 'The sources and pipeline behind detection.',
                        'content' => [
                            'technologies' => ['Wazuh', 'SIEM', 'Sysmon', 'Suricata'],
                            'configuration_requirements' => ['Agent deployment', 'Log retention', 'Alert routing'],
                        ],
                    ],
                    'compliance' => [
                        'title' => 'Monitoring requirements',
                        'description' => 'Where this practice supports a framework requirement.',
                        'content' => [
                            'controls' => ['SOC 2 CC7.2', 'ISO 27001 A.8.15', 'NIST DE.AE', 'CIS Control 8'],
                        ],
                    ],
                ],
            ],
            [
                'code' => 'PRAC-006',
                'slug' => 'review-who-has-access',
                'name' => 'Review who has access',
                'category' => 'manage-access',
                'effort' => EffortLevel::Low,
                'impact' => ImpactLevel::High,
                'metrics' => ['identity.access_review'],
                'layers' => [
                    'business' => [
                        'title' => 'Review who has access',
                        'description' => 'Check that people can only reach the systems their job needs.',
                        'content' => [
                            'risk' => 'Access that was never removed can let a former employee or outsider reach company data.',
                            'impact' => 'Unnecessary access increases the damage from any account compromise.',
                        ],
                    ],
                    'operational' => [
                        'title' => 'Run an access review',
                        'description' => 'Ask owners to confirm or remove access on a schedule.',
                        'content' => [
                            'actions' => [
                                'List every account and the systems it can reach.',
                                'Ask each system owner to confirm or remove access.',
                                'Remove accounts for people who have left or changed role.',
                                'Record who approved each remaining account.',
                            ],
                            'proof_examples' => [
                                'Access review report with reviewer names and dates.',
                                'List of removed accounts.',
                                'Manager approval record.',
                            ],
                            'estimated_effort' => '1-2 hours',
                            'estimated_time' => '1-2 hours',
                        ],
                    ],
                    'technical' => [
                        'title' => 'Access review sources',
                        'description' => 'The systems that provide the evidence.',
                        'content' => [
                            'technologies' => ['Microsoft Entra ID', 'Google Workspace', 'HR system'],
                            'configuration_requirements' => ['Access review campaign', 'Leaver workflow', 'Privileged role report'],
                        ],
                    ],
                    'compliance' => [
                        'title' => 'Access review requirements',
                        'description' => 'Where this practice supports a framework requirement.',
                        'content' => [
                            'controls' => ['SOC 2 CC6.2', 'ISO 27001 A.5.18', 'NIST PR.AC', 'CIS Control 5'],
                        ],
                    ],
                ],
            ],
            [
                'code' => 'PRAC-007',
                'slug' => 'review-vendor-security',
                'name' => 'Review vendor security',
                'category' => 'manage-vendors',
                'effort' => EffortLevel::Medium,
                'impact' => ImpactLevel::High,
                'metrics' => ['governance.vendor_review'],
                'layers' => [
                    'business' => [
                        'title' => 'Review vendor security',
                        'description' => 'Check that suppliers protect the systems and information they can reach.',
                        'content' => [
                            'risk' => 'A supplier with weak controls can become the way an attacker reaches the business.',
                            'impact' => 'Customer data and critical services could depend on an unmanaged third party.',
                        ],
                    ],
                    'operational' => [
                        'title' => 'Assess and review vendors',
                        'description' => 'Know which vendors matter and review them on a schedule.',
                        'content' => [
                            'actions' => [
                                'List vendors that handle customer data or critical services.',
                                'Send a security questionnaire before signing.',
                                'Review high-risk vendors every year.',
                                'Record the decision and any accepted risk.',
                            ],
                            'proof_examples' => [
                                'Completed vendor questionnaire.',
                                'Vendor risk assessment with a rating.',
                                'Signed security schedule or contract clause.',
                            ],
                            'estimated_effort' => '2-4 hours',
                            'estimated_time' => '2-4 hours',
                        ],
                    ],
                    'technical' => [
                        'title' => 'Vendor assessment sources',
                        'description' => 'The evidence a review should produce.',
                        'content' => [
                            'technologies' => ['Vendor register', 'Questionnaire', 'Contract repository'],
                            'configuration_requirements' => ['Vendor owner', 'Data classification', 'Review date'],
                        ],
                    ],
                    'compliance' => [
                        'title' => 'Third-party requirements',
                        'description' => 'Where this practice supports a framework requirement.',
                        'content' => [
                            'controls' => ['SOC 2 CC9.2', 'ISO 27001 A.5.19', 'NIST ID.SC', 'CIS Control 15'],
                        ],
                    ],
                ],
            ],
            [
                'code' => 'PRAC-008',
                'slug' => 'prepare-for-incidents',
                'name' => 'Prepare for incidents',
                'category' => 'respond-to-incidents',
                'effort' => EffortLevel::Medium,
                'impact' => ImpactLevel::VeryHigh,
                'metrics' => ['response.readiness'],
                'layers' => [
                    'business' => [
                        'title' => 'Prepare for incidents',
                        'description' => 'Agree who does what when a security problem is found.',
                        'content' => [
                            'risk' => 'Confusion during an incident gives an attacker more time and increases the damage.',
                            'impact' => 'A slow or unclear response can turn a small event into a business disruption.',
                        ],
                    ],
                    'operational' => [
                        'title' => 'Write and test the response plan',
                        'description' => 'Make the first hour of an incident predictable.',
                        'content' => [
                            'actions' => [
                                'Document who declares an incident and who leads the response.',
                                'List the first checks for account, endpoint and data incidents.',
                                'Record how to contact legal, privacy and communications support.',
                                'Run a tabletop exercise and update the plan.',
                            ],
                            'proof_examples' => [
                                'Incident response plan with named roles.',
                                'Tabletop exercise notes and actions.',
                                'Contact list and escalation path.',
                            ],
                            'estimated_effort' => '4-8 hours',
                            'estimated_time' => '4-8 hours',
                        ],
                    ],
                    'technical' => [
                        'title' => 'Response tooling',
                        'description' => 'The systems used during an investigation.',
                        'content' => [
                            'technologies' => ['SIEM', 'Endpoint detection', 'Ticketing'],
                            'configuration_requirements' => ['Alert routing', 'Evidence preservation', 'Incident channel'],
                        ],
                    ],
                    'compliance' => [
                        'title' => 'Incident response requirements',
                        'description' => 'Where this practice supports a framework requirement.',
                        'content' => [
                            'controls' => ['SOC 2 CC7.3', 'ISO 27001 A.5.24', 'NIST RS.MA', 'CIS Control 17'],
                        ],
                    ],
                ],
            ],
            [
                'code' => 'PRAC-009',
                'slug' => 'keep-policies-accepted',
                'name' => 'Keep policies accepted',
                'category' => 'govern-risk-and-compliance',
                'effort' => EffortLevel::Low,
                'impact' => ImpactLevel::Medium,
                'metrics' => ['governance.policy_acceptance'],
                'layers' => [
                    'business' => [
                        'title' => 'Keep policies accepted',
                        'description' => 'Make sure people have read and accepted the rules that apply to their work.',
                        'content' => [
                            'risk' => 'A policy nobody has read cannot guide behaviour during a real decision.',
                            'impact' => 'The business cannot show that staff understood their responsibilities.',
                        ],
                    ],
                    'operational' => [
                        'title' => 'Publish and collect acceptance',
                        'description' => 'Give people the current policy and record their acceptance.',
                        'content' => [
                            'actions' => [
                                'Publish the current policy to the people it applies to.',
                                'Ask each person to accept the current version.',
                                'Follow up with anyone who has not accepted.',
                                'Reopen acceptance when the policy changes.',
                            ],
                            'proof_examples' => [
                                'Policy acceptance report with names and dates.',
                                'Current policy revision record.',
                                'Reminder log for outstanding acceptances.',
                            ],
                            'estimated_effort' => '30 minutes',
                            'estimated_time' => '30 minutes',
                        ],
                    ],
                    'technical' => [
                        'title' => 'Policy acceptance sources',
                        'description' => 'The records behind the acceptance number.',
                        'content' => [
                            'technologies' => ['OpenGRC policy register', 'HR onboarding', 'Learning platform'],
                            'configuration_requirements' => ['Current revision', 'Audience', 'Acceptance date'],
                        ],
                    ],
                    'compliance' => [
                        'title' => 'Policy requirements',
                        'description' => 'Where this practice supports a framework requirement.',
                        'content' => [
                            'controls' => ['SOC 2 CC2.2', 'ISO 27001 A.5.1', 'NIST GV.PO', 'CIS Control 14'],
                        ],
                    ],
                ],
            ],
            [
                'code' => 'PRAC-010',
                'slug' => 'review-ai-generated-code',
                'name' => 'Review AI-generated code',
                'category' => 'use-ai-safely',
                'effort' => EffortLevel::Low,
                'impact' => ImpactLevel::VeryHigh,
                'metrics' => ['development.ai_review'],
                'layers' => [
                    'business' => [
                        'title' => 'Review AI-generated code',
                        'description' => 'Make sure code written with Artificial Intelligence (AI) is checked before it reaches customers.',
                        'content' => [
                            'risk' => 'AI can produce code that looks correct but contains a security or logic mistake.',
                            'impact' => 'A bad release could expose customer data or break a critical service.',
                        ],
                    ],
                    'operational' => [
                        'title' => 'Review and test AI-assisted changes',
                        'description' => 'Treat AI-generated code like any other code, with a named human reviewer.',
                        'content' => [
                            'actions' => [
                                'Require a human reviewer for every AI-assisted change.',
                                'Review authentication, authorization and input handling closely.',
                                'Run security scans and tests before release.',
                                'Record which changes used AI assistance.',
                            ],
                            'proof_examples' => [
                                'Pull request approval with a named reviewer.',
                                'Code scanning report from the pipeline.',
                                'Test results for the changed code.',
                            ],
                            'estimated_effort' => '30-60 minutes',
                            'estimated_time' => '30-60 minutes',
                        ],
                    ],
                    'technical' => [
                        'title' => 'AI code review tooling',
                        'description' => 'The checks that support the reviewer.',
                        'content' => [
                            'technologies' => ['CodeQL', 'Semgrep', 'GitHub pull requests', 'SonarQube'],
                            'configuration_requirements' => ['Branch protection', 'Required review', 'Secret scanning'],
                        ],
                    ],
                    'compliance' => [
                        'title' => 'Secure development requirements',
                        'description' => 'Where this practice supports a framework requirement.',
                        'content' => [
                            'controls' => ['NIST SSDF PW.7', 'OWASP SAMM', 'SOC 2 CC8.1', 'ISO 27001 A.8.28'],
                        ],
                    ],
                ],
            ],
            [
                'code' => 'PRAC-011',
                'slug' => 'run-awareness-simulations',
                'name' => 'Run awareness simulations',
                'category' => 'train-people',
                'effort' => EffortLevel::Low,
                'impact' => ImpactLevel::High,
                'metrics' => ['awareness.phishing_failure_rate'],
                'layers' => [
                    'business' => [
                        'title' => 'Run awareness simulations',
                        'description' => 'Help people recognise a phishing attempt before they click.',
                        'content' => [
                            'risk' => 'A convincing email can trick an employee into giving away a password.',
                            'impact' => 'One clicked link can lead to account takeover or a malware infection.',
                        ],
                    ],
                    'operational' => [
                        'title' => 'Run and review a phishing simulation',
                        'description' => 'Measure behaviour and follow up with the people who need it.',
                        'content' => [
                            'actions' => [
                                'Run a simulated phishing campaign for a defined group.',
                                'Review the aggregate click and report rate with the owner.',
                                'Send a short briefing to the people who clicked.',
                                'Record the result and repeat on a schedule.',
                            ],
                            'proof_examples' => [
                                'Gophish campaign summary export.',
                                'Awareness briefing record.',
                                'Campaign schedule and owner approval.',
                            ],
                            'estimated_effort' => '30-60 minutes',
                            'estimated_time' => '30-60 minutes',
                        ],
                    ],
                    'technical' => [
                        'title' => 'Gophish configuration',
                        'description' => 'The simulation platform and the read-only evidence source.',
                        'content' => [
                            'technologies' => ['Gophish'],
                            'configuration_requirements' => ['Read-only API key', 'Campaign groups', 'Completion tracking'],
                        ],
                    ],
                    'compliance' => [
                        'title' => 'Awareness and training requirements',
                        'description' => 'Where this practice supports a framework requirement.',
                        'content' => [
                            'controls' => ['NIST AT-2', 'ISO 27001 A.7.2.2', 'SOC 2 CC1.4', 'CIS Control 14'],
                        ],
                    ],
                ],
            ],
        ];
    }
}
