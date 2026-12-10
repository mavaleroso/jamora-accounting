<?php

namespace App\Models;

use App\Models\Concerns\TracksCreator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Department extends Model
{
    use TracksCreator;

    protected $fillable = [
        'code',
        'name',
        'description',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    /** Employees assigned to this department across all entities. */
    public function employees(): HasMany
    {
        return $this->hasMany(Employee::class, 'department', 'name')->withoutGlobalScope('entity');
    }

    /** Positions linked to this department. */
    public function positions(): HasMany
    {
        return $this->hasMany(Position::class, 'department', 'name');
    }
}
