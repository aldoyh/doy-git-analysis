<?php

namespace App\Services;

use LaravelZero\Framework\Kernel\Application as LaravelKernel;

class ConfigService
{
    protected static string $configDir;
    protected static string $configFile;

    public static function initialize(?string $path = null): void
    {
        $path = $path ?? getcwd();
        self::$configDir = $path;
        self::$configFile = "{$path}/.doy-tasker-config.json";
    }

    public static function get(string $key, $default = null)
    {
        $config = self::loadConfig();
        return $config[$key] ?? $default;
    }

    public static function set(string $key, $value): void
    {
        $config = self::loadConfig();
        $config[$key] = $value;
        self::saveConfig($config);
    }

    public static function forget(string $key): void
    {
        $config = self::loadConfig();
        unset($config[$key]);
        self::saveConfig($config);
    }

    public static function all(): array
    {
        return self::loadConfig();
    }

    protected static function loadConfig(): array
    {
        if (!file_exists(self::$configFile)) {
            return self::defaults();
        }

        $content = file_get_contents(self::$configFile);
        return json_decode($content, true) ?? self::defaults();
    }

    protected static function saveConfig(array $config): void
    {
        file_put_contents(
            self::$configFile,
            json_encode($config, JSON_PRETTY_PRINT)
        );
    }

    protected static function defaults(): array
    {
        return [
            'ollama_endpoint' => 'http://localhost:11434',
            'ollama_model' => 'llama3.2',
            'github_token' => '',
            'github_username' => '',
            'github_activity_hours' => 168,
            'github_event_types' => [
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
            ],
            'report_interval' => 'daily',
            'enable_performance_logging' => false,
            'repository_path' => getcwd(),
        ];
    }

    public static function ensureInitialized(): void
    {
        if (!self::$configFile) {
            self::initialize();
        }

        $config = self::loadConfig();
        if (empty($config)) {
            self::saveConfig(self::defaults());
        }
    }
}

config(['doy-tasker' => [
    'ollama_endpoint' => 'http://localhost:11434',
    'ollama_model' => 'llama3.2',
    'github_token' => '',
    'github_username' => '',
    'github_activity_hours' => 168,
    'github_event_types' => [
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
    ],
    'report_interval' => 'daily',
    'enable_performance_logging' => false,
]]);