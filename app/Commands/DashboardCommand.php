<?php

namespace App\Commands;

use App\Services\ActivityTracker;
use App\Services\GitHubClient;
use App\Services\OllamaClient;
use App\Services\TaskManager;
use LaravelZero\Framework\Commands\Command;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

class DashboardCommand extends Command
{
    protected $signature = 'dashboard
        {path? : The git repository path (defaults to current directory)}
        {--refresh : Force refresh all data}';

    protected $description = 'Show AI-powered dashboard with activity, tasks, and GitHub integration';

    protected ?string $repoPath = null;
    protected ActivityTracker $activityTracker;
    protected GitHubClient $githubClient;
    protected OllamaClient $ollamaClient;
    protected TaskManager $taskManager;

    public function handle(): int
    {
        $this->repoPath = $this->argument('path') ?? getcwd();

        if ($this->repoPath && !is_dir($this->repoPath)) {
            $this->components->error("Path does not exist: {$this->repoPath}");
            return self::FAILURE;
        }

        if (!$this->repoPath) {
            $this->repoPath = $this->detectGitRepo();
        }

        if (!is_dir($this->repoPath . '/.git')) {
            $this->components->error("Not a git repository: {$this->repoPath}");
            $this->line('  Use: <fg=cyan>doy-tasker dashboard /path/to/repo</>');
            return self::FAILURE;
        }

        $this->components->info("📋 Doy Tasker Dashboard");
        $this->line("  <fg=gray>Repository: {$this->repoPath}</>");
        $this->newLine();

        $this->activityTracker = new ActivityTracker($this->repoPath);
        $this->githubClient = new GitHubClient();
        $this->ollamaClient = new OllamaClient();
        $this->taskManager = new TaskManager($this->repoPath);

        $ollamaConnected = $this->ollamaClient->checkConnection();
        $githubAuthenticated = $this->githubClient->isAuthenticated();

        $this->showStatusIndicators($ollamaConnected, $githubAuthenticated);

        $stats = $this->activityTracker->getDailyStats();
        $gitLog = $this->activityTracker->getGitLog(7);
        $repoSummary = $this->activityTracker->getRepositorySummary();

        $this->showStatsCards($stats, $gitLog, $repoSummary);

        if ($this->option('refresh')) {
            $stats = $this->activityTracker->getDailyStats();
        }

        $this->runTaskLoop($stats);

        return self::SUCCESS;
    }

    protected function detectGitRepo(): string
    {
        $path = getcwd();
        while ($path && $path !== '/') {
            if (is_dir($path . '/.git')) {
                return $path;
            }
            $path = dirname($path);
        }
        return getcwd();
    }

    protected function showStatusIndicators(bool $ollamaConnected, bool $githubAuthenticated): void
    {
        $this->line('<fg=gray>────────────────────────────────────────</>');

        $ollamaStatus = $ollamaConnected
            ? '<fg=green>● Connected</>'
            : '<fg=yellow>○ Disconnected</>';
        $trackingStatus = '<fg=green>● Active</>';
        $githubStatus = $githubAuthenticated
            ? '<fg=green>● Connected</>'
            : '<fg=yellow>○ Not Connected</>';

        $this->line("  <fg=cyan>Ollama</>       {$ollamaStatus}");
        $this->line("  <fg=cyan>Tracking</>    {$trackingStatus}");
        $this->line("  <fg=cyan>GitHub</>       {$githubStatus}");
        $this->line('<fg=gray>────────────────���───────────────────────</>');
    }

    protected function showStatsCards(array $stats, array $gitLog, array $repoSummary): void
    {
        $edits = $stats['totalEdits'] ?? 0;
        $commits = $stats['totalCommits'] ?? count($gitLog);
        $topFiles = $stats['topFiles'] ?? [];
        $repo = $repoSummary['repo'] ?? 'N/A';
        $totalCommits = $repoSummary['totalCommits'] ?? 0;
        $yearCommits = $repoSummary['yearCommits'] ?? 0;

        $this->newLine();

        $this->line("  <fg=cyan>📊 Edits Today:</> <fg=white>{$edits}</>");
        $this->line("  <fg=cyan>📝 Git Commits (7d):</> <fg=white>{$commits}</>");
        $this->line("  <fg=cyan>📁 Repository:</> <fg=white>{$repo}</>");
        $this->line("  <fg=cyan>📈 Total Commits:</> <fg=white>{$totalCommits}</>");
        $this->line("  <fg=cyan>📅 This Year:</> <fg=white>{$yearCommits}</>");

        if (!empty($topFiles)) {
            $this->newLine();
            $this->components->info('Top Files');
            $this->line('<fg=gray>────────────────────────────────────────</>');

            foreach (array_slice($topFiles, 0, 5) as $file) {
                $fileName = basename($file['file'] ?? 'unknown');
                $fEdits = $file['edits'] ?? 0;
                $this->line("  <fg=cyan>• {$fileName}</> <fg=gray>({$fEdits} edits)</>");
            }
        }

        $this->newLine();
    }

