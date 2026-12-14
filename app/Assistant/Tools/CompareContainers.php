<?php

namespace App\Assistant\Tools;

use App\Assistant\Tool;
use App\Assistant\ToolContext;
use App\Assistant\ToolError;
use App\Enums\CalculationStatus;
use App\Enums\Permission;
use App\Models\Container;
use App\Services\History\History;
use App\Support\Format;

final class CompareContainers extends Tool
{
    use CalculationLookup;

    public function name(): string
    {
        return 'comparer_conteneurs';
    }

    public function description(): string
    {
        return 'Compare deux conteneurs article par article (rapprochement par référence) : prix d\'achat, droits de douane par pièce, coût unitaire et leur évolution ; signale les articles dont le coût augmente. Par défaut : les deux derniers conteneurs ayant un calcul validé.';
    }

    public function permission(): ?Permission
    {
        return Permission::ViewReports;
    }

    protected function properties(): array
    {
        return ['conteneurs' => [
            'type' => 'array',
            'items' => ['type' => 'string'],
            'description' => 'Deux références de conteneur, le plus ancien d\'abord. Facultatif.',
        ]];
    }

    public function run(array $input, ToolContext $context): array
    {
        $refs = array_values(array_filter((array) ($input['conteneurs'] ?? [])));
        if (count($refs) === 2) {
            $pair = [$context->container($refs[0]), $context->container($refs[1])];
        } elseif ($refs === []) {
            $pair = Container::whereHas('calculations', fn ($q) => $q->where('status', CalculationStatus::Validated))
                ->orderByDesc('arrived_at')->orderByDesc('id')->limit(2)->get()->reverse()->values()->all();
            if (count($pair) < 2) {
                throw new ToolError('Il faut au moins deux conteneurs avec un calcul validé, ou indiquer deux références.');
            }
            $pair = array_map(fn ($c) => $context->container($c->internal_reference), $pair);
        } else {
            throw new ToolError('Indiquez exactement deux conteneurs, ou aucun pour comparer les deux derniers.');
        }

        [$ca, $cb] = array_map(fn ($c) => $this->calculation($c), $pair);
        $result = app(History::class)->compare($ca, $cb);

        $lines = [];
        foreach ($result['rows'] as $r) {
            $x = $r['old'];
            $y = $r['new'];
            $lines[] = array_filter([
                'reference' => $r['reference'],
                'designation' => $r['name'],
                'prix_achat' => Format::number($x['unit_price'], 2).' '.$x['currency'].' → '.Format::number($y['unit_price'], 2).' '.$y['currency'],
                'achat_par_piece' => Format::number($x['purchase'], 2).' F → '.Format::number($y['purchase'], 2).' F',
                'douane_par_piece' => Format::number($x['customs'], 2).' F → '.Format::number($y['customs'], 2).' F',
                'cout_unitaire' => Format::number($x['unit_cost'], 4).' F → '.Format::number($y['unit_cost'], 4).' F',
                'evolution_cout' => $r['evolution'] ? ($r['evolution']->isPositive() ? '+' : '').Format::percent($r['evolution'], 1) : null,
            ]);
        }
        foreach ([0, 1] as $i) {
            foreach ($result['only_in'][$i] as $label) {
                $lines[] = ['article' => $label, 'remarque' => 'présent seulement dans '.$pair[$i]->internal_reference];
            }
        }

        return [
            'sources' => [$this->source($ca), $this->source($cb)],
            'articles' => $lines,
            'articles_en_hausse' => $result['rising'],
            'totaux' => [
                $pair[0]->internal_reference => Format::xof($ca->total_cost_xof),
                $pair[1]->internal_reference => Format::xof($cb->total_cost_xof),
            ],
            'ecran' => route('history.index', ['a' => $pair[0]->id, 'b' => $pair[1]->id]),
        ];
    }
}
