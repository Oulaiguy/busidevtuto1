<?php

/*
 * Recette (phase 11) : les 14 critères de validation de la section 12.3 du cahier des charges.
 *
 * Un conteneur complet est saisi par les écrans, comme le ferait le comptable :
 * conteneur en dollars, trois articles (cartons uniformes et cartons de contenances
 * différentes, casse), neuf dépenses en F CFA, dollars et euros, une par méthode de
 * répartition plus une TVA non incorporable. Chaque test porte le numéro du critère.
 */

use App\Assistant\Assistant;
use App\Assistant\LanguageModel;
use App\Domain\Costing\CostingEngine;
use App\Enums\AllocationMethod;
use App\Enums\CalculationStatus;
use App\Enums\ContainerStatus;
use App\Enums\Role;
use App\Models\Container;
use App\Models\Conversation;
use App\Models\CostCalculation;
use App\Models\ExpenseCategory;
use App\Models\PricingTier;
use App\Models\User;
use App\Reports\ReportBuilder;
use App\Services\Costing\ContainerCostingInputs;
use App\Services\Costing\CostCalculationService;
use App\Services\Pricing\PriceGrid;
use App\Support\Format;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Database\Seeders\DemoSeeder;
use Livewire\Volt\Volt;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\FakeLanguageModel as Fake;

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    $this->admin = User::role(Role::Admin->value)->firstOrFail();
    $this->accountant = User::role(Role::Accountant->value)->firstOrFail();
    $this->sales = User::role(Role::Sales->value)->firstOrFail();
    $this->viewer = User::role(Role::Viewer->value)->firstOrFail();
});

