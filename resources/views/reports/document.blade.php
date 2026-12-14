@php use App\Reports\CellFormatter; @endphp
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <title>{{ $report->title }} — {{ $report->container->internal_reference }}</title>
    <style>
        @page { size: A4 {{ $report->landscape ? 'landscape' : 'portrait' }}; margin: 12mm 10mm; }
        body { font-family: 'DejaVu Sans', Arial, sans-serif; font-size: {{ $report->landscape ? '8pt' : '9pt' }}; color: #111827; margin: 0; }
        .screen { max-width: 1200px; margin: 0 auto; padding: 16px; }
        h1 { font-size: 15pt; margin: 0 0 2px; }
        .app { color: #6b7280; font-size: 8pt; margin-bottom: 8px; }
        table.meta { border-collapse: collapse; margin-bottom: 8px; }
        table.meta td { padding: 1px 12px 1px 0; vertical-align: top; }
        table.meta td.k { font-weight: bold; white-space: nowrap; }
        .notice { border: 1px solid #f59e0b; background: #fffbeb; color: #92400e; padding: 4px 6px; margin: 4px 0; font-weight: bold; }
        h2 { font-size: 11pt; margin: 14px 0 4px; }
        table.data { width: 100%; border-collapse: collapse; }
        table.data th { background: #e5e7eb; text-align: left; padding: 3px 4px; border: 1px solid #d1d5db; font-size: 0.95em; }
        table.data td { padding: 2px 4px; border: 1px solid #e5e7eb; }
        table.data .n { text-align: right; white-space: nowrap; }
        table.data tr.total td { font-weight: bold; border-top: 2px solid #6b7280; background: #f9fafb; }
        table.data td.neg { color: #b91c1c; }
        thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
        .note { font-style: italic; color: #4b5563; margin-top: 3px; }
        .empty { color: #6b7280; font-style: italic; }
        .toolbar { margin-bottom: 12px; display: flex; gap: 8px; }
        .toolbar button, .toolbar a { font: inherit; font-size: 10pt; padding: 6px 12px; border-radius: 6px; border: 1px solid #d1d5db; background: #fff; color: #111827; text-decoration: none; cursor: pointer; }
        .toolbar button { background: #4f46e5; color: #fff; border-color: #4f46e5; }
        @media print { .toolbar { display: none; } .screen { padding: 0; max-width: none; } }
    </style>
</head>
<body>
<div class="{{ $print ? 'screen' : '' }}">
    @if ($print)
        <div class="toolbar">
            <button type="button" onclick="window.print()">Imprimer</button>
            <a href="{{ route('containers.reports', $report->container) }}">← Retour aux rapports</a>
        </div>
    @endif

    <h1>{{ $report->title }}</h1>
    <div class="app">{{ config('app.name') }}</div>

    <table class="meta">
        @foreach ($report->meta as $label => $value)
            <tr><td class="k">{{ $label }}</td><td>{{ $value }}</td></tr>
        @endforeach
    </table>

    @foreach ($report->notices as $notice)
        <div class="notice">{{ $notice }}</div>
    @endforeach

    @foreach ($report->tables as $table)
        <h2>{{ $table->title }}</h2>
        @if (empty($table->rows))
            <p class="empty">Aucune ligne.</p>
        @else
            <table class="data">
                <thead>
                    <tr>
                        @foreach ($table->columns as $column)
                            <th @class(['n' => $column->numeric()])>{{ $column->label }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($table->rows as $row)
                        <tr>
                            @foreach ($table->columns as $i => $column)
                                @php $v = $row[$i] ?? null; @endphp
                                <td @class(['n' => $column->numeric(), 'neg' => $column->numeric() && is_numeric((string) $v) && (float) (string) $v < 0])>{{ CellFormatter::display($column, $v) }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                    @if ($table->footer !== null)
                        <tr class="total">
                            @foreach ($table->columns as $i => $column)
                                <td @class(['n' => $column->numeric()])>{{ CellFormatter::display($column, $table->footer[$i] ?? null) }}</td>
                            @endforeach
                        </tr>
                    @endif
                </tbody>
            </table>
        @endif
        @if ($table->note)
            <p class="note">{{ $table->note }}</p>
        @endif
    @endforeach
</div>
</body>
</html>
