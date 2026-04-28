<?php

namespace App\Commands;

use App\Services\ActivityTracker;
use App\Services\GitHubClient;
use App\Services\OllamaClient;
use App\Services\TaskManager;
use LaravelZero\Framework\Commands\Command;

class ReportCommand extends Command
{
    protected $signature = 'report
        {path? : The git repository path}
        {--format= : Output format (text|json)}
        {--output= : Output file path}';

    protected $description = 'Generate activity and task report';

    protected ?string $repoPath = null;
    protected ActivityTracker $activityTracker;
    protected GitHubClient $githubClient;
    protected OllamaClient $ollamaClient;
    protected TaskManager $taskManager;

    public function handle(): int
    {
        $this->repoPath = $this->detectGitRepo();

        if (!is_dir($this->repoPath . '/.git')) {
            $this->components->error("Not a git repository: {$this->repoPath}");
            return self::FAILURE;
        }

        $this->activityTracker = new ActivityTracker($this->repoPath);
        $this->githubClient = new GitHubClient();
        $this->ollamaClient = new OllamaClient();
        $this->taskManager = new TaskManager($this->repoPath);

        $format = $this->option('format') ?? 'text';
        $outputFile = $this->option('output');

        // Gather data
        $stats = $this->activityTracker->getDailyStats();
        $gitLog = $this->activityTracker->getGitLog(7);
        $repoSummary = $this->activityTracker->getRepositorySummary();
        $tasks = $this->taskManager->getTasks();
        $enrichedTasks = $this->taskManager->enrichTasks($tasks, $stats);

        $githubStats = [];
        $username = null;
        if ($this->githubClient->isAuthenticated()) {
            $username = $this->githubClient->getUsername();
            if ($username) {
                $githubStats = $this->githubClient->getRecentActivity();
            }
        }

        // Build report
        $report = $this->buildReport($stats, $gitLog, $repoSummary, $enrichedTasks, $githubStats, $username, $format);

        if ($outputFile) {
            file_put_contents($outputFile, $report);
            $this->components->info("Report saved to: {$outputFile}");
            return self::SUCCESS;
        }

        // Output to console
        $this->line($report);

        return self::SUCCESS;
    }

    protected function detectGitRepo(): string
    {
        $path = $this->argument('path') ?? getcwd();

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

        return getcwd();
    }

    protected function buildReport(
        array $stats,
        array $gitLog,
        array $repoSummary,
        array $tasks,
        array $githubStats,
        ?string $username,
        string $format
    ): string {
        if ($format === 'json') {
            return json_encode([
                'generatedAt' => date('c'),
                'repository' => $repoSummary,
                'stats' => $stats,
                'github' => [
                    'username' => $username,
                    'recentEvents' => count($githubStats),
                ],
                'tasks' => $tasks,
            ], JSON_PRETTY_PRINT);
        }

        // Text format
        $lines = [];
        $lines[] = '═══════════════════════════════════════════════════════════';
        $lines[] = '                    DOY TASKER REPORT';
        $lines[] = '═══════════════════════════════════════════════════════════';
        $lines[] = '';
        $lines[] = "Generated: " . date('Y-m-d H:i:s');
        $lines[] = "Repository: " . ($repoSummary['repo'] ?? 'N/A');
        if ($username) {
            $lines[] = "GitHub: @{$username}";
        }
        $lines[] = '';
        $lines[] = '───────────────────────────────────────────────────────────';
        $lines[] = 'STATS';
        $lines[] = '───────────────────────────────────────────────────────────';
        $lines[] = "Edits Today:    " . ($stats['totalEdits'] ?? 0);
        $lines[] = "Git Commits (7d): " . count($gitLog);
        $lines[] = "GitHub Events:  " . count($githubStats);
        $lines[] = '';

        // Top files
        $topFiles = $stats['topFiles'] ?? [];
        if (!empty($topFiles)) {
            $lines[] = '───────────────────────────────────────────────────────────';
            $lines[] = 'TOP FILES';
            $lines[] = '───────────────────────────────────────────────────────────';
            foreach (array_slice($topFiles, 0, 10) as $file) {
                $fileName = basename($file['file'] ?? 'unknown');
                $edits = $file['edits'] ?? 0;
                $lines[] = "  {$fileName}: {$edits} edits";
            }
            $lines[] = '';
        }

        // Tasks
        if (!empty($tasks)) {
            $lines[] = '───────────────────────────────────────────────────────────';
            $lines[] = 'TASKS';
            $lines[] = '───────────────────────────────────────────────────────────';
            foreach ($tasks as $index => $task) {
                $label = $task['label'];
                $priority = strtoupper($task['priority'] ?? 'LOW');
                $done = $task['done'] ? '[x]' : '[ ]';
                $lines[] = "  {$done} [{$priority}] {$label}";
            }
            $lines[] = '';
        }

        // Repo summary
        $lines[] = '───────────────────────────────────────────────────────────';
        $lines[] = 'REPOSITORY';
        $lines[] = '───────────────────────────────────────────────────────────';
        $lines[] = 'Total Commits: ' . ($repoSummary['totalCommits'] ?? 0);
        $lines[] = 'This Year:   ' . ($repoSummary['yearCommits'] ?? 0);
        $lines[] = '';
        $lines[] = '═══════════════════════════════════════════════════════════════════';

        return implode("\n", $lines);
    }
}