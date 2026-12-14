<?php

namespace App\Assistant\Tools;

use App\Assistant\Tool;
use App\Assistant\ToolContext;
use App\Enums\Permission;
use App\Services\Costing\ContainerControl;

final class CheckContainer extends Tool
{
    use ContainerParam;

    public function __construct(private readonly ContainerControl $control) {}

    public function name(): string
    {
        return 'controler_conteneur';
    }

    public function description(): string
    {
        return 'Contrôle un conteneur avant calcul : anomalies bloquantes (le calcul serait refusé) et points à vérifier. À utiliser avant lancer_calcul.';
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
        $c = $context->container($this->string($input, 'conteneur'));
        if (! $c->isEditable()) {
            return ['conteneur' => $c->internal_reference, 'message' => "Le conteneur est « {$c->status->label()} » : il n'y a plus rien à contrôler avant calcul."];
        }

        $report = $this->control->check($c);

        return [
            'conteneur' => $c->internal_reference,
            'bloquant' => $report['blocking'],
            'a_verifier' => $report['warnings'],
            'pret_pour_le_calcul' => $report['blocking'] === [],
            'ecran' => $context->url('containers.calculation', $c),
        ];
    }
}
