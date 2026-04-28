<?php

namespace App\Services;

use App\Models\Repository;
use App\Models\AnalysisHistory;
use App\Models\Task;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\DB;

class AnalysisService
{
    protected ?string $repoPath = null;
    protected ?Repository $repository = null;

    public function __construct(?string $path = null)
    {
        $this->repoPath = $path ?? getcwd();
    }

    public function setPath(string $path): self
    {
        $this->repoPath = $path;
        $this->repository = null;
        return $this;
    }

    public function analyze(): array
    {
        $path = $this->repoPath;
        if (!is_dir($path . '/.git')) {
            throw new \Exception("Not a git repository: {$path}");
        }

        $repoName = basename($path);
        $this->repository = Repository::findOrCreate($path, $repoName);

        // Gather all analysis data
        $gitStats = $this->getGitStats();
        $activityStats = $this->getActivityStats();
        $topFiles = $this->getTopFiles();
        $contributors = $this->getContributors();
        $languages = $this->getLanguages();

        // Create analysis record
        $analysis = AnalysisHistory::create([
            'repository_id' => $this->repository->id,
            'total_commits' => $gitStats['total_commits'] ?? 0,
            'year_commits' => $gitStats['year_commits'] ?? 0,
            'month_commits' => $gitStats['month_commits'] ?? 0,
            'week_commits' => $gitStats['week_commits'] ?? 0,
            'duration_days' => $gitStats['duration_days'] ?? 0,
            'duration_label' => $gitStats['duration_label'] ?? 'N/A',
            'total_edits' => $activityStats['total_edits'] ?? 0,
            'top_files' => $topFiles,
            'active_contributors' => count($contributors),
            'metadata' => [
                'languages' => $languages,
                'contributors' => $contributors,
                'current_branch' => $gitStats['current_branch'],
                'first_commit' => $gitStats['first_commit'],
                'last_commit' => $gitStats['last_commit'],
            ],
        ]);

        // Update repository
        $this->repository->updateFromGit(
            $gitStats['current_branch'],
            array_merge($gitStats, ['year_commits' => $gitStats['year_commits']])
        );

        return [
            'repository' => $this->repository,
            'analysis' => $analysis,
            'git_stats' => $gitStats,
            'activity' => $activityStats,
            'top_files' => $topFiles,
            'contributors' => $contributors,
            'languages' => $languages,
        ];
    }

    public function getGitStats(): array
    {
        $stats = [];

        // Current branch
        $result = Process::run('git branch --show-current');
        $stats['current_branch'] = $result->successful() ? trim($result->output()) : 'main';

        // First commit
        $result = Process::run('git log --first-parent --format=%ai | tail -1');
        $stats['first_commit'] = $result->successful() ? trim($result->output()) : null;

        // Last commit
        $result = Process::run('git log -1 --format=%ai');
        $stats['last_commit'] = $result->successful() ? trim($result->output()) : null;

        // Total commits
        $result = Process::run('git rev-list --all --count');
        $stats['total_commits'] = $result->successful() ? (int) trim($result->output()) : 0;

        // Commits this year
        $result = Process::run('git log --since="1 year ago" --all --oneline');
        $stats['year_commits'] = $result->successful() ? substr_count($result->output(), "\n") : 0;

        // Commits this month
        $result = Process::run('git log --since="1 month ago" --all --oneline');
        $stats['month_commits'] = $result->successful() ? substr_count($result->output(), "\n") : 0;

        // Commits this week
        $result = Process::run('git log --since="1 week ago" --all --oneline');
        $stats['week_commits'] = $result->successful() ? substr_count($result->output(), "\n") : 0;

        // Calculate duration
        if ($stats['first_commit']) {
            $first = new \DateTime($stats['first_commit']);
            $last = new \DateTime($stats['last_commit']);
            $days = (int) (( $last->getTimestamp() - $first->getTimestamp()) / (24 * 60 * 60));
            $stats['duration_days'] = max(1, $days);
            $stats['duration_label'] = $this->formatDuration($stats['duration_days']);
        } else {
            $stats['duration_days'] = 0;
            $stats['duration_label'] = 'N/A';
        }

        return $stats;
    }

    public function getActivityStats(): array
    {
        $stats = [];

        // Files changed today
        $result = Process::run('git diff --name-only --since="today"');
        $todayFiles = $result->successful() ? array_filter(explode("\n", trim($result->output()))) : [];

        // Files changed this week
        $result = Process::run('git diff --name-only --since="1 week ago"');
        $weekFiles = $result->successful() ? array_filter(explode("\n", trim($result->output()))) : [];

        // Total edits
        $stats['total_edits'] = count($weekFiles);
        $stats['today_edits'] = count($todayFiles);

        return $stats;
    }

    public function getTopFiles(int $limit = 10): array
    {
        $result = Process::run("git log --since='1 month ago' --name-only --pretty=format:");

        if (!$result->successful()) {
            return [];
        }

        $files = array_count_values(explode("\n", trim($result->output())));
        arsort($files);

        $topFiles = [];
        foreach (array_slice($files, 0, $limit) as $file => $count) {
            $topFiles[] = [
                'file' => $file,
                'commits' => $count,
            ];
        }

        return $topFiles;
    }

