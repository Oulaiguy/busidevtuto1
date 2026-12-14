<?php

namespace App\Assistant\Tools;

use App\Assistant\Tool;
use App\Assistant\ToolContext;
use App\Assistant\ToolError;
use App\Enums\Permission;
use App\Services\Pricing\PriceGrid;
use App\Support\Format;
use App\Support\Numbers;
use Brick\Math\BigDecimal;

final class SimulateProfit extends Tool
{
    use CalculationLookup;
    use ContainerParam;
    use PricingInputs;

    public function __construct(private readonly PriceGrid $grid) {}

    public function name(): string
    {
        return 'simuler_rentabilite';
    }

    public function description(): string
    {
        return 'Rentabilité prévisionnelle calculée par le moteur : chiffre d\'affaires, coût, bénéfice brut et taux de marge pour « tout en grossiste / semi-grossiste / détaillant » et pour une répartition des ventes choisie ; classement des articles par bénéfice. Prévisionnel, pas réel.';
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
            'repartition' => [
                'type' => 'object',
                'description' => 'Part des ventes en % par niveau, total 100. Clés : '.$this->tierCodesDescription().'. Ex. {"wholesale": 60, "semi_wholesale": 30, "retail": 10}.',
                'additionalProperties' => ['type' => 'number'],
            ],
        ];
    }

    public function run(array $input, ToolContext $context): array
    {
        $c = $context->container($this->string($input, 'conteneur'));
        $calc = $this->calculation($c);
        [$tiers, $rounding, $notes] = $this->pricingInputs($this->grid, $input);
        $rows = $this->grid->build($calc, $tiers, $rounding);

        $format = fn (string $label, array $s) => [
            'scenario' => $label,
            'chiffre_affaires' => Format::xof($s['revenue']),
            'cout_total' => Format::xof($s['cost']),
            'benefice_brut' => Format::xof($s['profit']),
            'taux_de_marge' => $s['margin_rate'] ? Format::percent($s['margin_rate'], 1) : null,
            'marge_sur_cout' => $s['margin_on_cost'] ? Format::percent($s['margin_on_cost'], 1) : null,
        ];

        $scenarios = [];
        foreach ($tiers as $tier) {
            $scenarios[] = $format('Tout en '.mb_strtolower($tier->name), $this->grid->scenario($rows, [$tier->id => '1'], $calc->total_cost_xof));
        }

        $shares = null;
        if (! empty($input['repartition'])) {
            $shares = [];
            $total = BigDecimal::zero();
            foreach ((array) $input['repartition'] as $code => $pct) {
                $tier = $tiers->firstWhere('code', $code) ?? throw new ToolError("Niveau « {$code} » inconnu. Niveaux : ".$this->tierCodesDescription().'.');
                $pct = Numbers::normalize((string) $pct);
                if (! is_numeric($pct) || $pct < 0) {
                    throw new ToolError('Part de vente invalide.');
                }
                $shares[$tier->id] = BigDecimal::of($pct)->dividedBy(100, 6);
                $total = $total->plus($pct);
            }
            if (! $total->isEqualTo(100)) {
                throw new ToolError("La répartition fait {$total} % : elle doit faire 100 %.");
            }
            $label = 'Répartition '.$tiers->filter(fn ($t) => isset($shares[$t->id]))
                ->map(fn ($t) => Format::number($shares[$t->id]->multipliedBy(100)).' % '.mb_strtolower($t->name))->implode(', ');
            $scenarios[] = $format($label, $this->grid->scenario($rows, $shares, $calc->total_cost_xof));
        }

        // Classement des articles : sur la répartition demandée, sinon par niveau.
        $ranking = collect($rows)->map(function ($r) use ($shares, $tiers) {
            $profit = $shares
                ? collect($shares)->reduce(fn ($s, $share, $id) => $s->plus($r['cells'][$id]['profit']->multipliedBy($share)), BigDecimal::zero())
                : null;

            return array_filter([
                'designation' => $r['label'],
                'benefice' => $profit ? Format::xof($profit) : null,
                'benefice_par_niveau' => $shares ? null : $tiers->mapWithKeys(fn ($t) => [$t->name => Format::xof($r['cells'][$t->id]['profit'])])->all(),
                '_tri' => ($profit ?? $r['cells'][$tiers->last()->id]['profit'])->toFloat(),
            ], fn ($v) => $v !== null);
        })->sortByDesc('_tri')->map(fn ($r) => array_diff_key($r, ['_tri' => 1]))->values()->all();

        return [
            'source' => $this->source($calc),
            'simulation' => $notes ?: null,
            'rappel' => 'Bénéfices prévisionnels : toutes les pièces vendables vendues aux prix de la grille. Ce ne sont pas des bénéfices réels.',
            'scenarios' => $scenarios,
            'articles_par_benefice' => $ranking,
            'ecran' => $context->url('containers.prices', $c),
        ];
    }
}
