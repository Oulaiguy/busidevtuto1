<?php

use App\Enums\ContainerStatus;
use App\Enums\Role;
use App\Models\Container;
use App\Models\Product;
use App\Models\User;
use App\Services\Items\ItemImporter;
use App\Services\Items\ItemService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    $this->accountant = User::factory()->create()->assignRole(Role::Accountant->value);
    $this->container = Container::create([
        'number' => 'MSKU1234567', 'internal_reference' => 'CONT-IMPORT',
        'currency' => 'XOF', 'exchange_rate' => '1', 'status' => ContainerStatus::Preparing,
    ]);
    $this->importer = app(ItemImporter::class);
});

function xlsx(array $rows): string
{
    $spreadsheet = new Spreadsheet;
    $spreadsheet->getActiveSheet()->fromArray($rows);
    $path = tempnam(sys_get_temp_dir(), 'test').'.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    return $path;
}

$header = ['Référence', 'Désignation', 'Catégorie', 'Code SH', 'Prix unitaire', 'Quantité commandée', 'Quantité reçue', 'Quantité endommagée', 'Poids unitaire (kg)', 'Volume unitaire (m3)', 'Nb cartons', 'Pièces par carton'];

test('l’aperçu contrôle chaque ligne sans rien enregistrer', function () use ($header) {
    $path = xlsx([
        $header,
        ['LED-001', 'Ampoule LED', 'Électricité', '8539.50', 1200, 1000, 1000, 0, 0.05, 0.0004, 50, 20],
        ['MPR-001', 'Multiprise', 'Électricité', '8536.69', '1 600', 400, 400, 10, 0.35, null, null, '20;18;25'],
        [null, null, null, null, null, null, null, null, null, null, null, null],
        ['INT-001', '', null, null, -5, 0, null, null, null, null, null, null],
        ['LED-001', 'Ampoule LED', null, null, 1200, 10, null, null, null, null, null, null],
        ['CAS-001', 'Cassé', null, null, 100, 10, 10, 11, null, null, null, null],
    ]);

    $preview = $this->importer->preview($this->container, $path);

    expect($preview['valid'])->toBe(2)
        ->and($preview['invalid'])->toBe(3)
        ->and(array_column($preview['rows'], 'line'))->toBe([2, 3, 5, 6, 7])
        ->and($preview['rows'][1]['data']['carton_mode'])->toBe('variable')
        ->and($preview['rows'][1]['data']['cartons'])->toBe([20, 18, 25])
        ->and($preview['rows'][1]['data']['unit_price'])->toBe('1600')
        ->and($preview['rows'][2]['errors'])->toContain('Le champ désignation est obligatoire.')
        ->and(implode(' ', $preview['rows'][3]['errors']))->toContain('en double')
        ->and(implode(' ', $preview['rows'][4]['errors']))->toContain('endommagée');

    expect($this->container->items()->count())->toBe(0);
});

test('l’import enregistre les lignes valides', function () use ($header) {
    $path = xlsx([
        $header,
        ['LED-001', 'Ampoule LED', 'Électricité', '8539.50', 1200, 1000, 1000, 0, 0.05, 0.0004, 50, 20],
        ['MPR-001', 'Multiprise', 'Électricité', null, 1600, 400, 400, 10, 0.35, null, 4, '20;18;25;15'],
        ['BAD', '', null, null, 1, 1, null, null, null, null, null, null],
    ]);

    $preview = $this->importer->preview($this->container, $path);
    $count = $this->importer->import($this->container, $preview['rows'], app(ItemService::class));

    expect($count)->toBe(2);
    $items = $this->container->items()->with(['product', 'cartons'])->get();
    expect($items->pluck('product.reference')->all())->toBe(['LED-001', 'MPR-001'])
        ->and($items[0]->unit_weight)->toBe('0.0500')
        ->and($items[0]->cartonCount())->toBe(50)
        ->and($items[1]->cartons->pluck('pieces')->all())->toBe([20, 18, 25, 15])
        ->and($items[1]->sellableQuantity())->toBe(390);
});

test('un fichier sans les colonnes obligatoires est refusé avec un message clair', function () {
    $path = xlsx([['Code', 'Libellé'], ['A', 'B']]);

    expect(fn () => $this->importer->preview($this->container, $path))
        ->toThrow(ValidationException::class, 'Prix unitaire, Quantité commandée');
});

test('les en-têtes sont reconnus sans accents ni majuscules, et un CSV est accepté', function () {
    $path = tempnam(sys_get_temp_dir(), 'csv').'.csv';
    file_put_contents($path, "reference;designation;prix;qte\nLED-001;Ampoule;1200;10\n");

    $preview = $this->importer->preview($this->container, $path);

    expect($preview['valid'])->toBe(1)->and($preview['rows'][0]['data']['quantity_ordered'])->toBe('10');
});

test('l’aperçu signale qu’une désignation du catalogue sera remplacée', function () use ($header) {
    Product::create(['reference' => 'LED-001', 'name' => 'Ampoule ancienne']);
    $path = xlsx([$header, ['LED-001', 'Ampoule LED', null, null, 1200, 10, null, null, null, null, null, null]]);

    $row = $this->importer->preview($this->container, $path)['rows'][0];

    expect($row['new_product'])->toBeFalse()
        ->and($row['warnings'][0])->toContain('Ampoule ancienne');
});

test('le modèle téléchargeable est relu sans erreur', function () {
    $preview = $this->importer->preview($this->container, $this->importer->template());

    expect($preview['valid'])->toBe(2)->and($preview['invalid'])->toBe(0);
});

test('écran : téléversement, aperçu puis confirmation', function () use ($header) {
    $this->actingAs($this->accountant);
    $file = UploadedFile::fake()->createWithContent('articles.xlsx', file_get_contents(xlsx([
        $header,
        ['LED-001', 'Ampoule LED', null, null, 1200, 1000, null, null, null, null, 50, 20],
    ])));

    Volt::test('pages.containers.items', ['container' => $this->container])
        ->set('importing', true)
        ->set('file', $file)
        ->assertHasNoErrors()
        ->assertSee('1 ligne(s) valide(s)')
        ->call('confirmImport')
        ->assertSee('1 article(s) importé(s)');

    expect($this->container->items()->count())->toBe(1);
});

test('le modèle se télécharge', function () {
    $this->actingAs($this->accountant)->get('/containers/items-template')
        ->assertOk()
        ->assertDownload('modele-articles-aci.xlsx');
});
