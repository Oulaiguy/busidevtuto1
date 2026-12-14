<?php

use App\Enums\AllocationMethod;
use App\Models\Container;
use App\Models\ContainerItem;
use App\Models\Document;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Services\Containers\ContainerRules;
use App\Services\Expenses\ExpenseRules;
use App\Services\Expenses\ExpenseService;
use App\Support\Format;
use App\Support\Numbers;
use Brick\Math\BigDecimal;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

/*
 * Dépenses d'un conteneur (module 4). Le prix d'achat des marchandises n'en fait pas partie.
 */
new #[Layout('layouts.app')] class extends Component
{
    use WithFileUploads;

    public Container $container;

    /** null : formulaire fermé ; 0 : nouvelle dépense ; sinon id de la dépense modifiée. */
    public ?int $editing = null;

    public array $form = [];

    /** Imputation directe : « single » (100 % sur un article) ou « amounts » (montants par article). */
    public string $directMode = 'single';
    public string $directItem = '';
    public array $directAmounts = [];
    public array $manual = [];
    public array $combined = [];

    public $attachment = null;

    public function mount(Container $container): void
    {
        $this->authorize('view', $container);
        $this->container = $container;
        $this->resetForm();
    }

    public function create(): void
    {
        $this->authorize('manageExpenses', $this->container);
        $this->resetForm();
        $this->editing = 0;
    }

    public function edit(int $id, ExpenseService $expenses): void
    {
        $this->authorize('manageExpenses', $this->container);
        $expense = $this->container->expenses()->findOrFail($id);

        $this->resetForm();
        $data = $expenses->currentData($expense);
        $parameters = $data['parameters'];
        unset($data['parameters']);

        $this->form = array_map(fn ($v) => is_bool($v) ? $v : ($v === null ? '' : (string) $v), $data);
        $this->form['amount'] = Format::rate($data['amount']);
        $this->form['exchange_rate'] = $data['currency'] === 'XOF' ? '1' : Format::rate($data['exchange_rate']);

        $formatted = array_map(fn ($v) => $v === null ? null : Format::rate($v), $parameters);
        if ($expense->allocation_method === AllocationMethod::Direct) {
            if (count($parameters) === 1 && reset($parameters) === null) {
                $this->directMode = 'single';
                $this->directItem = (string) array_key_first($parameters);
            } else {
                $this->directMode = 'amounts';
                $this->directAmounts = $formatted;
            }
        } elseif ($expense->allocation_method === AllocationMethod::Manual) {
            $this->manual = $formatted;
        } elseif ($expense->allocation_method === AllocationMethod::Combined) {
            $this->combined = $formatted;
        }

        $this->editing = $expense->id;
    }

    public function cancel(): void
    {
        $this->resetForm();
    }

    /** La catégorie propose sa méthode et son caractère incorporable par défaut. */
    public function updatedFormExpenseCategoryId(string $id): void
    {
        $category = ExpenseCategory::find($id);
        if ($category) {
            $this->form['allocation_method'] = $category->default_method->value;
            $this->form['is_incorporable'] = $category->default_incorporable;
            if ($this->form['label'] === '') {
                $this->form['label'] = $category->name;
            }
        }
    }

    public function updatedFormCurrency(string $currency): void
    {
        if ($currency === 'XOF') {
            $this->form['exchange_rate'] = '1';
            $this->form['exchange_rate_date'] = '';
        } else {
            // Le taux du conteneur est proposé pour la même devise.
            $this->form['exchange_rate'] = $this->container->currency === $currency ? Format::rate($this->container->exchange_rate) : '';
            $this->form['exchange_rate_date'] = $this->container->currency === $currency ? (string) $this->container->exchange_rate_date?->toDateString() : '';
        }
    }

    public function save(ExpenseService $expenses): void
    {
        $this->authorize('manageExpenses', $this->container);

        $data = $this->form;
        $data['amount'] = Numbers::normalize($data['amount']);
        $data['exchange_rate'] = Numbers::normalize($data['exchange_rate']);
        $data['parameters'] = $this->parameters();

        try {
            $validated = validator($data, ExpenseRules::rules(), [], ExpenseRules::attributes())->validate();
            $this->validate(
                ['attachment' => ['nullable', 'file', 'mimes:'.ExpenseRules::ATTACHMENT_MIMES, 'max:'.ExpenseRules::ATTACHMENT_MAX_KB]],
                [], ExpenseRules::attributes()
            );

            if ($this->editing === 0) {
                $expenses->create($this->container, auth()->user(), $validated, $this->attachment);
                session()->flash('status', 'Dépense enregistrée.');
            } else {
                $expenses->update($this->container->expenses()->findOrFail($this->editing), auth()->user(), $validated, $this->attachment);
                session()->flash('status', 'Dépense modifiée.');
            }
        } catch (ValidationException $e) {
            $messages = [];
            foreach ($e->errors() as $key => $list) {
                $target = in_array($key, ['parameters', 'container', 'attachment'], true) ? $key : "form.$key";
                $messages[$target] = $list;
            }
            throw ValidationException::withMessages($messages);
        }

        $this->resetForm();
    }

    public function delete(int $id, ExpenseService $expenses): void
    {
        $this->authorize('manageExpenses', $this->container);
        $expenses->delete($this->container->expenses()->findOrFail($id));
        session()->flash('status', 'Dépense supprimée.');
    }

    public function removeAttachment(int $documentId, ExpenseService $expenses): void
    {
        $this->authorize('manageExpenses', $this->container);
        $document = Document::where('documentable_type', Expense::class)
            ->whereIn('documentable_id', $this->container->expenses()->select('id'))
            ->findOrFail($documentId);
        $expenses->removeAttachment($document);
    }

    public function with(): array
    {
        $expenses = $this->container->expenses()->with(['category', 'documents', 'allocationInputs'])
            ->orderBy('incurred_at')->orderBy('id')->get();
        $items = $this->container->items()->with('product')->get()
            ->each(fn (ContainerItem $i) => $i->setRelation('container', $this->container));

        $incorporable = $expenses->where('is_incorporable', true)->reduce(fn ($c, $e) => $c->plus($e->amount_xof), BigDecimal::zero());
        $other = $expenses->where('is_incorporable', false)->reduce(fn ($c, $e) => $c->plus($e->amount_xof), BigDecimal::zero());

        $usedCategories = $expenses->pluck('expense_category_id')->unique();

        return [
            'expenses' => $expenses,
            'items' => $items,
            'categories' => ExpenseCategory::orderBy('position')->get(),
            'missingCategories' => ExpenseCategory::orderBy('position')->whereNotIn('id', $usedCategories)->pluck('name'),
            'methods' => AllocationMethod::cases(),
            'bases' => array_filter(AllocationMethod::cases(), fn ($m) => $m->isBasis()),
            'currencies' => ContainerRules::currencies(),
            'canEdit' => auth()->user()->can('manageExpenses', $this->container),
            'totals' => ['incorporable' => $incorporable, 'other' => $other, 'all' => $incorporable->plus($other)],
            'warnings' => $this->basisWarnings($expenses, $items),
        ];
    }

    /** @return array<int|string, string|null> */
    private function parameters(): array
    {
        return match ($this->form['allocation_method'] ?? null) {
            AllocationMethod::Direct->value => $this->directMode === 'single'
                ? ($this->directItem !== '' ? [$this->directItem => null] : [])
                : array_map(fn ($v) => Numbers::normalize($v) ?? '', $this->directAmounts),
            AllocationMethod::Manual->value => array_map(fn ($v) => Numbers::normalize($v) ?? '', $this->manual),
            AllocationMethod::Combined->value => array_map(fn ($v) => Numbers::normalize($v) ?? '', $this->combined),
            default => [],
        };
    }

    /**
     * Dépenses réparties selon une base absente pour certains articles (le calcul serait bloqué).
     *
     * @return array<int, string>
     */
    private function basisWarnings($expenses, $items): array
    {
        $missing = [
            AllocationMethod::Weight->value => $items->filter(fn ($i) => $i->totalWeight() === null)->count(),
            AllocationMethod::Volume->value => $items->filter(fn ($i) => $i->totalVolume() === null)->count(),
        ];

        $warnings = [];
        foreach ($expenses->where('is_incorporable', true) as $expense) {
            $bases = $expense->allocation_method === AllocationMethod::Combined
                ? $expense->allocationInputs->pluck('basis')->map->value->all()
                : [$expense->allocation_method->value];
            foreach ($bases as $basis) {
                if (($missing[$basis] ?? 0) > 0) {
                    $label = AllocationMethod::from($basis)->label();
                    $warnings[$expense->id] = "{$label} manquant pour {$missing[$basis]} article(s) : le calcul sera bloqué.";
                }
            }
        }

        return $warnings;
    }

    private function resetForm(): void
    {
        $this->resetErrorBag();
        $this->editing = null;
        $this->attachment = null;
        $this->form = [
            'expense_category_id' => '', 'label' => '', 'amount' => '', 'currency' => 'XOF',
            'exchange_rate' => '1', 'exchange_rate_date' => '', 'incurred_at' => now()->toDateString(),
            'beneficiary' => '', 'invoice_reference' => '', 'is_incorporable' => true,
            'allocation_method' => AllocationMethod::PurchaseValue->value,
        ];
        $this->directMode = 'single';
        $this->directItem = '';
        $this->directAmounts = $this->manual = $this->combined = [];
    }
}; ?>

