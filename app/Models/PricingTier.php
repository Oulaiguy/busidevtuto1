<?php

namespace App\Models;

use App\Models\Concerns\AuditsChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Niveau de clientèle défini par des seuils de quantité modifiables (module 6).
 */
class PricingTier extends Model
{
    use AuditsChanges;

    protected $fillable = ['code', 'name', 'threshold_unit', 'min_quantity', 'max_quantity', 'default_margin', 'position'];

    protected function casts(): array
    {
        return [
            'min_quantity' => 'integer',
            'max_quantity' => 'integer',
            'default_margin' => 'decimal:4',
        ];
    }

    public function rules(): HasMany
    {
        return $this->hasMany(PricingRule::class);
    }

    /**
     * Marge applicable : article, sinon catégorie, sinon marge par défaut du niveau.
     */
    public function marginFor(Product $product): string
    {
        $rules = $this->relationLoaded('rules') ? $this->rules : $this->rules()->get();

        return $rules->firstWhere('product_id', $product->id)?->margin
            ?? ($product->product_category_id
                ? $rules->where('product_id', null)->firstWhere('product_category_id', $product->product_category_id)?->margin
                : null)
            ?? $this->default_margin;
    }
}
