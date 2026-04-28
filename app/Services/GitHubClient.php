<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;

class GitHubClient
{
    protected ?string $token = null;
    protected ?string $username = null;
    protected string $baseUrl = 'https://api.github.com';
    protected int $perPage = 30;

    public function __construct(?string $token = null)
    {
        $this->token = $token ?? config('doy-tasker.github_token', '');
    }

    public function isAuthenticated(): bool
    {
        return !empty($this->token);
    }

    public function setToken(string $token): self
    {
        $this->token = $token;
        config(['doy-tasker.github_token' => $token]);
        return $this;
    }

    public function clearToken(): void
    {
        $this->token = null;
        config(['doy-tasker.github_token' => '']);
    }

    public function authenticate(?string $token = null): bool
    {
        $token = $token ?? $this->token;

        if (!$token) {
            return false;
        }

        try {
            $response = Http::withToken($token)
                ->get("{$this->baseUrl}/user");

            if ($response->successful()) {
                $this->token = $token;
                $this->username = $response['login'];
                config(['doy-tasker.github_token' => $token]);
                return true;
            }
        } catch (\Exception $e) {
            // Authentication failed
        }

        return false;
    }

    public function getUsername(): ?string
    {
        if ($this->username) {
            return $this->username;
        }

        if (!$this->isAuthenticated()) {
            return null;
        }

        try {
            $response = Http::withToken($this->token)
                ->get("{$this->baseUrl}/user");

            if ($response->successful()) {
                $this->username = $response['login'];
                return $this->username;
            }
        } catch (\Exception $e) {
            // Failed to get username
        }

        return null;
    }

    public function getUserEvents(int $perPage = 30, int $pages = 5): array
    {
        $username = $this->getUsername();

        if (!$username) {
            return [];
        }

        $events = [];

        for ($page = 1; $page <= $pages; $page++) {
            try {
                $response = Http::withToken($this->token)
                    ->get("{$this->baseUrl}/users/{$username}/events", [
                        'per_page' => $perPage,
                        'page' => $page,
                    ]);

                if (!$response->successful()) {
                    break;
                }

                $pageEvents = $response->json();
                if (empty($pageEvents)) {
                    break;
                }

                $events = array_merge($events, $pageEvents);
            } catch (\Exception $e) {
                break;
            }
        }

        return $this->formatEvents($events);
    }

    public function getRecentActivity(?int $hours = null, ?array $eventTypes = null): array
    {
        $hours = $hours ?? config('doy-tasker.github_activity_hours', 168);
        $eventTypes = $eventTypes ?? config('doy-tasker.github_event_types', [
            'PushEvent',
            'PullRequestEvent',
            'PullRequestReviewEvent',
            'IssuesEvent',
            'IssueCommentEvent',
            'CreateEvent',
            'DeleteEvent',
            'ReleaseEvent',
            'ForkEvent',
            'WatchEvent',
            'CommitCommentEvent',
        ]);

        $events = $this->getUserEvents();
        $cutoff = now()->subHours($hours);

        return array_filter($events, function ($event) use ($cutoff, $eventTypes) {
            $eventDate = isset($event['created_at'])
                ? new \DateTime($event['created_at'])
                : null;

            return $eventDate && $eventDate > $cutoff
                && in_array($event['type'] ?? '', $eventTypes);
        });
    }

    public function getRepositories(int $maxPages = 5, int $perPage = 100): array
    {
        if (!$this->isAuthenticated()) {
            return [];
        }

        $repos = [];

        for ($page = 1; $page <= $maxPages; $page++) {
            try {
                $response = Http::withToken($this->token)
                    ->get("{$this->baseUrl}/user/repos", [
                        'per_page' => $perPage,
                        'page' => $page,
                        'sort' => 'updated',
                        'affiliation' => 'owner,collaborator,organization_member',
                    ]);

                if (!$response->successful()) {
                    break;
                }

                $pageRepos = $response->json();
                if (empty($pageRepos)) {
                    break;
                }

                $repos = array_merge($repos, $pageRepos);
            } catch (\Exception $e) {
                break;
            }
        }

        return array_map(fn($repo) => $repo['full_name'], $repos);
    }

    public function getRepositoryCommitSpan(string $repoFullName): ?array
    {
        if (!$this->isAuthenticated() || !$repoFullName) {
            return null;
        }

        try {
            $response = Http::withToken($this->token)
                ->get("{$this->baseUrl}/repos/{$repoFullName}/commits", [
                    'per_page' => 1,
                ]);

            if (!$response->successful()) {
                return null;
            }

            $commits = $response->json();
            if (empty($commits)) {
                return null;
            }

            $latestCommit = $commits[0];
            $latestDate = $latestCommit['commit']['committer']['date'] ?? null;

            if (!$latestDate) {
                return null;
            }

            $response = Http::withToken($this->token)
                ->get("{$this->baseUrl}/repos/{$repoFullName}/commits", [
                    'per_page' => 1,
                    'page' => 100,
                ]);

            $firstCommit = $response->successful() && !empty($response->json())
                ? $response->json()[0]
                : $latestCommit;

            $firstDate = $firstCommit['commit']['committer']['date'] ?? $latestDate;

            $latest = new \DateTime($latestDate);
            $first = new \DateTime($firstDate);
            $days = (int) (( $latest->getTimestamp() - $first->getTimestamp()) / (24 * 60 * 60));

            return [
                'repo' => $repoFullName,
                'firstCommitDate' => $firstDate,
                'lastCommitDate' => $latestDate,
                'totalCommits' => 1,
                'durationDays' => max(1, $days),
                'totalDurationLabel' => $this->formatDurationLabel(1, max(1, $days)),
            ];
        } catch (\Exception $e) {
            return null;
        }
    }

    public function getRepositoryCommitSummaries(array $repoNames, int $maxRepos = 5): array
    {
        $uniqueRepos = array_slice(array_unique(array_filter($repoNames)), 0, $maxRepos);

        $summaries = [];
        foreach ($uniqueRepos as $repo) {
            $summary = $this->getRepositoryCommitSpan($repo);
            if ($summary) {
                $summaries[] = $summary;
            }
        }

        return $summaries;
    }

    public function formatEvents(array $events): array
    {
        return array_map(function ($event) {
            return [
                'type' => $event['type'] ?? 'Unknown',
                'repo' => $event['repo']['name'] ?? ($event['repo'] ?? 'unknown/repo'),
                'date' => $event['created_at'] ?? null,
                'payload' => $event['payload'] ?? null,
            ];
        }, $events);
    }

    public function formatDurationLabel(int $commitCount, int $durationDays): string
    {
        if ($durationDays <= 0) {
            return 'N/A';
        }

        $commitsPerDay = round(($commitCount / $durationDays) * 10) / 10;

        $years = intdiv($durationDays, 365);
        $months = intdiv($durationDays % 365, 30);
        $days = $durationDays % 30;

        $parts = [];
        if ($years > 0) {
            $parts[] = "{$years}y";
        }
        if ($months > 0) {
            $parts[] = "{$months}mo";
        }
        if ($days > 0 || empty($parts)) {
            $parts[] = "{$days}d";
        }

        return implode(' ', $parts) . " ({$commitCount} commits, {$commitsPerDay}/day)";
    }

    public function logout(): void
    {
        $this->token = null;
        $this->username = null;
        config(['doy-tasker.github_token' => '']);
    }
}