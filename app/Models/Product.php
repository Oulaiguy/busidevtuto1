<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Article du catalogue, commun à tous les conteneurs (permet les comparaisons du module 8).
 */
class Product extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = ['reference', 'name', 'product_category_id', 'description', 'hs_code'];

    public function category(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class, 'product_category_id');
    }

    public function containerItems(): HasMany
    {
        return $this->hasMany(ContainerItem::class);
    }
}
