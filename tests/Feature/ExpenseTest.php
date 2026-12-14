<?php

use App\Enums\AllocationMethod;
use App\Enums\ContainerStatus;
use App\Enums\Role;
use App\Models\Container;
use App\Models\Document;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\User;
use App\Services\Costing\CostCalculationService;
use App\Services\Expenses\ExpenseService;
use Database\Seeders\DemoSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    Storage::fake('local');
    $this->seed(DemoSeeder::class);
    $this->container = Container::where('internal_reference', 'DEMO-001')->firstOrFail();
    $this->accountant = User::role(Role::Accountant->value)->firstOrFail();
    $this->sales = User::role(Role::Sales->value)->firstOrFail();
    $this->admin = User::role(Role::Admin->value)->firstOrFail();
    $this->expenses = app(ExpenseService::class);
    $this->category = fn (string $code) => ExpenseCategory::where('code', $code)->value('id');
});

function expenseData(array $overrides = []): array
{
    return [
        'expense_category_id' => ExpenseCategory::where('code', 'transport')->value('id'),
        'label' => 'Fret maritime', 'amount' => '1500', 'currency' => 'USD',
        'exchange_rate' => '602.5', 'exchange_rate_date' => '2026-12-01', 'incurred_at' => '2026-12-02',
        'beneficiary' => 'MSC', 'invoice_reference' => 'F-2026-118', 'is_incorporable' => true,
        'allocation_method' => 'carton_count', 'parameters' => [],
        ...$overrides,
    ];
}

function expensesPage(Container $c): Testable
{
    return Volt::test('pages.containers.expenses', ['container' => $c]);
}

test('le montant XOF est montant × taux, arrondi au franc, et tout est conservé (règle 8)', function () {
    $expense = $this->expenses->create($this->container, $this->accountant, expenseData(['amount' => '1234.56', 'exchange_rate' => '602.5']));

    expect($expense->fresh())
        ->amount->toBe('1234.56')
        ->currency->toBe('USD')
        ->exchange_rate->toBe('602.500000')
        ->exchange_rate_date->toDateString()->toBe('2026-12-01')
        ->amount_xof->toBe('743822.00'); // 743 822,40 → 743 822
});

test('en XOF le taux vaut 1 et la date du taux est vide', function () {
    $expense = $this->expenses->create($this->container, $this->accountant, expenseData(['currency' => 'XOF', 'amount' => '250000', 'exchange_rate' => '999']));

    expect($expense->exchange_rate)->toBe('1.000000')
        ->and($expense->exchange_rate_date)->toBeNull()
        ->and($expense->amount_xof)->toBe('250000.00');
});

test('une devise étrangère exige le taux et sa date', function () {
    $this->actingAs($this->accountant);

    expensesPage($this->container)->call('create')
        ->set('form.expense_category_id', (string) ($this->category)('transport'))
        ->set('form.amount', '1500')
        ->set('form.currency', 'USD')
        ->set('form.exchange_rate', '')
        ->call('save')
        ->assertHasErrors(['form.exchange_rate', 'form.exchange_rate_date']);
});

test('écran : la catégorie propose sa méthode et sa désignation', function () {
    $this->actingAs($this->accountant);

    expensesPage($this->container)->call('create')
        ->set('form.expense_category_id', (string) ($this->category)('transport'))
        ->assertSet('form.allocation_method', 'volume')
        ->assertSet('form.label', 'Transport')
        ->set('form.expense_category_id', (string) ($this->category)('handling'))
        ->assertSet('form.allocation_method', 'carton_count')
        ->set('form.currency', 'EUR')
        ->assertSet('form.exchange_rate', '');
});

test('écran : le comptable enregistre une dépense en euros avec un justificatif', function () {
    $this->actingAs($this->accountant);

    expensesPage($this->container)->call('create')
        ->set('form.expense_category_id', (string) ($this->category)('insurance'))
        ->set('form.label', 'Assurance maritime')
        ->set('form.amount', '850')
        ->set('form.currency', 'EUR')
        ->set('form.exchange_rate', '655,957')
        ->set('form.exchange_rate_date', '2026-12-01')
        ->set('attachment', UploadedFile::fake()->create('police.pdf', 120, 'application/pdf'))
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('Dépense enregistrée');

    $expense = Expense::where('label', 'Assurance maritime')->sole();
    expect($expense->amount_xof)->toBe('557563.00')
        ->and($expense->allocation_method)->toBe(AllocationMethod::PurchaseValue)
        ->and($expense->created_by)->toBe($this->accountant->id)
        ->and($expense->documents()->sole()->original_name)->toBe('police.pdf');

    Storage::disk('local')->assertExists($expense->documents()->sole()->path);
});

