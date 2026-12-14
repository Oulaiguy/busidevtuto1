<?php

namespace App\Assistant\Tools;

use App\Assistant\Tool;
use App\Assistant\ToolContext;
use App\Enums\Permission;
use App\Models\Container;
use App\Support\Format;

final class ListContainers extends Tool
{
    public function name(): string
    {
        return 'lister_conteneurs';
    }

    public function description(): string
    {
        return 'Liste les conteneurs (les plus récents d\'abord) avec leur statut et leur coût total validé. Sert à retrouver la référence d\'un conteneur.';
    }

    public function permission(): ?Permission
    {
        return Permission::ViewReports;
    }

    protected function properties(): array
    {
        return [
            'recherche' => ['type' => 'string', 'description' => 'Filtre sur la référence, le numéro ou le fournisseur.'],
            'inclure_archives' => ['type' => 'boolean', 'description' => 'Inclure les conteneurs archivés (non par défaut).'],
        ];
    }

    public function run(array $input, ToolContext $context): array
    {
        $search = $this->string($input, 'recherche');
        $containers = Container::with(['supplier', 'validatedCalculation'])
            ->when(! ($input['inclure_archives'] ?? false), fn ($q) => $q->where('status', '!=', 'archived'))
            ->when($search, fn ($q) => $q->where(fn ($q) => $q
                ->where('internal_reference', 'like', "%$search%")
                ->orWhere('number', 'like', "%$search%")
                ->orWhereHas('supplier', fn ($q) => $q->where('name', 'like', "%$search%"))))
            ->latest('id')->limit(20)->get();

        return ['conteneurs' => $containers->map(fn (Container $c) => [
            'reference' => $c->internal_reference,
            'numero' => $c->number,
            'fournisseur' => $c->supplier?->name,
            'statut' => $c->status->label(),
            'arrivee' => $c->arrived_at?->format('d/m/Y'),
            'cout_total_valide' => $c->validatedCalculation ? Format::xof($c->validatedCalculation->total_cost_xof) : null,
            'ecran' => $context->url('containers.show', $c),
        ])->all()];
    }
}
