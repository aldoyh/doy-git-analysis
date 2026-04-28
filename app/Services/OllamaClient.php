<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;

class OllamaClient
{
    protected string $endpoint;
    protected string $model;
    protected bool $isConnected = false;

    public function __construct(
        ?string $endpoint = null,
        ?string $model = null
    ) {
        $this->endpoint = $endpoint ?? config('doy-tasker.ollama_endpoint', 'http://localhost:11434');
        $this->model = $model ?? config('doy-tasker.ollama_model', 'llama3.2');
    }

    public function getEndpoint(): string
    {
        return $this->endpoint;
    }

    public function setEndpoint(string $endpoint): self
    {
        $this->endpoint = $endpoint;
        config(['doy-tasker.ollama_endpoint' => $endpoint]);
        return $this;
    }

    public function getModel(): string
    {
        return $this->model;
    }

    public function setModel(string $model): self
    {
        $this->model = $model;
        config(['doy-tasker.ollama_model' => $model]);
        return $this;
    }

    public function isConnected(): bool
    {
        return $this->isConnected;
    }

    public function checkConnection(): bool
    {
        try {
            $response = Http::timeout(3)
                ->get("{$this->endpoint}/api/tags");

            $this->isConnected = $response->successful();

            return $this->isConnected;
        } catch (\Exception $e) {
            $this->isConnected = false;
            return false;
        }
    }

    public function listModels(): array
    {
        try {
            $response = Http::timeout(5)
                ->get("{$this->endpoint}/api/tags");

            if (!$response->successful()) {
                return [];
            }

            $data = $response->json();
            $models = $data['models'] ?? [];

            return array_filter(
                array_map(fn($m) => $m['name'] ?? null, $models)
            );
        } catch (\Exception $e) {
            return [];
        }
    }

    public function generate(string $prompt, string $systemPrompt = ''): string
    {
        $systemPrompt = $systemPrompt ?: 'You are a helpful task management assistant. Provide concise, actionable task suggestions.';

        try {
            $response = Http::timeout(60)
                ->post("{$this->endpoint}/api/generate", [
                    'model' => $this->model,
                    'prompt' => $prompt,
                    'stream' => false,
                    'system' => $systemPrompt,
                ]);

            if ($response->successful()) {
                return $response['response'] ?? '';
            }

            throw new \Exception("Ollama error: {$response->status()}");
        } catch (\Exception $e) {
            throw new \Exception("Ollama request failed: {$e->getMessage()}");
        }
    }

    public function generateTasks(array $vsCodeStats, array $githubStats, array $context = []): string
    {
        $prompt = $this->buildTaskPrompt($vsCodeStats, $githubStats, $context);
        $systemPrompt = $this->buildTaskSystemPrompt();

        return $this->generate($prompt, $systemPrompt);
    }

    protected function buildTaskSystemPrompt(): string
    {
        return implode(' ', [
            'You are a senior engineering lead producing high-quality, execution-ready development tasks.',
            'Use only the supplied evidence and avoid generic filler.',
            'Prefer concrete file/module/repository references when present in context.',
            'Prioritize risk reduction, unblockers, and high-impact progress.',
            'Output only a numbered list with one task per line and no extra commentary.',
        ]);
    }

    protected function computeActivitySignals(array $vsCodeStats = [], array $githubStats = []): array
    {
        $topFiles = $vsCodeStats['topFiles'] ?? [];
        $totalEdits = $vsCodeStats['totalEdits'] ?? 0;

        $eventTypeCounts = [];
        $repoCounts = [];

        foreach ($githubStats as $event) {
            $type = $event['type'] ?? 'UnknownEvent';
            $eventTypeCounts[$type] = ($eventTypeCounts[$type] ?? 0) + 1;

            $repo = $event['repo'] ?? 'unknown/repo';
            $repoCounts[$repo] = ($repoCounts[$repo] ?? 0) + 1;
        }

        arsort($repoCounts);
        $topRepos = array_slice($repoCounts, 0, 5, true);

        return [
            'totalEdits' => $totalEdits,
            'topFiles' => $topFiles,
            'topRepos' => $topRepos,
            'eventTypeCounts' => $eventTypeCounts,
            'githubEvents' => count($githubStats),
        ];
    }

