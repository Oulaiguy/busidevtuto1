<?php

namespace App\Assistant\Tools;

use App\Assistant\Tool;
use App\Assistant\ToolContext;
use App\Assistant\ToolError;
use App\Enums\CalculationStatus;
use App\Enums\Permission;
use App\Models\CostCalculation;
use App\Services\Costing\CostCalculationService;
use App\Support\Format;

final class ValidateCalculation extends Tool
{
    use ContainerParam;
    use ValidatesInput;

    public function __construct(private readonly CostCalculationService $service) {}

    public function name(): string
    {
        return 'valider_calcul';
    }

    public function description(): string
    {
        return 'Propose de valider le brouillon de calcul d\'un conteneur réceptionné : le conteneur est alors verrouillé (seul un administrateur peut le rouvrir, depuis l\'écran). Rien n\'est validé avant confirmation.';
    }

    public function permission(): ?Permission
    {
        return Permission::ValidateCalculations;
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
        $this->allow($context->user, 'validateCalculation', $container, "Validation impossible sur {$container->internal_reference} (droits ou statut « {$container->status->label()} »).");
        $draft = $container->calculations()->where('status', CalculationStatus::Draft)->first()
            ?? throw new ToolError('Aucun brouillon de calcul à valider : lancez d\'abord le calcul.');
        if (! $this->service->isUpToDate($draft)) {
            throw new ToolError('Les données ont changé depuis le calcul : relancez-le avant de valider.');
        }

        return [
            'summary' => "Valider la version {$draft->version} de {$container->internal_reference} et verrouiller le conteneur",
            'lines' => [
                ['Coût total', Format::xof($draft->total_cost_xof)],
                ['Achats', Format::xof($draft->total_purchase_xof)],
                ['Frais', Format::xof($draft->total_charges_xof)],
                ['Effet', 'Le conteneur sera verrouillé ; seul un administrateur pourra le rouvrir.'],
            ],
            'params' => ['calculation' => $draft->id],
        ];
    }

    public function execute(array $params, ToolContext $context): array
    {
        $draft = CostCalculation::with('container')->findOrFail($params['calculation']);
        $this->allow($context->user, 'validateCalculation', $draft->container, 'La validation n\'est plus possible.');
        if ($draft->status !== CalculationStatus::Draft) {
            throw new ToolError('Ce brouillon a été remplacé entre-temps.');
        }
        $this->attempt(fn () => $this->service->validate($draft, $context->user));

        return [
            'message' => "Version {$draft->version} validée : {$draft->container->internal_reference} est verrouillé.",
            'ecran' => $context->url('containers.calculation', ['container' => $draft->container, 'version' => $draft->version]),
        ];
    }
}
