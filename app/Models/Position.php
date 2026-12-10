<?php

namespace App\Models;

use App\Models\Concerns\TracksCreator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Position extends Model
{
    use TracksCreator;

    protected $fillable = [
        'code',
        'name',
        'department',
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

    /** Employees currently assigned this position title across all entities. */
    public function employees(): HasMany
    {
        return $this->hasMany(Employee::class, 'position', 'name')->withoutGlobalScope('entity');
    }
}
