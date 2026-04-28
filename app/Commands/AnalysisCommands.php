<?php

namespace App\Commands;

use App\Services\AnalysisService;
use App\Services\OllamaClient;
use App\Models\Repository;
use App\Models\AnalysisHistory;
use App\Models\Task;
use LaravelZero\Framework\Commands\Command;
use function Laravel\Prompts\text;
use function Laravel\Prompts\select;
use function Laravel\Prompts\confirm;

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
        $path = $this->getRepoPath();

        if (!$path || !is_dir($path . '/.git')) {
            $this->components->error("Not a git repository: {$path}");
            return self::FAILURE;
        }

        $this->components->info("🔍 Analyzing repository...");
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
            // Run analysis
            $result = $this->analysis->analyze();

            // Display results
            $this->displayAnalysis($result);

            // Generate and save tasks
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

        // Try to find git repo in current directory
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

        // Repository header
        $this->components->info("📊 Repository Analysis");
        $this->line("  <fg=gray>{$repo->path}</>");
        $this->newLine();

        // Duration card
        $this->line('<fg=cyan>━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━</>');
        $this->components->info('⏱ Duration');
        $this->line("  <fg=cyan>First commit:</> {$stats['first_commit']}");
        $this->line("  <fg=cyan>Last commit:</>  {$stats['last_commit']}");
        $this->line("  <fg=cyan>Total span:</>  {$stats['duration_label']} ({$stats['duration_days']} days)");
        $this->newLine();

        // Commit stats
        $this->components->info('📈 Commit Activity');
        $this->line("  <fg=cyan>Total commits:</>  {$stats['total_commits']}");
        $this->line("  <fg=cyan>This year:</>    {$stats['year_commits']}");
        $this->line("  <fg=cyan>This month:</>  {$stats['month_commits']}");
        $this->line("  <fg=cyan>This week:</>   {$stats['week_commits']}");
        $this->newLine();

        // Current branch
        $this->components->info('🌿 Branch');
        $this->line("  <fg=cyan>Current:</> {$stats['current_branch']}");
        $this->newLine();

        // Top files
        $topFiles = $result['top_files'];
        if (!empty($topFiles)) {
            $this->components->info('📝 Most Active Files (30 days)');
            $this->line('<fg=gray>────────────────────────────────────────</>');
            foreach (array_slice($topFiles, 0, 5) as $file) {
                $fileName = basename($file['file']);
                $commits = $file['commits'];
                $this->line("  <fg=cyan>• {$fileName}</> <fg=gray>({$commits} commits)</>");
            }
            $this->newLine();
        }

        // Contributors
        $contributors = $result['contributors'];
        if (!empty($contributors)) {
            $this->components->info('👥 Contributors');
            $this->line('<fg=gray>────────────────────────────────────────</>');
            foreach (array_slice($contributors, 0, 5) as $contrib) {
                $name = substr($contrib['name'], 0, 25);
                $commits = $contrib['commits'];
                $this->line("  <fg=cyan>{$name}</> <fg=gray>({$commits} commits)</>");
            }
            $this->newLine();
        }
    }

    protected function saveTasks(array $result): void
    {
        $repo = $result['repository'];
        $analysis = $result['analysis'];

        // Generate tasks
        $tasks = $this->analysis->getSuggestedTasks($this->ollama);

        if (!empty($tasks)) {
            // Save to database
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

            $this->components->info("✓ Saved " . count($tasks) . " tasks to database");
            $this->newLine();

            // Show tasks
            $this->components->info('🎯 Suggested Tasks');
            $this->line('<fg=gray>────────────────────────────────────────</>');
            foreach ($tasks as $index => $task) {
                $priority = strtoupper($task['priority'] ?? 'LOW');
                $label = substr($task['label'], 0, 50);
                $this->line("  <fg=cyan>[{$priority}]</> {$label}");
            }
        }
    }
}

class ReposListCommand extends Command
{
    protected $signature = 'repos
        {--all : Show all repositories}
        {--recent : Show recently analyzed}';

    protected $description = 'List analyzed repositories';

