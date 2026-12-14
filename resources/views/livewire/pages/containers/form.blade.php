<?php

use App\Models\Container;
use App\Models\Supplier;
use App\Services\Containers\ContainerRules;
use App\Services\Containers\ContainerService;
use App\Support\Countries;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/*
 * Fiche conteneur : création et modification (module 2).
 */
new #[Layout('layouts.app')] class extends Component
{
    public ?Container $container = null;

    public string $number = '';
    public string $internal_reference = '';
    public ?string $supplier_id = null;
    public ?string $origin_country = null;
    public ?string $ordered_at = null;
    public ?string $arrived_at = null;
    public ?string $received_at = null;
    public string $currency = 'XOF';
    public ?string $exchange_rate = '1';
    public ?string $exchange_rate_date = null;
    public ?string $notes = null;

    // Création rapide d'un fournisseur.
    public bool $addingSupplier = false;
    public string $supplier_name = '';
    public ?string $supplier_country = null;

    public function mount(?Container $container = null): void
    {
        if ($container?->exists) {
            $this->authorize('update', $container);
            $this->container = $container;
            $this->fill([
                'number' => $container->number,
                'internal_reference' => $container->internal_reference,
                'supplier_id' => $container->supplier_id ? (string) $container->supplier_id : null,
                'origin_country' => $container->origin_country,
                'ordered_at' => $container->ordered_at?->toDateString(),
                'arrived_at' => $container->arrived_at?->toDateString(),
                'received_at' => $container->received_at?->toDateString(),
                'currency' => $container->currency,
                'exchange_rate' => rtrim(rtrim($container->exchange_rate, '0'), '.'),
                'exchange_rate_date' => $container->exchange_rate_date?->toDateString(),
                'notes' => $container->notes,
            ]);
        } else {
            $this->authorize('create', Container::class);
            $this->container = null;
            $this->internal_reference = $this->suggestReference();
        }
    }

    public function updatedCurrency(string $value): void
    {
        if ($value === 'XOF') {
            $this->exchange_rate = '1';
            $this->exchange_rate_date = null;
        } elseif ($this->exchange_rate === '1') {
            $this->exchange_rate = null;
        }
    }

    public function updatedSupplierId(?string $value): void
    {
        // Le pays du fournisseur sert de pays d'origine par défaut.
        if ($value && ! $this->origin_country) {
            $this->origin_country = Supplier::find($value)?->country;
        }
    }

    public function saveSupplier(): void
    {
        $this->authorize('create', Container::class);

        $data = $this->validate([
            'supplier_name' => ['required', 'string', 'max:255', Rule::unique('suppliers', 'name')->whereNull('deleted_at')],
            'supplier_country' => ['nullable', Rule::in(Countries::codes())],
        ], [], ['supplier_name' => 'nom du fournisseur', 'supplier_country' => 'pays du fournisseur']);

        $supplier = Supplier::create(['name' => $data['supplier_name'], 'country' => $data['supplier_country']]);

        $this->supplier_id = (string) $supplier->id;
        $this->origin_country ??= $supplier->country;
        $this->addingSupplier = false;
        $this->supplier_name = '';
        $this->supplier_country = null;
    }

    public function save(ContainerService $service): void
    {
        // Saisie à la française : « 655,957 » ou « 1 000,5 ».
        if ($this->exchange_rate !== null) {
            $this->exchange_rate = str_replace([' ', "\u{202F}", "\u{A0}", ','], ['', '', '', '.'], trim($this->exchange_rate));
        }

        $data = $this->validate(
            ContainerRules::rules($this->container?->id),
            [],
            ContainerRules::attributes(),
        );

        if ($this->container) {
            $this->authorize('update', $this->container);
            $container = $service->update($this->container, $data);
            session()->flash('status', 'Conteneur modifié.');
        } else {
            $this->authorize('create', Container::class);
            $container = $service->create(auth()->user(), $data);
            session()->flash('status', 'Conteneur créé.');
        }

        $this->redirectRoute('containers.show', $container, navigate: true);
    }

    public function with(): array
    {
        return [
            'suppliers' => Supplier::orderBy('name')->get(['id', 'name']),
            'countries' => Countries::all(),
            'currencies' => ContainerRules::currencies(),
        ];
    }

    private function suggestReference(): string
    {
        $prefix = 'CONT-'.now()->format('Y').'-';
        $last = Container::withTrashed()->where('internal_reference', 'like', $prefix.'%')
            ->pluck('internal_reference')
            ->map(fn ($r) => (int) substr($r, strlen($prefix)))
            ->max() ?? 0;

        return $prefix.str_pad((string) ($last + 1), 3, '0', STR_PAD_LEFT);
    }
}; ?>

<x-slot name="header">
    <h2 class="font-semibold text-xl text-gray-800 leading-tight">
        {{ $container ? 'Modifier le conteneur '.$container->internal_reference : 'Nouveau conteneur' }}
    </h2>
</x-slot>