/** Saisit le conteneur de recette par les écrans et le passe « Réceptionné ». */
function recetteContainer(string $reference = 'RECETTE-001', string $lampPrice = '10'): Container
{
    test()->actingAs(test()->accountant);

    Volt::test('pages.containers.form')
        ->set('number', 'TGHU 123456 7')
        ->set('internal_reference', $reference)
        ->set('origin_country', 'CN')
        ->set('currency', 'USD')
        ->set('exchange_rate', '600')
        ->set('exchange_rate_date', '2026-11-20')
        ->set('ordered_at', '2026-10-01')
        ->set('arrived_at', '2026-11-25')
        ->call('save')
        ->assertHasNoErrors();
    $container = Container::where('internal_reference', $reference)->firstOrFail();

    $items = fn () => Volt::test('pages.containers.items', ['container' => $container->fresh()]);
    // Lampe : 20 cartons de 10, 4 cassées.
    $items()->call('create')
        ->set('product.reference', 'LAMP-01')->set('product.name', 'Lampe de bureau')
        ->set('form.unit_price', $lampPrice)->set('form.quantity_ordered', '200')
        ->set('form.quantity_received', '200')->set('form.quantity_damaged', '4')
        ->set('form.weight_mode', 'total')->set('form.weight', '300')
        ->set('form.volume_mode', 'total')->set('form.volume', '2')
        ->set('form.uniform_carton_count', '20')->set('form.uniform_pieces_per_carton', '10')
        ->call('save')->assertHasNoErrors();
    // Câble : cartons de contenances différentes, 10 manquants à la réception.
    $items()->call('create')
        ->set('product.reference', 'CABLE-05')->set('product.name', 'Câble 5 m')
        ->set('form.unit_price', '2,5')->set('form.quantity_ordered', '1 000')
        ->set('form.quantity_received', '990')
        ->set('form.weight_mode', 'total')->set('form.weight', '500')
        ->set('form.volume_mode', 'total')->set('form.volume', '3')
        ->set('form.carton_mode', 'variable')->set('cartonList', "500\n300\n190")
        ->call('save')->assertHasNoErrors();
    // Prise : 12 cartons de 50, 6 cassées ; poids et volume par pièce.
    $items()->call('create')
        ->set('product.reference', 'PRISE-01')->set('product.name', 'Prise murale')
        ->set('form.unit_price', '1')->set('form.quantity_ordered', '600')
        ->set('form.quantity_received', '600')->set('form.quantity_damaged', '6')
        ->set('form.weight', '0,2')->set('form.volume', '0,001666')
        ->set('form.uniform_carton_count', '12')->set('form.uniform_pieces_per_carton', '50')
        ->call('save')->assertHasNoErrors();

    $ids = $container->items()->with('product')->get()->mapWithKeys(fn ($i) => [$i->product->reference => (string) $i->id]);
    $category = fn (string $code) => (string) ExpenseCategory::where('code', $code)->value('id');
    $expense = function (string $code, string $label, string $amount, string $currency, string $method, array $extra = []) use ($container, $category) {
        $page = Volt::test('pages.containers.expenses', ['container' => $container->fresh()])
            ->call('create')
            ->set('form.expense_category_id', $category($code))
            ->set('form.label', $label)
            ->set('form.amount', $amount)
            ->set('form.currency', $currency);
        foreach (['USD' => ['600', '2026-11-20'], 'EUR' => ['655,957', '2026-11-20']][$currency] ?? [] as $i => $v) {
            $page->set($i === 0 ? 'form.exchange_rate' : 'form.exchange_rate_date', $v);
        }
        $page->set('form.allocation_method', $method);
        foreach ($extra as $k => $v) {
            $page->set($k, $v);
        }
        $page->call('save')->assertHasNoErrors();
    };

    $expense('transport', 'Fret maritime', '2 000', 'USD', AllocationMethod::Volume->value);
    $expense('customs', 'Droits de douane', '900 000', 'XOF', AllocationMethod::PurchaseValue->value);
    $expense('insurance', 'Assurance maritime', '500', 'EUR', AllocationMethod::Weight->value);
    $expense('handling', 'Manutention port', '130 000', 'XOF', AllocationMethod::CartonCount->value);
    $expense('transit', 'Transit', '250 000', 'XOF', AllocationMethod::PieceCount->value);
    $expense('misc', 'Stockage câbles', '60 000', 'XOF', AllocationMethod::Direct->value, ['directMode' => 'single', 'directItem' => $ids['CABLE-05']]);
    $expense('misc', 'Frais divers', '100 000', 'XOF', AllocationMethod::Manual->value, [
        'manual' => [$ids['LAMP-01'] => '50', $ids['CABLE-05'] => '30', $ids['PRISE-01'] => '20'],
    ]);
    $expense('unloading', 'Transport local', '75 000', 'XOF', AllocationMethod::Combined->value, [
        'combined' => [AllocationMethod::Weight->value => '50', AllocationMethod::Volume->value => '50'],
    ]);
    $expense('clearance', 'TVA déductible', '180 000', 'XOF', AllocationMethod::PurchaseValue->value, ['form.is_incorporable' => false]);

    Volt::test('pages.containers.show', ['container' => $container->fresh()])
        ->set('newStatus', ContainerStatus::Received->value)
        ->call('changeStatus')->assertHasNoErrors();

    return $container->fresh();
}

function runCalculation(Container $container): CostCalculation
{
    test()->actingAs(test()->accountant);
    Volt::test('pages.containers.calculation', ['container' => $container->fresh()])
        ->call('calculate')->assertHasNoErrors();

    return $container->calculations()->latest('version')->firstOrFail();
}

function validateCalculation(Container $container): CostCalculation
{
    runCalculation($container);
    test()->actingAs(test()->accountant);
    Volt::test('pages.containers.calculation', ['container' => $container->fresh()])
        ->call('validateCalculation')->assertHasNoErrors();

    return $container->fresh()->validatedCalculation;
}

test('critère 1 — un conteneur avec plusieurs articles', function () {
    $container = recetteContainer();

    expect($container->currency)->toBe('USD')
        ->and($container->items()->count())->toBe(3)
        ->and($container->status)->toBe(ContainerStatus::Received);

    $this->actingAs($this->viewer)->get(route('containers.items', $container))
        ->assertOk()->assertSee('LAMP-01')->assertSee('CABLE-05')->assertSee('PRISE-01');
});

test('critère 2 — des cartons de contenances différentes', function () {
    $cable = recetteContainer()->items()->whereHas('product', fn ($q) => $q->where('reference', 'CABLE-05'))->firstOrFail();

    expect($cable->cartons->pluck('pieces')->all())->toBe([500, 300, 190])
        ->and($cable->cartonCount())->toBe(3)
        ->and($cable->cartonDiscrepancy())->toBe(0);
});

