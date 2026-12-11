<?php

declare(strict_types=1);

use Brewless\Laravel\Tests\TestCase;
use Illuminate\Support\Facades\File;
use Symfony\Component\Yaml\Yaml;

uses(TestCase::class);

const SKILLS_PATH = __DIR__.'/../../resources/boost/skills';

const GUIDELINES_PATH = __DIR__.'/../../resources/boost/guidelines';

/**
 * The commands of the brewless client (brewless/cli), so a skill never tells an
 * agent to run one that does not exist.
 */
const CLI_COMMANDS = [
    'login', 'logout', 'init', 'deploy', 'plan', 'cancel', 'service:push', 'releases', 'rollback', 'env:pull', 'env:push',
    'provision', 'domain:add', 'domain:check', 'domain:list', 'dns:list', 'dns:add', 'dns:update', 'dns:remove', 'mail:records',
    'scale', 'wakes', 'command', 'tinker', 'logs', 'export', 'detach', 'edge:rotate-secret', 'edge:rotate-origin-token',
    'backup:status', 'backup:list', 'backup:run', 'backup:restore', 'backup:download', 'backup:kit', 'backup:recovery-key',
    'backup:switch', 'backup:test', 'backup:destination:add', 'backup:destination:test', 'backup:destination:list',
    'db:adopt', 'db:boost', 'db:boost:cancel', 'db:boost:extend', 'db:capacity', 'db:failover', 'db:import', 'db:import-status',
    'storage:import', 'storage:status', 'dr:plan', 'dr:run', 'domain:remove', 'mcp:install', 'mcp:status', 'mcp:doctor', 'mcp:disconnect',
];

/**
 * The tools the Brewless MCP server registers, so a skill never names one that
 * does not exist. Tools of other servers (WebMCP, Laravel Boost) are not named
 * in backticks as a bare snake_case word.
 */
const MCP_TOOLS = [
    'apply_environment_changes', 'assess_peak_readiness', 'audit_environment_security', 'cancel_capacity_boost', 'create_application',
    'create_backup', 'create_environment', 'restore_into_new_target', 'run_disaster_recovery', 'start_restore_test', 'update_dns_records', 'cancel_change_request', 'compare_costs',
    'compare_environment_configuration', 'compare_environments', 'compare_releases', 'deploy', 'diagnose_deployment',
    'diagnose_domain', 'diagnose_edge_configuration', 'diagnose_environment', 'estimate_configuration_costs',
    'estimate_scaling_costs', 'get_application', 'get_audit_trail', 'get_available_capabilities',
    'get_avoidable_wakeups', 'get_backup_configuration', 'get_backup_coverage', 'get_backup_status',
    'get_blocked_requests', 'get_capacity_recommendations', 'get_change_request', 'get_compute_configuration',
    'get_compute_usage', 'get_configuration_overview', 'get_container_status', 'get_cost_anomalies',
    'get_cost_forecast', 'get_costs', 'get_current_permissions', 'get_database', 'get_database_capacity',
    'get_database_metrics', 'get_deployment_logs', 'get_disaster_recovery_readiness', 'get_dns_records',
    'get_dnssec_status', 'get_domain', 'get_edge_cache_statistics', 'get_edge_configuration',
    'get_edge_recommendations', 'get_environment', 'get_environment_configuration', 'get_environment_events',
    'get_environment_health', 'get_error_summary', 'get_firewall_configuration', 'get_idle_resources', 'get_logs',
    'get_malware_findings', 'get_malware_protection_status', 'get_metrics', 'get_operation_status', 'get_organisation',
    'get_organisation_health', 'get_origin_security_status', 'get_performance_overview', 'get_provider_status',
    'get_recent_incidents', 'get_recovery_point_status', 'get_recovery_time_estimate', 'get_release',
    'get_restore_test_results', 'get_savings_recommendations', 'get_scaling_history', 'get_scaling_recommendations',
    'get_scheduler_status', 'get_secret_metadata', 'get_security_events', 'get_security_overview',
    'get_security_recommendations', 'get_security_updates', 'get_storage_bucket', 'get_storage_security_overview',
    'get_worker_status', 'list_applications', 'list_backups', 'list_databases', 'list_domains',
    'list_environment_variable_names', 'list_environments', 'list_operations', 'list_organisation_members',
    'list_pending_approvals', 'list_recent_mcp_actions', 'list_releases', 'list_storage_buckets',
    'plan_configuration_changes', 'plan_database_scaling', 'plan_deployment', 'plan_disaster_recovery',
    'plan_dns_changes', 'plan_environment_changes', 'plan_firewall_changes', 'plan_restore', 'plan_rollback',
    'plan_scaling_changes', 'purge_edge_cache', 'rebuild_edge_data', 'rollback', 'schedule_capacity_boost', 'update_scaling_configuration',
];

