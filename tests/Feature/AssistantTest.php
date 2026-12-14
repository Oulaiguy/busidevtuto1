<?php

use App\Assistant\Assistant;
use App\Assistant\ClaudeModel;
use App\Assistant\LanguageModel;
use App\Assistant\Tools\ListContainers;
use App\Enums\CalculationStatus;
use App\Enums\Role;
use App\Models\AgentTask;
use App\Models\Container;
use App\Models\Conversation;
use App\Models\Expense;
use App\Models\PricingTier;
use App\Models\User;
use App\Services\Costing\CostCalculationService;
use Database\Seeders\DemoSeeder;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\FakeLanguageModel as Fake;

beforeEach(function () {
    Storage::fake('local');
    $this->seed(DemoSeeder::class);
    $this->container = Container::where('internal_reference', 'DEMO-001')->firstOrFail();
    $this->user = fn (Role $role) => User::role($role->value)->firstOrFail();
    $this->model = new Fake;
    app()->instance(LanguageModel::class, $this->model);
    $this->assistant = app(Assistant::class);
    $this->ask = function (User $user, string $text, ?Container $container = null) {
        $conversation = Conversation::create(['user_id' => $user->id, 'container_id' => $container?->id]);
        $this->assistant->addUserMessage($conversation, $text);
        $this->assistant->respond($conversation, $user);

        return $conversation;
    };
});

function lastToolResult(Fake $model): array
{
    $messages = end($model->requests)['messages'];
    $block = collect(end($messages)['content'])->firstWhere('type', 'tool_result');

    return ['content' => $block['content'], 'error' => $block['is_error'] ?? false, 'json' => json_decode($block['content'], true)];
}

test('« Calcule le coût réel de mes ampoules » : contrôle, proposition, confirmation, résultats du moteur', function () {
    $accountant = ($this->user)(Role::Accountant);
    $this->model->queue(
        Fake::tool('controler_conteneur', [], 'tu_1'),
        Fake::tool('lancer_calcul', [], 'tu_2', 'Le conteneur est prêt.'),
        Fake::text('Je vous propose de lancer le calcul : vérifiez puis cliquez « Confirmer ».'),
    );

    $conversation = ($this->ask)($accountant, 'Calcule le coût réel de mes ampoules', $this->container);

    $tasks = AgentTask::orderBy('id')->get();
    expect($tasks->pluck('tool')->all())->toBe(['controler_conteneur', 'lancer_calcul'])
        ->and($tasks[0]->status)->toBe('executed')
        ->and($tasks[0]->result['pret_pour_le_calcul'])->toBeTrue()
        ->and($tasks[1]->status)->toBe('proposed')
        ->and($this->container->calculations()->count())->toBe(0); // rien avant confirmation

    // Les blocs de l'assistant (réflexion comprise) sont rejoués à l'identique, suivis des résultats.
    $replayed = $this->model->requests[1]['messages'];
    expect($replayed[1]['content'][0])->toBe(['type' => 'thinking', 'thinking' => '', 'signature' => 'sig-tu_1'])
        ->and($replayed[2]['content'][0]['tool_use_id'])->toBe('tu_1');

    $this->model->queue(
        Fake::tool('lire_resultats', ['article' => 'ampoule'], 'tu_3'),
        Fake::text('Coût unitaire de l\'ampoule : 1 579,4990 F (version 1, brouillon).'),
    );
    $this->assistant->confirm($tasks[1], $accountant);
    $this->assistant->respond($conversation, $accountant);

    $calc = $this->container->calculations()->firstOrFail();
    expect($calc->status)->toBe(CalculationStatus::Draft)
        ->and($tasks[1]->fresh()->status)->toBe('executed')
        ->and($conversation->messages()->where('role', 'event')->first()->content['text'])->toContain('a confirmé la proposition');

    $result = lastToolResult($this->model)['json'];
    expect($result['articles'])->toHaveCount(1)
        ->and($result['articles'][0]['cout_unitaire'])->toBe("1\u{202F}579,4990 F")
        ->and($result['source']['version'])->toBe(1)
        ->and($result['source']['avertissement'])->toContain('non validé');
});