test('critère 3 — des dépenses de plusieurs catégories et devises, converties au franc', function () {
    $expenses = recetteContainer()->expenses()->with('category')->get();

    expect($expenses)->toHaveCount(9)
        ->and($expenses->pluck('currency')->unique()->sort()->values()->all())->toBe(['EUR', 'USD', 'XOF'])
        ->and($expenses->pluck('category.code')->unique())->toHaveCount(8)
        ->and((string) $expenses->firstWhere('label', 'Fret maritime')->amount_xof)->toBe('1200000.00')
        // 500 € × 655,957 = 327 978,5 → arrondi au franc
        ->and((string) $expenses->firstWhere('label', 'Assurance maritime')->amount_xof)->toBe('327979.00')
        ->and($expenses->firstWhere('label', 'TVA déductible')->is_incorporable)->toBeFalse();
});

test('critère 4 — chacune des 8 méthodes de répartition est appliquée', function () {
    $container = recetteContainer();
    $calc = runCalculation($container);

    $methods = $calc->allocations()->get()->pluck('method')->map->value->unique()->sort()->values()->all();
    $all = collect(AllocationMethod::cases())->map->value->sort()->values()->all();

    // La combinée est enregistrée sous ses bases ; chaque dépense a bien sa méthode.
    expect($container->expenses()->where('is_incorporable', true)->pluck('allocation_method')->map->value->sort()->values()->all())->toBe($all)
        ->and($methods)->not->toBeEmpty();

    $byLabel = fn (string $label) => $calc->allocations()->whereHas('expense', fn ($q) => $q->where('label', $label))->with('item.product')->get()
        ->mapWithKeys(fn ($a) => [$a->item->product->reference => (string) $a->amount_xof])->all();

    // Valeur d'achat : 1 200 000 / 1 500 000 / 360 000 F sur 3 060 000 F, soit 352 941,18 / 441 176,47 / 105 882,35 :
    // le franc restant va à la plus forte décimale (le câble).
    expect($byLabel('Droits de douane'))->toBe(['LAMP-01' => '352941.00', 'CABLE-05' => '441177.00', 'PRISE-01' => '105882.00'])
        // Imputation directe : tout sur le câble.
        ->and($byLabel('Stockage câbles'))->toBe(['CABLE-05' => '60000.00'])
        // Manuelle 50 / 30 / 20.
        ->and($byLabel('Frais divers'))->toBe(['LAMP-01' => '50000.00', 'CABLE-05' => '30000.00', 'PRISE-01' => '20000.00'])
        // Nombre de cartons : 20 / 3 / 12 sur 35.
        ->and($byLabel('Manutention port'))->toBe(['LAMP-01' => '74286.00', 'CABLE-05' => '11143.00', 'PRISE-01' => '44571.00'])
        // Nombre de pièces (vendables) : 196 / 990 / 594 sur 1 780.
        ->and(array_sum($byLabel('Transit')))->toEqual(250000);
});

test('critère 5 — chaque dépense est répartie au franc près', function () {
    $container = recetteContainer();
    $calc = runCalculation($container);

    foreach ($container->expenses()->where('is_incorporable', true)->get() as $expense) {
        $sum = $calc->allocations()->where('expense_id', $expense->id)->get()
            ->reduce(fn ($s, $a) => $s->plus($a->amount_xof), BigDecimal::zero());
        expect($sum->isEqualTo($expense->amount_xof))->toBeTrue("{$expense->label} : {$sum} ≠ {$expense->amount_xof}");
        $calc->allocations()->where('expense_id', $expense->id)->get()
            ->each(fn ($a) => expect(BigDecimal::of($a->amount_xof)->getFractionalPart())->toBe('00'));
    }

    // La TVA non incorporable n'est pas répartie ; les frais = somme des dépenses incorporées.
    $incorporable = $container->expenses()->where('is_incorporable', true)->get()->reduce(fn ($s, $e) => $s->plus($e->amount_xof), BigDecimal::zero());
    expect(BigDecimal::of($calc->total_charges_xof)->isEqualTo($incorporable))->toBeTrue()
        ->and($calc->allocations()->whereHas('expense', fn ($q) => $q->where('is_incorporable', false))->count())->toBe(0);
});

