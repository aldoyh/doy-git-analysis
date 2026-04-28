<?php

namespace App\Services;

use Illuminate\Support\Facades\Process;

class TaskManager
{
    protected array $tasks = [];
    protected string $cacheFile;

    public function __construct(?string $path = null)
    {
        $path = $path ?? getcwd();
        $this->cacheFile = "{$path}/.doy-tasker-tasks.json";
        $this->loadTasks();
    }

    public function loadTasks(): void
    {
        if (file_exists($this->cacheFile)) {
            $this->tasks = json_decode(file_get_contents($this->cacheFile), true) ?? [];
        }
    }

    public function saveTasks(): void
    {
        file_put_contents(
            $this->cacheFile,
            json_encode($this->tasks, JSON_PRETTY_PRINT)
        );
    }

    public function getTasks(): array
    {
        return $this->tasks;
    }

    public function parseTasks(string $taskList): array
    {
        $tasks = [];
        $lines = explode("\n", $taskList);

        foreach ($lines as $line) {
            if (preg_match('/^\s*(?:\d+[\.\)]|[-*]|\[[ xX]?\])\s*(.+)/', $line, $match)) {
                $label = trim($match[1]);
                if (strlen($label) > 5) {
                    $tasks[] = [
                        'label' => $label,
                        'done' => false,
                    ];
                }
            }
        }

        // Deduplicate
        $deduped = [];
        $seen = [];
        foreach ($tasks as $task) {
            $key = strtolower($task['label']);
            if (!in_array($key, $seen)) {
                $seen[] = $key;
                $deduped[] = $task;
            }
        }

        return $deduped;
    }

    public function setTasks(array $tasks): void
    {
        $this->tasks = $tasks;
        $this->saveTasks();
    }

    public function addTask(string $label): void
    {
        $this->tasks[] = [
            'label' => $label,
            'done' => false,
        ];
        $this->saveTasks();
    }

    public function completeTask(int $index): void
    {
        if (isset($this->tasks[$index])) {
            $this->tasks[$index]['done'] = !$this->tasks[$index]['done'];
            $this->saveTasks();
        }
    }

    public function editTask(int $index, string $label): void
    {
        if (isset($this->tasks[$index])) {
            $this->tasks[$index]['label'] = $label;
            $this->saveTasks();
        }
    }

    public function deleteTask(int $index): void
    {
        if (isset($this->tasks[$index])) {
            unset($this->tasks[$index]);
            $this->tasks = array_values($this->tasks);
            $this->saveTasks();
        }
    }

    public function computeTaskEvidence(string $taskLabel, array $stats = []): array
    {
        $normalized = strtolower($taskLabel);
        $evidence = [];
        $score = 0;

        $topFiles = $stats['topFiles'] ?? [];
        foreach (array_slice($topFiles, 0, 4) as $file) {
            $fileName = basename($file['file'] ?? '');
            $fileBase = preg_replace('/\.[a-z0-9]+$/i', '', $fileName);
            if (strpos($normalized, strtolower($fileBase)) !== false) {
                $evidence[] = "Touches hot file {$fileName}";
                $score += 25;
            }
        }

        if (($stats['totalEdits'] ?? 0) > 40) {
            $evidence[] = 'High edit volume today';
            $score += 15;
        }

        if (preg_match('/test|coverage|validate|verify/i', $normalized)) {
            $evidence[] = 'Quality hardening task';
            $score += 10;
        }

        if (preg_match('/fix|bug|issue|error|refactor/i', $normalized)) {
            $evidence[] = 'Risk reduction task';
            $score += 20;
        }

        $priority = $score >= 55 ? 'High' : ($score >= 30 ? 'Medium' : 'Low');

        return [
            'priority' => $priority,
            'evidence' => array_slice($evidence, 0, 3),
            'score' => $score,
        ];
    }

    public function enrichTasks(array $tasks, array $stats = []): array
    {
        return array_map(function ($task) use ($stats) {
            $enrichment = $this->computeTaskEvidence($task['label'], $stats);

            return array_merge($task, [
                'priority' => $enrichment['priority'],
                'evidence' => $enrichment['evidence'],
                'score' => $enrichment['score'],
                'meta' => $enrichment['evidence'][0] ?? 'Context-based suggestion',
            ]);
        }, $tasks);
    }

    public function getDefaultTasks(array $stats = []): array
    {
        $topFile = basename($stats['topFiles'][0]['file'] ?? 'module');
        $mostActiveRepo = $stats['mostActiveRepo'] ?? 'repository';

        return [
            [
                'label' => "Clean up {$topFile} after edits",
                'done' => false,
                'meta' => 'Highest recent edit activity',
            ],
            [
                'label' => "Test changes in {$topFile}",
                'done' => false,
                'meta' => 'Prevent regressions',
            ],
            [
                'label' => "Follow up in {$mostActiveRepo}",
                'done' => false,
                'meta' => 'GitHub activity pending',
            ],
            [
                'label' => 'Prepare high-impact pull request',
                'done' => false,
                'meta' => 'No recent PR activity',
            ],
            [
                'label' => "Add tests for {$topFile}",
                'done' => false,
                'meta' => 'Harden code paths',
            ],
        ];
    }
}