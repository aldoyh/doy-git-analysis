<?php

namespace App\Services;

use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

class ActivityTracker
{
    protected string $repoPath;
    protected string $cacheFile;
    protected array $dailyStats = [];

    public function __construct(?string $repoPath = null)
    {
        $this->repoPath = $repoPath ?? getcwd();
        $this->cacheFile = $this->repoPath . '/.doy-tasker-cache.json';
        $this->loadDailyStats();
    }

    public function loadDailyStats(): void
    {
        $today = date('Y-m-d');

        if (!file_exists($this->cacheFile)) {
            $this->dailyStats = [
                'date' => $today,
                'files' => [],
                'totalEdits' => 0,
                'commits' => 0,
                'branches' => [],
            ];
            return;
        }

        $cached = json_decode(file_get_contents($this->cacheFile), true);

        if (!$cached || ($cached['date'] ?? '') !== $today) {
            $this->dailyStats = [
                'date' => $today,
                'files' => [],
                'totalEdits' => 0,
                'commits' => 0,
                'branches' => [],
            ];
            return;
        }

        $this->dailyStats = $cached;
    }

    public function saveDailyStats(): void
    {
        file_put_contents(
            $this->cacheFile,
            json_encode($this->dailyStats, JSON_PRETTY_PRINT)
        );
    }

    public function trackCommit(array $commit): void
    {
        $this->dailyStats['commits'] = ($this->dailyStats['commits'] ?? 0) + 1;
        $this->dailyStats['totalEdits'] = ($this->dailyStats['totalEdits'] ?? 0) + 1;

        $files = $commit['files'] ?? [];
        foreach ($files as $file) {
            $fileName = is_array($file) ? ($file['file'] ?? 'unknown') : $file;
            $this->dailyStats['files'][$fileName] = ($this->dailyStats['files'][$fileName] ?? 0) + 1;
        }

        if (isset($commit['branch'])) {
            $branch = $commit['branch'];
            if (!in_array($branch, $this->dailyStats['branches'] ?? [])) {
                $this->dailyStats['branches'][] = $branch;
            }
        }

        $this->saveDailyStats();
    }

    public function getDailyStats(): array
    {
        $files = $this->dailyStats['files'] ?? [];
        arsort($files);
        $topFiles = array_slice($files, 0, 10, true);

        return [
            'date' => $this->dailyStats['date'] ?? date('Y-m-d'),
            'totalEdits' => array_sum($files),
            'totalCommits' => $this->dailyStats['commits'] ?? 0,
            'topFiles' => array_map(
                fn($edits, $file) => ['file' => $file, 'edits' => $edits],
                $topFiles,
                array_keys($topFiles)
            ),
            'branches' => $this->dailyStats['branches'] ?? [],
        ];
    }

    public function getGitLog(int $days = 7): array
    {
        $since = date('Y-m-d', strtotime("-{$days} days"));

        $result = Process::run("git log --since='{$since}' --pretty=format:'%h|%s|%an|%ai|%D' --all");

        if ($result->failed()) {
            return [];
        }

        $commits = [];
        foreach (explode("\n", trim($result->output())) as $line) {
            if (empty(trim($line))) {
                continue;
            }

            $parts = explode('|', $line);
            if (count($parts) >= 5) {
                $commits[] = [
                    'hash' => $parts[0],
                    'message' => $parts[1],
                    'author' => $parts[2],
                    'date' => $parts[3],
                    'branch' => $parts[4] ?? null,
                ];
            }
        }

        return $commits;
    }

    public function getBranches(): array
    {
        $result = Process::run('git branch -a');

        if ($result->failed()) {
            return [];
        }

        return array_filter(
            array_map(
                fn($line) => trim(str_replace(['* ', ' '], '', $line)),
                explode("\n", trim($result->output()))
            )
        );
    }

    public function getCurrentBranch(): string
    {
        $result = Process::run('git branch --show-current');

        return trim($result->output()) ?: 'unknown';
    }

    public function getRepositorySummary(): array
    {
        $result = Process::run('git log --first-commit --pretty=format:%ai');

        $firstCommitDate = trim($result->output()) ?: null;

        $result = Process::run('git log -1 --pretty=format:%ai');
        $lastCommitDate = trim($result->output()) ?: null;

        $result = Process::run('git rev-list --all --count');
        $totalCommits = (int) trim($result->output()) ?: 0;

        $result = Process::run('git log --pretty=format:%ai --since="1 year ago"');
        $yearCommits = count(array_filter(explode("\n", trim($result->output()))));

        return [
            'repo' => basename($this->repoPath),
            'path' => $this->repoPath,
            'firstCommitDate' => $firstCommitDate,
            'lastCommitDate' => $lastCommitDate,
            'totalCommits' => $totalCommits,
            'yearCommits' => $yearCommits,
        ];
    }

    public function isGitRepo(): bool
    {
        return is_dir($this->repoPath . '/.git');
    }
}