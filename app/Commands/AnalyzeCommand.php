<?php

namespace App\Commands;

use App\Services\Database;
use App\Services\AnalysisService;
use App\Services\OllamaClient;
use App\Models\Repository;
use App\Models\AnalysisHistory;
use App\Models\Task;
use LaravelZero\Framework\Commands\Command;

class AnalyzeCommand extends Command
{
    protected $signature = 'analyze
        {path? : The git repository path to analyze}
        {--ai : Generate AI-powered task suggestions}
        {--no-save : Do not save to database}';

    protected $description = 'Analyze a git repository and generate insights';

    protected AnalysisService $analysis;
    protected ?OllamaClient $ollama = null;

    public function handle(): int
    {
        // Initialize database
        Database::initialize();

        $path = $this->getRepoPath();

        if (!$path || !is_dir($path . '/.git')) {
            $this->components->error("Not a git repository: {$path}");
            return self::FAILURE;
        }

        $this->components->info("Analyzing repository...");
        $this->newLine();

        $this->analysis = new AnalysisService($path);

        // Initialize Ollama if requested
        if ($this->option('ai')) {
            $this->ollama = new OllamaClient();
            if (!$this->ollama->checkConnection()) {
                $this->components->warn('Ollama not available - using rule-based tasks');
                $this->ollama = null;
            }
        }

        try {
            $result = $this->analysis->analyze();
            $this->displayAnalysis($result);

            if (!$this->option('no-save')) {
                $this->saveTasks($result);
            }

            return self::SUCCESS;
        } catch (\Exception $e) {
            $this->components->error("Analysis failed: " . $e->getMessage());
            return self::FAILURE;
        }
    }

    protected function getRepoPath(): ?string
    {
        $path = $this->argument('path');

        if ($path && is_dir($path)) {
            return $path;
        }

        $current = getcwd();
        while ($current && $current !== '/') {
            if (is_dir($current . '/.git')) {
                return $current;
            }
            $current = dirname($current);
        }

        return null;
    }

    protected function displayAnalysis(array $result): void
    {
        $repo = $result['repository'];
        $analysis = $result['analysis'];
        $stats = $result['git_stats'];

        $this->components->info("Repository Analysis");
        $this->line("  {$repo->path}");
        $this->newLine();

        $this->line('━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━');
        $this->components->info('Duration');
        $this->line("  First commit: {$stats['first_commit']}");
        $this->line("  Last commit:  {$stats['last_commit']}");
        $this->line("  Total span:  {$stats['duration_label']} ({$stats['duration_days']} days)");
        $this->newLine();

        $this->components->info('Commit Activity');
        $this->line("  Total commits:  {$stats['total_commits']}");
        $this->line("  This year:    {$stats['year_commits']}");
        $this->line("  This month:  {$stats['month_commits']}");
        $this->line("  This week:   {$stats['week_commits']}");
        $this->newLine();

        $this->components->info('Branch');
        $this->line("  Current: {$stats['current_branch']}");
        $this->newLine();

        $topFiles = $result['top_files'];
        if (!empty($topFiles)) {
            $this->components->info('Most Active Files (30 days)');
            foreach (array_slice($topFiles, 0, 5) as $file) {
                $fileName = basename($file['file']);
                $commits = $file['commits'];
                $this->line("  {$fileName} ({$commits} commits)");
            }
            $this->newLine();
        }

        $contributors = $result['contributors'];
        if (!empty($contributors)) {
            $this->components->info('Contributors');
            foreach (array_slice($contributors, 0, 5) as $contrib) {
                $name = substr($contrib['name'], 0, 25);
                $commits = $contrib['commits'];
                $this->line("  {$name} ({$commits} commits)");
            }
            $this->newLine();
        }
    }

    protected function saveTasks(array $result): void
    {
        $repo = $result['repository'];
        $analysis = $result['analysis'];
        $tasks = $this->analysis->getSuggestedTasks($this->ollama);

        if (!empty($tasks)) {
            foreach ($tasks as $index => $task) {
                Task::create([
                    'repository_id' => $repo->id,
                    'analysis_id' => $analysis->id,
                    'label' => $task['label'],
                    'priority' => $task['priority'] ?? 'LOW',
                    'evidence' => is_array($task['evidence']) ? json_encode($task['evidence']) : ($task['evidence'] ?? null),
                    'meta' => $task['meta'] ?? null,
                    'score' => $task['score'] ?? 0,
                    'sort_order' => $index,
                ]);
            }

            $this->components->info("Saved " . count($tasks) . " tasks to database");
            $this->newLine();

            $this->components->info('Suggested Tasks');
            foreach ($tasks as $index => $task) {
                $priority = strtoupper($task['priority'] ?? 'LOW');
                $label = substr($task['label'], 0, 50);
                $this->line("  [{$priority}] {$label}");
            }
        }
    }
}