<?php

namespace App\Assistant\Tools;

use App\Assistant\Tool;
use App\Assistant\ToolContext;
use App\Assistant\ToolError;
use App\Enums\Permission;
use App\Models\PricingTier;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Services\Pricing\PricingService;
use App\Support\Format;
use App\Support\Numbers;
use Brick\Math\BigDecimal;

final class SetMargin extends Tool
{
    use PricingInputs;
    use ValidatesInput;

    public function __construct(private readonly PricingService $pricing) {}

    public function name(): string
    {
        return 'definir_marge';
    }

    public function description(): string
    {
        return 'Propose d\'enregistrer une marge sur coût pour un niveau de clientèle : marge par défaut du niveau, ou marge propre à une catégorie ou à un article. Simuler d\'abord avec simuler_prix. Rien n\'est enregistré avant confirmation.';
    }

    public function permission(): ?Permission
    {
        return Permission::ManagePricing;
    }

    public function writes(): bool
    {
        return true;
    }

    protected function properties(): array
    {
        return [
            'niveau' => ['type' => 'string', 'description' => 'Code du niveau : '.$this->tierCodesDescription().'.'],
            'marge' => ['type' => 'number', 'description' => 'Marge sur coût en %, ex. 20.'],
            'article' => ['type' => 'string', 'description' => 'Référence article, pour une marge propre à cet article.'],
            'categorie' => ['type' => 'string', 'description' => 'Nom de catégorie d\'article, pour une marge propre à la catégorie.'],
        ];
    }

    protected function required(): array
    {
        return ['niveau', 'marge'];
    }

    public function prepare(array $input, ToolContext $context): array
    {
        $tier = PricingTier::where('code', $this->string($input, 'niveau'))->first()
            ?? throw new ToolError('Niveau inconnu : '.$this->tierCodesDescription().'.');
        $fraction = Numbers::percentToFraction((string) ($input['marge'] ?? ''));
        if (! is_string($fraction)) {
            throw new ToolError('Marge illisible.');
        }

        $product = ($ref = $this->string($input, 'article')) ? (Product::where('reference', $ref)->first() ?? throw new ToolError("Article « {$ref} » inconnu.")) : null;
        $category = ! $product && ($name = $this->string($input, 'categorie'))
            ? (ProductCategory::where('name', $name)->first() ?? throw new ToolError("Catégorie « {$name} » inconnue."))
            : null;

        $target = $product ? "l'article {$product->reference} — {$product->name}" : ($category ? "la catégorie {$category->name}" : 'tous les articles (marge par défaut du niveau)');
        $current = $product || $category
            ? ($tier->rules()->where($product ? 'product_id' : 'product_category_id', ($product ?? $category)->id)->when($category, fn ($q) => $q->whereNull('product_id'))->value('margin'))
            : $tier->default_margin;

        return [
            'summary' => "Marge {$tier->name} : ".Format::percent($fraction, 2)." pour {$target}",
            'lines' => [
                ['Niveau', $tier->name],
                ['Portée', $target],
                ['Marge actuelle', $current !== null ? Format::percent($current, 2) : '— (héritée)'],
                ['Nouvelle marge', Format::percent($fraction, 2)],
                ['Remarque', 'La grille tarifaire d\'un calcul validé doit être enregistrée à nouveau depuis l\'écran des prix.'],
            ],
            'params' => ['tier' => $tier->id, 'product' => $product?->id, 'category' => $category?->id, 'margin' => $fraction],
        ];
    }

    public function execute(array $params, ToolContext $context): array
    {
        if (! $context->user->can(Permission::ManagePricing->value)) {
            throw new ToolError("L'utilisateur n'a pas le droit de modifier les marges.");
        }
        $tier = PricingTier::findOrFail($params['tier']);

        $this->attempt(function () use ($tier, $params) {
            if ($params['product'] || $params['category']) {
                $this->pricing->setRule($tier, $params['product'], $params['product'] ? null : $params['category'], $params['margin']);
            } else {
                $this->pricing->updateTier($tier, [...$tier->only(['name', 'threshold_unit', 'min_quantity', 'max_quantity']), 'default_margin' => $params['margin']]);
            }
        });

        return ['message' => 'Marge enregistrée : '.Format::percent(BigDecimal::of($params['margin']), 2).'.', 'ecran' => $context->url('pricing.index')];
    }
}
