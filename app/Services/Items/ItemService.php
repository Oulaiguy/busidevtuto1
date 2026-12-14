<?php

namespace App\Services\Items;

use App\Enums\CartonMode;
use App\Enums\ContainerStatus;
use App\Models\Container;
use App\Models\ContainerItem;
use App\Models\Product;
use App\Models\ProductCategory;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Lignes d'articles d'un conteneur et leurs cartons (module 3).
 *
 * Selon le statut du conteneur (module 2) :
 *  - avant réception : toute saisie ;
 *  - réceptionné : seules les quantités reçues et endommagées et les cartons changent ;
 *  - calcul validé ou archivé : rien ne change.
 *
 * Les données sont validées avec ItemRules avant d'arriver ici.
 */
final class ItemService
{
    /** Champs modifiables quand le conteneur est réceptionné. */
    public const RECEPTION_FIELDS = [
        'quantity_received', 'quantity_damaged',
        'carton_mode', 'uniform_carton_count', 'uniform_pieces_per_carton', 'cartons',
    ];

    public static function receptionOnly(Container $container): bool
    {
        return $container->status === ContainerStatus::Received;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(Container $container, array $data): ContainerItem
    {
        $this->ensureFullEdit($container, "d'ajouter un article");
        $this->checkQuantities($data);

        return DB::transaction(function () use ($container, $data) {
            $product = $this->resolveProduct($data);
            $this->ensureNotInContainer($container, $product);

            $item = $container->items()->create([
                ...$this->itemAttributes($data),
                'product_id' => $product->id,
                'position' => (int) $container->items()->max('position') + 1,
            ]);

            $this->syncCartons($item, $data);

            return $item;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(ContainerItem $item, array $data): ContainerItem
    {
        $container = $item->container;
        $this->ensureEditable($container);

        if (self::receptionOnly($container)) {
            $data = [...$this->currentData($item), ...array_intersect_key($data, array_flip(self::RECEPTION_FIELDS))];
        }

        $this->checkQuantities($data);

        return DB::transaction(function () use ($item, $container, $data) {
            if (! self::receptionOnly($container)) {
                $product = $this->resolveProduct($data);
                $this->ensureNotInContainer($container, $product, $item);
                $item->product_id = $product->id;
            }

            $item->fill($this->itemAttributes($data))->save();
            $this->syncCartons($item, $data);

            return $item->refresh();
        });
    }

    public function delete(ContainerItem $item): void
    {
        $this->ensureFullEdit($item->container, 'de supprimer un article');

        $item->delete();
    }

    /**
     * Données actuelles d'une ligne, dans le format de saisie.
     *
     * @return array<string, mixed>
     */
    public function currentData(ContainerItem $item): array
    {
        $item->loadMissing(['product.category', 'cartons']);

        return [
            'reference' => $item->product->reference,
            'name' => $item->product->name,
            'category' => $item->product->category?->name,
            'hs_code' => $item->product->hs_code,
            'description' => $item->product->description,
            'unit_price' => $item->unit_price,
            'quantity_ordered' => $item->quantity_ordered,
            'quantity_received' => $item->quantity_received,
            'quantity_damaged' => $item->quantity_damaged,
            'weight_mode' => $item->total_weight !== null ? 'total' : 'unit',
            'weight' => $item->total_weight ?? $item->unit_weight,
            'volume_mode' => $item->total_volume !== null ? 'total' : 'unit',
            'volume' => $item->total_volume ?? $item->unit_volume,
            'carton_mode' => $item->carton_mode->value,
            'uniform_carton_count' => $item->uniform_carton_count,
            'uniform_pieces_per_carton' => $item->uniform_pieces_per_carton,
            'cartons' => $item->cartons->pluck('pieces')->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function itemAttributes(array $data): array
    {
        $uniform = ($data['carton_mode'] ?? CartonMode::Uniform->value) === CartonMode::Uniform->value;
        $weightTotal = ($data['weight_mode'] ?? 'unit') === 'total';
        $volumeTotal = ($data['volume_mode'] ?? 'unit') === 'total';

        return [
            'unit_price' => $data['unit_price'],
            'quantity_ordered' => (int) $data['quantity_ordered'],
            'quantity_received' => self::intOrNull($data['quantity_received'] ?? null),
            'quantity_damaged' => (int) ($data['quantity_damaged'] ?? 0),
            'unit_weight' => $weightTotal ? null : self::blankToNull($data['weight'] ?? null),
            'total_weight' => $weightTotal ? self::blankToNull($data['weight'] ?? null) : null,
            'unit_volume' => $volumeTotal ? null : self::blankToNull($data['volume'] ?? null),
            'total_volume' => $volumeTotal ? self::blankToNull($data['volume'] ?? null) : null,
            'carton_mode' => $uniform ? CartonMode::Uniform : CartonMode::Variable,
            'uniform_carton_count' => $uniform ? self::intOrNull($data['uniform_carton_count'] ?? null) : null,
            'uniform_pieces_per_carton' => $uniform ? self::intOrNull($data['uniform_pieces_per_carton'] ?? null) : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function syncCartons(ContainerItem $item, array $data): void
    {
        $item->cartons()->delete();

        if ($item->carton_mode === CartonMode::Variable) {
            foreach (array_values($data['cartons'] ?? []) as $i => $pieces) {
                $item->cartons()->create(['number' => $i + 1, 'pieces' => (int) $pieces]);
            }
        }

        $item->unsetRelation('cartons');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveProduct(array $data): Product
    {
        $reference = trim((string) $data['reference']);
        $category = filled($data['category'] ?? null)
            ? ProductCategory::firstOrCreate(['name' => trim($data['category'])])
            : null;

        $product = Product::withTrashed()->firstOrNew(['reference' => $reference]);
        if ($product->trashed()) {
            $product->restore();
        }

        // La fiche catalogue suit la dernière saisie (désignation, catégorie, code SH).
        $product->fill([
            'name' => trim((string) $data['name']),
            'product_category_id' => $category?->id ?? $product->product_category_id,
            'hs_code' => self::blankToNull($data['hs_code'] ?? null) ?? $product->hs_code,
            'description' => self::blankToNull($data['description'] ?? null) ?? $product->description,
        ])->save();

        return $product;
    }

    private function ensureNotInContainer(Container $container, Product $product, ?ContainerItem $except = null): void
    {
        $exists = $container->items()
            ->where('product_id', $product->id)
            ->when($except, fn ($q) => $q->whereKeyNot($except->id))
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'reference' => "L'article {$product->reference} est déjà dans ce conteneur : modifiez sa ligne.",
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function checkQuantities(array $data): void
    {
        $received = self::intOrNull($data['quantity_received'] ?? null) ?? (int) $data['quantity_ordered'];
        $damaged = (int) ($data['quantity_damaged'] ?? 0);

        if ($damaged > $received) {
            throw ValidationException::withMessages([
                'quantity_damaged' => "La quantité endommagée ({$damaged}) dépasse la quantité reçue ({$received}).",
            ]);
        }
    }

    private function ensureEditable(Container $container): void
    {
        if (! $container->isEditable()) {
            throw ValidationException::withMessages([
                'container' => "Le conteneur est verrouillé ({$container->status->label()}).",
            ]);
        }
    }

    private function ensureFullEdit(Container $container, string $action): void
    {
        $this->ensureEditable($container);

        if (self::receptionOnly($container)) {
            throw ValidationException::withMessages([
                'container' => "Le conteneur est réceptionné : impossible {$action}. Seules les quantités reçues, endommagées et les cartons se modifient.",
            ]);
        }
    }

    private static function intOrNull(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : (int) $value;
    }

    private static function blankToNull(mixed $value): mixed
    {
        return $value === '' ? null : $value;
    }
}