test('critère 6 — l’exemple de la section 8 est retrouvé exactement', function () {
    $demo = Container::where('internal_reference', 'DEMO-001')->firstOrFail();
    $calc = app(CostCalculationService::class)->calculate($demo, $this->accountant);

    $units = $calc->landedCosts()->with('item.product')->get()->mapWithKeys(fn ($l) => [$l->item->product->reference => (string) $l->unit_cost])->all();
    expect($units)->toBe(['LED-001' => '1579.4990', 'MPR-001' => '2183.3436', 'INT-001' => '674.4985'])
        ->and((string) $calc->total_purchase_xof)->toBe('2840000.00')
        ->and((string) $calc->total_charges_xof)->toBe('940000.00')
        ->and((string) $calc->total_cost_xof)->toBe('3780000.00');

    // Le moteur seul, sans base de données ni écran, donne le même résultat.
    ['items' => $items, 'expenses' => $expenses] = app(ContainerCostingInputs::class)->build($demo);
    $result = app(CostingEngine::class)->calculate($items, $expenses);
    expect($result->totalCost()->isEqualTo(3780000))->toBeTrue();
});

test('critère 7 — coût de chaque pièce et de chaque carton, casse comprise', function () {
    $container = recetteContainer();
    $calc = runCalculation($container);
    $landed = $calc->landedCosts()->with('item.product')->get()->keyBy(fn ($l) => $l->item->product->reference);

    foreach ($landed as $ref => $l) {
        expect(BigDecimal::of($l->total_cost_xof)->isEqualTo(BigDecimal::of($l->purchase_xof)->plus($l->charges_xof)))->toBeTrue($ref)
            ->and((string) $l->unit_cost)->toBe((string) BigDecimal::of($l->total_cost_xof)->dividedBy($l->sellable_quantity, 4, RoundingMode::HalfUp));
    }

    // Casse : la lampe est payée 200 pièces et n'en vend que 196 ; le câble, 990 reçues.
    expect($landed['LAMP-01']->sellable_quantity)->toBe(196)
        ->and($landed['CABLE-05']->sellable_quantity)->toBe(990)
        ->and($landed['PRISE-01']->sellable_quantity)->toBe(594)
        ->and(BigDecimal::of($landed['LAMP-01']->unit_cost)->isGreaterThan(BigDecimal::of($landed['LAMP-01']->total_cost_xof)->dividedBy(200, 4, RoundingMode::HalfUp)))->toBeTrue();

    // Coût par carton : à l'écran et dans le rapport de coût de revient.
    $cartonLamp = BigDecimal::of($landed['LAMP-01']->unit_cost)->multipliedBy(10)->toScale(0, RoundingMode::HalfUp);
    $report = app(ReportBuilder::class)->build('cout-de-revient', $container->fresh());
    $row = collect($report->tables[0]->rows)->firstWhere(0, 'LAMP-01');
    $cable = collect($report->tables[0]->rows)->firstWhere(0, 'CABLE-05');
    expect($row[7])->toBe(Format::xof($cartonLamp))
        ->and($cable[7])->toContain(' à '); // cartons variables : une fourchette
});

test('critère 8 — prix grossiste, semi-grossiste et détaillant', function () {
    $container = recetteContainer();
    $calc = validateCalculation($container);
    $tiers = PricingTier::orderBy('position')->get();
    $rows = app(PriceGrid::class)->build($calc);

    expect($tiers->pluck('name')->all())->toBe(['Grossiste', 'Semi-grossiste', 'Détaillant'])
        ->and($rows)->toHaveCount(3);
    foreach ($rows as $row) {
        $prices = collect($tiers)->map(fn ($t) => $row['cells'][$t->id]['price']);
        // Plus la clientèle est petite, plus le prix est haut ; tous au-dessus du coût.
        expect($prices[0]->isLessThanOrEqualTo($prices[1]))->toBeTrue()
            ->and($prices[1]->isLessThanOrEqualTo($prices[2]))->toBeTrue()
            ->and($prices[0]->isGreaterThan($row['cost']))->toBeTrue()
            // Arrondi à 25 F supérieurs par défaut.
            ->and($prices[2]->remainder(25)->isZero())->toBeTrue();
    }

    $this->actingAs($this->accountant);
    Volt::test('pages.containers.prices', ['container' => $container->fresh()])->call('saveGrid')->assertHasNoErrors();
    expect($calc->sellingPrices()->count())->toBe(9);
});