<x-slot name="header">
    <div class="flex flex-wrap items-center gap-3">
        <a href="{{ route('containers.show', $container) }}" wire:navigate class="text-gray-500 hover:text-gray-700">← {{ $container->internal_reference }}</a>
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Dépenses</h2>
        <x-status-badge :status="$container->status" />
    </div>
</x-slot>

<div class="py-10">
    <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
        @if ($canEdit)
            <div class="flex justify-end">
                <x-primary-button type="button" wire:click="create">Ajouter une dépense</x-primary-button>
            </div>
        @endif

        @if (session('status'))
            <div class="rounded-md bg-green-50 px-4 py-3 text-sm text-green-800">{{ session('status') }}</div>
        @endif
        @error('container')
            <div class="rounded-md bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</div>
        @enderror
        @if (! $container->isEditable())
            <div class="rounded-md bg-slate-100 px-4 py-3 text-sm text-slate-700">
                {{ $container->status->label() }} : les dépenses sont en lecture seule. Une dépense reçue après validation nécessite la réouverture du calcul par un administrateur.
            </div>
        @endif

        <p class="text-sm text-gray-600">
            Le prix d'achat des marchandises n'est pas une dépense : il est saisi par article dans « Marchandises ».
        </p>

        {{-- Formulaire --}}
        @if ($editing !== null)
            <form wire:submit="save" class="bg-white shadow-sm sm:rounded-lg p-6 space-y-6">
                <h3 class="font-medium text-gray-900">{{ $editing === 0 ? 'Nouvelle dépense' : 'Modifier la dépense' }}</h3>

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-3"
                     x-data="{ xof: '—', calc() {
                         const a = aci.parse($refs.amount?.value);
                         const r = $refs.rate ? aci.parse($refs.rate.value) : 1;
                         this.xof = Number.isFinite(a) && Number.isFinite(r) ? aci.fmt(Math.round(a * r)) + '\u202FF' : '—';
                     } }"
                     x-init="calc()" x-on:input="calc()">
                    <div>
                        <x-input-label for="category" value="Catégorie *" />
                        <select wire:model.live="form.expense_category_id" id="category" class="block mt-1 w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                            <option value="">—</option>
                            @foreach ($categories as $c)
                                <option value="{{ $c->id }}">{{ $c->name }} — {{ $c->description }}</option>
                            @endforeach
                        </select>
                        <x-input-error :messages="$errors->get('form.expense_category_id')" class="mt-2" />
                    </div>
                    <div class="sm:col-span-2">
                        <x-input-label for="label" value="Désignation *" />
                        <x-text-input wire:model="form.label" id="label" class="block mt-1 w-full" />
                        <x-input-error :messages="$errors->get('form.label')" class="mt-2" />
                    </div>

                    <div>
                        <x-input-label for="amount" value="Montant *" />
                        <x-text-input wire:model="form.amount" x-ref="amount" id="amount" inputmode="decimal" class="block mt-1 w-full tabular-nums" />
                        <x-input-error :messages="$errors->get('form.amount')" class="mt-2" />
                    </div>
                    <div>
                        <x-input-label for="currency" value="Devise *" />
                        <select wire:model.live="form.currency" id="currency" class="block mt-1 w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                            @foreach ($currencies as $code)<option value="{{ $code }}">{{ $code }}</option>@endforeach
                        </select>
                    </div>
                    <div class="flex items-end">
                        <p class="text-sm text-gray-700">
                            Montant en F CFA :
                            <span class="font-semibold tabular-nums" x-text="xof"></span>
                        </p>
                    </div>

                    @if ($form['currency'] !== 'XOF')
                        <div>
                            <x-input-label for="exchange_rate" :value="'Taux : 1 '.$form['currency'].' = ? F *'" />
                            <x-text-input wire:model="form.exchange_rate" x-ref="rate" x-init="$nextTick(() => calc())" id="exchange_rate" inputmode="decimal" class="block mt-1 w-full tabular-nums" />
                            <x-input-error :messages="$errors->get('form.exchange_rate')" class="mt-2" />
                        </div>
                        <div>
                            <x-input-label for="exchange_rate_date" value="Date du taux *" />
                            <x-text-input wire:model="form.exchange_rate_date" id="exchange_rate_date" type="date" class="block mt-1 w-full" />
                            <x-input-error :messages="$errors->get('form.exchange_rate_date')" class="mt-2" />
                        </div>
                        <div></div>
                    @endif

                    <div>
                        <x-input-label for="incurred_at" value="Date de la dépense" />
                        <x-text-input wire:model="form.incurred_at" id="incurred_at" type="date" class="block mt-1 w-full" />
                        <x-input-error :messages="$errors->get('form.incurred_at')" class="mt-2" />
                    </div>
                    <div>
                        <x-input-label for="beneficiary" value="Bénéficiaire" />
                        <x-text-input wire:model="form.beneficiary" id="beneficiary" class="block mt-1 w-full" />
                    </div>
                    <div>
                        <x-input-label for="invoice_reference" value="Référence de facture" />
                        <x-text-input wire:model="form.invoice_reference" id="invoice_reference" class="block mt-1 w-full" />
                    </div>
                </div>

                <div class="border-t border-gray-100 pt-6 space-y-4">
                    <label class="inline-flex items-start gap-2">
                        <input type="checkbox" wire:model.live="form.is_incorporable" class="mt-1 rounded border-gray-300 text-indigo-600">
                        <span class="text-sm text-gray-700">
                            <span class="font-medium">Incorporable au coût de revient</span><br>
                            Décochez pour une taxe récupérable (TVA déductible) : elle reste dans l'état des dépenses mais n'entre pas dans le coût.
                        </span>
                    </label>

                    @if ($form['is_incorporable'])
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                            <div>
                                <x-input-label for="allocation_method" value="Méthode de répartition *" />
                                <select wire:model.live="form.allocation_method" id="allocation_method" class="block mt-1 w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                                    @foreach ($methods as $m)<option value="{{ $m->value }}">{{ $m->label() }}</option>@endforeach
                                </select>
                                <x-input-error :messages="$errors->get('form.allocation_method')" class="mt-2" />
                            </div>
                        </div>

                        @if ($form['allocation_method'] === 'direct')
                            <div class="space-y-3">
                                <div class="flex gap-6 text-sm">
                                    <label class="inline-flex items-center gap-2"><input type="radio" wire:model.live="directMode" value="single" class="text-indigo-600"> 100 % sur un article</label>
                                    <label class="inline-flex items-center gap-2"><input type="radio" wire:model.live="directMode" value="amounts" class="text-indigo-600"> Montants par article (F CFA)</label>
                                </div>
                                @if ($directMode === 'single')
                                    <select wire:model="directItem" class="block w-full sm:w-1/2 border-gray-300 rounded-md shadow-sm">
                                        <option value="">— Choisir l'article —</option>
                                        @foreach ($items as $item)<option value="{{ $item->id }}">{{ $item->product->reference }} · {{ $item->product->name }}</option>@endforeach
                                    </select>
                                @else
                                    <div x-data="{ total: 0 }" x-init="total = aci.sum($el)" x-on:input="total = aci.sum($el)">
                                    <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                                        @foreach ($items as $item)
                                            <label class="flex items-center gap-3 text-sm">
                                                <span class="w-2/3 truncate">{{ $item->product->reference }} · {{ $item->product->name }}</span>
                                                <x-text-input data-sum wire:model="directAmounts.{{ $item->id }}" inputmode="numeric" class="w-1/3 tabular-nums" />
                                            </label>
                                        @endforeach
                                    </div>
                                    <p class="text-sm text-gray-600 tabular-nums">Total imputé : <span x-text="aci.fmt(total)"></span>&#8239;F (doit égaler le montant en F CFA)</p>
                                    </div>
                                @endif
                            </div>
                        @elseif ($form['allocation_method'] === 'manual')
                            <div x-data="{ total: 0 }" x-init="total = aci.sum($el)" x-on:input="total = aci.sum($el)">
                            <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                                @foreach ($items as $item)
                                    <label class="flex items-center gap-3 text-sm">
                                        <span class="w-2/3 truncate">{{ $item->product->reference }} · {{ $item->product->name }}</span>
                                        <x-text-input data-sum wire:model="manual.{{ $item->id }}" inputmode="decimal" class="w-1/4 tabular-nums" /> %
                                    </label>
                                @endforeach
                            </div>
                            <p class="text-sm text-gray-600 tabular-nums">Total : <span x-text="aci.fmt(total, 4)"></span>&#8239;% (doit faire exactement 100 %)</p>
                            </div>
                        @elseif ($form['allocation_method'] === 'combined')
                            <div x-data="{ total: 0 }" x-init="total = aci.sum($el)" x-on:input="total = aci.sum($el)">
                            <div class="grid grid-cols-1 gap-2 sm:grid-cols-3">
                                @foreach ($bases as $b)
                                    <label class="flex items-center gap-3 text-sm">
                                        <span class="w-1/2">{{ $b->label() }}</span>
                                        <x-text-input data-sum wire:model="combined.{{ $b->value }}" inputmode="decimal" class="w-1/3 tabular-nums" /> %
                                    </label>
                                @endforeach
                            </div>
                            <p class="text-sm text-gray-600 tabular-nums">Total des pondérations : <span x-text="aci.fmt(total, 4)"></span>&#8239;% (doit faire exactement 100 %)</p>
                            </div>
                        @endif
                        <x-input-error :messages="$errors->get('parameters')" />
                    @endif
                </div>

                <div class="border-t border-gray-100 pt-6">
                    <x-input-label for="attachment" value="Justificatif (PDF ou image, 10 Mo au plus)" />
                    <input type="file" wire:model="attachment" id="attachment" accept=".pdf,.jpg,.jpeg,.png,.webp" class="mt-1 block text-sm" />
                    <x-input-error :messages="$errors->get('attachment')" class="mt-2" />
                </div>

                <div class="flex justify-end gap-3">
                    <x-secondary-button wire:click="cancel">Annuler</x-secondary-button>
                    <x-primary-button>Enregistrer</x-primary-button>
                </div>
            </form>
        @endif

        @if ($missingCategories->isNotEmpty() && $container->isEditable())
            <div class="rounded-md bg-blue-50 px-4 py-3 text-sm text-blue-800">
                Aucune dépense saisie pour : {{ $missingCategories->implode(', ') }}. Vérifiez qu'il n'en manque pas.
            </div>
        @endif

        {{-- Liste --}}
        <div class="bg-white shadow-sm sm:rounded-lg overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 text-sm">
                <thead class="bg-gray-50 text-left text-gray-600">
                    <tr>
                        <th class="px-3 py-3 font-medium">Date</th>
                        <th class="px-3 py-3 font-medium">Catégorie</th>
                        <th class="px-3 py-3 font-medium">Désignation</th>
                        <th class="px-3 py-3 font-medium text-right">Montant d'origine</th>
                        <th class="px-3 py-3 font-medium text-right">Taux</th>
                        <th class="px-3 py-3 font-medium text-right">Montant XOF</th>
                        <th class="px-3 py-3 font-medium">Répartition</th>
                        <th class="px-3 py-3 font-medium">Justificatif</th>
                        <th class="px-3 py-3"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse ($expenses as $expense)
                        <tr wire:key="exp-{{ $expense->id }}" class="{{ $expense->is_incorporable ? '' : 'bg-gray-50 text-gray-600' }}">
                            <td class="px-3 py-2 whitespace-nowrap">{{ $expense->incurred_at?->format('d/m/Y') ?? '—' }}</td>
                            <td class="px-3 py-2">{{ $expense->category->name }}</td>
                            <td class="px-3 py-2">
                                {{ $expense->label }}
                                @if ($expense->beneficiary || $expense->invoice_reference)
                                    <div class="text-xs text-gray-500">{{ collect([$expense->beneficiary, $expense->invoice_reference ? 'Fact. '.$expense->invoice_reference : null])->filter()->implode(' · ') }}</div>
                                @endif
                                @isset($warnings[$expense->id])<div class="text-xs text-red-700">{{ $warnings[$expense->id] }}</div>@endisset
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums whitespace-nowrap">{{ Format::number($expense->amount, 2) }} {{ $expense->currency }}</td>
                            <td class="px-3 py-2 text-right tabular-nums whitespace-nowrap">
                                @if ($expense->currency !== 'XOF')
                                    {{ Format::rate($expense->exchange_rate) }}
                                    <div class="text-xs text-gray-500">{{ $expense->exchange_rate_date?->format('d/m/Y') }}</div>
                                @else
                                    —
                                @endif
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums whitespace-nowrap font-medium">{{ Format::xof($expense->amount_xof) }}</td>
                            <td class="px-3 py-2">
                                @if ($expense->is_incorporable)
                                    {{ $expense->allocation_method->label() }}
                                @else
                                    <span class="inline-flex rounded-md bg-gray-200 px-2 py-0.5 text-xs">Non incorporable</span>
                                @endif
                            </td>
                            <td class="px-3 py-2">
                                @foreach ($expense->documents as $doc)
                                    <div class="whitespace-nowrap">
                                        <a href="{{ route('documents.show', $doc) }}" target="_blank" class="text-indigo-600 hover:text-indigo-800">{{ \Illuminate\Support\Str::limit($doc->original_name, 24) }}</a>
                                        @if ($canEdit)
                                            <button wire:click="removeAttachment({{ $doc->id }})" wire:confirm="Retirer ce justificatif ?" class="ms-1 text-xs text-red-600" title="Retirer">✕</button>
                                        @endif
                                    </div>
                                @endforeach
                            </td>
                            <td class="px-3 py-2 text-right whitespace-nowrap">
                                @if ($canEdit)
                                    <button wire:click="edit({{ $expense->id }})" class="text-indigo-600 hover:text-indigo-800">Modifier</button>
                                    <button wire:click="delete({{ $expense->id }})" wire:confirm="Supprimer cette dépense ?" class="ms-3 text-red-600 hover:text-red-800">Supprimer</button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="px-4 py-8 text-center text-gray-500">Aucune dépense.</td></tr>
                    @endforelse
                </tbody>
                @if ($expenses->isNotEmpty())
                    <tfoot class="bg-gray-50 text-sm">
                        <tr>
                            <td colspan="5" class="px-3 py-2 text-right">Dépenses incorporables (coût de revient)</td>
                            <td class="px-3 py-2 text-right tabular-nums font-semibold">{{ Format::xof($totals['incorporable']) }}</td>
                            <td colspan="3"></td>
                        </tr>
                        @if (! $totals['other']->isZero())
                            <tr>
                                <td colspan="5" class="px-3 py-2 text-right">Non incorporables</td>
                                <td class="px-3 py-2 text-right tabular-nums">{{ Format::xof($totals['other']) }}</td>
                                <td colspan="3"></td>
                            </tr>
                            <tr>
                                <td colspan="5" class="px-3 py-2 text-right">Total des dépenses</td>
                                <td class="px-3 py-2 text-right tabular-nums">{{ Format::xof($totals['all']) }}</td>
                                <td colspan="3"></td>
                            </tr>
                        @endif
                    </tfoot>
                @endif
            </table>
        </div>
    </div>
</div>