    protected function buildTaskPrompt(array $vsCodeStats, array $githubStats, array $context = []): string
    {
        $signals = $this->computeActivitySignals($vsCodeStats, $githubStats);

        $topFilesLines = empty($signals['topFiles'])
            ? '- No file edit data available'
            : implode("\n", array_map(
                fn($f) => "- {$f['file']}: {$f['edits']} edits",
                array_slice($signals['topFiles'], 0, 6)
            ));

        $topReposLines = empty($signals['topRepos'])
            ? '- No repository event data available'
            : implode("\n", array_map(
                fn($r, $c) => "- {$r}: {$c} events",
                array_keys($signals['topRepos']),
                $signals['topRepos']
            ));

        $eventBreakdown = empty($signals['eventTypeCounts'])
            ? '- No GitHub event type data available'
            : implode("\n", array_map(
                fn($c, $t) => "- {$t}: {$c}",
                array_keys($signals['eventTypeCounts']),
                $signals['eventTypeCounts']
            ));

        $recentEventsLines = empty($githubStats)
            ? '- No recent GitHub events available'
            : implode("\n", array_map(
                fn($e) => "- {$e['type']} in {$e['repo']}",
                array_slice($githubStats, 0, 12)
            ));

        $focus = $context['focus'] ?? 'Deliver meaningful progress with minimal context switching.';
        $goal = $context['goal'] ?? 'Produce practical next actions that can be started immediately.';

        return implode("\n", [
            'Generate a prioritized suggested task list from observed development activity.',
            '',
            'Context goals:',
            "- Focus: {$focus}",
            "- Goal: {$goal}",
            '',
            'Observed git signals:',
            "- Total edits: {$signals['totalEdits']}",
            $topFilesLines,
            '',
            'Observed GitHub signals:',
            "- Total events: {$signals['githubEvents']}",
            '- Top repositories:',
            $topReposLines,
            '- Event type breakdown:',
            $eventBreakdown,
            '- Sample recent events:',
            $recentEventsLines,
            '',
            'Prioritization rubric (apply in order):',
            '1. Unblock current work and remove immediate risks first.',
            '2. Stabilize frequently edited files or active repos next.',
            '3. Then add validation and follow-up quality tasks.',
            '4. Avoid speculative work unsupported by activity evidence.',
            '',
            'Output constraints:',
            '- Return 6 to 8 tasks.',
            '- Use numbered lines only: 1. ..., 2. ..., etc.',
            '- Each task must start with a priority tag: [High], [Medium], or [Low].',
            '- Each task must include a concrete action verb and a specific target (file, module, repo, or artifact).',
            '- Keep each task under 120 characters.',
            '- Do not include explanations, headings, markdown, or blank lines.',
        ]);
    }

    public function refineTask(string $task, string $userFeedback): string
    {
        $prompt = implode("\n", [
            "Current task: \"{$task}\"",
            "User feedback: {$userFeedback}",
            '',
            'Rewrite the task into one concise, execution-ready line.',
            'Requirements:',
            '- Keep it under 120 characters.',
            '- Start with an action verb.',
            '- Include a specific target (file, module, repo, test, or artifact).',
            '- Preserve user intent from feedback.',
            '- Return only the rewritten task line.',
        ]);

        return $this->generate($prompt, 'You write precise software engineering tasks. Return only one improved task line.');
    }

    public function testModel(string $modelName): array
    {
        $startTime = microtime(true);

        try {
            $response = Http::timeout(8)
                ->post("{$this->endpoint}/api/generate", [
                    'model' => $modelName,
                    'prompt' => 'Respond with just the word "ok".',
                    'stream' => false,
                ]);

            $responseTime = (int) ((microtime(true) - $startTime) * 1000);

            if ($response->successful() && !empty($response['response'])) {
                return [
                    'isHealthy' => true,
                    'responseTime' => $responseTime,
                    'modelName' => $modelName,
                ];
            }

            return [
                'isHealthy' => false,
                'responseTime' => $responseTime,
                'modelName' => $modelName,
                'error' => 'Invalid response format',
            ];
        } catch (\Exception $e) {
            return [
                'isHealthy' => false,
                'responseTime' => (int) ((microtime(true) - $startTime) * 1000),
                'modelName' => $modelName,
                'error' => $e->getMessage(),
            ];
        }
    }

    public function healthCheckModels(array $modelNames): array
    {
        $healthStatus = [];

        $promises = array_map(fn($name) => $this->testModel($name), $modelNames);

        foreach ($promises as $result) {
            $healthStatus[$result['modelName']] = [
                'isHealthy' => $result['isHealthy'],
                'responseTime' => $result['responseTime'],
                'error' => $result['error'] ?? null,
            ];
        }

        return $healthStatus;
    }

    public function filterHealthyModels(array $modelNames, array $healthStatus = []): array
    {
        return array_filter($modelNames, fn($name) =>
            ($healthStatus[$name]['isHealthy'] ?? false) === true
        );
    }
}