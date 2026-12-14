<?php

use App\Assistant\Assistant;
use App\Models\AgentTask;
use App\Models\Container;
use App\Models\Conversation;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

/*
 * Espace de discussion avec l'assistant (section 6), accessible depuis chaque écran.
 * La conversation se rattache au conteneur de l'écran ouvert ; l'historique est conservé.
 */
new class extends Component
{
    use WithFileUploads;

    public ?int $conversationId = null;
    public ?int $containerId = null;
    public string $text = '';
    public array $files = [];
    public bool $thinking = false;

    public function mount(): void
    {
        $routeContainer = request()->route('container');
        $this->containerId = $routeContainer instanceof Container ? $routeContainer->id : (is_numeric($routeContainer) ? (int) $routeContainer : null);

        // Reprend la dernière conversation sur ce conteneur (ou la dernière tout court).
        $this->conversationId = Conversation::where('user_id', auth()->id())
            ->when($this->containerId, fn ($q) => $q->where('container_id', $this->containerId))
            ->latest('updated_at')->value('id');
    }

    private function conversation(): ?Conversation
    {
        return $this->conversationId
            ? Conversation::where('user_id', auth()->id())->find($this->conversationId)
            : null;
    }

    public function newConversation(): void
    {
        $this->conversationId = null;
        $this->reset('text', 'files');
    }

    public function open(int $id): void
    {
        $this->conversationId = Conversation::where('user_id', auth()->id())->findOrFail($id)->id;
        $this->dispatch('assistant-updated');
    }

    public function send(Assistant $assistant): void
    {
        abort_unless(Assistant::canUse(auth()->user()), 403);
        $this->validate([
            'text' => ['required', 'string', 'max:4000'],
            'files.*' => ['file', 'max:10240', 'mimes:pdf,jpg,jpeg,png,webp,xlsx,xls,csv,txt'],
        ], [], ['text' => 'message', 'files.*' => 'fichier']);

        $conversation = $this->conversation() ?? Conversation::create([
            'user_id' => auth()->id(),
            'container_id' => $this->containerId && auth()->user()->can('view', Container::find($this->containerId)) ? $this->containerId : null,
        ]);
        $this->conversationId = $conversation->id;

        $documents = [];
        foreach ($this->files as $file) {
            $documents[] = $conversation->documents()->create([
                'type' => 'piece_jointe',
                'disk' => 'local',
                'path' => $file->store("assistant/{$conversation->id}", 'local'),
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getMimeType(),
                'size' => $file->getSize(),
                'uploaded_by' => auth()->id(),
            ]);
        }

        $assistant->addUserMessage($conversation, trim($this->text), $documents);
        $this->reset('text', 'files');

        // Le message s'affiche tout de suite ; la réponse est demandée juste après.
        $this->thinking = true;
        $this->dispatch('assistant-updated');
        $this->js('$wire.respond()');
    }

    public function respond(Assistant $assistant): void
    {
        $this->thinking = false;
        $conversation = $this->conversation();
        if (! $conversation) {
            return;
        }

        try {
            $assistant->respond($conversation, auth()->user());
        } catch (RuntimeException $e) {
            $conversation->messages()->create(['role' => 'note', 'content' => ['text' => $e->getMessage()]]);
        }
        $conversation->touch();
        $this->dispatch('assistant-updated');
    }

    public function confirm(int $taskId, Assistant $assistant): void
    {
        $task = AgentTask::findOrFail($taskId);
        try {
            $assistant->confirm($task, auth()->user());
        } catch (ValidationException $e) {
            $this->addError('task', $e->getMessage());

            return;
        }

        // L'assistant prend acte du résultat et enchaîne.
        $this->thinking = true;
        $this->js('$wire.respond()');
    }

    public function reject(int $taskId, Assistant $assistant): void
    {
        try {
            $assistant->reject(AgentTask::findOrFail($taskId), auth()->user());
        } catch (ValidationException $e) {
            $this->addError('task', $e->getMessage());
        }
        $this->dispatch('assistant-updated');
    }

    public function with(Assistant $assistant): array
    {
        $conversation = $this->conversation();
        $messages = $conversation
            ? $conversation->messages()->with('agentTasks')->get()
            : collect();
        $documents = $conversation ? $conversation->documents()->get()->keyBy('id') : collect();

        return [
            'configured' => $assistant->isConfigured(),
            'conversation' => $conversation,
            'messages' => $messages,
            'documents' => $documents,
            'history' => Conversation::where('user_id', auth()->id())->with('container')->latest('updated_at')->limit(15)->get(),
            'readOnly' => ! auth()->user()->can(\App\Enums\Permission::UseAssistant->value),
        ];
    }
}; ?>

