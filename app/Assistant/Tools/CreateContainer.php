<?php

namespace App\Assistant\Tools;

use App\Assistant\Tool;
use App\Assistant\ToolContext;
use App\Enums\Permission;
use App\Models\Container;
use App\Models\Supplier;
use App\Services\Containers\ContainerRules;
use App\Services\Containers\ContainerService;
use App\Support\Countries;
use App\Support\Format;
use App\Support\Numbers;

final class CreateContainer extends Tool
{
    use ValidatesInput;

    public function __construct(private readonly ContainerService $service) {}

    public function name(): string
    {
        return 'creer_conteneur';
    }

    public function description(): string
    {
        return 'Propose la création d\'un conteneur (fiche). Rien n\'est enregistré avant la confirmation de l\'utilisateur. Demandez les informations manquantes obligatoires (numéro, devise, taux si la devise n\'est pas le F CFA) avant d\'appeler l\'outil.';
    }

    public function permission(): ?Permission
    {
        return Permission::ManageContainers;
    }

    public function writes(): bool
    {
        return true;
    }

    protected function properties(): array
    {
        return [
            'numero' => ['type' => 'string', 'description' => 'Numéro du conteneur (ex. MSCU1234567).'],
            'fournisseur' => ['type' => 'string', 'description' => 'Nom du fournisseur ; créé s\'il n\'existe pas.'],
            'pays_origine' => ['type' => 'string', 'description' => 'Code pays ISO à 2 lettres (CN, TR, FR…).'],
            'devise' => ['type' => 'string', 'enum' => ContainerRules::currencies()],
            'taux_change' => ['type' => 'number', 'description' => 'Valeur d\'une unité de devise en F CFA (obligatoire hors XOF), ex. 655.957 pour l\'euro.'],
            'date_taux' => ['type' => 'string', 'description' => 'AAAA-MM-JJ'],
            'date_commande' => ['type' => 'string', 'description' => 'AAAA-MM-JJ'],
            'date_arrivee' => ['type' => 'string', 'description' => 'AAAA-MM-JJ'],
            'notes' => ['type' => 'string'],
        ];
    }

    protected function required(): array
    {
        return ['numero', 'devise'];
    }

    public function prepare(array $input, ToolContext $context): array
    {
        $this->allow($context->user, 'create', Container::class, "L'utilisateur n'a pas le droit de créer un conteneur.");

        $supplierName = $this->string($input, 'fournisseur');
        $supplier = $supplierName ? Supplier::where('name', $supplierName)->first() : null;
        $country = $this->string($input, 'pays_origine');

        $data = $this->check([
            'number' => strtoupper(str_replace(' ', '', (string) $this->string($input, 'numero'))),
            'internal_reference' => ContainerService::suggestReference(),
            'supplier_id' => $supplier?->id,
            'origin_country' => $country ? strtoupper($country) : $supplier?->country,
            'currency' => strtoupper((string) $this->string($input, 'devise')),
            'exchange_rate' => Numbers::normalize($input['taux_change'] ?? null),
            'exchange_rate_date' => $this->string($input, 'date_taux'),
            'ordered_at' => $this->string($input, 'date_commande'),
            'arrived_at' => $this->string($input, 'date_arrivee'),
            'notes' => $this->string($input, 'notes'),
        ], ContainerRules::rules(), ContainerRules::attributes());

        return [
            'summary' => "Créer le conteneur {$data['number']} ({$data['internal_reference']})",
            'lines' => array_values(array_filter([
                ['Référence interne', $data['internal_reference']],
                ['Numéro', $data['number']],
                $supplierName ? ['Fournisseur', $supplierName.($supplier ? '' : ' (nouveau fournisseur)')] : null,
                $data['origin_country'] ?? null ? ['Pays d\'origine', Countries::all()[$data['origin_country']] ?? $data['origin_country']] : null,
                ['Devise', $data['currency'].($data['currency'] === 'XOF' ? '' : ' — taux '.Format::rate($data['exchange_rate']))],
                $data['ordered_at'] ?? null ? ['Commande', $data['ordered_at']] : null,
                $data['arrived_at'] ?? null ? ['Arrivée', $data['arrived_at']] : null,
            ])),
            'params' => ['data' => $data, 'supplier' => $supplier ? null : $supplierName],
        ];
    }

    public function execute(array $params, ToolContext $context): array
    {
        $this->allow($context->user, 'create', Container::class, "L'utilisateur n'a pas le droit de créer un conteneur.");
        $data = $params['data'];

        if ($params['supplier']) {
            $supplier = Supplier::firstOrCreate(['name' => $params['supplier']], ['country' => $data['origin_country'] ?? null]);
            $data['supplier_id'] = $supplier->id;
        }
        // La référence proposée a pu être prise entre-temps.
        if (Container::withTrashed()->where('internal_reference', $data['internal_reference'])->exists()) {
            $data['internal_reference'] = ContainerService::suggestReference();
        }

        $container = $this->service->create($context->user, $data);
        $context->conversation->update(['container_id' => $container->id]);

        return [
            'conteneur' => $container->internal_reference,
            'message' => "Conteneur {$container->internal_reference} créé.",
            'ecran' => $context->url('containers.show', $container),
        ];
    }
}
