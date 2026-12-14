<?php

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Models\Container;
use App\Reports\ExcelRenderer;
use App\Reports\Report;
use App\Reports\ReportBuilder;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Les huit rapports du module 9 : impression directe (html), PDF et Excel.
 * Paramètre facultatif « version » pour éditer une ancienne version du calcul.
 */
class ReportController extends Controller
{
    public function show(Request $request, Container $container, string $report, string $format, ReportBuilder $builder): Response
    {
        Gate::authorize('view', $container);
        Gate::authorize($format === 'html' ? Permission::ViewReports->value : Permission::Export->value);

        $version = $request->filled('version') ? (int) $request->query('version') : null;
        $document = $builder->build($report, $container, $version);

        if ($format !== 'html') {
            activity('rapports')->performedOn($container)->causedBy($request->user())
                ->withProperties(['rapport' => $report, 'format' => $format, 'version' => $document->calculation?->version])
                ->log('Export : '.$document->title);
        }

        return match ($format) {
            'html' => response()->view('reports.document', ['report' => $document, 'print' => true]),
            'pdf' => $this->pdf($document),
            'xlsx' => response()->download(app(ExcelRenderer::class)->render($document), $document->filename('xlsx'), [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])->deleteFileAfterSend(),
        };
    }

    private function pdf(Report $report): Response
    {
        return Pdf::loadView('reports.document', ['report' => $report, 'print' => false])
            ->setPaper('a4', $report->landscape ? 'landscape' : 'portrait')
            ->download($report->filename('pdf'));
    }
}