    public function getContributors(): array
    {
        $result = Process::run('git shortlog -s --all | head -10');

        if (!$result->successful()) {
            return [];
        }

        $contributors = [];
        foreach (explode("\n", trim($result->output())) as $line) {
            $line = trim($line);
            if (preg_match('/^\s*(\d+)\s+(.+)$/', $line, $matches)) {
                $contributors[] = [
                    'name' => trim($matches[2]),
                    'commits' => (int) $matches[1],
                ];
            }
        }

        return $contributors;
    }

    public function getLanguages(): array
    {
        // Try to detect from file extensions
        $result = Process::run("git log --since='1 year ago' --name-only --pretty=format:");

        if (!$result->successful()) {
            return [];
        }

        $files = array_filter(explode("\n", trim($result->output())));
        $extensions = [];

        foreach ($files as $file) {
            $ext = pathinfo($file, PATHINFO_EXTENSION);
            if ($ext) {
                $extensions[$ext] = ($extensions[$ext] ?? 0) + 1;
            }
        }

        arsort($extensions);
        return array_slice($extensions, 0, 5, true);
    }

    public function getSuggestedTasks(OllamaClient $ollama = null): array
    {
        $stats = $this->getGitStats();
        $activity = $this->getActivityStats();
        $topFiles = $this->getTopFiles();

        $tasks = [];

        // If Ollama is available, generate AI tasks
        if ($ollama && $ollama->checkConnection()) {
            try {
                $context = [
                    'focus' => 'Analyze repository activity and suggest high-impact next actions.',
                    'goal' => 'Prioritize tasks based on recent commits, active files, and contributors.',
                ];

                $aiTasks = $ollama->generateTasks(
                    array_merge($stats, $activity, ['topFiles' => $topFiles]),
                    [],
                    $context
                );

                $tasks = $this->parseAiTasks($aiTasks);
            } catch (\Exception $e) {
                // Fall back to rule-based tasks
            }
        }

        // If no AI tasks, generate rule-based tasks
        if (empty($tasks)) {
            $tasks = $this->generateRuleBasedTasks($stats, $topFiles);
        }

        // Enrich with priority
        $tasks = $this->enrichTasks($tasks, $stats, $activity);

        return $tasks;
    }

    protected function parseAiTasks(string $taskList): array
    {
        $tasks = [];
        $lines = explode("\n", $taskList);

        foreach ($lines as $line) {
            if (preg_match('/^\s*(?:\d+[\.\)]|[-*])\s*(.+)/', $line, $match)) {
                $label = trim($match[1]);
                if (strlen($label) > 5) {
                    $tasks[] = ['label' => $label];
                }
            }
        }

        return $tasks;
    }

    protected function generateRuleBasedTasks(array $stats, array $topFiles): array
    {
        $tasks = [];
        $totalCommits = $stats['total_commits'] ?? 0;
        $yearCommits = $stats['year_commits'] ?? 0;

        // High priority - based on recent activity
        if ($yearCommits > 50) {
            $tasks[] = [
                'label' => 'Continue active development - momentum is high',
                'priority' => 'HIGH',
                'evidence' => 'High commit activity this year',
            ];
        }

        // Check top files for maintenance tasks
        if (!empty($topFiles)) {
            $mainFile = basename($topFiles[0]['file'] ?? '');

            $tasks[] = [
                'label' => "Review and test recent changes in {$mainFile}",
                'priority' => 'HIGH',
                'evidence' => 'Most actively modified file',
            ];
        }

        // Test-related tasks
        $tasks[] = [
            'label' => 'Run test suite and verify all tests pass',
            'priority' => 'MEDIUM',
            'evidence' => 'Ensure code quality',
        ];

        // Documentation
        if ($totalCommits > 100) {
            $tasks[] = [
                'label' => 'Update README and documentation',
                'priority' => 'LOW',
                'evidence' => 'Mature repository with significant history',
            ];
        }

        // Cleanup tasks
        $tasks[] = [
            'label' => 'Clean up unused branches',
            'priority' => 'LOW',
            'evidence' => 'Regular maintenance',
        ];

        return $tasks;
    }

    protected function enrichTasks(array $tasks, array $stats, array $activity): array
    {
        return array_map(function ($task, $index) use ($stats, $activity) {
            $priority = $task['priority'] ?? 'LOW';
            $score = match ($priority) {
                'HIGH' => 55,
                'MEDIUM' => 30,
                default => 10,
            };

            // Boost score based on activity
            if (($activity['today_edits'] ?? 0) > 10) {
                $score += 15;
            }

            if ($index === 0) {
                $score += 10;
            }

            return array_merge($task, [
                'score' => $score,
                'meta' => $task['evidence'] ?? 'Rule-based suggestion',
            ]);
        }, $tasks, array_keys($tasks));
    }

    public function getRecentRepos(int $limit = 5): array
    {
        return Repository::where('is_analyzed', true)
            ->orderBy('last_analyzed_at', 'desc')
            ->limit($limit)
            ->get()
            ->toArray();
    }

    public function getAnalysisHistory(int $repoId, int $limit = 10): array
    {
        return AnalysisHistory::findForRepo($repoId, $limit)->toArray();
    }

    protected function formatDuration(int $days): string
    {
        $years = intdiv($days, 365);
        $months = intdiv($days % 365, 30);
        $remainingDays = $days % 30;

        $parts = [];
        if ($years > 0) $parts[] = "{$years}y";
        if ($months > 0) $parts[] = "{$months}mo";
        if ($remainingDays > 0 || empty($parts)) $parts[] = "{$remainingDays}d";

        return implode(' ', $parts);
    }
}