test('les outils proposés dépendent des droits de l’utilisateur', function () {
    $this->model->queue(Fake::text('ok'), Fake::text('ok'), Fake::text('ok'));

    ($this->ask)(($this->user)(Role::Viewer), 'Bonjour');
    $viewer = $this->model->toolNames();
    ($this->ask)(($this->user)(Role::Sales), 'Bonjour');
    $sales = $this->model->toolNames();
    ($this->ask)(($this->user)(Role::Accountant), 'Bonjour');
    $accountant = $this->model->toolNames();

    expect($viewer)->toContain('lire_resultats', 'simuler_prix')
        ->not->toContain('creer_depense', 'definir_marge', 'lancer_calcul')
        ->and($sales)->toContain('definir_marge')->not->toContain('creer_depense', 'lancer_calcul')
        ->and($accountant)->toContain('creer_depense', 'lancer_calcul', 'valider_calcul', 'importer_excel')
        ->and($this->model->requests[0]['system'])->toContain('lecture seule');
});

test('un outil non autorisé demandé par le modèle est refusé', function () {
    $this->model->queue(Fake::tool('creer_depense', ['categorie' => 'customs', 'montant' => 1000, 'devise' => 'XOF']), Fake::text('Désolé.'));

    ($this->ask)(($this->user)(Role::Viewer), 'Ajoute une dépense', $this->container);

    expect(lastToolResult($this->model)['error'])->toBeTrue()
        ->and(lastToolResult($this->model)['content'])->toContain('indisponible')
        ->and(Expense::count())->toBe(3);
});

test('« Voici mes frais de douane » en dollars : aperçu en F CFA, rien avant confirmation', function () {
    $accountant = ($this->user)(Role::Accountant);
    $this->model->queue(
        Fake::tool('creer_depense', [
            'categorie' => 'transport', 'libelle' => 'Fret MSC', 'montant' => 1500, 'devise' => 'USD',
            'taux_change' => 602.5, 'date_taux' => '2026-12-01', 'facture' => 'MSC-1',
        ]),
        Fake::text('Vérifiez puis confirmez.'),
    );

    ($this->ask)($accountant, 'Voici mes frais de fret', $this->container);
    $task = AgentTask::where('tool', 'creer_depense')->firstOrFail();

    expect($task->status)->toBe('proposed')
        ->and(collect($task->preview['lines'])->firstWhere(0, 'Montant en F CFA')[1])->toBe("903\u{202F}750\u{202F}F")
        ->and(collect($task->preview['lines'])->firstWhere(0, 'Répartition')[1])->toContain('Volume')
        ->and(Expense::count())->toBe(3);

    $this->assistant->confirm($task, $accountant);

    $expense = Expense::where('label', 'Fret MSC')->firstOrFail();
    expect($expense->amount_xof)->toBe('903750.00')->and($expense->container_id)->toBe($this->container->id);
});

test('refuser une proposition n’enregistre rien', function () {
    $accountant = ($this->user)(Role::Accountant);
    $this->model->queue(Fake::tool('lancer_calcul'), Fake::text('À confirmer.'));
    ($this->ask)($accountant, 'Calcule', $this->container);
    $task = AgentTask::where('tool', 'lancer_calcul')->firstOrFail();

    $this->assistant->reject($task, $accountant);

    expect($task->fresh()->status)->toBe('rejected')
        ->and($this->container->calculations()->count())->toBe(0);
    expect(fn () => $this->assistant->confirm($task->fresh(), $accountant))->toThrow(ValidationException::class);
});

test('une proposition ne peut être confirmée que par l’auteur de la conversation', function () {
    $this->model->queue(Fake::tool('lancer_calcul'), Fake::text('À confirmer.'));
    ($this->ask)(($this->user)(Role::Accountant), 'Calcule', $this->container);

    $this->assistant->confirm(AgentTask::firstOrFail(), ($this->user)(Role::Admin));
})->throws(HttpException::class);