test('une taxe récupérable non incorporable n’entre pas dans le coût de revient (règle 7)', function () {
    $this->expenses->create($this->container, $this->accountant, expenseData([
        'label' => 'TVA déductible', 'expense_category_id' => ($this->category)('customs'),
        'currency' => 'XOF', 'amount' => '500000', 'is_incorporable' => false,
    ]));

    $calculation = app(CostCalculationService::class)->calculate($this->container->fresh(), $this->admin);

    expect($calculation->total_charges_xof)->toBe('940000.00');
});

test('imputation directe 100 % sur un article', function () {
    $led = $this->container->items()->first();
    $this->expenses->create($this->container, $this->accountant, expenseData([
        'currency' => 'XOF', 'amount' => '50000', 'allocation_method' => 'direct', 'parameters' => [$led->id => null],
    ]));

    $calculation = app(CostCalculationService::class)->calculate($this->container->fresh(), $this->admin);
    expect($calculation->landedCosts()->where('container_item_id', $led->id)->value('charges_xof'))->toBe('429499.00');
});

test('imputation directe par montants : le total doit égaler la dépense', function () {
    [$a, $b] = $this->container->items()->take(2)->pluck('id')->all();

    expect(fn () => $this->expenses->create($this->container, $this->accountant, expenseData([
        'currency' => 'XOF', 'amount' => '50000', 'allocation_method' => 'direct', 'parameters' => [$a => '30000', $b => '10000'],
    ])))->toThrow(ValidationException::class, '40000 F au lieu de 50000 F');

    $expense = $this->expenses->create($this->container, $this->accountant, expenseData([
        'currency' => 'XOF', 'amount' => '50000', 'allocation_method' => 'direct', 'parameters' => [$a => '30000', $b => '20000'],
    ]));
    expect($expense->allocationInputs()->pluck('value', 'container_item_id')->all())->toBe([$a => '30000.0000', $b => '20000.0000']);
});

test('pourcentages manuels : total exactement 100 % (règle 13)', function () {
    [$a, $b, $c] = $this->container->items()->pluck('id')->all();

    expect(fn () => $this->expenses->create($this->container, $this->accountant, expenseData([
        'allocation_method' => 'manual', 'parameters' => [$a => '50', $b => '30', $c => '19.99'],
    ])))->toThrow(ValidationException::class, '99.99 % au lieu de 100 %');

    $this->expenses->create($this->container, $this->accountant, expenseData([
        'allocation_method' => 'manual', 'parameters' => [$a => '50', $b => '30', $c => '20'],
    ]));
    expect(Expense::where('allocation_method', 'manual')->sole()->allocationInputs()->count())->toBe(3);
});

test('méthode combinée : au moins deux bases, pondérations à 100 %', function () {
    expect(fn () => $this->expenses->create($this->container, $this->accountant, expenseData([
        'allocation_method' => 'combined', 'parameters' => ['purchase_value' => '100'],
    ])))->toThrow(ValidationException::class);

    $expense = $this->expenses->create($this->container, $this->accountant, expenseData([
        'allocation_method' => 'combined', 'parameters' => ['purchase_value' => '50', 'carton_count' => '50', 'weight' => ''],
    ]));

    expect($expense->allocationInputs()->pluck('value', 'basis')->all())
        ->toBe(['purchase_value' => '50.0000', 'carton_count' => '50.0000']);
});

test('un article d’un autre conteneur est refusé', function () {
    $other = Container::create(['number' => 'X', 'internal_reference' => 'AUTRE', 'currency' => 'XOF', 'exchange_rate' => '1', 'status' => ContainerStatus::Preparing]);

    expect(fn () => $this->expenses->create($other, $this->accountant, expenseData([
        'allocation_method' => 'direct', 'parameters' => [$this->container->items()->first()->id => null],
    ])))->toThrow(ValidationException::class);
});

