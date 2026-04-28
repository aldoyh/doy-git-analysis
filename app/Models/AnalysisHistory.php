<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AnalysisHistory extends Model
{
    protected $table = 'analysis_history';

    public $timestamps = true;
    protected $guarded = [];

    public function repository()
    {
        return $this->belongsTo(Repository::class, 'repository_id');
    }

    public function tasks()
    {
        return $this->hasMany(Task::class, 'analysis_id');
    }

    public static function findLatestForRepo(int $repoId)
    {
        return static::where('repository_id', $repoId)
            ->latest()
            ->first();
    }

    public static function findForRepo(int $repoId, int $limit = 10)
    {
        return static::where('repository_id', $repoId)
            ->latest()
            ->limit($limit)
            ->get();
    }

    public function setAiTasksAttribute($value)
    {
        $this->attributes['ai_tasks'] = is_array($value) ? json_encode($value) : $value;
    }

    public function getAiTasksAttribute($value)
    {
        return $value ? json_decode($value, true) : [];
    }

    public function setTopFilesAttribute($value)
    {
        $this->attributes['top_files'] = is_array($value) ? json_encode($value) : $value;
    }

    public function getTopFilesAttribute($value)
    {
        return $value ? json_decode($value, true) : [];
    }

    public function setMetadataAttribute($value)
    {
        $this->attributes['metadata'] = is_array($value) ? json_encode($value) : $value;
    }

    public function getMetadataAttribute($value)
    {
        return $value ? json_decode($value, true) : [];
    }

    public function getFormattedDateAttribute()
    {
        return $this->created_at ? $this->created_at->format('Y-m-d H:i') : 'N/A';
    }
}