<div class="py-10">
    <div class="max-w-4xl mx-auto sm:px-6 lg:px-8">
        <form wire:submit="save" class="bg-white shadow-sm sm:rounded-lg p-6 space-y-8">
            <section class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <h3 class="sm:col-span-2 font-medium text-gray-900">Identification</h3>

                <div>
                    <x-input-label for="number" value="Numéro du conteneur *" />
                    <x-text-input wire:model="number" id="number" class="block mt-1 w-full font-mono uppercase" placeholder="MSKU1234567" required />
                    <x-input-error :messages="$errors->get('number')" class="mt-2" />
                </div>
                <div>
                    <x-input-label for="internal_reference" value="Référence interne *" />
                    <x-text-input wire:model="internal_reference" id="internal_reference" class="block mt-1 w-full" required />
                    <x-input-error :messages="$errors->get('internal_reference')" class="mt-2" />
                </div>

                <div>
                    <x-input-label for="supplier_id" value="Fournisseur" />
                    <div class="flex gap-2 mt-1">
                        <select wire:model.live="supplier_id" id="supplier_id" class="block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                            <option value="">—</option>
                            @foreach ($suppliers as $supplier)
                                <option value="{{ $supplier->id }}">{{ $supplier->name }}</option>
                            @endforeach
                        </select>
                        <x-secondary-button wire:click="$toggle('addingSupplier')" title="Nouveau fournisseur">+</x-secondary-button>
                    </div>
                    <x-input-error :messages="$errors->get('supplier_id')" class="mt-2" />
                </div>
                <div>
                    <x-input-label for="origin_country" value="Pays d'origine" />
                    <select wire:model="origin_country" id="origin_country" class="block mt-1 w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                        <option value="">—</option>
                        @foreach ($countries as $code => $name)
                            <option value="{{ $code }}">{{ $name }}</option>
                        @endforeach
                    </select>
                    <x-input-error :messages="$errors->get('origin_country')" class="mt-2" />
                </div>

                @if ($addingSupplier)
                    <div class="sm:col-span-2 rounded-md border border-gray-200 bg-gray-50 p-4 grid grid-cols-1 gap-3 sm:grid-cols-3 sm:items-end">
                        <div>
                            <x-input-label for="supplier_name" value="Nom du nouveau fournisseur" />
                            <x-text-input wire:model="supplier_name" id="supplier_name" class="block mt-1 w-full" />
                            <x-input-error :messages="$errors->get('supplier_name')" class="mt-2" />
                        </div>
                        <div>
                            <x-input-label for="supplier_country" value="Pays" />
                            <select wire:model="supplier_country" id="supplier_country" class="block mt-1 w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                                <option value="">—</option>
                                @foreach ($countries as $code => $name)
                                    <option value="{{ $code }}">{{ $name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <x-secondary-button wire:click="saveSupplier">Ajouter le fournisseur</x-secondary-button>
                        </div>
                    </div>
                @endif
            </section>

            <section class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                <h3 class="sm:col-span-3 font-medium text-gray-900">Dates</h3>
                <div>
                    <x-input-label for="ordered_at" value="Commande" />
                    <x-text-input wire:model="ordered_at" id="ordered_at" type="date" class="block mt-1 w-full" />
                    <x-input-error :messages="$errors->get('ordered_at')" class="mt-2" />
                </div>
                <div>
                    <x-input-label for="arrived_at" value="Arrivée" />
                    <x-text-input wire:model="arrived_at" id="arrived_at" type="date" class="block mt-1 w-full" />
                    <x-input-error :messages="$errors->get('arrived_at')" class="mt-2" />
                </div>
                <div>
                    <x-input-label for="received_at" value="Réception" />
                    <x-text-input wire:model="received_at" id="received_at" type="date" class="block mt-1 w-full" />
                    <x-input-error :messages="$errors->get('received_at')" class="mt-2" />
                </div>
            </section>

            <section class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                <div class="sm:col-span-3">
                    <h3 class="font-medium text-gray-900">Devise de la facture fournisseur</h3>
                    <p class="text-sm text-gray-500">Le taux convertit les prix d'achat des articles en francs CFA : 1 unité de devise = taux × 1 F.</p>
                </div>
                <div>
                    <x-input-label for="currency" value="Devise d'achat *" />
                    <select wire:model.live="currency" id="currency" class="block mt-1 w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                        @foreach ($currencies as $code)
                            <option value="{{ $code }}">{{ $code }}</option>
                        @endforeach
                    </select>
                    <x-input-error :messages="$errors->get('currency')" class="mt-2" />
                </div>
                @if ($currency !== 'XOF')
                    <div>
                        <x-input-label for="exchange_rate" :value="'Taux : 1 '.$currency.' = ? F *'" />
                        <x-text-input wire:model="exchange_rate" id="exchange_rate" inputmode="decimal" class="block mt-1 w-full tabular-nums" placeholder="655,957" />
                        <x-input-error :messages="$errors->get('exchange_rate')" class="mt-2" />
                    </div>
                    <div>
                        <x-input-label for="exchange_rate_date" value="Date du taux" />
                        <x-text-input wire:model="exchange_rate_date" id="exchange_rate_date" type="date" class="block mt-1 w-full" />
                        <x-input-error :messages="$errors->get('exchange_rate_date')" class="mt-2" />
                    </div>
                @endif
            </section>

            <section>
                <x-input-label for="notes" value="Observations" />
                <textarea wire:model="notes" id="notes" rows="3" class="block mt-1 w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500"></textarea>
                <x-input-error :messages="$errors->get('notes')" class="mt-2" />
            </section>

            <div class="flex justify-end gap-3">
                <a href="{{ $container ? route('containers.show', $container) : route('containers.index') }}" wire:navigate
                   class="inline-flex items-center px-4 py-2 bg-white border border-gray-300 rounded-md font-semibold text-xs text-gray-700 uppercase tracking-widest shadow-sm hover:bg-gray-50">
                    Annuler
                </a>
                <x-primary-button>Enregistrer</x-primary-button>
            </div>
        </form>
    </div>
</div>
