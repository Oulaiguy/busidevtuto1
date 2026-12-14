<?php

namespace App\Models;

use App\Enums\AllocationMethod;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ExpenseCategory extends Model
{
    protected $fillable = ['code', 'name', 'description', 'default_method', 'default_incorporable', 'position'];

    protected function casts(): array
    {
        return [
            'default_method' => AllocationMethod::class,
            'default_incorporable' => 'boolean',
        ];
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }
}
