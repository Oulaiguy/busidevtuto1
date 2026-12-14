<?php

namespace App\Assistant\Tools;

use App\Assistant\Tool;
use App\Assistant\ToolContext;
use App\Enums\CartonMode;
use App\Enums\Permission;
use App\Models\Container;
use App\Services\Items\ItemRules;
use App\Services\Items\ItemService;
use App\Support\Format;

final class CreateItem extends Tool
{
    use ContainerParam;
    use ItemInput;
    use ValidatesInput;

    public function __construct(private readonly ItemService $items) {}

    public function name(): string
    {
        return 'creer_article';
    }

    public function description(): string
    {
        return 'Propose l\'ajout d\'un article (ligne de marchandise) dans un conteneur, avec ses cartons. Le prix unitaire est dans la devise du conteneur. Rien n\'est enregistré avant la confirmation de l\'utilisateur.';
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
            ...$this->containerProperty(),
            'reference' => ['type' => 'string', 'description' => 'Référence article (ex. LED-001).'],
            'designation' => ['type' => 'string'],
            'categorie' => ['type' => 'string'],
            'prix_unitaire' => ['type' => 'number', 'description' => 'Prix d\'achat unitaire dans la devise du conteneur.'],
            'quantite_commandee' => ['type' => 'integer', 'minimum' => 1],
            ...$this->quantityProperties(),
            'poids' => ['type' => 'number', 'description' => 'Poids en kg.'],
            'poids_par' => ['type' => 'string', 'enum' => ['piece', 'total'], 'description' => 'Le poids est-il par pièce ou pour toute la ligne ?'],
            'volume' => ['type' => 'number', 'description' => 'Volume en m³.'],
            'volume_par' => ['type' => 'string', 'enum' => ['piece', 'total']],
        ];
    }

    protected function required(): array
    {
        return ['reference', 'designation', 'prix_unitaire', 'quantite_commandee'];
    }

    public function prepare(array $input, ToolContext $context): array
    {
        $container = $context->container($this->string($input, 'conteneur'));
        $this->allow($context->user, 'update', $container, "Le conteneur {$container->internal_reference} n'est pas modifiable par cet utilisateur (droits ou statut « {$container->status->label()} »).");

        $data = $this->check([
            'reference' => $this->string($input, 'reference'),
            'name' => $this->string($input, 'designation'),
            'category' => $this->string($input, 'categorie'),
            'unit_price' => $this->number($input['prix_unitaire'] ?? null),
            'quantity_ordered' => $input['quantite_commandee'] ?? null,
            'quantity_received' => $input['quantite_recue'] ?? null,
            'quantity_damaged' => $input['endommagees'] ?? null,
            'weight_mode' => ($input['poids_par'] ?? 'piece') === 'total' ? 'total' : 'unit',
            'weight' => $this->number($input['poids'] ?? null),
            'volume_mode' => ($input['volume_par'] ?? 'piece') === 'total' ? 'total' : 'unit',
            'volume' => $this->number($input['volume'] ?? null),
            'carton_mode' => CartonMode::Uniform->value,
            'uniform_carton_count' => null,
            'uniform_pieces_per_carton' => null,
            'cartons' => [],
            ...$this->cartonData($input),
        ], ItemRules::rules(), ItemRules::attributes());

        return [
            'summary' => "Ajouter « {$data['name']} » à {$container->internal_reference}",
            'lines' => array_values(array_filter([
                ['Article', "{$data['reference']} — {$data['name']}".($data['category'] ?? null ? " ({$data['category']})" : '')],
                ['Prix unitaire', Format::number($data['unit_price'], 2).' '.$container->currency],
                ['Quantité commandée', Format::number($data['quantity_ordered'])],
                isset($data['quantity_received']) ? ['Quantité reçue', Format::number($data['quantity_received'])] : null,
                isset($data['quantity_damaged']) ? ['Endommagées', Format::number($data['quantity_damaged'])] : null,
                ['Cartons', $this->cartonLabel($data)],
                isset($data['weight']) ? ['Poids', $data['weight'].' kg '.($data['weight_mode'] === 'total' ? 'au total' : 'par pièce')] : null,
                isset($data['volume']) ? ['Volume', $data['volume'].' m³ '.($data['volume_mode'] === 'total' ? 'au total' : 'par pièce')] : null,
            ])),
            'params' => ['container' => $container->id, 'data' => $data],
        ];
    }

    public function execute(array $params, ToolContext $context): array
    {
        $container = Container::findOrFail($params['container']);
        $this->allow($context->user, 'update', $container, 'Le conteneur n\'est plus modifiable.');
        $item = $this->attempt(fn () => $this->items->create($container, $params['data']));

        return [
            'message' => "Article {$params['data']['reference']} ajouté à {$container->internal_reference}.",
            'pieces_vendables' => $item->sellableQuantity(),
            'ecran' => $context->url('containers.items', $container),
        ];
    }
}
