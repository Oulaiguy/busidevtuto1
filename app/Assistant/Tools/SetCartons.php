<?php

namespace App\Assistant\Tools;

use App\Assistant\Tool;
use App\Assistant\ToolContext;
use App\Assistant\ToolError;
use App\Enums\Permission;
use App\Models\ContainerItem;
use App\Services\Items\ItemRules;
use App\Services\Items\ItemService;
use App\Support\Format;

final class SetCartons extends Tool
{
    use ContainerParam;
    use ItemInput;
    use ValidatesInput;

    public function __construct(private readonly ItemService $items) {}

    public function name(): string
    {
        return 'ajouter_cartons';
    }

    public function description(): string
    {
        return 'Propose de saisir la réception d\'un article existant : cartons (identiques ou variables), quantité reçue, pièces endommagées. Les cartons indiqués remplacent les cartons enregistrés. Rien n\'est enregistré avant confirmation.';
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
            'article' => ['type' => 'string', 'description' => 'Référence de l\'article (ou mot de sa désignation).'],
            ...$this->quantityProperties(),
        ];
    }

    protected function required(): array
    {
        return ['article'];
    }

    public function prepare(array $input, ToolContext $context): array
    {
        $container = $context->container($this->string($input, 'conteneur'));
        $this->allow($context->user, 'update', $container, "Le conteneur {$container->internal_reference} n'est pas modifiable par cet utilisateur (droits ou statut « {$container->status->label()} »).");
        $item = $this->findItem($container, $this->string($input, 'article'));

        $changes = array_filter([
            'quantity_received' => $input['quantite_recue'] ?? null,
            'quantity_damaged' => $input['endommagees'] ?? null,
        ], fn ($v) => $v !== null) + $this->cartonData($input);
        if ($changes === []) {
            throw new ToolError('Rien à modifier : indiquez des cartons, une quantité reçue ou des pièces endommagées.');
        }

        $current = $this->items->currentData($item);
        $data = $this->check([...$current, ...$changes], ItemRules::rules(), ItemRules::attributes());

        return [
            'summary' => "Réception de « {$item->product->name} » ({$container->internal_reference})",
            'lines' => array_values(array_filter([
                isset($changes['carton_mode']) ? ['Cartons', $this->cartonLabel($current).' → '.$this->cartonLabel($data)] : null,
                isset($changes['quantity_received']) ? ['Quantité reçue', Format::number($current['quantity_received'] ?? 0).' → '.Format::number($data['quantity_received'])] : null,
                isset($changes['quantity_damaged']) ? ['Endommagées', Format::number($current['quantity_damaged'] ?? 0).' → '.Format::number($data['quantity_damaged'])] : null,
            ])),
            'params' => ['item' => $item->id, 'data' => $data],
        ];
    }

    public function execute(array $params, ToolContext $context): array
    {
        $item = ContainerItem::with('container')->findOrFail($params['item']);
        $this->allow($context->user, 'update', $item->container, 'Le conteneur n\'est plus modifiable.');
        $item = $this->attempt(fn () => $this->items->update($item, $params['data']));

        return [
            'message' => 'Réception enregistrée.',
            'cartons' => $item->cartonCount(),
            'ecart_cartons_pieces' => $item->cartonDiscrepancy(),
            'pieces_vendables' => $item->sellableQuantity(),
            'ecran' => $context->url('containers.items', $item->container),
        ];
    }
}