test('« Propose-moi une marge de 20 % pour les détaillants » : simulation puis enregistrement', function () {
    app(CostCalculationService::class)->calculate($this->container, ($this->user)(Role::Admin));
    $sales = ($this->user)(Role::Sales);
    $this->model->queue(
        Fake::tool('simuler_prix', ['marges' => ['retail' => 20], 'arrondi' => 0, 'article' => 'LED-001'], 'tu_1'),
        Fake::tool('definir_marge', ['niveau' => 'retail', 'marge' => 20], 'tu_2'),
        Fake::text('Voici la simulation ; confirmez pour appliquer.'),
    );

    ($this->ask)($sales, 'Propose-moi une marge de 20 % pour les détaillants', $this->container);

    $simulation = AgentTask::where('tool', 'simuler_prix')->firstOrFail()->result;
    expect($simulation['articles'][0]['prix']['Détaillant']['prix_theorique'])->toBe("1\u{202F}895,40 F") // 1 579,4990 × 1,20
        ->and($simulation['simulation'][0])->toContain('non enregistrée')
        ->and(PricingTier::where('code', 'retail')->value('default_margin'))->toBe('0.2500');

    $this->assistant->confirm(AgentTask::where('tool', 'definir_marge')->firstOrFail(), $sales);
    expect(PricingTier::where('code', 'retail')->value('default_margin'))->toBe('0.2000');
});

test('« Montre-moi les articles qui me rapportent le plus » : classement par bénéfice prévisionnel', function () {
    app(CostCalculationService::class)->calculate($this->container, ($this->user)(Role::Admin));
    $this->model->queue(Fake::tool('simuler_rentabilite', ['repartition' => ['wholesale' => 60, 'semi_wholesale' => 30, 'retail' => 10]]), Fake::text('…'));

    ($this->ask)(($this->user)(Role::Viewer), 'Quels articles me rapportent le plus ?', $this->container);
    $result = lastToolResult($this->model)['json'];

    expect($result['scenarios'])->toHaveCount(4)
        ->and($result['rappel'])->toContain('pas des bénéfices réels')
        ->and(array_column($result['articles_par_benefice'], 'designation'))->toBe(['Ampoule LED', 'Interrupteur', 'Multiprise']);
});

test('comparer demande deux conteneurs avec un calcul validé', function () {
    $this->model->queue(Fake::tool('comparer_conteneurs'), Fake::text('…'));
    ($this->ask)(($this->user)(Role::Viewer), 'Compare mes deux derniers conteneurs');

    expect(lastToolResult($this->model)['error'])->toBeTrue()
        ->and(lastToolResult($this->model)['content'])->toContain('au moins deux conteneurs');
});

test('créer un conteneur puis y importer un fichier Excel joint', function () {
    $accountant = ($this->user)(Role::Accountant);
    $this->model->queue(
        Fake::tool('creer_conteneur', ['numero' => 'MSCU 7654321', 'fournisseur' => 'Ningbo Lights', 'pays_origine' => 'CN', 'devise' => 'USD', 'taux_change' => 602.5]),
        Fake::text('Confirmez la création.'),
    );
    $conversation = ($this->ask)($accountant, 'Enregistre un nouveau conteneur');
    $this->assistant->confirm(AgentTask::where('tool', 'creer_conteneur')->firstOrFail(), $accountant);

    $container = Container::where('number', 'MSCU7654321')->firstOrFail();
    expect($container->supplier->name)->toBe('Ningbo Lights')
        ->and($conversation->fresh()->container_id)->toBe($container->id);

    $csv = "Référence;Désignation;Prix unitaire;Quantité commandée\nLMP-1;Lampe;2,5;100\nLMP-2;Lampe 2;;50\n";
    $doc = $conversation->documents()->create(['type' => 'piece_jointe', 'disk' => 'local', 'path' => 'assistant/a.csv', 'original_name' => 'articles.csv', 'mime_type' => 'text/csv', 'size' => strlen($csv), 'uploaded_by' => $accountant->id]);
    Storage::disk('local')->put('assistant/a.csv', $csv);

    $this->model->queue(Fake::tool('importer_excel', ['document' => $doc->id]), Fake::text('1 ligne importable.'));
    $this->assistant->addUserMessage($conversation, 'Voici la liste', [$doc]);
    $this->assistant->respond($conversation->fresh(), $accountant);

    // Le tableur n'est pas transmis au modèle : seul son numéro l'est.
    $sent = collect(end($this->model->requests)['messages'])->flatMap(fn ($m) => (array) $m['content'])->pluck('text')->filter()->implode(' ');
    expect($sent)->toContain("document = {$doc->id}")->not->toContain('LMP-1');

    $task = AgentTask::where('tool', 'importer_excel')->firstOrFail();
    expect($task->preview['lines'][0])->toBe(['Lignes valides', '1'])
        ->and($task->preview['table']['rows'])->toHaveCount(2);

    $this->assistant->confirm($task, $accountant);
    expect($container->items()->count())->toBe(1);
});

