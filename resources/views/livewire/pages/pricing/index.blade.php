<?php

use App\Domain\Pricing\PriceCalculator;
use App\Enums\Permission;
use App\Models\PricingRule;
use App\Models\PricingTier;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Services\Pricing\PriceGrid;
use App\Services\Pricing\PricingService;
use App\Support\Format;
use App\Support\Numbers;
use Brick\Math\BigDecimal;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/*
 * Paramètres de tarification (module 6) : niveaux de clientèle et leurs seuils,
 * marges par défaut, marges par catégorie et par article, arrondi commercial.
 */
new #[Layout('layouts.app')] class extends Component
{
    /** @var array<int, array{name: string, threshold_unit: string, min_quantity: string, max_quantity: string, default_margin: string}> */
    public array $tiers = [];

    public string $rounding_step = '';
    public bool $rounding_upward = true;

    /** Nouvelle marge spécifique. */
    public array $rule = ['tier' => '', 'target' => '', 'margin' => ''];

    public function mount(PriceGrid $grid): void
    {
        $this->loadTiers();
        $r = $grid->rounding();
        $this->rounding_step = (string) ($r['step'] ?? '');
        $this->rounding_upward = $r['upward'];
    }

    private function loadTiers(): void
    {
        $this->tiers = PricingTier::orderBy('position')->get()->mapWithKeys(fn ($t) => [$t->id => [
            'name' => $t->name,
            'threshold_unit' => $t->threshold_unit,
            'min_quantity' => (string) $t->min_quantity,
            'max_quantity' => (string) ($t->max_quantity ?? ''),
            'default_margin' => Format::number(BigDecimal::of($t->default_margin)->multipliedBy(100), 2),
        ]])->all();
    }

    private function authorizeManage(): void
    {
        abort_unless(auth()->user()->can(Permission::ManagePricing->value), 403);
    }

    public function saveTiers(PricingService $service): void
    {
        $this->authorizeManage();
        $this->validate([
            'tiers.*.name' => ['required', 'string', 'max:60'],
            'tiers.*.threshold_unit' => ['required', 'in:carton,piece'],
            'tiers.*.min_quantity' => ['required', 'integer', 'min:1'],
            'tiers.*.max_quantity' => ['nullable', 'integer', 'min:1'],
            'tiers.*.default_margin' => ['required'],
        ], [], ['tiers.*.name' => 'nom', 'tiers.*.min_quantity' => 'minimum', 'tiers.*.max_quantity' => 'maximum', 'tiers.*.default_margin' => 'marge']);

        foreach ($this->tiers as $id => $data) {
            $margin = Numbers::percentToFraction($data['default_margin']);
            if (! is_string($margin)) {
                $this->addError("tiers.$id.default_margin", 'Marge illisible.');

                return;
            }
            try {
                $service->updateTier(PricingTier::findOrFail($id), [
                    'name' => trim($data['name']),
                    'threshold_unit' => $data['threshold_unit'],
                    'min_quantity' => (int) $data['min_quantity'],
                    'max_quantity' => $data['max_quantity'] === '' ? null : (int) $data['max_quantity'],
                    'default_margin' => $margin,
                ]);
            } catch (ValidationException $e) {
                foreach ($e->errors() as $key => $messages) {
                    $this->addError("tiers.$id.$key", $messages[0]);
                }

                return;
            }
        }

        $this->loadTiers();
        session()->flash('status', 'Niveaux de clientèle enregistrés.');
    }

    public function saveRounding(PricingService $service): void
    {
        $this->authorizeManage();
        $this->validate(['rounding_step' => ['nullable', 'in:'.implode(',', PriceCalculator::ALLOWED_STEPS)]]);

        $service->setRounding($this->rounding_step === '' ? null : (int) $this->rounding_step, $this->rounding_upward);
        session()->flash('status', 'Arrondi enregistré.');
    }

    public function addRule(PricingService $service): void
    {
        $this->authorizeManage();
        $this->validate([
            'rule.tier' => ['required', 'exists:pricing_tiers,id'],
            'rule.target' => ['required', 'regex:/^(c|p):\d+$/'],
            'rule.margin' => ['required'],
        ], [], ['rule.tier' => 'niveau', 'rule.target' => 'catégorie ou article', 'rule.margin' => 'marge']);

        $margin = Numbers::percentToFraction($this->rule['margin']);
        if (! is_string($margin)) {
            $this->addError('rule.margin', 'Marge illisible.');

            return;
        }
        [$kind, $id] = explode(':', $this->rule['target']);

        try {
            $service->setRule(PricingTier::findOrFail($this->rule['tier']), $kind === 'p' ? (int) $id : null, $kind === 'c' ? (int) $id : null, $margin);
        } catch (ValidationException $e) {
            $this->addError('rule.margin', $e->errors()['margin'][0] ?? 'Marge refusée.');

            return;
        }

        $this->rule = ['tier' => $this->rule['tier'], 'target' => '', 'margin' => ''];
        session()->flash('status', 'Marge spécifique enregistrée.');
    }

    public function deleteRule(int $id): void
    {
        $this->authorizeManage();
        PricingRule::findOrFail($id)->delete();
    }

    public function with(): array
    {
        return [
            'canManage' => auth()->user()->can(Permission::ManagePricing->value),
            'tierModels' => PricingTier::orderBy('position')->get(),
            'rules' => PricingRule::with(['tier', 'category', 'product'])->get()
                ->sortBy(fn ($r) => [$r->tier->position, $r->product_id ? 1 : 0, $r->category?->name ?? $r->product?->name]),
            'categories' => ProductCategory::orderBy('name')->get(),
            'products' => Product::orderBy('name')->get(),
            'steps' => PriceCalculator::ALLOWED_STEPS,
        ];
    }
}; ?>