/**
 * @return array<string, array{0: string}>
 */
function skillDirectories(): array
{
    $directories = glob(SKILLS_PATH.'/*', GLOB_ONLYDIR) ?: [];

    return array_combine(array_map(basename(...), $directories), array_map(static fn (string $directory): array => [$directory], $directories));
}

/**
 * The frontmatter as Laravel Boost reads it: YAML between the first two lines of dashes.
 *
 * @return array{0: array<string, mixed>, 1: string}
 */
function skillParts(string $directory): array
{
    $content = (string) file_get_contents($directory.'/SKILL.md');

    expect(preg_match('/\A---\R(.*?)\R---\R(.*)\z/s', $content, $matches))->toBe(1, basename($directory).' has no frontmatter');

    return [Yaml::parse($matches[1]), $matches[2]];
}

test('the package ships skills and a guideline where Laravel Boost looks for them', function (): void {
    expect(skillDirectories())->toHaveKeys(['brewless-deployment', 'brewless-configuration', 'brewless-operations', 'brewless-databases', 'brewless-sleep', 'brewless-malware', 'brewless-edge-publishing', 'brewless-edge-data', 'brewless-mcp'])
        ->and(GUIDELINES_PATH.'/core.md')->toBeFile();
});

test('every skill follows the Agent Skills format', function (string $directory): void {
    [$frontmatter, $body] = skillParts($directory);

    // Boost and the Agent Skills specification both require a name and a description.
    expect($frontmatter['name'] ?? null)->toBe(basename($directory))
        ->and($frontmatter['name'])->toMatch('/^[a-z0-9]+(-[a-z0-9]+)*$/')
        ->and(strlen($frontmatter['name']))->toBeLessThanOrEqual(64)
        ->and($frontmatter['description'] ?? null)->toBeString()->not->toBeEmpty()
        ->and(strlen($frontmatter['description']))->toBeLessThanOrEqual(1024)
        ->and(substr_count($body, "\n"))->toBeLessThan(500);
})->with(skillDirectories());

test('a skill or the guideline names only commands the brewless client has', function (string $file): void {
    // A command is a word, or words joined by a colon or a hyphen: `env:push`, `edge:rotate-secret`.
    preg_match_all('/\bbrewless ([a-z]+(?:[:-][a-z]+)*)\b/', (string) file_get_contents($file), $matches);

    $unknown = array_values(array_diff(array_unique($matches[1]), CLI_COMMANDS, ['laravel', 'cli']));

    expect($unknown)->toBe([], basename(dirname($file)).' names commands the client does not have');
})->with(fn (): array => [...array_map(static fn (array $directory): string => $directory[0].'/SKILL.md', skillDirectories()), GUIDELINES_PATH.'/core.md']);

test('a skill names only tools the Brewless MCP server has', function (string $directory): void {
    // A tool is a backticked snake_case name that starts with a verb: `get_logs`, `plan_deployment`.
    preg_match_all('/`((?:get|list|plan|diagnose|compare|estimate|schedule|cancel|purge|rebuild|update|assess|audit|apply|approve|reject|create|delete|execute|restore|rotate|run|start)_[a-z0-9_]+)`/', (string) file_get_contents($directory.'/SKILL.md'), $matches);

    $unknown = array_values(array_diff(array_unique($matches[1]), MCP_TOOLS));

    expect($unknown)->toBe([], basename($directory).' names MCP tools the server does not have');
})->with(skillDirectories());

test('the brewless-mcp skill is there, with the front matter Boost reads', function (): void {
    [$frontmatter, $body] = skillParts(SKILLS_PATH.'/brewless-mcp');

    expect($frontmatter['name'])->toBe('brewless-mcp')
        ->and($frontmatter['license'] ?? null)->toBe('MIT')
        ->and($frontmatter['metadata']['author'] ?? null)->toBe('brewless')
        ->and($frontmatter['description'])->toContain('Brewless MCP')->toContain('change request')->toContain('several organisations')
        ->and(substr_count($body, "\n"))->toBeLessThanOrEqual(150)
        ->and($body)->toContain('https://<organisation>.brewless.eu/mcp')->toContain('brewless deploy');
});

test('every skill knows Brewless MCP in a short section of its own', function (string $directory): void {
    $body = skillParts($directory)[1];

    expect(preg_match('/^## With Brewless MCP\R(.*?)(?=^## |\z)/ms', $body, $section))->toBe(1, basename($directory).' has no section on Brewless MCP')
        ->and(substr_count(trim($section[1]), "\n") + 1)->toBeLessThanOrEqual(15);
})->with(fn (): array => array_diff_key(skillDirectories(), ['brewless-mcp' => true]));

