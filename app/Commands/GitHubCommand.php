<?php

namespace App\Commands;

use App\Services\GitHubClient;
use LaravelZero\Framework\Commands\Command;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

class GitHubCommand extends Command
{
    protected $signature = 'github {action? : Action (connect|events|repos|disconnect)}
        {arg? : Argument for the action}';

    protected $description = 'GitHub integration commands';

    public function handle(): int
    {
        $action = $this->argument('action') ?? 'menu';

        return match ($action) {
            'connect' => $this->connect(),
            'events' => $this->events(),
            'repos' => $this->repos(),
            'disconnect' => $this->disconnect(),
            default => $this->showMenu(),
        };
    }

    protected function showMenu(): int
    {
        $choice = select(
            ['github:connect - Connect to GitHub', 'github:events - View events', 'github:repos - List repos', 'github:disconnect - Disconnect'],
            label: 'Select GitHub action:',
        );

        return match ($choice) {
            0 => $this->connect(),
            1 => $this->events(),
            2 => $this->repos(),
            3 => $this->disconnect(),
            default => self::SUCCESS,
        };
    }

    protected function connect(): int
    {
        $token = $this->argument('arg');

        if (!$token) {
            $token = text(
                'Enter GitHub Personal Access Token:',
                placeholder: 'ghp_xxxxxxxxxxxx',
            );
        }

        if (!$token) {
            $this->components->error('Token is required');
            return self::FAILURE;
        }

        $github = new GitHubClient();

        $this->components->info('Connecting to GitHub...');

        if ($github->authenticate($token)) {
            $username = $github->getUsername();
            $this->components->info("✓ Connected as @{$username}");

            return self::SUCCESS;
        }

        $this->components->error('✗ Failed to authenticate');
        return self::FAILURE;
    }

    protected function events(): int
    {
        $hours = (int) ($this->argument('arg') ?? 168);

        $github = new GitHubClient();

        if (!$github->isAuthenticated()) {
            $this->components->warn('Not connected. Run: github connect <token>');
            return self::FAILURE;
        }

        $username = $github->getUsername();
        $this->components->info("Events for @{$username}");
        $this->line("  <fg=gray>Last {$hours} hours</>");
        $this->newLine();

        $events = $github->getRecentActivity($hours);

        if (empty($events)) {
            $this->components->warn('No recent events');
            return self::SUCCESS;
        }

        $typeCounts = [];
        foreach ($events as $event) {
            $type = $event['type'];
            $typeCounts[$type] = ($typeCounts[$type] ?? 0) + 1;
        }

        $this->components->info('Event Types');
        $this->line('<fg=gray>────────────────────────────────────────</>');
        foreach ($typeCounts as $type => $count) {
            $this->line("  <fg=cyan>{$type}:</> <fg=white>{$count}</>");
        }

        $this->newLine();

        $choices = [];
        foreach (array_slice($events, 0, 30) as $event) {
            $type = $event['type'];
            $repo = $event['repo'];
            $date = date('M d H:i', strtotime($event['date'] ?? 'now'));
            $choices[] = "[{$date}] {$type} in {$repo}";
        }

        select(choices, 'Recent Events:',
            scroll: 15,
        );

        return self::SUCCESS;
    }

    protected function repos(): int
    {
        $github = new GitHubClient();

        if (!$github->isAuthenticated()) {
            $this->components->warn('Not connected');
            return self::FAILURE;
        }

        $this->components->info('Your repositories');
        $this->newLine();

        $repos = $github->getRepositories(10, 100);

        if (empty($repos)) {
            $this->components->warn('No repositories found');
            return self::SUCCESS;
        }

        $choices = array_map(fn($repo) => $repo, $repos);

        select(
            array_slice($choices, 0, 30),
            label: 'Repositories:',
            scroll: 15,
        );

        return self::SUCCESS;
    }

    protected function disconnect(): int
    {
        $github = new GitHubClient();
        $github->logout();

        $this->components->info('✓ Disconnected from GitHub');
        return self::SUCCESS;
    }
}