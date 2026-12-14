<?php

namespace App\Assistant;

use App\Enums\Permission;
use App\Enums\Role;
use App\Models\AgentTask;
use App\Models\Conversation;
use App\Models\Document;
use App\Models\Message;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Assistant « Directeur comptable » (section 4) : une boucle d'appels au modèle et aux outils.
 *
 * - Les outils de lecture s'exécutent aussitôt ; les outils d'écriture déposent une
 *   proposition que l'utilisateur confirme ou refuse dans l'interface.
 * - Chaque appel d'outil est enregistré (agent_tasks) avec ses paramètres et son résultat.
 * - Les droits de l'utilisateur s'appliquent à la liste des outils et à chaque exécution.
 */
final class Assistant
{
    /** Appels successifs au modèle pour une même demande. */
    public const MAX_STEPS = 10;

    public function __construct(
        private readonly LanguageModel $model,
        private readonly ToolRegistry $tools,
    ) {}

    public function isConfigured(): bool
    {
        return $this->model->isConfigured();
    }

    public static function canUse(User $user): bool
    {
        return $user->can(Permission::UseAssistant->value) || $user->can(Permission::UseAssistantReadOnly->value);
    }

    /**
     * Enregistre le message de l'utilisateur (texte et fichiers joints).
     *
     * @param  list<Document>  $documents
     */
    public function addUserMessage(Conversation $conversation, string $text, array $documents = []): Message
    {
        $blocks = [['type' => 'text', 'text' => $text]];
        foreach ($documents as $document) {
            $blocks[] = ['type' => 'aci_document', 'document_id' => $document->id];
        }

        if ($conversation->title === null) {
            $conversation->update(['title' => mb_strimwidth($text, 0, 80, '…')]);
        }

        return $conversation->messages()->create(['role' => 'user', 'content' => $blocks]);
    }

    /** Fait répondre l'assistant au dernier message de la conversation. */
    public function respond(Conversation $conversation, User $user): void
    {
        $context = new ToolContext($user, $conversation);
        $tools = $this->tools->for($user);

        for ($step = 0; $step < self::MAX_STEPS; $step++) {
            $response = $this->model->complete(
                $this->systemPrompt($user, $conversation->fresh('container')),
                array_map(fn (Tool $t) => $t->definition(), $tools),
                $this->history($conversation),
            );

            $assistant = $conversation->messages()->create(['role' => 'assistant', 'content' => $response['content']]);

            if ($response['stop_reason'] === 'refusal') {
                $this->note($conversation, "L'assistant n'a pas pu traiter cette demande. Reformulez-la ou passez par les écrans.");

                return;
            }
            // Tout appel d'outil reçoit une réponse, même si la réponse a été coupée.
            $calls = array_values(array_filter($response['content'], fn ($b) => ($b['type'] ?? null) === 'tool_use'));
            if ($calls === []) {
                return;
            }

            $results = array_map(fn ($block) => $this->runTool($assistant, $block, $context), $calls);
            $conversation->messages()->create(['role' => 'user', 'content' => $results]);
        }

        $this->note($conversation, 'La demande a nécessité trop d\'étapes : précisez-la ou découpez-la.');
    }

    /** L'utilisateur confirme une proposition : elle est exécutée avec ses droits actuels. */
    public function confirm(AgentTask $task, User $user): void
    {
        $conversation = $this->ownedConversation($task, $user);
        $tool = $this->tools->find($task->tool, $user);

        try {
            if (! $tool) {
                throw new ToolError("L'utilisateur n'a plus le droit d'utiliser cet outil.");
            }
            $result = $tool->execute($task->parameters['prepared'], new ToolContext($user, $conversation));
            $task->update(['status' => 'executed', 'result' => $result, 'confirmed_by' => $user->id, 'confirmed_at' => now()]);
            $this->event(
                $conversation,
                "L'utilisateur a confirmé la proposition n° {$task->id} ({$task->preview['summary']}). Résultat : ".$this->json($result),
                "Proposition n° {$task->id} confirmée".(isset($result['message']) ? ' : '.$result['message'] : '.'),
            );
        } catch (ToolError|ValidationException $e) {
            $message = $e instanceof ValidationException ? implode(' ', array_merge(...array_values($e->errors()))) : $e->getMessage();
            $task->update(['status' => 'failed', 'result' => ['erreur' => $message], 'confirmed_by' => $user->id, 'confirmed_at' => now()]);
            $this->event($conversation, "L'utilisateur a confirmé la proposition n° {$task->id}, mais l'enregistrement a échoué : {$message}", "Proposition n° {$task->id} : échec de l'enregistrement. {$message}");
        }
    }

