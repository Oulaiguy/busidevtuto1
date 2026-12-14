<?php

namespace App\Assistant\Tools;

use App\Assistant\Tool;
use App\Assistant\ToolContext;
use App\Enums\Permission;
use App\Services\Pricing\PriceGrid;
use App\Support\Format;

final class SimulatePrices extends Tool
{
    use CalculationLookup;
    use ContainerParam;
    use PricingInputs;

    public function __construct(private readonly PriceGrid $grid) {}

    public function name(): string
    {
        return 'simuler_prix';
    }

    public function description(): string
    {
        return 'Grille de prix de vente par niveau de clientèle calculée par le moteur (prix théorique, prix arrondi, marge en F et en %, alerte sous le coût), avec les marges enregistrées ou des marges simulées. Ne modifie rien : pour appliquer une marge, utiliser definir_marge.';
    }

    public function permission(): ?Permission
    {
        return Permission::ViewReports;
    }

    protected function properties(): array
    {
        return [
            ...$this->containerProperty(),
            ...$this->marginsProperty(),
            'arrondi' => ['type' => 'integer', 'description' => 'Simulation : pas d\'arrondi en F (0, 5, 25, 50 ou 100).'],
            'article' => ['type' => 'string', 'description' => 'Limiter à un article (référence ou mot de la désignation).'],
        ];
    }

    public function run(array $input, ToolContext $context): array
    {
        $c = $context->container($this->string($input, 'conteneur'));
        $calc = $this->calculation($c);
        [$tiers, $rounding, $notes] = $this->pricingInputs($this->grid, $input);
        $filter = mb_strtolower((string) $this->string($input, 'article'));
        $sources = ['product' => 'marge de l\'article', 'category' => 'marge de la catégorie', 'tier' => 'marge du niveau'];

        $rows = array_filter($this->grid->build($calc, $tiers, $rounding), fn ($r) => $filter === ''
            || str_contains(mb_strtolower($r['label']), $filter) || mb_strtolower($r['reference']) === $filter);

        return [
            'source' => $this->source($calc),
            'simulation' => $notes ?: null,
            'arrondi' => $rounding['step'] ? "à {$rounding['step']} F ".($rounding['upward'] ? 'supérieurs' : 'près') : 'aucun',
            'articles' => array_values(array_map(fn ($r) => [
                'reference' => $r['reference'],
                'designation' => $r['label'],
                'cout_unitaire' => Format::number($r['cost'], 4).' F',
                'prix' => collect($r['cells'])->mapWithKeys(function ($cell, $tierId) use ($tiers, $sources) {
                    $tier = $tiers->firstWhere('id', $tierId);

                    return [$tier->name => array_filter([
                        'marge' => Format::percent($cell['margin'], 2).' ('.$sources[$cell['source']].')',
                        'prix_theorique' => Format::number($cell['theoretical'], 2).' F',
                        'prix_de_vente' => Format::xof($cell['price'], $cell['rounded'] ? 0 : 2),
                        'marge_unitaire' => Format::number($cell['unit_margin'], 2).' F',
                        'taux_de_marque' => $cell['markup'] ? Format::percent($cell['markup'], 1) : null,
                        'prix_du_carton' => $cell['carton_price'] ? Format::xof($cell['carton_price']) : null,
                        'alerte' => $cell['below_cost'] ? 'PRIX INFÉRIEUR AU COÛT DE REVIENT' : null,
                    ])];
                })->all(),
            ], $rows)),
            'ecran' => $context->url('containers.prices', $c),
        ];
    }
}
