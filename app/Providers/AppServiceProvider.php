<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Facades\DB;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->lazyInitialize();
    }

    public function register(): void
    {
        //
    }

    protected function lazyInitialize(): void
    {
        $dbPath = $this->getDbPath();

        $database = new Capsule;
        $database->addConnection([
            'driver' => 'sqlite',
            'database' => $dbPath,
            'prefix' => '',
            'foreign_keys' => true,
        ]);

        $database->setAsGlobal();
        $database->bootEloquent();

        try {
            $this->createTablesIfNeeded();
        } catch (\Exception $e) {
            // Table might already exist or DB not ready yet
        }
    }

    protected function getDbPath(): string
    {
        $basePath = $this->app->basePath();
        $dbDir = $basePath . '/database';

        if (!is_dir($dbDir)) {
            mkdir($dbDir, 0755, true);
        }

        return $dbDir . '/doy-tasker.sqlite';
    }

    protected function createTablesIfNeeded(): void
    {
        $capsule = new Capsule;
        $capsule->addConnection([
            'driver' => 'sqlite',
            'database' => $this->getDbPath(),
            'prefix' => '',
            'foreign_keys' => true,
        ]);

        $db = $capsule->connection();
        $schema = $db->getSchemaBuilder();

        if (!$schema->hasTable('repositories')) {
            $schema->create('repositories', function ($table) {
                $table->increments('id');
                $table->string('name');
                $table->string('path')->unique();
                $table->string('current_branch')->nullable();
                $table->integer('total_commits')->default(0);
                $table->dateTime('first_commit_at')->nullable();
                $table->dateTime('last_commit_at')->nullable();
                $table->integer('duration_days')->default(0);
                $table->string('duration_label')->nullable();
                $table->integer('commits_this_year')->default(0);
                $table->integer('commits_this_month')->default(0);
                $table->integer('commits_this_week')->default(0);
                $table->integer('active_contributors')->default(0);
                $table->text('top_contributors')->nullable();
                $table->text('top_languages')->nullable();
                $table->boolean('is_analyzed')->default(false);
                $table->dateTime('last_analyzed_at')->nullable();
                $table->timestamps();
            });
        }

        if (!$schema->hasTable('analysis_history')) {
            $schema->create('analysis_history', function ($table) {
                $table->increments('id');
                $table->integer('repository_id')->unsigned();
                $table->foreign('repository_id')->references('id')->on('repositories')->onDelete('cascade');
                $table->integer('total_commits')->default(0);
                $table->integer('year_commits')->default(0);
                $table->integer('month_commits')->default(0);
                $table->integer('week_commits')->default(0);
                $table->integer('duration_days')->default(0);
                $table->string('duration_label')->nullable();
                $table->integer('total_edits')->default(0);
                $table->text('top_files')->nullable();
                $table->integer('active_contributors')->default(0);
                $table->text('github_events')->nullable();
                $table->text('ai_tasks')->nullable();
                $table->text('execution_plan')->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();
            });
        }

        if (!$schema->hasTable('tasks')) {
            $schema->create('tasks', function ($table) {
                $table->increments('id');
                $table->integer('repository_id')->unsigned()->nullable();
                $table->foreign('repository_id')->references('id')->on('repositories')->onDelete('cascade');
                $table->integer('analysis_id')->unsigned()->nullable();
                $table->foreign('analysis_id')->references('id')->on('analysis_history')->onDelete('cascade');
                $table->string('label');
                $table->string('priority')->default('LOW');
                $table->text('evidence')->nullable();
                $table->text('meta')->nullable();
                $table->integer('score')->default(0);
                $table->boolean('done')->default(false);
                $table->integer('sort_order')->default(0);
                $table->timestamps();
            });
        }
    }
}