test('une facture PDF jointe est transmise au modèle comme document', function () {
    $accountant = ($this->user)(Role::Accountant);
    $conversation = Conversation::create(['user_id' => $accountant->id, 'container_id' => $this->container->id]);
    Storage::disk('local')->put('assistant/f.pdf', '%PDF-1.4 facture');
    $doc = $conversation->documents()->create(['type' => 'piece_jointe', 'disk' => 'local', 'path' => 'assistant/f.pdf', 'original_name' => 'douane.pdf', 'mime_type' => 'application/pdf', 'size' => 16, 'uploaded_by' => $accountant->id]);

    $this->model->queue(Fake::text('Montant relevé : …'));
    $this->assistant->addUserMessage($conversation, 'Voici mes frais de douane', [$doc]);
    $this->assistant->respond($conversation, $accountant);

    $blocks = $this->model->requests[0]['messages'][0]['content'];
    expect(array_column($blocks, 'type'))->toBe(['text', 'text', 'document'])
        ->and($blocks[2]['source']['data'])->toBe(base64_encode('%PDF-1.4 facture'));
});

test('panneau : envoi d’un message et réponse affichée', function () {
    $this->actingAs(($this->user)(Role::Accountant));
    $this->model->queue(Fake::text('Bonjour, **je suis là**.'));

    Volt::test('assistant.panel')
        ->set('text', 'Bonjour')
        ->call('send')
        ->assertSet('thinking', true)
        ->call('respond')
        ->assertSee('Bonjour')
        ->assertSeeHtml('<strong>je suis là</strong>');

    expect(Conversation::first()->title)->toBe('Bonjour');
});

test('panneau : proposition confirmée depuis l’interface', function () {
    $user = ($this->user)(Role::Accountant);
    $this->actingAs($user);
    $this->model->queue(Fake::tool('lancer_calcul'), Fake::text('Confirmez.'), Fake::text('Calcul fait.'));

    $panel = Volt::test('assistant.panel')->set('containerId', $this->container->id)
        ->set('text', 'Calcule')->call('send')->call('respond')
        ->assertSee('Proposition n°')->assertSee('Confirmer');

    $panel->call('confirm', AgentTask::firstOrFail()->id)->call('respond')
        ->assertSee('Confirmé et enregistré');

    expect($this->container->calculations()->count())->toBe(1);
});

test('panneau : message clair si l’assistant n’est pas configuré', function () {
    app()->instance(LanguageModel::class, new Fake(configured: false));
    $this->actingAs(($this->user)(Role::Accountant));

    Volt::test('assistant.panel')->assertSee('ANTHROPIC_API_KEY');
});

test('le panneau est présent sur les écrans pour les rôles autorisés', function () {
    $this->actingAs(($this->user)(Role::Viewer));
    $this->get(route('dashboard'))->assertSee('Assistant');
});

test('client Claude : requête envoyée avec repli, effort, cache et outils', function () {
    $history = [];
    $stack = HandlerStack::create(new MockHandler([new Response(200, ['content-type' => 'application/json'], json_encode([
        'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5', 'stop_reason' => 'end_turn', 'stop_sequence' => null,
        'content' => [['type' => 'text', 'text' => 'Bonjour']], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
    ]))]));
    $stack->push(Middleware::history($history));
    $model = new ClaudeModel('cle-test', 'claude-opus-5-5', 'medium', 30, new HttpClient(['handler' => $stack]));

    $result = $model->complete('Consignes', [(new ListContainers)->definition()], [['role' => 'user', 'content' => 'Bonjour']]);
    $body = json_decode((string) $history[0]['request']->getBody(), true);

    expect($result)->toBe(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => 'Bonjour']]])
        ->and($body['model'])->toBe('claude-opus-5-5')
        ->and($body['fallbacks'])->toBe('default')
        ->and($body['output_config'])->toBe(['effort' => 'medium'])
        ->and($body['cache_control'])->toBe(['type' => 'ephemeral'])
        ->and($body['tools'][0]['name'])->toBe('lister_conteneurs')
        ->and($body['tools'][0])->toHaveKey('input_schema')
        ->and($history[0]['request']->getHeaderLine('anthropic-beta'))->toContain('server-side-fallback-2026-07-01')
        ->and($history[0]['request']->getHeaderLine('Authorization'))->toBe('Bearer cle-test');
});
