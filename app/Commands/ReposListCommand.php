<?php

namespace App\Commands;

use App\Services\Database;
use App\Models\Repository;
use App\Models\AnalysisHistory;
use App\Models\Task;
use LaravelZero\Framework\Commands\Command;

class ReposListCommand extends Command
{
    protected $signature = 'repos
        {--all : Show all repositories}
        {--recent : Show recently analyzed}';

    protected $description = 'List analyzed repositories';

    public function handle(): int
    {
        Database::initialize();

        $query = Repository::query();

        if ($this->option('recent')) {
            $query->where('last_analyzed_at', '>=', now()->subDays(30));
        } elseif (!$this->option('all')) {
            $query->where('is_analyzed', true);
        }

        $repos = $query->orderBy('last_analyzed_at', 'desc')->get();

        if ($repos->isEmpty()) {
            $this->components->warn('No repositories found. Run: analyze <path>');
            return self::SUCCESS;
        }

        $this->components->info('Repositories');
        $this->line('────────────────────────────────────────');

        foreach ($repos as $repo) {
            $status = $repo->is_analyzed ? '✓' : '○';
            $duration = $repo->duration_label ?: 'N/A';
            $commits = $repo->total_commits ?: 0;
            $year = $repo->commits_this_year ?: 0;

            $this->line("  [{$repo->id}] {$repo->name}");
            $this->line("      {$repo->path}");
            $this->line("      Duration: {$duration} | Commits: {$commits} | This year: {$year}");
            $this->newLine();
        }

        return self::SUCCESS;
    }
}