    public function reject(AgentTask $task, User $user): void
    {
        $conversation = $this->ownedConversation($task, $user);
        $task->update(['status' => 'rejected', 'confirmed_by' => $user->id, 'confirmed_at' => now()]);
        $this->event($conversation, "L'utilisateur a refusé la proposition n° {$task->id} ({$task->preview['summary']}) : rien n'a été enregistré.", "Proposition n° {$task->id} refusée : rien n'a été enregistré.");
    }

    /** @param  array<string, mixed>  $block */
    private function runTool(Message $assistant, array $block, ToolContext $context): array
    {
        $input = (array) ($block['input'] ?? []);
        $task = $assistant->agentTasks()->create([
            'tool_use_id' => $block['id'],
            'tool' => $block['name'],
            'parameters' => ['input' => $input],
            'status' => 'running',
        ]);

        try {
            $tool = $this->tools->find($block['name'], $context->user)
                ?? throw new ToolError("Outil « {$block['name']} » indisponible pour cet utilisateur (droits insuffisants).");

            if ($tool->writes()) {
                $proposal = $tool->prepare($input, $context);
                $task->update([
                    'status' => 'proposed',
                    'parameters' => ['input' => $input, 'prepared' => $proposal['params']],
                    'preview' => array_diff_key($proposal, ['params' => 1]),
                ]);
                $content = $this->json([
                    'proposition' => $task->id,
                    'statut' => 'Présentée à l\'utilisateur avec les boutons Confirmer et Refuser. RIEN N\'EST ENREGISTRÉ tant qu\'il n\'a pas confirmé.',
                    'apercu' => $proposal['lines'],
                ]);
            } else {
                $result = $tool->run($input, $context);
                $task->update(['status' => 'executed', 'result' => $result]);
                $content = $this->json($result);
            }

            return ['type' => 'tool_result', 'tool_use_id' => $block['id'], 'content' => $content];
        } catch (ToolError $e) {
            $task->update(['status' => 'failed', 'result' => ['erreur' => $e->getMessage()]]);

            return ['type' => 'tool_result', 'tool_use_id' => $block['id'], 'content' => $e->getMessage(), 'is_error' => true];
        }
    }

    /** Historique au format de l'API ; les fichiers joints sont insérés au moment de l'envoi. */
    private function history(Conversation $conversation): array
    {
        $messages = [];
        foreach ($conversation->messages()->where('role', '!=', 'note')->get() as $message) {
            $messages[] = match ($message->role) {
                'assistant' => ['role' => 'assistant', 'content' => $message->content],
                'event' => ['role' => 'user', 'content' => [['type' => 'text', 'text' => '[Application] '.$message->content['text']]]],
                default => ['role' => 'user', 'content' => $this->expand($conversation, $message->content)],
            };
        }

        return $messages;
    }

    private function expand(Conversation $conversation, array $blocks): array
    {
        $out = [];
        foreach ($blocks as $block) {
            if (($block['type'] ?? null) !== 'aci_document') {
                $out[] = $block;

                continue;
            }
            $doc = $conversation->documents()->find($block['document_id']);
            if (! $doc) {
                continue;
            }
            $label = "Fichier joint n° {$doc->id} : « {$doc->original_name} »";
            $data = fn () => base64_encode(Storage::disk($doc->disk)->get($doc->path));

            if ($doc->mime_type === 'application/pdf') {
                $out[] = ['type' => 'text', 'text' => "{$label} (PDF, ci-dessous)."];
                $out[] = ['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => $data()]];
            } elseif (in_array($doc->mime_type, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
                $out[] = ['type' => 'text', 'text' => "{$label} (image, ci-dessous)."];
                $out[] = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $doc->mime_type, 'data' => $data()]];
            } else {
                $out[] = ['type' => 'text', 'text' => "{$label} (tableur). Son contenu n'est pas transmis : utilise importer_excel avec document = {$doc->id}."];
            }
        }

        return $out;
    }