<x-slot name="header">
    <h2 class="font-semibold text-xl text-gray-800 leading-tight">Tarification</h2>
</x-slot>

<div class="py-10">
    <div class="max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-6">
        @if (session('status'))
            <div class="rounded-md bg-green-50 px-4 py-3 text-sm text-green-800">{{ session('status') }}</div>
        @endif

        <p class="text-sm text-gray-600">
            Marge sur coût = (prix − coût) ÷ coût. La marge appliquée à un article est, dans l'ordre :
            sa marge propre, sinon celle de sa catégorie, sinon la marge par défaut du niveau.
        </p>

        {{-- Niveaux --}}
        <form wire:submit="saveTiers" class="bg-white shadow-sm sm:rounded-lg">
            <div class="px-6 py-4 border-b border-gray-100">
                <h3 class="font-medium text-gray-900">Niveaux de clientèle</h3>
                <p class="text-xs text-gray-500">Les seuils sont indicatifs : ils décrivent à qui s'applique chaque prix.</p>
            </div>
            <table class="min-w-full text-sm">
                <thead class="bg-gray-50 text-left text-gray-600">
                    <tr>
                        <th class="px-4 py-2 font-medium">Niveau</th>
                        <th class="px-4 py-2 font-medium">Unité du seuil</th>
                        <th class="px-4 py-2 font-medium">À partir de</th>
                        <th class="px-4 py-2 font-medium">Jusqu'à</th>
                        <th class="px-4 py-2 font-medium">Marge par défaut</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach ($tiers as $id => $tier)
                        <tr wire:key="tier-{{ $id }}">
                            <td class="px-4 py-2">
                                <x-text-input wire:model="tiers.{{ $id }}.name" class="w-44" :disabled="! $canManage" />
                                <x-input-error :messages="$errors->get('tiers.'.$id.'.name')" />
                            </td>
                            <td class="px-4 py-2">
                                <select wire:model="tiers.{{ $id }}.threshold_unit" class="border-gray-300 rounded-md shadow-sm" @disabled(! $canManage)>
                                    <option value="carton">cartons</option>
                                    <option value="piece">pièces</option>
                                </select>
                            </td>
                            <td class="px-4 py-2">
                                <x-text-input wire:model="tiers.{{ $id }}.min_quantity" class="w-20 text-right" :disabled="! $canManage" />
                                <x-input-error :messages="$errors->get('tiers.'.$id.'.min_quantity')" />
                            </td>
                            <td class="px-4 py-2">
                                <x-text-input wire:model="tiers.{{ $id }}.max_quantity" class="w-20 text-right" placeholder="∞" :disabled="! $canManage" />
                                <x-input-error :messages="$errors->get('tiers.'.$id.'.max_quantity')" />
                            </td>
                            <td class="px-4 py-2">
                                <div class="flex items-center gap-1">
                                    <x-text-input wire:model="tiers.{{ $id }}.default_margin" class="w-24 text-right" :disabled="! $canManage" />
                                    <span class="text-gray-500">%</span>
                                </div>
                                <x-input-error :messages="$errors->get('tiers.'.$id.'.default_margin')" />
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            @if ($canManage)
                <div class="px-6 py-3 border-t border-gray-100 flex justify-end">
                    <x-primary-button>Enregistrer les niveaux</x-primary-button>
                </div>
            @endif
        </form>

        {{-- Arrondi --}}
        <form wire:submit="saveRounding" class="bg-white shadow-sm sm:rounded-lg p-6 space-y-3">
            <h3 class="font-medium text-gray-900">Arrondi commercial</h3>
            <p class="text-sm text-gray-600">Le prix théorique est toujours conservé ; le prix arrondi est proposé à côté et sert de prix de vente.</p>
            <div class="flex flex-wrap items-end gap-4">
                <div>
                    <x-input-label for="rounding_step" value="Arrondir à" />
                    <select wire:model="rounding_step" id="rounding_step" class="mt-1 border-gray-300 rounded-md shadow-sm" @disabled(! $canManage)>
                        <option value="">pas d'arrondi</option>
                        @foreach ($steps as $s)
                            <option value="{{ $s }}">{{ $s }} F près</option>
                        @endforeach
                    </select>
                </div>
                <label class="flex items-center gap-2 text-sm text-gray-700 pb-2">
                    <input type="checkbox" wire:model="rounding_upward" class="rounded border-gray-300" @disabled(! $canManage)>
                    toujours vers le haut (sinon au plus proche)
                </label>
                @if ($canManage)
                    <x-primary-button>Enregistrer</x-primary-button>
                @endif
            </div>
            <x-input-error :messages="$errors->get('rounding_step')" />
        </form>

        {{-- Marges spécifiques --}}
        <div class="bg-white shadow-sm sm:rounded-lg">
            <div class="px-6 py-4 border-b border-gray-100">
                <h3 class="font-medium text-gray-900">Marges par catégorie et par article</h3>
            </div>
            @if ($canManage)
                <form wire:submit="addRule" class="px-6 py-4 flex flex-wrap items-start gap-3 border-b border-gray-100">
                    <div>
                        <select wire:model="rule.tier" class="border-gray-300 rounded-md shadow-sm" aria-label="Niveau">
                            <option value="">Niveau…</option>
                            @foreach ($tierModels as $t)<option value="{{ $t->id }}">{{ $t->name }}</option>@endforeach
                        </select>
                        <x-input-error :messages="$errors->get('rule.tier')" />
                    </div>
                    <div>
                        <select wire:model="rule.target" class="border-gray-300 rounded-md shadow-sm max-w-xs" aria-label="Catégorie ou article">
                            <option value="">Catégorie ou article…</option>
                            <optgroup label="Catégories">
                                @foreach ($categories as $c)<option value="c:{{ $c->id }}">{{ $c->name }}</option>@endforeach
                            </optgroup>
                            <optgroup label="Articles">
                                @foreach ($products as $p)<option value="p:{{ $p->id }}">{{ $p->reference }} — {{ $p->name }}</option>@endforeach
                            </optgroup>
                        </select>
                        <x-input-error :messages="$errors->get('rule.target')" />
                    </div>
                    <div>
                        <div class="flex items-center gap-1">
                            <x-text-input wire:model="rule.margin" class="w-24 text-right" placeholder="20" aria-label="Marge" />
                            <span class="text-gray-500">%</span>
                        </div>
                        <x-input-error :messages="$errors->get('rule.margin')" />
                    </div>
                    <x-primary-button>Ajouter</x-primary-button>
                </form>
            @endif
            <table class="min-w-full text-sm">
                <tbody class="divide-y divide-gray-100">
                    @forelse ($rules as $r)
                        <tr wire:key="rule-{{ $r->id }}">
                            <td class="px-6 py-2 text-gray-600">{{ $r->tier->name }}</td>
                            <td class="px-6 py-2">
                                @if ($r->product)
                                    <span class="text-xs rounded bg-indigo-50 px-1.5 py-0.5 text-indigo-700">article</span> {{ $r->product->reference }} — {{ $r->product->name }}
                                @else
                                    <span class="text-xs rounded bg-gray-100 px-1.5 py-0.5 text-gray-700">catégorie</span> {{ $r->category?->name }}
                                @endif
                            </td>
                            <td class="px-6 py-2 text-right tabular-nums">{{ Format::percent($r->margin, 2) }}</td>
                            <td class="px-6 py-2 text-right">
                                @if ($canManage)
                                    <button type="button" wire:click="deleteRule({{ $r->id }})" wire:confirm="Retirer cette marge ? La marge de la catégorie ou du niveau s'appliquera." class="text-sm text-red-600 hover:text-red-800">Retirer</button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td class="px-6 py-4 text-gray-500">Aucune marge spécifique : les marges par défaut des niveaux s'appliquent.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
