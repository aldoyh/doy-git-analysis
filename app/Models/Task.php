<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Task extends Model
{
    protected $table = 'tasks';

    public $timestamps = true;
    protected $guarded = [];

    public function repository()
    {
        return $this->belongsTo(Repository::class, 'repository_id');
    }

    public function analysis()
    {
        return $this->belongsTo(AnalysisHistory::class, 'analysis_id');
    }

    public function scopePending($query)
    {
        return $query->where('done', false);
    }

    public function scopeCompleted($query)
    {
        return $query->where('done', true);
    }

    public function scopeForRepository($query, int $repoId)
    {
        return $query->where('repository_id', $repoId);
    }

    public function scopeHighPriority($query)
    {
        return $query->where('priority', 'HIGH');
    }

    public function toggleComplete()
    {
        $this->done = !$this->done;
        $this->save();
        return $this;
    }

    public static function createForAnalysis(int $analysisId, int $repoId, array $tasks)
    {
        $created = [];
        foreach ($tasks as $index => $task) {
            $created[] = static::create([
                'repository_id' => $repoId,
                'analysis_id' => $analysisId,
                'label' => $task['label'] ?? $task,
                'priority' => $task['priority'] ?? 'LOW',
                'evidence' => $task['evidence'] ?? null,
                'meta' => $task['meta'] ?? null,
                'score' => $task['score'] ?? 0,
                'sort_order' => $index,
            ]);
        }
        return $created;
    }

    public static function getForRepo(int $repoId, bool $includeDone = true)
    {
        $query = static::where('repository_id', $repoId);
        if (!$includeDone) {
            $query->where('done', false);
        }
        return $query->orderBy('sort_order')->get();
    }
}