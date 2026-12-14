<?php

namespace App\Assistant\Tools;

use App\Assistant\Tool;
use App\Assistant\ToolContext;
use App\Assistant\ToolError;
use App\Domain\Costing\CalculationBlocked;
use App\Enums\Permission;
use App\Models\Container;
use App\Services\Costing\ContainerControl;
use App\Services\Costing\CostCalculationService;
use App\Support\Format;

final class RunCalculation extends Tool
{
    use ContainerParam;
    use ValidatesInput;

    public function __construct(private readonly ContainerControl $control, private readonly CostCalculationService $service) {}

    public function name(): string
    {
        return 'lancer_calcul';
    }

    public function description(): string
    {
        return 'Propose de lancer le calcul du coût de revient par le moteur (enregistré comme brouillon, à valider ensuite). Refusé si le contrôle trouve une anomalie bloquante. Après confirmation, lire les résultats avec lire_resultats.';
    }

    public function permission(): ?Permission
    {
        return Permission::RunCalculations;
    }

    public function writes(): bool
    {
        return true;
    }

    protected function properties(): array
    {
        return $this->containerProperty();
    }

    public function prepare(array $input, ToolContext $context): array
    {
        $container = $context->container($this->string($input, 'conteneur'));
        $this->allow($context->user, 'runCalculation', $container, "Calcul impossible sur {$container->internal_reference} (droits ou statut « {$container->status->label()} »).");

        $report = $this->control->check($container);
        if ($report['blocking']) {
            throw new ToolError('Calcul bloqué : '.implode(' ', $report['blocking']));
        }

        return [
            'summary' => "Calculer le coût de revient de {$container->internal_reference}",
            'lines' => array_merge(
                [['Articles', (string) $container->items()->count()], ['Dépenses', (string) $container->expenses()->count()]],
                array_map(fn ($w) => ['À vérifier', $w], $report['warnings']),
            ),
            'params' => ['container' => $container->id],
        ];
    }

    public function execute(array $params, ToolContext $context): array
    {
        $container = Container::findOrFail($params['container']);
        $this->allow($context->user, 'runCalculation', $container, 'Le calcul n\'est plus possible sur ce conteneur.');

        try {
            $calc = $this->service->calculate($container, $context->user);
        } catch (CalculationBlocked $e) {
            throw new ToolError('Calcul bloqué : '.collect($e->issues)->pluck('message')->implode(' '));
        }

        return [
            'message' => "Calcul effectué : version {$calc->version} (brouillon).",
            'cout_total' => Format::xof($calc->total_cost_xof),
            'ecran' => $context->url('containers.calculation', ['container' => $container, 'version' => $calc->version]),
        ];
    }
}