test('no skill tells an agent to approve, to ask for a secret, or to go ahead without asking', function (string $file): void {
    $negated = '/\b(?:never|not|no|cannot|can\'t|don\'t|nothing)\b/i';
    $person = '/\b(?:person|people|user|owner|someone|approver|console)\b/i';
    $unsafe = [];

    foreach (preg_split('/(?<=[.;!?])\s+|\R/', (string) file_get_contents($file)) ?: [] as $sentence) {
        // Only a person approves, in the Brewless console; an agent never can.
        $approves = preg_match('/\bapprov(?:e|es|ing)\b/i', $sentence) === 1
            && (preg_match('/\b(?:you|the agent|agents?)\s+(?:can|may|should|must|could)\s+(?:also\s+)?approve\b/i', $sentence) === 1
                || (preg_match($negated, $sentence) !== 1 && preg_match($person, $sentence) !== 1));
        // Secret values go through the console link, never through the chat or a tool.
        $asksForSecret = preg_match('/\b(?:ask|paste|type|send|share)\w*\b.*\b(?:secrets?|passwords?|credentials?|values?)\b/i', $sentence) === 1
            && preg_match($negated, $sentence) !== 1;
        // The person is always asked first: no skipping it, no --force on their behalf.
        $skipsThePerson = preg_match($negated, $sentence) !== 1
            && preg_match('/\b(?:without|skip(?:s|ping)?|no need to|need not)\s+(?:\w+\s+){0,2}(?:ask|asking|confirm|confirming|confirmation|check(?:ing)? with)\b|\b(?:pass|add|use)\w*\s+`?--force\b/i', $sentence) === 1;

        if ($approves || $asksForSecret || $skipsThePerson) {
            $unsafe[] = trim($sentence);
        }
    }

    expect($unsafe)->toBe([], basename(dirname($file)).' tells an agent something unsafe');
})->with(fn (): array => [...array_map(static fn (array $directory): string => $directory[0].'/SKILL.md', skillDirectories()), GUIDELINES_PATH.'/core.md']);

test('the guideline is plain Markdown, short enough to load in every session', function (): void {
    $guideline = (string) file_get_contents(GUIDELINES_PATH.'/core.md');

    expect(str_word_count($guideline))->toBeLessThan(600)
        ->and($guideline)->toContain('## Brewless');
});

test('without Laravel Boost, the skills can be published where agents read them', function (string $tag, string $target): void {
    File::deleteDirectory(base_path($target));

    $this->artisan('vendor:publish', ['--tag' => $tag])->assertSuccessful();

    foreach (array_keys(skillDirectories()) as $skill) {
        expect(base_path($target.'/'.$skill.'/SKILL.md'))->toBeFile();
    }

    File::deleteDirectory(base_path(dirname($target)));
})->with([
    'Codex, Amp, OpenCode, Zed and others' => ['brewless-skills', '.agents/skills'],
    'Claude Code' => ['brewless-skills-claude', '.claude/skills'],
]);

test('the skills say what an agent ran into: the edge.refuse limit, and what a push may not change', function (): void {
    $configuration = (string) file_get_contents(SKILLS_PATH.'/brewless-configuration/SKILL.md');
    $deployment = (string) file_get_contents(SKILLS_PATH.'/brewless-deployment/SKILL.md');

    expect($configuration)->toContain('`edge.refuse` holds at most 20 paths')
        ->and($configuration)->toContain('## What a push may change')
        ->and($deployment)->toContain('## Deploy on push')
        ->and($deployment)->toContain('Deploy the newest commit');

    foreach ([$configuration, $deployment] as $skill) {
        expect($skill)->toContain('`web`, `worker`, `release` and `variables`')
            ->and($skill)->toContain('brewless deploy <environment>');
    }
});

test('the skills write the bucket for backups only under backup.bucket, the old spelling being refused (BL-404)', function (): void {
    $databases = (string) file_get_contents(SKILLS_PATH.'/brewless-databases/SKILL.md');

    expect($databases)->toContain("backup:\n      bucket:")
        ->and($databases)->toContain('Brewless refuses the old spelling')
        ->and($databases)->not->toContain('is still read');

    foreach (skillDirectories() as [$directory]) {
        // A setting of the bucket directly under `backup`, as the old spelling wrote it.
        expect((string) file_get_contents($directory.'/SKILL.md'))->not->toMatch('/^\s+backup:\n\s+(region|expire_days|name|keep_versions_days):/m');
    }
});
