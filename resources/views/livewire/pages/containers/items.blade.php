<?php

use App\Enums\CartonMode;
use App\Models\Container;
use App\Models\ContainerItem;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Services\Items\ItemImporter;
use App\Services\Items\ItemRules;
use App\Services\Items\ItemService;
use App\Support\Format;
use App\Support\Numbers;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

/*
 * Marchandises et cartons d'un conteneur (module 3).
 */
new #[Layout('layouts.app')] class extends Component
{
    use WithFileUploads;

    public Container $container;

    /** null : formulaire fermé ; 0 : nouvelle ligne ; sinon id de la ligne modifiée. */
    public ?int $editing = null;

    /** Fiche catalogue de l'article (séparée des quantités : la recherche par référence ne touche qu'elle). */
    public array $product = [];

    /** Prix, quantités, poids, volume et cartons. */
    public array $form = [];

    /** Saisie libre des cartons en mode variable : « 20, 18, 25 ». */
    public string $cartonList = '';

    public bool $importing = false;
    public $file = null;
    public ?array $preview = null;

    public function mount(Container $container): void
    {
        $this->authorize('view', $container);
        $this->container = $container;
        [$this->product, $this->form] = $this->emptyForm();
    }

    public function create(): void
    {
        $this->authorize('update', $this->container);
        $this->resetErrorBag();
        $this->importing = false;
        [$this->product, $this->form] = $this->emptyForm();
        $this->cartonList = '';
        $this->editing = 0;
    }

    public function edit(int $id, ItemService $items): void
    {
        $this->authorize('update', $this->container);
        $item = $this->container->items()->findOrFail($id);

        $this->resetErrorBag();
        $this->importing = false;
        $data = array_map(fn ($v) => is_array($v) ? $v : ($v === null ? '' : (string) $v), $items->currentData($item));
        $this->product = array_intersect_key($data, array_flip(self::PRODUCT_FIELDS));
        $this->form = array_diff_key($data, array_flip(self::PRODUCT_FIELDS));
        $this->form['unit_price'] = Format::rate($this->form['unit_price']);
        foreach (['weight', 'volume'] as $k) {
            if ($this->form[$k] !== '') {
                $this->form[$k] = Format::rate($this->form[$k]);
            }
        }
        $this->cartonList = implode(', ', $this->form['cartons']);
        $this->editing = $item->id;
    }

    public function cancel(): void
    {
        $this->editing = null;
        $this->resetErrorBag();
    }

    /** Renseigne la fiche quand la référence existe déjà au catalogue. */
    public function updatedProductReference(string $value): void
    {
        if ($this->editing !== 0) {
            return;
        }

        $product = Product::with('category')->where('reference', trim($value))->first();
        if ($product) {
            // On ne remplit que ce qui est encore vide : rien de ce qui a été tapé n'est écrasé.
            $known = ['name' => $product->name, 'category' => $product->category?->name, 'hs_code' => $product->hs_code, 'description' => $product->description];
            foreach ($known as $key => $value) {
                if (($this->product[$key] ?? '') === '' && $value !== null) {
                    $this->product[$key] = $value;
                }
            }
        }
    }

    public function save(ItemService $items): void
    {
        $this->authorize('update', $this->container);

        $data = [...$this->product, ...$this->form];
        foreach (['unit_price', 'quantity_ordered', 'quantity_received', 'quantity_damaged', 'weight', 'volume', 'uniform_carton_count', 'uniform_pieces_per_carton'] as $key) {
            $data[$key] = Numbers::normalize($data[$key] ?? null);
        }
        $data['cartons'] = $data['carton_mode'] === CartonMode::Variable->value ? ItemRules::parseCartonList($this->cartonList) : [];

        $rules = ItemRules::rules();
        if (ItemService::receptionOnly($this->container)) {
            $rules = array_intersect_key($rules, array_flip([...ItemService::RECEPTION_FIELDS, 'cartons.*']));
        }

        $validator = validator($data, $rules, [], ItemRules::attributes())
            ->after(function ($v) use ($data) {
                if ($data['carton_mode'] === CartonMode::Variable->value && $data['cartons'] === []) {
                    $v->errors()->add('cartons', 'Saisissez le nombre de pièces de chaque carton.');
                }
            });

        try {
            $validated = $validator->validate();

            if ($this->editing === 0) {
                $items->create($this->container, $validated);
                session()->flash('status', 'Article ajouté.');
            } else {
                $items->update($this->container->items()->findOrFail($this->editing), $validated);
                session()->flash('status', 'Article modifié.');
            }
        } catch (ValidationException $e) {
            throw $this->prefixed($e->errors());
        }

        $this->editing = null;
    }

    public function delete(int $id, ItemService $items): void
    {
        $this->authorize('update', $this->container);
        $items->delete($this->container->items()->findOrFail($id));
        session()->flash('status', 'Article supprimé.');
    }

    public function updatedFile(ItemImporter $importer): void
    {
        $this->authorize('update', $this->container);
        $this->preview = null;

        $this->validate(['file' => ['required', 'file', 'max:5120', 'mimes:xlsx,xls,csv,txt']], [], ['file' => 'fichier']);

        try {
            $this->preview = $importer->preview($this->container, $this->file->getRealPath());
        } catch (ValidationException $e) {
            $this->addError('file', $e->validator->errors()->first('file'));
        }
    }

    public function confirmImport(ItemImporter $importer, ItemService $items): void
    {
        $this->authorize('update', $this->container);
        abort_if($this->preview === null, 400);

        // L'aperçu est recalculé sur le fichier : on n'importe jamais des données envoyées par le navigateur.
        $preview = $importer->preview($this->container, $this->file->getRealPath());
        $count = $importer->import($this->container, $preview['rows'], $items);

        $this->reset('file', 'preview', 'importing');
        session()->flash('status', "{$count} article(s) importé(s).");
    }

    public function with(): array
    {
        $items = $this->container->items()->with(['product.category', 'cartons'])->get()
            ->each(fn (ContainerItem $i) => $i->setRelation('container', $this->container));

        return [
            'items' => $items,
            'canEdit' => auth()->user()->can('update', $this->container),
            'receptionOnly' => ItemService::receptionOnly($this->container),
            'categories' => ProductCategory::orderBy('name')->pluck('name'),
            'totals' => [
                'ordered' => $items->sum('quantity_ordered'),
                'sellable' => $items->sum(fn ($i) => $i->sellableQuantity()),
                'cartons' => $items->sum(fn ($i) => $i->cartonCount()),
                'purchase' => $items->reduce(fn ($c, $i) => $c->plus($i->purchaseXof()), \Brick\Math\BigDecimal::zero()),
            ],
            'cartonListTotal' => array_sum(array_filter(ItemRules::parseCartonList($this->cartonList), 'is_int')),
            'cartonListCount' => count(ItemRules::parseCartonList($this->cartonList)),
        ];
    }

    private const PRODUCT_FIELDS = ['reference', 'name', 'category', 'hs_code', 'description'];

    /** @return array{0: array, 1: array} */
    private function emptyForm(): array
    {
        return [[
            'reference' => '', 'name' => '', 'category' => '', 'hs_code' => '', 'description' => '',
        ], [
            'unit_price' => '', 'quantity_ordered' => '', 'quantity_received' => '', 'quantity_damaged' => '0',
            'weight_mode' => 'unit', 'weight' => '', 'volume_mode' => 'unit', 'volume' => '',
            'carton_mode' => CartonMode::Uniform->value, 'uniform_carton_count' => '', 'uniform_pieces_per_carton' => '',
            'cartons' => [],
        ]];
    }

    /** Les erreurs portent sur form.* pour s'afficher sous les bons champs. */
    private function prefixed(array $errors): ValidationException
    {
        $messages = [];
        foreach ($errors as $key => $list) {
            $target = match (true) {
                str_starts_with($key, 'cartons') => 'cartonList',
                $key === 'container' => 'container',
                in_array($key, self::PRODUCT_FIELDS, true) => "product.$key",
                default => "form.$key",
            };
            $messages[$target] = array_merge($messages[$target] ?? [], (array) $list);
        }

        return ValidationException::withMessages($messages);
    }
}; ?>