    public function handle(): int
    {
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

        $this->components->info('📁 Repositories');
        $this->line('<fg=gray>────────────────────────────────────────</>');

        foreach ($repos as $repo) {
            $status = $repo->is_analyzed ? '✓' : '○';
            $duration = $repo->duration_label ?: 'N/A';
            $commits = $repo->total_commits ?: 0;
            $year = $repo->commits_this_year ?: 0;

            $this->line("  <fg=cyan>[{$repo->id}]</> {$repo->name}");
            $this->line("      <fg=gray>{$repo->path}</>");
            $this->line("      <fg=gray>Duration: {$duration} | Commits: {$commits} | This year: {$year}</>");
            $this->newLine();
        }

        return self::SUCCESS;
    }
}

class HistoryCommand extends Command
{
    protected $signature = 'history
        {repo : Repository ID or path}
        {--limit=10 : Number of history entries}';

    protected $description = 'Show analysis history for a repository';

    public function handle(): int
    {
        $repoInput = $this->argument('repo');
        $limit = (int) $this->option('limit');

        if (!$repoInput) {
            $this->components->error('Repository ID or path required');
            return self::FAILURE;
        }

        // Find repository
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

        $this->components->info("📜 Analysis History: {$repo->name}");
        $this->line('<fg=gray>────────────────────────────────────────</>');

        foreach ($analyses as $analysis) {
            $date = $analysis->created_at->format('Y-m-d H:i');
            $duration = $analysis->duration_label;
            $commits = $analysis->total_commits;
            $year = $analysis->year_commits;

            $this->line("  <fg=cyan>[{$analysis->id}]</> {$date}");
            $this->line("      Duration: {$duration} | Commits: {$commits} | Year: {$year}");
            $this->newLine();
        }

        return self::SUCCESS;
    }
}

class SelectRepoCommand extends Command
{
    protected $signature = 'select {repo : Repository ID to select}';

    protected $description = 'Select a repository for analysis';

    public function handle(): int
    {
        $repoInput = $this->argument('repo');

        $repo = is_numeric($repoInput)
            ? Repository::find($repoInput)
            : Repository::where('path', $repoInput)->first();

        if (!$repo) {
            $this->components->error("Repository not found: {$repoInput}");
            return self::FAILURE;
        }

        // Save selected repo to config
        config(['doy-tasker.selected_repo_id' => $repo->id]);
        config(['doy-tasker.selected_repo_path' => $repo->path]);

        $this->components->info("✓ Selected: {$repo->name}");
        $this->line("  <fg=gray>{$repo->path}</>");

        return self::SUCCESS;
    }
}

class TasksListCommand extends Command
{
    protected $signature = 'tasks
        {repo? : Repository ID or path}
        {--pending : Show only pending tasks}
        {--all : Show all tasks including completed}';

    protected $description = 'List tasks for a repository';

    public function handle(): int
    {
        $repoInput = $this->argument('repo') ?? config('doy-tasker.selected_repo_id');

        if (!$repoInput) {
            $this->components->error('No repository specified. Run: select <repo-id>');
            return self::FAILURE;
        }

        $repo = is_numeric($repoInput)
            ? Repository::find($repoInput)
            : Repository::where('path', $repoInput)->first();

        if (!$repo) {
            $this->components->error("Repository not found");
            return self::SUCCESS;
        }

        $query = Task::where('repository_id', $repo->id);

        if ($this->option('pending')) {
            $query->where('done', false);
        } elseif (!$this->option('all')) {
            $query->where('done', false);
        }

        $tasks = $query->orderBy('sort_order')->get();

        if ($tasks->isEmpty()) {
            $this->components->warn('No tasks found. Run: analyze --ai');
            return self::SUCCESS;
        }

        $this->components->info("🎯 Tasks: {$repo->name}");
        $this->line('<fg=gray>────────────────────────────────────────</>');

        foreach ($tasks as $task) {
            $status = $task->done ? '✓' : '○';
            $priority = strtoupper($task->priority ?? 'LOW');
            $label = $task->label;

            $this->line("  [{$task->id}] {$status} [{$priority}] {$label}");
        }

        return self::SUCCESS;
    }
}