<div x-data="{ open: $persist(false).as('aci-assistant-open') }" class="print:hidden">
    {{-- Bouton d'ouverture --}}
    <button type="button" x-show="! open" x-on:click="open = true"
        class="fixed bottom-5 right-5 z-40 rounded-full bg-indigo-600 px-5 py-3 text-sm font-medium text-white shadow-lg hover:bg-indigo-700">
        Assistant
    </button>

    {{-- Panneau --}}
    <aside x-show="open" x-cloak x-transition.opacity
        class="fixed inset-y-0 right-0 z-40 flex w-full max-w-xl flex-col border-l border-gray-200 bg-white shadow-2xl">
        <div class="flex items-center gap-2 border-b border-gray-200 px-4 py-3">
            <h2 class="font-semibold text-gray-900">Assistant</h2>
            @if ($conversation?->container)
                <span class="rounded bg-indigo-50 px-2 py-0.5 text-xs text-indigo-700">{{ $conversation->container->internal_reference }}</span>
            @endif
            <div class="ms-auto flex items-center gap-2">
                <div x-data="{ list: false }" class="relative">
                    <button type="button" x-on:click="list = ! list" class="text-sm text-gray-600 hover:text-gray-900">Historique ▾</button>
                    <div x-show="list" x-on:click.outside="list = false" x-cloak class="absolute right-0 mt-2 w-80 rounded-md bg-white py-1 text-sm shadow-lg ring-1 ring-black/5">
                        @forelse ($history as $c)
                            <button type="button" wire:click="open({{ $c->id }})" x-on:click="list = false" class="block w-full px-3 py-2 text-left hover:bg-gray-50 {{ $c->id === $conversationId ? 'bg-indigo-50' : '' }}">
                                <span class="block truncate">{{ $c->title ?? 'Conversation' }}</span>
                                <span class="text-xs text-gray-500">{{ $c->container?->internal_reference ?? 'général' }} · {{ $c->updated_at->format('d/m H:i') }}</span>
                            </button>
                        @empty
                            <p class="px-3 py-2 text-gray-500">Aucune conversation.</p>
                        @endforelse
                    </div>
                </div>
                <button type="button" wire:click="newConversation" class="text-sm text-indigo-600 hover:text-indigo-800">Nouvelle</button>
                <button type="button" x-on:click="open = false" class="ms-1 text-gray-400 hover:text-gray-600" aria-label="Fermer">✕</button>
            </div>
        </div>

        <div class="flex-1 space-y-4 overflow-y-auto px-4 py-4 text-sm" id="assistant-messages"
             x-init="$nextTick(() => $el.scrollTop = $el.scrollHeight)"
             x-on:assistant-updated.window="$nextTick(() => $el.scrollTop = $el.scrollHeight)">
            @if (! $configured)
                <div class="rounded-md bg-amber-50 p-3 text-amber-900">
                    L'assistant n'est pas encore configuré : l'administrateur doit renseigner la clé d'API (<code>ANTHROPIC_API_KEY</code>) dans la configuration du serveur. Toutes les fonctions restent disponibles par les écrans.
                </div>
            @elseif ($messages->isEmpty())
                <div class="space-y-2 text-gray-600">
                    <p>Posez votre question ou décrivez ce que vous voulez faire. Exemples :</p>
                    <ul class="list-disc ps-5 space-y-1">
                        <li>« Enregistre un nouveau conteneur. »</li>
                        <li>« Voici mes frais de douane. » (joignez la facture)</li>
                        <li>« Calcule le coût réel de mes ampoules. »</li>
                        <li>« Propose-moi une marge de 20 % pour les détaillants. »</li>
                        <li>« Compare le coût de mes deux derniers conteneurs. »</li>
                        <li>« Montre-moi les articles qui me rapportent le plus. »</li>
                    </ul>
                    <p class="text-xs text-gray-500">L'assistant ne calcule rien lui-même : tous les montants viennent du moteur de calcul. Rien n'est enregistré sans votre confirmation.@if ($readOnly) Vous l'utilisez en lecture seule.@endif</p>
                </div>
            @endif

            @foreach ($messages as $message)
                @php $content = $message->content; @endphp
                @if ($message->role === 'user' && ($content[0]['type'] ?? null) !== 'tool_result')
                    <div class="ms-10 rounded-lg bg-indigo-600 px-3 py-2 text-white" wire:key="m-{{ $message->id }}">
                        @foreach ($content as $block)
                            @if ($block['type'] === 'text')
                                <p class="whitespace-pre-line">{{ $block['text'] }}</p>
                            @elseif ($block['type'] === 'aci_document' && ($doc = $documents[$block['document_id']] ?? null))
                                <p class="mt-1 text-xs text-indigo-100">📎 {{ $doc->original_name }}</p>
                            @endif
                        @endforeach
                    </div>
                @elseif ($message->role === 'assistant')
                    <div class="me-6 space-y-2" wire:key="m-{{ $message->id }}">
                        @foreach ($content as $block)
                            @if ($block['type'] === 'text' && trim($block['text']) !== '')
                                <div class="aci-md rounded-lg bg-gray-100 px-3 py-2 text-gray-900">{!! Str::markdown($block['text'], ['html_input' => 'strip', 'allow_unsafe_links' => false]) !!}</div>
                            @endif
                        @endforeach
                        @foreach ($message->agentTasks as $task)
                            @if ($task->preview)
                                <div wire:key="t-{{ $task->id }}" @class([
                                    'rounded-lg border p-3',
                                    'border-indigo-300 bg-indigo-50' => $task->status === 'proposed',
                                    'border-green-300 bg-green-50' => $task->status === 'executed',
                                    'border-gray-200 bg-gray-50 opacity-75' => $task->status === 'rejected',
                                    'border-red-300 bg-red-50' => $task->status === 'failed',
                                ])>
                                    <p class="font-medium text-gray-900">Proposition n° {{ $task->id }} : {{ $task->preview['summary'] }}</p>
                                    <dl class="mt-2 grid grid-cols-3 gap-x-3 gap-y-1 text-xs">
                                        @foreach ($task->preview['lines'] as [$label, $value])
                                            <dt class="text-gray-500">{{ $label }}</dt>
                                            <dd class="col-span-2 text-gray-900">{{ $value }}</dd>
                                        @endforeach
                                    </dl>
                                    @if (! empty($task->preview['table']))
                                        <div class="mt-2 max-h-56 overflow-auto rounded border border-gray-200 bg-white">
                                            <table class="min-w-full text-xs">
                                                <thead class="bg-gray-50"><tr>@foreach ($task->preview['table']['head'] as $h)<th class="px-2 py-1 text-left font-medium text-gray-600">{{ $h }}</th>@endforeach</tr></thead>
                                                <tbody class="divide-y divide-gray-100">
                                                    @foreach ($task->preview['table']['rows'] as $row)
                                                        <tr>@foreach ($row as $cell)<td class="px-2 py-1">{{ $cell }}</td>@endforeach</tr>
                                                    @endforeach
                                                </tbody>
                                            </table>
                                        </div>
                                    @endif
                                    @if ($task->status === 'proposed')
                                        <div class="mt-3 flex gap-2">
                                            <button type="button" wire:click="confirm({{ $task->id }})" wire:loading.attr="disabled" class="rounded-md bg-indigo-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-indigo-700">Confirmer</button>
                                            <button type="button" wire:click="reject({{ $task->id }})" wire:loading.attr="disabled" class="rounded-md bg-white px-3 py-1.5 text-xs font-semibold text-gray-700 ring-1 ring-gray-300 hover:bg-gray-50">Refuser</button>
                                        </div>
                                    @else
                                        <p class="mt-2 text-xs {{ $task->status === 'failed' ? 'text-red-700' : 'text-gray-600' }}">
                                            {{ ['executed' => '✓ Confirmé et enregistré', 'rejected' => 'Refusé : rien n\'a été enregistré', 'failed' => '✗ Échec : '.($task->result['erreur'] ?? '')][$task->status] ?? $task->status }}
                                            @if ($task->confirmed_at) · {{ $task->confirmed_at->format('d/m H:i') }} @endif
                                        </p>
                                    @endif
                                </div>
                            @else
                                <p class="text-xs text-gray-400" wire:key="t-{{ $task->id }}">
                                    {{ $task->status === 'failed' ? '⚠' : '⚙' }} {{ $task->tool }}{{ $task->status === 'failed' ? ' : '.($task->result['erreur'] ?? '') : '' }}
                                </p>
                            @endif
                        @endforeach
                    </div>
                @elseif (in_array($message->role, ['event', 'note'], true))
                    <p class="text-center text-xs italic text-gray-500" wire:key="m-{{ $message->id }}">{{ $message->content['display'] ?? $message->content['text'] }}</p>
                @endif
            @endforeach

            @error('task')<p class="text-xs text-red-700">{{ $message }}</p>@enderror

            <div wire:loading.flex wire:target="respond" class="items-center gap-2 text-gray-500">
                <span class="inline-block h-2 w-2 animate-pulse rounded-full bg-indigo-500"></span> L'assistant réfléchit…
            </div>
        </div>

        @if ($configured)
            <form wire:submit="send" class="border-t border-gray-200 p-3 space-y-2" x-on:submit="$dispatch('assistant-updated')">
                <textarea wire:model="text" rows="2" placeholder="Votre demande…" aria-label="Votre demande"
                    x-on:keydown.enter="if (! $event.shiftKey) { $event.preventDefault(); $el.form.requestSubmit() }"
                    class="block w-full resize-none rounded-md border-gray-300 text-sm shadow-sm"></textarea>
                <x-input-error :messages="$errors->get('text')" />
                <x-input-error :messages="$errors->get('files.*')" />
                <div class="flex items-center gap-2">
                    <label class="cursor-pointer text-xs text-gray-600 hover:text-gray-900">
                        📎 Joindre (Excel, PDF, image)
                        <input type="file" wire:model="files" multiple class="hidden" accept=".pdf,.jpg,.jpeg,.png,.webp,.xlsx,.xls,.csv">
                    </label>
                    @foreach ($files as $f)
                        <span class="truncate text-xs text-gray-500 max-w-[8rem]">{{ $f->getClientOriginalName() }}</span>
                    @endforeach
                    <x-primary-button class="ms-auto" wire:loading.attr="disabled" wire:target="send,respond,files">Envoyer</x-primary-button>
                </div>
            </form>
        @endif
    </aside>
</div>
