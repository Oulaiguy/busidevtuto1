<?php

namespace App\Assistant\Tools;

use App\Assistant\Tool;
use App\Assistant\ToolContext;
use App\Enums\AllocationMethod;
use App\Enums\Permission;
use App\Models\ExpenseCategory;

final class ProposeAllocation extends Tool
{
    use ContainerParam;

    private const WHY = [
        'purchase_value' => 'proportionnelle à la valeur d\'achat : les droits et assurances dépendent de la valeur des marchandises.',
        'piece_count' => 'au nombre de pièces vendables : chaque pièce supporte la même part.',
        'weight' => 'au poids : adaptée quand le coût dépend du poids (fret aérien, pesage). Exige le poids de chaque article.',
        'volume' => 'au volume : adaptée au fret maritime, facturé à l\'encombrement. Exige le volume de chaque article.',
        'carton_count' => 'au nombre de cartons : adaptée au déchargement et à la manutention, payés au colis.',
        'direct' => 'imputation directe à un ou plusieurs articles précis (ex. une taxe propre à un produit).',
        'manual' => 'pourcentages fixés par l\'utilisateur, à exactement 100 %.',
        'combined' => 'combinaison pondérée de plusieurs bases (ex. 50 % volume, 50 % valeur), à 100 %.',
    ];

    public function name(): string
    {
        return 'proposer_repartition';
    }

    public function description(): string
    {
        return 'Méthode de répartition conseillée pour chaque catégorie de dépense, avec sa justification, et les bases disponibles ou manquantes (poids, volume) pour un conteneur donné.';
    }

    public function permission(): ?Permission
    {
        return Permission::ViewReports;
    }

    protected function properties(): array
    {
        return $this->containerProperty();
    }

    public function run(array $input, ToolContext $context): array
    {
        $result = [
            'categories' => ExpenseCategory::orderBy('position')->get()->map(fn ($cat) => [
                'code' => $cat->code,
                'categorie' => $cat->name,
                'methode_conseillee' => $cat->default_method->label(),
                'code_methode' => $cat->default_method->value,
                'pourquoi' => self::WHY[$cat->default_method->value],
                'incorporable_par_defaut' => $cat->default_incorporable,
            ])->all(),
            'methodes' => collect(AllocationMethod::cases())->mapWithKeys(fn ($m) => [$m->value => $m->label().' : '.self::WHY[$m->value]])->all(),
        ];

        if ($this->string($input, 'conteneur') || $context->conversation->container_id) {
            $c = $context->container($this->string($input, 'conteneur'));
            $items = $c->items()->with('product')->get();
            $result['conteneur'] = $c->internal_reference;
            $result['articles_sans_poids'] = $items->filter(fn ($i) => $i->totalWeight() === null)->map(fn ($i) => $i->product->name)->values()->all();
            $result['articles_sans_volume'] = $items->filter(fn ($i) => $i->totalVolume() === null)->map(fn ($i) => $i->product->name)->values()->all();
        }

        return $result;
    }
}
