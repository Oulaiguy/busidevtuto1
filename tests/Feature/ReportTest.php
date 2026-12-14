<?php

use App\Enums\Role;
use App\Models\Container;
use App\Models\User;
use App\Reports\ReportBuilder;
use App\Services\Costing\CostCalculationService;
use Brick\Math\BigDecimal;
use Database\Seeders\DemoSeeder;
use Livewire\Volt\Volt;
use PhpOffice\PhpSpreadsheet\IOFactory;

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    $this->container = Container::where('internal_reference', 'DEMO-001')->firstOrFail();
    $this->admin = User::role(Role::Admin->value)->firstOrFail();
    $this->accountant = User::role(Role::Accountant->value)->firstOrFail();
    $this->viewer = User::role(Role::Viewer->value)->firstOrFail();
    $this->service = app(CostCalculationService::class);
});

function validatedDemo($test)
{
    $calc = $test->service->calculate($test->container, $test->accountant);

    return $test->service->validate($calc, $test->accountant);
}

function reportUrl($container, string $key, string $format, array $extra = []): string
{
    return route('containers.report', ['container' => $container, 'report' => $key, 'format' => $format, ...$extra]);
}

test('les huit rapports s’affichent en impression directe avec la version, la date et le validateur', function () {
    $calc = validatedDemo($this);

    foreach (array_keys(ReportBuilder::REPORTS) as $key) {
        $this->actingAs($this->viewer)->get(reportUrl($this->container, $key, 'html'))
            ->assertOk()
            ->assertSee(ReportBuilder::REPORTS[$key])
            ->assertSee('Version '.$calc->version.' · Validé', false)
            ->assertSee($this->accountant->name.' le '.$calc->validated_at->format('d/m/Y'))
            ->assertSee('window.print()', false);
    }
});

test('le rapport de coût de revient reprend les coûts unitaires de la section 8', function () {
    validatedDemo($this);

    $this->actingAs($this->viewer)->get(reportUrl($this->container, 'cout-de-revient', 'html'))
        ->assertSee("1\u{202F}579,4990")
        ->assertSee("2\u{202F}183,3436")
        ->assertSee('674,4985');
});

test('la répartition des charges : chaque dépense est répartie au franc près', function () {
    $calc = validatedDemo($this);
    $report = app(ReportBuilder::class)->build('repartition', $this->container);

    $table = $report->tables[0];
    $footer = $table->footer;
    expect(end($footer))->toBe((string) $calc->total_charges_xof);
    foreach ($this->container->expenses()->where('is_incorporable', true)->get() as $expense) {
        $col = collect($table->columns)->search(fn ($c) => str_ends_with($c->label, $expense->label));
        expect(BigDecimal::of($footer[$col])->isEqualTo($expense->amount_xof))->toBeTrue();
    }
});

test('les huit rapports se téléchargent en PDF', function () {
    validatedDemo($this);

    foreach (array_keys(ReportBuilder::REPORTS) as $key) {
        $response = $this->actingAs($this->viewer)->get(reportUrl($this->container, $key, 'pdf'))->assertOk();
        expect($response->headers->get('content-type'))->toBe('application/pdf')
            ->and($response->getContent())->toStartWith('%PDF')
            ->and($response->headers->get('content-disposition'))->toContain('-demo-001-v1.pdf');
    }
});

test('les huit rapports se téléchargent en Excel, avec des montants numériques', function () {
    validatedDemo($this);

    foreach (array_keys(ReportBuilder::REPORTS) as $key) {
        $response = $this->actingAs($this->viewer)->get(reportUrl($this->container, $key, 'xlsx'))->assertOk();
        $sheet = IOFactory::load($response->getFile()->getPathname())->getActiveSheet();
        expect($sheet->getCell('A1')->getValue())->toBe(ReportBuilder::REPORTS[$key]);
    }

    $response = $this->actingAs($this->viewer)->get(reportUrl($this->container, 'cout-de-revient', 'xlsx'));
    $sheet = IOFactory::load($response->getFile()->getPathname())->getActiveSheet();
    $values = collect($sheet->toArray(null, false, false))->flatten();
    expect($values->contains(fn ($v) => is_float($v) && abs($v - 1579.499) < 0.0001))->toBeTrue();
});

test('un brouillon donne des documents marqués provisoires', function () {
    $this->service->calculate($this->container, $this->accountant);

    $this->actingAs($this->viewer)->get(reportUrl($this->container, 'cout-de-revient', 'html'))
        ->assertSee('PROVISOIRE')
        ->assertSee('non validé');
});

test('sans calcul, les rapports de calcul l’indiquent ; la fiche de réception reste disponible', function () {
    $this->actingAs($this->viewer)->get(reportUrl($this->container, 'repartition', 'html'))
        ->assertOk()->assertSee('Aucun calcul n');
    $this->actingAs($this->viewer)->get(reportUrl($this->container, 'reception', 'html'))
        ->assertOk()->assertSee('Quantités reçues');
});

test('une ancienne version reste éditable après réouverture', function () {
    validatedDemo($this);
    $this->service->reopen($this->container, $this->admin, 'Facture de transit corrigée');
    $calc2 = $this->service->calculate($this->container->fresh(), $this->accountant);

    $this->actingAs($this->viewer)->get(reportUrl($this->container, 'bilan', 'html', ['version' => 1]))
        ->assertSee('Version 1 · Remplacé', false)
        ->assertSee('Facture de transit corrigée');
    $this->actingAs($this->viewer)->get(reportUrl($this->container, 'bilan', 'html'))
        ->assertSee('Version '.$calc2->version);
    $this->actingAs($this->viewer)->get(reportUrl($this->container, 'bilan', 'html', ['version' => 9]))->assertNotFound();
});

test('rapport inconnu ou format inconnu : 404 ; invité : redirigé vers la connexion', function () {
    $this->actingAs($this->viewer)->get(reportUrl($this->container, 'inconnu', 'html'))->assertNotFound();
    $this->actingAs($this->viewer)->get('/containers/'.$this->container->id.'/reports/bilan.doc')->assertNotFound();
    auth()->logout();
    $this->get(reportUrl($this->container, 'bilan', 'pdf'))->assertRedirect(route('login'));
});

test('l’export est enregistré dans le journal', function () {
    validatedDemo($this);
    $this->actingAs($this->viewer)->get(reportUrl($this->container, 'bilan', 'pdf'));

    $this->assertDatabaseHas('activity_log', ['log_name' => 'rapports', 'causer_id' => $this->viewer->id]);
});

test('l’écran des rapports liste les huit documents', function () {
    validatedDemo($this);

    $this->actingAs($this->viewer)->get(route('containers.reports', $this->container))
        ->assertOk()
        ->assertSee('Documents et rapports')
        ->assertSee('Bilan récapitulatif du conteneur')
        ->assertSee(reportUrl($this->container, 'grille-tarifaire', 'xlsx'), false);

    Volt::actingAs($this->viewer)->test('pages.containers.reports', ['container' => $this->container])
        ->set('version', '1')
        ->assertSee('version 1', false);
});
