<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Repository extends Model
{
    protected $table = 'repositories';

    public $timestamps = true;
    protected $guarded = [];

    public function analyses()
    {
        return $this->hasMany(AnalysisHistory::class, 'repository_id');
    }

    public function tasks()
    {
        return $this->hasMany(Task::class, 'repository_id');
    }

    public function latestAnalysis()
    {
        return $this->hasOne(AnalysisHistory::class, 'repository_id')->latest();
    }

    public function scopeActive($query)
    {
        return $query->where('is_analyzed', true);
    }

    public function scopeRecent($query, $days = 30)
    {
        return $query->where('last_analyzed_at', '>=', now()->subDays($days));
    }

    public static function findByPath(string $path)
    {
        return static::where('path', $path)->first();
    }

    public static function findOrCreate(string $path, string $name)
    {
        $repo = static::findByPath($path);

        if (!$repo) {
            $repo = static::create([
                'name' => $name,
                'path' => $path,
            ]);
        }

        return $repo;
    }

    public function updateFromGit(string $branch, array $stats)
    {
        $this->update([
            'current_branch' => $branch,
            'total_commits' => $stats['total_commits'] ?? 0,
            'first_commit_at' => $stats['first_commit_at'] ?? null,
            'last_commit_at' => $stats['last_commit_at'] ?? null,
            'duration_days' => $stats['duration_days'] ?? 0,
            'duration_label' => $stats['duration_label'] ?? null,
            'commits_this_year' => $stats['year_commits'] ?? 0,
            'commits_this_month' => $stats['month_commits'] ?? 0,
            'commits_this_week' => $stats['week_commits'] ?? 0,
            'is_analyzed' => true,
            'last_analyzed_at' => now(),
        ]);
    }

    public function getDurationAttribute()
    {
        if ($this->duration_label) {
            return $this->duration_label;
        }
        if ($this->duration_days > 0) {
            return $this->formatDuration($this->duration_days);
        }
        return 'N/A';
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