    protected function runTaskLoop(array $stats): void
    {
        $running = true;

        while ($running) {
            $tasks = $this->taskManager->getTasks();

            if (empty($tasks)) {
                $tasks = $this->taskManager->getDefaultTasks($stats);
                $this->taskManager->setTasks($tasks);
            }

            $enrichedTasks = $this->taskManager->enrichTasks($tasks, $stats);

            $choices = $this->formatTaskChoices($enrichedTasks);
            $choices[] = '+ Add new task';
            $choices[] = '↻ Refresh tasks';
            $choices[] = '🎲 Generate with AI';
            $choices[] = '🔧 Settings';
            $choices[] = '❌ Exit';

            $choice = select(
                'Select an action:',
                $choices,
                scroll: 10,
            );

            if ($choice === null) {
                $running = false;
                continue;
            }

            $taskCount = count($enrichedTasks);

            if ($choice < $taskCount) {
                $this->manageTask($enrichedTasks[$choice], $choice, $stats);
            } else {
                $offset = $choice - $taskCount;

                match ($offset) {
                    0 => $this->addNewTask(),
                    1 => $this->refreshTasks($stats),
                    2 => $this->generateAiTasks($stats),
                    3 => $this->showSettings(),
                    4 => $running = false,
                    default => null,
                };
            }
        }

        $this->components->info('Goodbye! 👋');
    }

    protected function formatTaskChoices(array $tasks): array
    {
        $choices = [];
        foreach ($tasks as $task) {
            $label = substr($task['label'], 0, 50);
            $priority = strtoupper($task['priority'] ?? 'LOW');
            $done = $task['done'] ? '✓' : '○';
            $choices[] = "{$done} [{$priority}] {$label}";
        }
        return $choices;
    }

    protected function manageTask(array $task, int $index, array $stats): void
    {
        $label = substr($task['label'], 0, 40);

$choice = select(
                "Task: {$label}",
                ['✓ Toggle Done', '✏️ Edit', '🗑 Delete', '📋 Generate Plan', '← Back'],
            );

        match ($choice) {
            0 => $this->taskManager->completeTask($index),
            1 => $this->editTask($index),
            2 => $this->taskManager->deleteTask($index),
            3 => $this->generateExecutionPlan($task, $stats),
            default => null,
        };
    }

    protected function addNewTask(): void
    {
        $label = text(
            'Enter task description:',
            placeholder: 'e.g., Fix authentication bug in login module',
        );

        if ($label) {
            $this->taskManager->addTask($label);
            $this->components->info("✓ Task added: {$label}");
        }
    }

    protected function editTask(int $index): void
    {
        $tasks = $this->taskManager->getTasks();
        $current = $tasks[$index]['label'] ?? '';

        $newLabel = text(
            'Edit task:',
            default: $current,
        );

        if ($newLabel && $newLabel !== $current) {
            $this->taskManager->editTask($index, $newLabel);
            $this->components->info('✓ Task updated');
        }
    }

    protected function refreshTasks(array $stats): void
    {
        $tasks = $this->taskManager->getDefaultTasks($stats);
        $this->taskManager->setTasks($tasks);
        $this->components->info('✓ Tasks refreshed');
    }

    protected function generateAiTasks(array $stats): void
    {
        if (!$this->ollamaClient->checkConnection()) {
            $this->components->warn('⚠ Ollama is not connected. Run: ollama serve');
            return;
        }

        $this->components->info('🤖 Generating AI tasks...');

        try {
            $taskList = $this->ollamaClient->generateTasks($stats, []);
            $tasks = $this->taskManager->parseTasks($taskList);

            if (!empty($tasks)) {
                $enriched = $this->taskManager->enrichTasks($tasks, $stats);
                $this->taskManager->setTasks($enriched);
                $this->components->info('✓ Generated ' . count($tasks) . ' AI tasks');
            } else {
                $this->components->warn('⚠ No tasks parsed from AI response');
            }
        } catch (\Exception $e) {
            $this->components->error('✗ Failed: ' . $e->getMessage());
        }
    }

    protected function generateExecutionPlan(array $task, array $stats): void
    {
        if (!$this->ollamaClient->checkConnection()) {
            $this->components->warn('⚠ Ollama is not connected');
            return;
        }

        $this->components->info('📋 Generating execution plan...');

        try {
            $prompt = $this->buildExecutionPlanPrompt($task, $stats);
            $plan = $this->ollamaClient->generate($prompt);

            $this->newLine();
            $this->line('<fg=cyan>━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━</>');
            $this->line('<fg=cyan>Execution Plan</fg=cyan>');
            $this->line('<fg=cyan>━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━</>');
            $this->line($plan);
            $this->line('');
        } catch (\Exception $e) {
            $this->components->error('✗ Failed: ' . $e->getMessage());
        }
    }

    protected function buildExecutionPlanPrompt(array $task, array $stats): string
    {
        $topFiles = implode(', ', array_column($stats['topFiles'] ?? [], 'file'));

        return implode("\n", [
            'Create an implementation plan for this software task.',
            '',
            "Task: {$task['label']}",
            "Priority: {$task['priority']}",
            "Evidence: " . implode(', ', $task['evidence'] ?? []),
            "Top files: {$topFiles}",
            '',
            'Return output as:',
            '1. Objective',
            '2. Step-by-step execution plan',
            '3. Files likely to change',
            '4. Validation/test checklist',
            '5. Risks + rollback',
        ]);
    }

    protected function showSettings(): void
    {
        $this->line('');
        $this->components->info('🔧 Settings');

        select(
            ['ollama:connect - Connect to Ollama', 'github:connect - Connect to GitHub', 'ollama:model - Select model', '← Back'],
            label: 'Configure:',
        );
    }
}