test('critère 9 — marges et bénéfices prévisionnels', function () {
    $container = recetteContainer();
    $calc = validateCalculation($container);
    $grid = app(PriceGrid::class);
    $rows = $grid->build($calc);
    $retail = PricingTier::where('code', 'retail')->firstOrFail();

    foreach ($rows as $row) {
        $cell = $row['cells'][$retail->id];
        expect($cell['unit_margin']->isEqualTo($cell['price']->minus($row['cost'])))->toBeTrue()
            ->and($cell['profit']->isEqualTo($cell['unit_margin']->multipliedBy($row['sellable'])))->toBeTrue();
    }

    $scenario = $grid->scenario($rows, [$retail->id => '1'], $calc->total_cost_xof);
    $revenue = collect($rows)->reduce(fn ($s, $r) => $s->plus($r['cells'][$retail->id]['revenue']), BigDecimal::zero())->toScale(0, RoundingMode::HalfUp);
    expect($scenario['revenue']->isEqualTo($revenue))->toBeTrue()
        ->and($scenario['profit']->isEqualTo($revenue->minus(BigDecimal::of($calc->total_cost_xof)->toScale(0))))->toBeTrue();

    $this->actingAs($this->viewer)->get(route('containers.prices', $container))
        ->assertOk()->assertSee('Tout en détaillant')->assertSee('pas un bénéfice réel', false);
});

test('critère 10 — rouvrir un calcul validé et retrouver l’ancienne version', function () {
    $container = recetteContainer();
    $v1 = validateCalculation($container);
    $v1Cost = (string) $v1->total_cost_xof;

    $this->actingAs($this->admin);
    Volt::test('pages.containers.calculation', ['container' => $container->fresh()])
        ->set('reason', 'Facture de transit rectifiée')->call('reopen')->assertHasNoErrors();

    $this->actingAs($this->accountant);
    $transit = $container->expenses()->where('label', 'Transit')->firstOrFail();
    Volt::test('pages.containers.expenses', ['container' => $container->fresh()])
        ->call('edit', $transit->id)->set('form.amount', '280 000')->call('save')->assertHasNoErrors();
    $v2 = validateCalculation($container);

    expect($v2->version)->toBe(2)
        ->and($v1->fresh()->status)->toBe(CalculationStatus::Superseded)
        ->and($v1->fresh()->reopen_reason)->toBe('Facture de transit rectifiée')
        ->and((string) $v1->fresh()->total_cost_xof)->toBe($v1Cost)
        ->and(BigDecimal::of($v2->total_cost_xof)->minus($v1Cost)->isEqualTo(30000))->toBeTrue();

    $this->actingAs($this->viewer)->get(route('containers.calculation', ['container' => $container, 'version' => 1]))
        ->assertOk()->assertSee('Facture de transit rectifiée');
});

test('critère 11 — un Lecteur ne peut rien modifier', function () {
    $container = recetteContainer();
    $calc = validateCalculation($container);
    $item = $container->items()->first();
    $expense = $container->expenses()->first();
    $tier = PricingTier::first();
    $this->actingAs($this->viewer);

    $this->get(route('containers.create'))->assertForbidden();
    $this->get(route('containers.edit', $container))->assertForbidden();
    $this->get(route('users.index'))->assertForbidden();

    $show = fn () => Volt::test('pages.containers.show', ['container' => $container->fresh()]);
    $show()->set('newStatus', 'arrived')->call('changeStatus')->assertForbidden();
    $show()->call('archive')->assertForbidden();
    $items = fn () => Volt::test('pages.containers.items', ['container' => $container->fresh()]);
    $items()->call('create')->assertForbidden();
    $items()->call('edit', $item->id)->assertForbidden();
    $items()->call('delete', $item->id)->assertForbidden();
    $expenses = fn () => Volt::test('pages.containers.expenses', ['container' => $container->fresh()]);
    $expenses()->call('create')->assertForbidden();
    $expenses()->call('delete', $expense->id)->assertForbidden();
    $calculation = fn () => Volt::test('pages.containers.calculation', ['container' => $container->fresh()]);
    $calculation()->call('calculate')->assertForbidden();
    $calculation()->call('validateCalculation')->assertForbidden();
    $calculation()->set('reason', 'x')->call('reopen')->assertForbidden();
    $prices = fn () => Volt::test('pages.containers.prices', ['container' => $container->fresh()]);
    $prices()->call('editMargin', $item->id, $tier->id)->assertForbidden();
    $prices()->call('saveGrid')->assertForbidden();
    $pricing = fn () => Volt::test('pages.pricing.index');
    $pricing()->call('saveTiers')->assertForbidden();
    $pricing()->call('saveRounding')->assertForbidden();
    $pricing()->call('addRule')->assertForbidden();

    // Rien n'a bougé.
    expect($container->fresh()->status)->toBe(ContainerStatus::Validated)
        ->and($container->items()->count())->toBe(3)
        ->and($container->expenses()->count())->toBe(9)
        ->and($calc->fresh()->status)->toBe(CalculationStatus::Validated)
        ->and($calc->sellingPrices()->count())->toBe(0);
});

