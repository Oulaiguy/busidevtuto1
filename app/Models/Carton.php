<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Carton extends Model
{
    use HasFactory;

    protected $fillable = ['container_item_id', 'number', 'pieces'];

    protected function casts(): array
    {
        return ['number' => 'integer', 'pieces' => 'integer'];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(ContainerItem::class, 'container_item_id');
    }
}
