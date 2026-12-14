<?php

namespace App\Http\Controllers;

use App\Models\Container;
use App\Models\Document;
use App\Models\Expense;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Téléchargement d'un document joint. Les fichiers sont privés : le droit de voir
 * le conteneur concerné est vérifié à chaque téléchargement.
 */
class DocumentController extends Controller
{
    public function show(Document $document): StreamedResponse
    {
        $container = match (true) {
            $document->documentable instanceof Expense => $document->documentable->container,
            $document->documentable instanceof Container => $document->documentable,
            default => abort(404),
        };

        Gate::authorize('view', $container);
        abort_unless(Storage::disk($document->disk)->exists($document->path), 404);

        return Storage::disk($document->disk)->response($document->path, $document->original_name);
    }
}