<x-slot name="header">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex items-center gap-3">
            <a href="{{ route('containers.show', $container) }}" wire:navigate class="text-gray-500 hover:text-gray-700">← {{ $container->internal_reference }}</a>
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">Marchandises</h2>
            <x-status-badge :status="$container->status" />
        </div>
    </div>
</x-slot>

<div class="py-10">
    <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
        {{-- Les actions restent dans le composant : l'en-tête de page est hors de Livewire. --}}
        @if ($canEdit && ! $receptionOnly)
            <div class="flex justify-end gap-2">
                <x-secondary-button wire:click="$set('importing', true)">Importer depuis Excel</x-secondary-button>
                <x-primary-button type="button" wire:click="create">Ajouter un article</x-primary-button>
            </div>
        @endif

        @if (session('status'))
            <div class="rounded-md bg-green-50 px-4 py-3 text-sm text-green-800">{{ session('status') }}</div>
        @endif
        @error('container')
            <div class="rounded-md bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</div>
        @enderror
        @if ($receptionOnly && $canEdit)
            <div class="rounded-md bg-amber-50 px-4 py-3 text-sm text-amber-800">
                Conteneur réceptionné : seules les quantités reçues et endommagées et les cartons se modifient.
            </div>
        @elseif (! $container->isEditable())
            <div class="rounded-md bg-slate-100 px-4 py-3 text-sm text-slate-700">
                {{ $container->status->label() }} : les marchandises sont en lecture seule.
            </div>
        @endif

        {{-- Import Excel --}}
        @if ($importing)
            <div class="bg-white shadow-sm sm:rounded-lg p-6 space-y-4">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h3 class="font-medium text-gray-900">Importer depuis Excel</h3>
                        <p class="text-sm text-gray-600">
                            Une ligne par article. Colonnes obligatoires : Référence, Désignation, Prix unitaire, Quantité commandée.
                            Pour des cartons de contenances différentes, écrivez les pièces séparées par « ; » (ex. 20;18;25).
                        </p>
                    </div>
                    <a href="{{ route('containers.items-template') }}" class="text-sm text-indigo-600 hover:text-indigo-800">Télécharger le modèle</a>
                </div>

                <input type="file" wire:model="file" accept=".xlsx,.xls,.csv" class="block text-sm" />
                <div wire:loading wire:target="file" class="text-sm text-gray-500">Lecture du fichier…</div>
                <x-input-error :messages="$errors->get('file')" />

                @if ($preview)
                    <p class="text-sm">
                        <span class="text-green-700 font-medium">{{ $preview['valid'] }} ligne(s) valide(s)</span>
                        @if ($preview['invalid'])
                            · <span class="text-red-700 font-medium">{{ $preview['invalid'] }} ligne(s) en erreur, qui ne seront pas importées</span>
                        @endif
                    </p>
                    <div class="overflow-x-auto max-h-96 border border-gray-200 rounded-md">
                        <table class="min-w-full text-sm">
                            <thead class="bg-gray-50 text-left text-gray-600 sticky top-0">
                                <tr>
                                    <th class="px-3 py-2">Ligne</th><th class="px-3 py-2">Référence</th><th class="px-3 py-2">Désignation</th>
                                    <th class="px-3 py-2 text-right">Prix</th><th class="px-3 py-2 text-right">Cmd</th><th class="px-3 py-2 text-right">Reçue</th>
                                    <th class="px-3 py-2 text-right">Endo.</th><th class="px-3 py-2">Cartons</th><th class="px-3 py-2">Contrôle</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                @foreach ($preview['rows'] as $row)
                                    @php $d = $row['data']; @endphp
                                    <tr class="{{ $row['errors'] ? 'bg-red-50' : '' }}">
                                        <td class="px-3 py-2 text-gray-500">{{ $row['line'] }}</td>
                                        <td class="px-3 py-2">{{ $d['reference'] }} @if ($row['new_product'] && ! $row['errors'])<span class="text-xs text-indigo-600">nouveau</span>@endif</td>
                                        <td class="px-3 py-2">{{ $d['name'] }}</td>
                                        <td class="px-3 py-2 text-right tabular-nums">{{ is_numeric($d['unit_price']) ? Format::rate($d['unit_price']) : $d['unit_price'] }}</td>
                                        <td class="px-3 py-2 text-right tabular-nums">{{ $d['quantity_ordered'] }}</td>
                                        <td class="px-3 py-2 text-right tabular-nums">{{ $d['quantity_received'] ?? '—' }}</td>
                                        <td class="px-3 py-2 text-right tabular-nums">{{ $d['quantity_damaged'] }}</td>
                                        <td class="px-3 py-2">
                                            @if ($d['carton_mode'] === 'variable')
                                                {{ count($d['cartons']) }} : {{ implode(', ', $d['cartons']) }}
                                            @elseif ($d['uniform_carton_count'])
                                                {{ $d['uniform_carton_count'] }} × {{ $d['uniform_pieces_per_carton'] }}
                                            @else
                                                —
                                            @endif
                                        </td>
                                        <td class="px-3 py-2">
                                            @foreach ($row['errors'] as $e)<div class="text-red-700">{{ $e }}</div>@endforeach
                                            @foreach ($row['warnings'] as $w)<div class="text-amber-700">{{ $w }}</div>@endforeach
                                            @if (! $row['errors'] && ! $row['warnings'])<span class="text-green-700">OK</span>@endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

                <div class="flex justify-end gap-3">
                    <x-secondary-button wire:click="$set('importing', false)">Annuler</x-secondary-button>
                    @if ($preview && $preview['valid'] > 0)
                        <x-primary-button wire:click="confirmImport">Confirmer l'import de {{ $preview['valid'] }} article(s)</x-primary-button>
                    @endif
                </div>
            </div>
        @endif

        {{-- Formulaire d'article --}}
        @if ($editing !== null)
            <form wire:submit="save" class="bg-white shadow-sm sm:rounded-lg p-6 space-y-6">
                <h3 class="font-medium text-gray-900">{{ $editing === 0 ? 'Nouvel article' : 'Modifier l’article' }}</h3>

                <fieldset @disabled($receptionOnly) class="grid grid-cols-1 gap-4 sm:grid-cols-4 disabled:opacity-60">
                    <div>
                        <x-input-label for="reference" value="Référence *" />
                        <x-text-input wire:model.blur="product.reference" id="reference" class="block mt-1 w-full" />
                        <x-input-error :messages="$errors->get('product.reference')" class="mt-2" />
                    </div>
                    <div class="sm:col-span-2">
                        <x-input-label for="name" value="Désignation *" />
                        <x-text-input wire:model="product.name" id="name" class="block mt-1 w-full" />
                        <x-input-error :messages="$errors->get('product.name')" class="mt-2" />
                    </div>
                    <div>
                        <x-input-label for="category" value="Catégorie" />
                        <x-text-input wire:model="product.category" id="category" list="categories" class="block mt-1 w-full" />
                        <datalist id="categories">@foreach ($categories as $c)<option value="{{ $c }}"></option>@endforeach</datalist>
                    </div>
                    <div>
                        <x-input-label for="hs_code" value="Code SH" />
                        <x-text-input wire:model="product.hs_code" id="hs_code" class="block mt-1 w-full" />
                        <x-input-error :messages="$errors->get('product.hs_code')" class="mt-2" />
                    </div>
                    <div>
                        <x-input-label for="unit_price" :value="'Prix unitaire ('.$container->currency.') *'" />
                        <x-text-input wire:model="form.unit_price" id="unit_price" inputmode="decimal" class="block mt-1 w-full tabular-nums" />
                        <x-input-error :messages="$errors->get('form.unit_price')" class="mt-2" />
                    </div>
                    <div>
                        <x-input-label for="quantity_ordered" value="Quantité commandée *" />
                        <x-text-input wire:model="form.quantity_ordered" id="quantity_ordered" inputmode="numeric" class="block mt-1 w-full tabular-nums" />
                        <x-input-error :messages="$errors->get('form.quantity_ordered')" class="mt-2" />
                    </div>
                    <div class="sm:col-span-1"></div>
                    <div>
                        <x-input-label for="weight" value="Poids (kg)" />
                        <div class="flex gap-2 mt-1">
                            <x-text-input wire:model="form.weight" id="weight" inputmode="decimal" class="block w-full tabular-nums" />
                            <select wire:model="form.weight_mode" class="border-gray-300 rounded-md shadow-sm text-sm">
                                <option value="unit">par pièce</option><option value="total">total</option>
                            </select>
                        </div>
                        <x-input-error :messages="$errors->get('form.weight')" class="mt-2" />
                    </div>
                    <div>
                        <x-input-label for="volume" value="Volume (m³)" />
                        <div class="flex gap-2 mt-1">
                            <x-text-input wire:model="form.volume" id="volume" inputmode="decimal" class="block w-full tabular-nums" />
                            <select wire:model="form.volume_mode" class="border-gray-300 rounded-md shadow-sm text-sm">
                                <option value="unit">par pièce</option><option value="total">total</option>
                            </select>
                        </div>
                        <x-input-error :messages="$errors->get('form.volume')" class="mt-2" />
                    </div>
                </fieldset>

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-4 border-t border-gray-100 pt-6">
                    <h4 class="sm:col-span-4 text-sm font-medium text-gray-900">Réception</h4>
                    <div>
                        <x-input-label for="quantity_received" value="Quantité reçue" />
                        <x-text-input wire:model="form.quantity_received" id="quantity_received" inputmode="numeric" placeholder="= commandée" class="block mt-1 w-full tabular-nums" />
                        <x-input-error :messages="$errors->get('form.quantity_received')" class="mt-2" />
                    </div>
                    <div>
                        <x-input-label for="quantity_damaged" value="Quantité endommagée" />
                        <x-text-input wire:model="form.quantity_damaged" id="quantity_damaged" inputmode="numeric" class="block mt-1 w-full tabular-nums" />
                        <x-input-error :messages="$errors->get('form.quantity_damaged')" class="mt-2" />
                    </div>
                </div>

                <div class="space-y-4 border-t border-gray-100 pt-6">
                    <h4 class="text-sm font-medium text-gray-900">Cartons</h4>
                    <div class="flex gap-6 text-sm">
                        <label class="inline-flex items-center gap-2">
                            <input type="radio" wire:model.live="form.carton_mode" value="uniform" class="text-indigo-600"> Quantité identique
                        </label>
                        <label class="inline-flex items-center gap-2">
                            <input type="radio" wire:model.live="form.carton_mode" value="variable" class="text-indigo-600"> Quantité variable
                        </label>
                    </div>

                    @if ($form['carton_mode'] === 'uniform')
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-4 items-end">
                            <div>
                                <x-input-label for="uniform_carton_count" value="Nombre de cartons" />
                                <x-text-input wire:model.live.debounce.300ms="form.uniform_carton_count" id="uniform_carton_count" inputmode="numeric" class="block mt-1 w-full tabular-nums" />
                                <x-input-error :messages="$errors->get('form.uniform_carton_count')" class="mt-2" />
                            </div>
                            <div>
                                <x-input-label for="uniform_pieces_per_carton" value="Pièces par carton" />
                                <x-text-input wire:model.live.debounce.300ms="form.uniform_pieces_per_carton" id="uniform_pieces_per_carton" inputmode="numeric" class="block mt-1 w-full tabular-nums" />
                                <x-input-error :messages="$errors->get('form.uniform_pieces_per_carton')" class="mt-2" />
                            </div>
                            <p class="sm:col-span-2 text-sm text-gray-600 tabular-nums">
                                @if (is_numeric($form['uniform_carton_count']) && is_numeric($form['uniform_pieces_per_carton']))
                                    = {{ Format::number((int) $form['uniform_carton_count'] * (int) $form['uniform_pieces_per_carton']) }} pièces
                                @endif
                            </p>
                        </div>
                    @else
                        <div>
                            <x-input-label for="cartonList" value="Pièces de chaque carton, dans l'ordre (séparées par des virgules ou des retours à la ligne)" />
                            <textarea wire:model.live.debounce.300ms="cartonList" id="cartonList" rows="3" placeholder="20, 18, 25, 15, 22" class="block mt-1 w-full border-gray-300 rounded-md shadow-sm font-mono text-sm"></textarea>
                            <p class="mt-1 text-sm text-gray-600 tabular-nums">{{ $cartonListCount }} carton(s), {{ Format::number($cartonListTotal) }} pièces</p>
                            <x-input-error :messages="$errors->get('cartonList')" class="mt-2" />
                        </div>
                    @endif
                </div>

                <div class="flex justify-end gap-3">
                    <x-secondary-button wire:click="cancel">Annuler</x-secondary-button>
                    <x-primary-button>Enregistrer</x-primary-button>
                </div>
            </form>
        @endif

        {{-- Liste des articles --}}
        <div class="bg-white shadow-sm sm:rounded-lg overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 text-sm">
                <thead class="bg-gray-50 text-left text-gray-600">
                    <tr>
                        <th class="px-3 py-3 font-medium">Référence</th>
                        <th class="px-3 py-3 font-medium">Désignation</th>
                        <th class="px-3 py-3 font-medium text-right">Prix ({{ $container->currency }})</th>
                        <th class="px-3 py-3 font-medium text-right">Cmd</th>
                        <th class="px-3 py-3 font-medium text-right">Reçue</th>
                        <th class="px-3 py-3 font-medium text-right">Endo.</th>
                        <th class="px-3 py-3 font-medium text-right">Vendable</th>
                        <th class="px-3 py-3 font-medium">Cartons</th>
                        <th class="px-3 py-3 font-medium text-right">Achat (XOF)</th>
                        <th class="px-3 py-3"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse ($items as $item)
                        @php $gap = $item->cartonCount() > 0 ? $item->cartonDiscrepancy() : 0; @endphp
                        <tr wire:key="item-{{ $item->id }}">
                            <td class="px-3 py-2 font-mono">{{ $item->product->reference }}</td>
                            <td class="px-3 py-2">
                                {{ $item->product->name }}
                                @if ($item->product->category)<div class="text-xs text-gray-500">{{ $item->product->category->name }}</div>@endif
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ Format::rate($item->unit_price) }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ Format::number($item->quantity_ordered) }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ $item->quantity_received === null ? '—' : Format::number($item->quantity_received) }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ $item->quantity_damaged ? Format::number($item->quantity_damaged) : '' }}</td>
                            <td class="px-3 py-2 text-right tabular-nums font-medium">{{ Format::number($item->sellableQuantity()) }}</td>
                            <td class="px-3 py-2">
                                @if ($item->carton_mode === CartonMode::Uniform)
                                    {{ $item->uniform_carton_count ? $item->uniform_carton_count.' × '.$item->uniform_pieces_per_carton : '—' }}
                                @else
                                    <span title="{{ $item->cartons->pluck('pieces')->implode(', ') }}">{{ $item->cartons->count() }} cartons variables</span>
                                @endif
                                @if ($gap !== 0)
                                    <div class="text-xs text-red-700">Écart : {{ $gap > 0 ? '+' : '' }}{{ Format::number($gap) }} pièce(s) / reçue</div>
                                @endif
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ Format::xof($item->purchaseXof()) }}</td>
                            <td class="px-3 py-2 text-right whitespace-nowrap">
                                @if ($canEdit)
                                    <button wire:click="edit({{ $item->id }})" class="text-indigo-600 hover:text-indigo-800">Modifier</button>
                                    @unless ($receptionOnly)
                                        <button wire:click="delete({{ $item->id }})" wire:confirm="Supprimer cet article du conteneur ?" class="ms-3 text-red-600 hover:text-red-800">Supprimer</button>
                                    @endunless
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="10" class="px-4 py-8 text-center text-gray-500">Aucun article. Ajoutez-en un ou importez un fichier Excel.</td></tr>
                    @endforelse
                </tbody>
                @if ($items->isNotEmpty())
                    <tfoot class="bg-gray-50 font-medium">
                        <tr>
                            <td class="px-3 py-3" colspan="3">{{ $items->count() }} article(s)</td>
                            <td class="px-3 py-3 text-right tabular-nums">{{ Format::number($totals['ordered']) }}</td>
                            <td colspan="2"></td>
                            <td class="px-3 py-3 text-right tabular-nums">{{ Format::number($totals['sellable']) }}</td>
                            <td class="px-3 py-3 tabular-nums">{{ Format::number($totals['cartons']) }} cartons</td>
                            <td class="px-3 py-3 text-right tabular-nums">{{ Format::xof($totals['purchase']) }}</td>
                            <td></td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>
    </div>
</div>
