<?php

namespace App\Commands;

use App\Services\Database;
use App\Models\Repository;
use App\Models\AnalysisHistory;
use App\Models\Task;
use LaravelZero\Framework\Commands\Command;

class HistoryCommand extends Command
{
    protected $signature = 'history
        {repo : Repository ID or path}
        {--limit=10 : Number of history entries}';

    protected $description = 'Show analysis history for a repository';

    public function handle(): int
    {
        Database::initialize();

        $repoInput = $this->argument('repo');
        $limit = (int) $this->option('limit');

        if (!$repoInput) {
            $this->components->error('Repository ID or path required');
            return self::FAILURE;
        }

        $repo = is_numeric($repoInput)
            ? Repository::find($repoInput)
            : Repository::where('path', $repoInput)->first();

        if (!$repo) {
            $this->components->error("Repository not found: {$repoInput}");
            return self::SUCCESS;
        }

        $analyses = AnalysisHistory::where('repository_id', $repo->id)
            ->latest()
            ->limit($limit)
            ->get();

        if ($analyses->isEmpty()) {
            $this->components->warn('No analysis history found');
            return self::SUCCESS;
        }

        $this->components->info("Analysis History: {$repo->name}");
        $this->line('────────────────────────────────────────');

        foreach ($analyses as $analysis) {
            $date = $analysis->created_at->format('Y-m-d H:i');
            $duration = $analysis->duration_label;
            $commits = $analysis->total_commits;
            $year = $analysis->year_commits;

            $this->line("  [{$analysis->id}] {$date}");
            $this->line("      Duration: {$duration} | Commits: {$commits} | Year: {$year}");
            $this->newLine();
        }

        return self::SUCCESS;
    }
}