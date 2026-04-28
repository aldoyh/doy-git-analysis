<?php

namespace App\Commands;

use App\Services\OllamaClient;
use LaravelZero\Framework\Commands\Command;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

class OllamaCommand extends Command
{
    protected $signature = 'ollama {action? : Action (connect|models|model|health)}
        {arg? : Argument for the action}';

    protected $description = 'Ollama LLM integration commands';

    public function handle(): int
    {
        $action = $this->argument('action') ?? 'menu';

        return match ($action) {
            'connect' => $this->connect(),
            'models' => $this->listModels(),
            'model' => $this->selectModel(),
            'health' => $this->healthCheck(),
            default => $this->showMenu(),
        };
    }

    protected function showMenu(): int
    {
        $choice = select(
            ['ollama:connect - Connect to Ollama', 'ollama:models - List models', 'ollama:model - Select model', 'ollama:health - Health check'],
            label: 'Select Ollama action:',
        );

        return match ($choice) {
            0 => $this->connect(),
            1 => $this->listModels(),
            2 => $this->selectModel(),
            3 => $this->healthCheck(),
            default => self::SUCCESS,
        };
    }

    protected function connect(): int
    {
        $endpoint = $this->argument('arg');

        if (!$endpoint) {
            $endpoint = text(
                'Enter Ollama endpoint:',
                default: 'http://localhost:11434',
            );
        }

        $ollama = new OllamaClient($endpoint);

        $this->components->info("Connecting to {$endpoint}...");

        if ($ollama->checkConnection()) {
            $this->components->info("✓ Connected to Ollama");

            $models = $ollama->listModels();
            $this->newLine();
            $this->line("  <fg=cyan>Available models:</> <fg=white>" . count($models) . "</>");

            return self::SUCCESS;
        }

        $this->components->error("✗ Failed to connect. Run: ollama serve");
        return self::FAILURE;
    }

    protected function listModels(): int
    {
        $ollama = new OllamaClient();

        if (!$ollama->checkConnection()) {
            $this->components->warn('Ollama not connected. Run: ollama connect');
            return self::FAILURE;
        }

        $models = $ollama->listModels();

        if (empty($models)) {
            $this->components->warn('No models available');
            return self::SUCCESS;
        }

        $this->components->info('Available Models');
        $this->line('<fg=gray>────────────────────────────────────────</>');
        $this->line("  <fg=cyan>Current model:</> <fg=white>{$ollama->getModel()}</>");
        $this->newLine();

        foreach ($models as $index => $model) {
            $isCurrent = ($model === $ollama->getModel()) ? ' ✓' : '';
            $this->line("  <fg=cyan>{$model}{$isCurrent}</>");
        }

        return self::SUCCESS;
    }

    protected function selectModel(): int
    {
        $modelName = $this->argument('arg');

        $ollama = new OllamaClient();

        if (!$ollama->checkConnection()) {
            $this->components->warn('Ollama not connected');
            return self::FAILURE;
        }

        $models = $ollama->listModels();

        if (empty($models)) {
            $this->components->warn('No models available');
            return self::SUCCESS;
        }

        if (!$modelName) {
            $modelName = select(models, 'Select model:',
            );
        }

        if (!$modelName || !in_array($modelName, $models)) {
            $this->components->error('Invalid model');
            return self::FAILURE;
        }

        $ollama->setModel($modelName);
        $this->components->info("✓ Model set to {$modelName}");

        return self::SUCCESS;
    }

    protected function healthCheck(): int
    {
        $ollama = new OllamaClient();

        $this->components->info('Checking Ollama health...');
        $this->newLine();

        $connected = $ollama->checkConnection();
        $status = $connected ? '<fg=green>✓ Connected</>' : '<fg=red>✗ Disconnected</>';
        $this->line("  <fg=cyan>Status:</> {$status}");

        if (!$connected) {
            return self::FAILURE;
        }

        $models = $ollama->listModels();
        $this->line("  <fg=cyan>Models:</> <fg=white>" . count($models) . "</>");

        if (!empty($models)) {
            $this->newLine();
            $this->components->info('Model Health');

            $healthStatus = $ollama->healthCheckModels($models);

            foreach ($healthStatus as $name => $status) {
                $isHealthy = $status['isHealthy'] ?? false;
                $responseTime = $status['responseTime'] ?? 0;
                $icon = $isHealthy ? '✓' : '✗';
                $color = $isHealthy ? 'green' : 'red';
                $time = $responseTime > 0 ? " ({$responseTime}ms)" : '';

                $this->line("  <fg={$color}>{$icon}</> <fg=cyan>{$name}</>{$time}");
            }

            $healthy = $ollama->filterHealthyModels($models, $healthStatus);
            $this->newLine();
            $this->line("  <fg=cyan>Healthy:</> <fg=white>" . count($healthy) . '/' . count($models) . "</>");
        }

        return self::SUCCESS;
    }
}