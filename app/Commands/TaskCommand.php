<?php

namespace App\Commands;

use App\Services\ActivityTracker;
use App\Services\GitHubClient;
use App\Services\OllamaClient;
use App\Services\TaskManager;
use LaravelZero\Framework\Commands\Command;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

class TaskCommand extends Command
{
    protected $signature = 'task
        {path? : The git repository path}
        {--list : List all tasks}
        {--add= : Add a new task}
        {--complete= : Mark task as complete}
        {--delete= : Delete a task}
        {--ai : Generate AI tasks}';

    protected $description = 'Manage tasks with AI assistance';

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

        $stats = $this->activityTracker->getDailyStats();

        if ($this->option('list')) {
            return $this->listTasks($stats);
        }

        if ($label = $this->option('add')) {
            $this->taskManager->addTask($label);
            $this->components->info("✓ Task added: {$label}");
            return self::SUCCESS;
        }

        if ($index = $this->option('complete')) {
            $this->taskManager->completeTask((int) $index);
            $this->components->info('✓ Task toggled');
            return self::SUCCESS;
        }

        if ($index = $this->option('delete')) {
            $this->taskManager->deleteTask((int) $index);
            $this->components->info('✓ Task deleted');
            return self::SUCCESS;
        }

        if ($this->option('ai')) {
            return $this->generateAiTasks($stats);
        }

        return $this->interactiveMode($stats);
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

    protected function listTasks(array $stats): int
    {
        $tasks = $this->taskManager->getTasks();

        if (empty($tasks)) {
            $this->components->warn('No tasks. Add one with --add or generate with --ai');
            return self::SUCCESS;
        }

        $enriched = $this->taskManager->enrichTasks($tasks, $stats);

        $this->components->info('Tasks');
        $this->line('<fg=gray>────────────────────────────────────────</>');

        foreach ($enriched as $index => $task) {
            $label = $task['label'];
            $priority = strtoupper($task['priority'] ?? 'LOW');
            $done = $task['done'] ? '✓' : '○';

            $this->line("  [{$index}] {$done} [{$priority}] {$label}");
        }

        return self::SUCCESS;
    }

    protected function generateAiTasks(array $stats): int
    {
        if (!$this->ollamaClient->checkConnection()) {
            $this->components->warn('Ollama not connected. Run: ollama connect');
            return self::FAILURE;
        }

        $this->components->info('Generating AI tasks...');

        try {
            $githubStats = [];
            if ($this->githubClient->isAuthenticated()) {
                $username = $this->githubClient->getUsername();
                if ($username) {
                    $githubStats = $this->githubClient->getRecentActivity();
                }
            }

            $taskList = $this->ollamaClient->generateTasks($stats, $githubStats);
            $tasks = $this->taskManager->parseTasks($taskList);

            if (!empty($tasks)) {
                $enriched = $this->taskManager->enrichTasks($tasks, $stats);
                $this->taskManager->setTasks($enriched);
                $this->components->info('✓ Generated ' . count($tasks) . ' tasks');
                return self::SUCCESS;
            }

            $this->components->warn('No tasks parsed from AI');
            return self::FAILURE;
        } catch (\Exception $e) {
            $this->components->error('✗ Failed: ' . $e->getMessage());
            return self::FAILURE;
        }
    }

    protected function interactiveMode(array $stats): int
    {
        $running = true;

        while ($running) {
            $tasks = $this->taskManager->getTasks();

            if (empty($tasks)) {
                $tasks = $this->taskManager->getDefaultTasks($stats);
                $this->taskManager->setTasks($tasks);
            }

            $enriched = $this->taskManager->enrichTasks($tasks, $stats);

            $choices = [];
            foreach ($enriched as $index => $task) {
                $label = substr($task['label'], 0, 45);
                $priority = strtoupper($task['priority'] ?? 'LOW');
                $done = $task['done'] ? '✓' : '○';
                $choices[] = "{$done} [{$priority}] [{$index}] {$label}";
            }

            $choices[] = '+ Add new task';
            $choices[] = '🤖 Generate AI tasks';
            $choices[] = '❌ Exit';

            $choice = select(choices, 'Tasks:',
                scroll: 10,
            );

            if ($choice === null) {
                $running = false;
                continue;
            }

            $taskCount = count($enriched);

            if ($choice < $taskCount) {
                $task = $enriched[$choice];
                $label = substr($task['label'], 0, 40);

                $action = select(
                    ['✓ Toggle Done', '✏️ Edit', '🗑 Delete', '← Back'],
                    label: "Action for: {$label}",
                );

                match ($action) {
                    0 => $this->taskManager->completeTask($choice),
                    1 => $this->editTask($choice),
                    2 => $this->taskManager->deleteTask($choice),
                    default => null,
                };
            } else {
                $offset = $choice - $taskCount;

                if ($offset === 0) {
                    $this->addNewTask();
                } elseif ($offset === 1) {
                    $this->generateAiTasks($stats);
                } else {
                    $running = false;
                }
            }
        }

        $this->components->info('Goodbye!');
        return self::SUCCESS;
    }

    protected function addNewTask(): void
    {
        $label = text(
            'Enter task:',
            placeholder: 'e.g., Fix login bug',
        );

        if ($label) {
            $this->taskManager->addTask($label);
            $this->components->info("✓ Added: {$label}");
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
            $this->components->info('✓ Updated');
        }
    }
}