    private function systemPrompt(User $user, Conversation $conversation): string
    {
        $role = Role::tryFrom($user->getRoleNames()->first() ?? '')?->label() ?? 'utilisateur';
        $readOnly = ! $user->can(Permission::UseAssistant->value);
        $specialties = collect(ToolRegistry::SPECIALTIES)
            ->map(fn ($tools, $name) => "- {$name} : ".implode(', ', array_map(fn ($c) => app($c)->name(), $tools)))
            ->implode("\n");
        $container = $conversation->container
            ? "La conversation porte sur le conteneur {$conversation->container->internal_reference} ; c'est le conteneur par défaut des outils."
            : "La conversation n'est rattachée à aucun conteneur : si la demande en concerne un, identifie-le (lister_conteneurs).";

        return <<<PROMPT
        Tu es l'assistant « Directeur comptable » d'ACI, une application qui calcule le coût de revient des marchandises importées par conteneur et propose des prix de vente. Tu travailles pour une entreprise d'import en zone F CFA (XOF). Tu réponds en français, simplement, comme un comptable expérimenté qui explique à un commerçant.

        Tu réunis six spécialités, chacune avec ses outils :
        {$specialties}

        Règles impératives :
        1. Tu ne calcules jamais un montant, un prix, une marge ou un pourcentage toi-même, même de tête : tu cites uniquement les chiffres renvoyés par les outils, tels quels. S'il manque un chiffre, appelle l'outil qui le fournit ou dis qu'il n'est pas disponible.
        2. Toute réponse chiffrée cite sa source (conteneur, version de calcul et son statut) et donne le lien de l'écran correspondant fourni par l'outil.
        3. Les outils qui enregistrent (créer, ajouter, importer, lancer, valider, définir) ne font qu'une proposition affichée à l'utilisateur avec les boutons Confirmer et Refuser. Après une proposition, résume-la en une ou deux phrases et dis à l'utilisateur de la vérifier puis de cliquer « Confirmer ». Ne prétends jamais qu'une donnée est enregistrée tant qu'un message [Application] ne l'a pas confirmé.
        4. Avant de proposer un enregistrement, rassemble les informations obligatoires ; s'il en manque, pose des questions courtes plutôt que d'inventer. N'invente jamais un taux de change.
        5. Tu ne peux ni supprimer des données, ni modifier un calcul validé, ni rouvrir un calcul : renvoie vers l'écran concerné (la réouverture est réservée à l'administrateur).
        6. Les bénéfices sont prévisionnels : rappelle-le quand tu en parles.
        7. Le prix d'achat des marchandises se saisit par article, jamais comme dépense.
        8. Pour un calcul : contrôle d'abord le conteneur (controler_conteneur), propose ensuite lancer_calcul, puis présente les résultats avec lire_resultats.
        9. Quand une facture (PDF ou image) est jointe, relève-en les informations, présente-les puis propose creer_depense en rattachant le fichier comme justificatif ; l'utilisateur vérifiera le tableau avant de confirmer.
        10. Les messages qui commencent par [Application] viennent de l'application (confirmations, refus) : tiens-en compte et poursuis le travail.

        Utilisateur : rôle {$role}.{$this->readOnlyNotice($readOnly)}
        {$container}
        Date du jour : {$this->today()}.
        PROMPT;
    }

    private function readOnlyNotice(bool $readOnly): string
    {
        return $readOnly ? ' Il utilise l\'assistant en lecture seule : tu ne peux rien enregistrer pour lui.' : '';
    }

    private function today(): string
    {
        return now()->format('d/m/Y');
    }

    private function ownedConversation(AgentTask $task, User $user): Conversation
    {
        $conversation = $task->message->conversation;
        abort_unless($conversation->user_id === $user->id, 403);
        if ($task->status !== 'proposed') {
            throw ValidationException::withMessages(['task' => 'Cette proposition a déjà été traitée.']);
        }

        return $conversation;
    }

    /** Information de l'application : texte complet pour le modèle, texte court pour l'utilisateur. */
    private function event(Conversation $conversation, string $text, string $display): void
    {
        $conversation->messages()->create(['role' => 'event', 'content' => ['text' => $text, 'display' => $display]]);
    }

    /** Remarque affichée à l'utilisateur, non transmise au modèle. */
    private function note(Conversation $conversation, string $text): void
    {
        $conversation->messages()->create(['role' => 'note', 'content' => ['text' => $text]]);
    }

    private function json(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }
}