test('écran : une base manquante est signalée avant le calcul', function () {
    $this->expenses->create($this->container, $this->accountant, expenseData(['allocation_method' => 'weight']));
    $this->actingAs($this->accountant);

    expensesPage($this->container)->assertSee('Poids manquant pour 3 article(s) : le calcul sera bloqué.');
});

test('écran : les catégories sans dépense sont rappelées', function () {
    $this->actingAs($this->accountant);

    expensesPage($this->container)->assertSee('Aucune dépense saisie pour : Transport, Assurance, Dédouanement, Transit, Manutention');
});

test('écran : modifier une dépense reprend ses paramètres de répartition', function () {
    [$a, $b, $c] = $this->container->items()->pluck('id')->all();
    $expense = $this->expenses->create($this->container, $this->accountant, expenseData([
        'allocation_method' => 'manual', 'parameters' => [$a => '50', $b => '25.5', $c => '24.5'],
    ]));
    $this->actingAs($this->accountant);

    expensesPage($this->container)
        ->call('edit', $expense->id)
        ->assertSet('form.allocation_method', 'manual')
        ->assertSet("manual.$b", '25,5')
        ->assertSet('form.exchange_rate', '602,5')
        ->set("manual.$c", '24,4')
        ->call('save')
        ->assertHasErrors('parameters');
});

test('le changement de taux d’une dépense est tracé', function () {
    $expense = $this->expenses->create($this->container, $this->accountant, expenseData());
    $this->actingAs($this->accountant);

    $this->expenses->update($expense, $this->accountant, expenseData(['exchange_rate' => '605']));

    $log = Activity::where('subject_type', Expense::class)->where('event', 'updated')->latest('id')->first();
    expect($log->properties['old']['exchange_rate'])->toBe('602.500000')
        ->and($log->properties['attributes']['exchange_rate'])->toBe('605.000000')
        ->and($log->properties['attributes']['amount_xof'])->toBe('907500.00');
});

test('le commercial et le lecteur consultent sans modifier', function () {
    $this->actingAs($this->sales);

    expensesPage($this->container)
        ->assertSee('Droits de douane')
        ->assertDontSee('Ajouter une dépense')
        ->call('create')->assertForbidden();
});

test('dépenses verrouillées après validation du calcul', function () {
    $service = app(CostCalculationService::class);
    $service->validate($service->calculate($this->container, $this->admin), $this->admin);

    expect(fn () => $this->expenses->create($this->container->fresh(), $this->accountant, expenseData()))
        ->toThrow(ValidationException::class, 'rouvrez le calcul');

    $this->actingAs($this->accountant);
    expensesPage($this->container->fresh())->assertSee('lecture seule')->call('create')->assertForbidden();
});

test('le justificatif se télécharge seulement si on peut voir le conteneur', function () {
    $expense = $this->expenses->create($this->container, $this->accountant, expenseData(),
        UploadedFile::fake()->create('facture.pdf', 50, 'application/pdf'));
    $doc = $expense->documents()->sole();

    $this->actingAs($this->sales)->get(route('documents.show', $doc))->assertOk();

    $outsider = User::factory()->create(); // aucun rôle
    $this->actingAs($outsider)->get(route('documents.show', $doc))->assertForbidden();
});

test('retirer un justificatif supprime le fichier', function () {
    $expense = $this->expenses->create($this->container, $this->accountant, expenseData(),
        UploadedFile::fake()->create('facture.pdf', 50, 'application/pdf'));
    $doc = $expense->documents()->sole();
    $this->actingAs($this->accountant);

    expensesPage($this->container)->call('removeAttachment', $doc->id);

    expect(Document::count())->toBe(0);
    Storage::disk('local')->assertMissing($doc->path);
});

test('un fichier non autorisé est refusé comme justificatif', function () {
    $this->actingAs($this->accountant);

    expensesPage($this->container)->call('create')
        ->set('form.expense_category_id', (string) ($this->category)('misc'))
        ->set('form.label', 'Divers')
        ->set('form.amount', '1000')
        ->set('attachment', UploadedFile::fake()->create('script.exe', 10))
        ->call('save')
        ->assertHasErrors('attachment');
});
