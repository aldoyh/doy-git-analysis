<?php

namespace App\Commands;

use App\Services\Database;
use App\Models\Repository;
use App\Models\Task;
use LaravelZero\Framework\Commands\Command;

class TasksCommand extends Command
{
    protected $signature = 'tasks
        {repo? : Repository ID or path}
        {--pending : Show only pending tasks}
        {--all : Show all tasks including completed}';

    protected $description = 'List tasks for a repository';

    public function handle(): int
    {
        Database::initialize();

        $repoInput = $this->argument('repo');

        if (!$repoInput) {
            $this->components->error('No repository specified');
            $this->line('Run: analyze <path> first, then: tasks <repo-id>');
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

        $this->components->info("Tasks: {$repo->name}");
        $this->line('────────────────────────────────────────');

        foreach ($tasks as $task) {
            $status = $task->done ? '✓' : '○';
            $priority = strtoupper($task->priority ?? 'LOW');
            $label = $task->label;

            $this->line("  [{$task->id}] {$status} [{$priority}] {$label}");
        }

        return self::SUCCESS;
    }
}