<?php

namespace App\Assistant\Tools;

use App\Assistant\Tool;
use App\Assistant\ToolContext;
use App\Assistant\ToolError;
use App\Enums\Permission;
use App\Models\Container;
use App\Models\Document;
use App\Services\Items\ItemImporter;
use App\Services\Items\ItemService;
use App\Support\Format;
use Illuminate\Support\Facades\Storage;

final class ImportExcel extends Tool
{
    use ContainerParam;
    use ValidatesInput;

    public function __construct(private readonly ItemImporter $importer, private readonly ItemService $items) {}

    public function name(): string
    {
        return 'importer_excel';
    }

    public function description(): string
    {
        return 'Propose l\'import des articles d\'un fichier Excel ou CSV joint à la conversation : l\'aperçu ligne par ligne (erreurs comprises) est montré à l\'utilisateur, seules les lignes valides seront importées après confirmation.';
    }

    public function permission(): ?Permission
    {
        return Permission::ManageContainers;
    }

    public function writes(): bool
    {
        return true;
    }

    protected function properties(): array
    {
        return [
            ...$this->containerProperty(),
            'document' => ['type' => 'integer', 'description' => 'Numéro du fichier joint (indiqué dans le message de l\'utilisateur).'],
        ];
    }

    protected function required(): array
    {
        return ['document'];
    }

    public function prepare(array $input, ToolContext $context): array
    {
        $container = $context->container($this->string($input, 'conteneur'));
        $this->allow($context->user, 'update', $container, "Le conteneur {$container->internal_reference} n'est pas modifiable par cet utilisateur.");
        $document = $this->document($context, (int) ($input['document'] ?? 0));
        $preview = $this->attempt(fn () => $this->importer->preview($container, Storage::disk($document->disk)->path($document->path)));

        if ($preview['valid'] === 0) {
            throw new ToolError('Aucune ligne importable : '.collect($preview['rows'])->map(fn ($r) => "ligne {$r['line']} : ".implode(' ', $r['errors']))->take(10)->implode(' ; '));
        }

        return [
            'summary' => "Importer {$preview['valid']} article(s) de « {$document->original_name} » dans {$container->internal_reference}",
            'lines' => array_values(array_filter([
                ['Lignes valides', (string) $preview['valid']],
                $preview['invalid'] ? ['Lignes refusées (non importées)', (string) $preview['invalid']] : null,
            ])),
            'table' => [
                'head' => ['Ligne', 'Référence', 'Désignation', 'Prix', 'Qté', 'Contrôle'],
                'rows' => array_map(fn ($r) => [
                    (string) $r['line'], (string) $r['data']['reference'], (string) $r['data']['name'],
                    $r['data']['unit_price'] === null ? '' : Format::number($r['data']['unit_price'], 2),
                    (string) $r['data']['quantity_ordered'],
                    $r['errors'] ? '✗ '.implode(' ', $r['errors']) : ($r['warnings'] ? '⚠ '.implode(' ', $r['warnings']) : '✓'),
                ], $preview['rows']),
            ],
            'params' => ['container' => $container->id, 'document' => $document->id],
        ];
    }

    public function execute(array $params, ToolContext $context): array
    {
        $container = Container::findOrFail($params['container']);
        $this->allow($context->user, 'update', $container, 'Le conteneur n\'est plus modifiable.');
        $document = $this->document($context, $params['document']);

        // Nouvel aperçu : le conteneur a pu changer depuis la proposition.
        $count = $this->attempt(function () use ($container, $document) {
            $preview = $this->importer->preview($container, Storage::disk($document->disk)->path($document->path));

            return $this->importer->import($container, $preview['rows'], $this->items);
        });

        return ['message' => "{$count} article(s) importé(s).", 'ecran' => $context->url('containers.items', $container)];
    }

    private function document(ToolContext $context, int $id): Document
    {
        return $context->conversation->documents()->find($id)
            ?? throw new ToolError("Fichier joint n° {$id} introuvable dans cette conversation.");
    }
}