test('critère 12 — l’assistant répond de façon explicable et cite la version de calcul', function () {
    $container = recetteContainer();
    $calc = validateCalculation($container);

    $model = new Fake;
    app()->instance(LanguageModel::class, $model);
    $model->queue(
        Fake::tool('lire_resultats', ['conteneur' => 'RECETTE-001']),
        Fake::text('Selon le calcul version 1 (validé), la lampe revient à … F la pièce.'),
    );
    $assistant = app(Assistant::class);
    $conversation = Conversation::create(['user_id' => $this->viewer->id, 'container_id' => $container->id]);
    $assistant->addUserMessage($conversation, 'Combien me coûte une lampe ?');
    $assistant->respond($conversation, $this->viewer);

    // Le résultat d'outil transmis au modèle porte la source et les chiffres du moteur.
    $messages = end($model->requests)['messages'];
    $result = json_decode(collect(end($messages)['content'])->firstWhere('type', 'tool_result')['content'], true);
    $unit = Format::number($calc->landedCosts()->whereHas('item.product', fn ($q) => $q->where('reference', 'LAMP-01'))->value('unit_cost'), 4);

    expect($result['source']['version'])->toBe(1)
        ->and($result['source']['statut'])->toBe('Validé')
        ->and($result['source']['valide_par'])->toBe($this->accountant->name)
        ->and(json_encode($result, JSON_UNESCAPED_UNICODE))->toContain($unit)
        // Le lecteur n'a que des outils de lecture.
        ->and($model->toolNames())->not->toContain('creer_depense', 'lancer_calcul', 'definir_marge')
        ->and($model->requests[0]['system'])->toContain('version');
});

test('critère 13 — rapports Excel et PDF', function () {
    $container = recetteContainer();
    validateCalculation($container);
    $this->actingAs($this->viewer);

    foreach (array_keys(ReportBuilder::REPORTS) as $key) {
        $pdf = $this->get(route('containers.report', ['container' => $container, 'report' => $key, 'format' => 'pdf']))->assertOk();
        expect($pdf->getContent())->toStartWith('%PDF');

        $xlsx = $this->get(route('containers.report', ['container' => $container, 'report' => $key, 'format' => 'xlsx']))->assertOk();
        $sheet = IOFactory::load($xlsx->getFile()->getPathname())->getActiveSheet();
        $text = collect($sheet->toArray(null, false, false))->flatten()->implode(' ');
        expect($text)->toContain(ReportBuilder::REPORTS[$key])->toContain('Version 1');
    }
});

test('critère 14 — retrouver les anciennes importations et les comparer', function () {
    $first = recetteContainer('RECETTE-001', '10');
    validateCalculation($first);
    $second = recetteContainer('RECETTE-002', '12');
    $second->update(['arrived_at' => '2026-12-10']);
    validateCalculation($second);

    $this->actingAs($this->viewer);
    // Par défaut, les deux derniers conteneurs validés sont comparés.
    Volt::test('pages.history.index')
        ->assertSet('a', (string) $first->id)
        ->assertSet('b', (string) $second->id)
        ->assertSee('Coût en hausse : Lampe de bureau')
        ->assertSee('10,00 USD')->assertSee('12,00 USD')
        ->set('product', 'LAMP-01')
        ->assertSee('RECETTE-001')->assertSee('RECETTE-002');

    $this->get(route('history.index'))->assertOk()->assertSee('Historique et comparaison');
    $this->get(route('containers.index'))->assertSee('RECETTE-001')->assertSee('RECETTE-002');
});
