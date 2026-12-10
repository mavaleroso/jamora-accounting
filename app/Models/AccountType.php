<?php

namespace App\Models;

use App\Models\Concerns\TracksCreator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccountType extends Model
{
    use TracksCreator;

    protected $fillable = [
        'name',
        'classification',
        'normal_balance',
        'statement',
        'created_by',
        'updated_by',
    ];

    public function accounts(): HasMany
    {
        return $this->hasMany(Account::class);
    }
}
