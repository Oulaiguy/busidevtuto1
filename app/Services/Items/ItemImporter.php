<?php

namespace App\Services\Items;

use App\Enums\CartonMode;
use App\Models\Container;
use App\Models\Product;
use App\Support\Numbers;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Throwable;

/**
 * Import de la liste des articles depuis un fichier Excel (module 3).
 *
 * 1. preview() lit le fichier et contrôle chaque ligne, sans rien enregistrer.
 * 2. L'utilisateur vérifie l'aperçu.
 * 3. import() enregistre les lignes valides.
 */
final class ItemImporter
{
    public const MAX_ROWS = 1000;

    /** Colonnes reconnues : clé de saisie => en-têtes acceptés (normalisés). */
    private const COLUMNS = [
        'reference' => ['reference', 'ref', 'code', 'code_article'],
        'name' => ['designation', 'libelle', 'nom', 'article'],
        'category' => ['categorie', 'famille'],
        'hs_code' => ['code_sh', 'sh', 'hs', 'hs_code'],
        'description' => ['description'],
        'unit_price' => ['prix_unitaire', 'prix', 'prix_achat', 'prix_d_achat', 'prix_d_achat_unitaire', 'pu'],
        'quantity_ordered' => ['quantite_commandee', 'qte_commandee', 'quantite', 'qte'],
        'quantity_received' => ['quantite_recue', 'qte_recue'],
        'quantity_damaged' => ['quantite_endommagee', 'qte_endommagee', 'casse', 'endommagee'],
        'unit_weight' => ['poids_unitaire', 'poids', 'poids_unitaire_kg', 'poids_kg'],
        'total_weight' => ['poids_total', 'poids_total_kg'],
        'unit_volume' => ['volume_unitaire', 'volume', 'volume_unitaire_m3', 'volume_m3'],
        'total_volume' => ['volume_total', 'volume_total_m3'],
        'carton_count' => ['nb_cartons', 'nombre_de_cartons', 'cartons'],
        'pieces_per_carton' => ['pieces_par_carton', 'pcs_carton', 'pieces_carton'],
    ];

    private const REQUIRED = ['reference', 'name', 'unit_price', 'quantity_ordered'];

    /** En-têtes du modèle téléchargeable. */
    public const TEMPLATE_HEADERS = [
        'Référence', 'Désignation', 'Catégorie', 'Code SH', 'Prix unitaire', 'Quantité commandée',
        'Quantité reçue', 'Quantité endommagée', 'Poids unitaire (kg)', 'Volume unitaire (m3)',
        'Nb cartons', 'Pièces par carton',
    ];

    /**
     * Lit le fichier et renvoie l'aperçu, ligne par ligne.
     *
     * @return array{rows: list<array{line: int, data: array<string, mixed>, errors: list<string>, warnings: list<string>, new_product: bool}>, valid: int, invalid: int}
     *
     * @throws ValidationException si le fichier est illisible ou s'il manque des colonnes
     */
    public function preview(Container $container, string $path): array
    {
        $raw = $this->read($path);
        $header = array_shift($raw) ?? [];
        $map = $this->mapColumns($header);

        $missing = array_diff(self::REQUIRED, array_keys($map));
        if ($missing !== []) {
            $labels = ['reference' => 'Référence', 'name' => 'Désignation', 'unit_price' => 'Prix unitaire', 'quantity_ordered' => 'Quantité commandée'];
            throw ValidationException::withMessages([
                'file' => 'Colonnes obligatoires absentes : '.implode(', ', array_map(fn ($k) => $labels[$k], $missing)).'. Téléchargez le modèle pour voir le format attendu.',
            ]);
        }

        $existingInContainer = $container->items()->with('product')->get()->pluck('product.reference')->map(fn ($r) => mb_strtolower($r))->all();
        $catalog = Product::whereIn('reference', collect($raw)->map(fn ($r) => trim((string) ($r[$map['reference']] ?? '')))->filter()->all())
            ->get()->keyBy(fn ($p) => mb_strtolower($p->reference));

        $rows = [];
        $seen = [];

        foreach ($raw as $index => $cells) {
            if (count(array_filter($cells, fn ($c) => $c !== null && trim((string) $c) !== '')) === 0) {
                continue; // ligne vide
            }
            if (count($rows) >= self::MAX_ROWS) {
                throw ValidationException::withMessages(['file' => 'Le fichier dépasse '.self::MAX_ROWS.' lignes.']);
            }

            $line = $index + 2;
            $data = $this->rowData($cells, $map);
            $errors = $this->validateRow($data);
            $warnings = [];

            $key = mb_strtolower((string) $data['reference']);
            if ($key !== '') {
                if (isset($seen[$key])) {
                    $errors[] = "Référence en double dans le fichier (ligne {$seen[$key]}).";
                } else {
                    $seen[$key] = $line;
                }
                if (in_array($key, $existingInContainer, true)) {
                    $errors[] = 'Article déjà présent dans ce conteneur.';
                }
            }

            $product = $catalog[$key] ?? null;
            if ($product && $product->name !== $data['name']) {
                $warnings[] = "Désignation du catalogue : « {$product->name} » ; elle sera remplacée.";
            }

            $rows[] = [
                'line' => $line,
                'data' => $data,
                'errors' => $errors,
                'warnings' => $warnings,
                'new_product' => $product === null,
            ];
        }

        $invalid = count(array_filter($rows, fn ($r) => $r['errors'] !== []));

        return ['rows' => $rows, 'valid' => count($rows) - $invalid, 'invalid' => $invalid];
    }

    /**
     * Enregistre les lignes valides de l'aperçu ; tout ou rien.
     *
     * @param  list<array{data: array<string, mixed>, errors: list<string>}>  $rows
     */
    public function import(Container $container, array $rows, ItemService $items): int
    {
        $valid = array_values(array_filter($rows, fn ($r) => $r['errors'] === []));

        DB::transaction(function () use ($container, $valid, $items) {
            foreach ($valid as $row) {
                $items->create($container, $row['data']);
            }
        });

        return count($valid);
    }

    /** Écrit le modèle Excel dans un fichier temporaire et renvoie son chemin. */
    public function template(): string
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Articles');
        $sheet->fromArray([
            self::TEMPLATE_HEADERS,
            ['LED-001', 'Ampoule LED 9 W', 'Électricité', '8539.50', 1.83, 1000, 1000, 0, 0.05, 0.0004, 50, 20],
            ['MPR-001', 'Multiprise 4 prises', 'Électricité', '8536.69', 2.44, 400, 400, 10, 0.35, 0.002, 4, '100;100;110;90'],
        ]);
        foreach (range('A', 'L') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
        $sheet->getStyle('A1:L1')->getFont()->setBold(true);

        $path = tempnam(sys_get_temp_dir(), 'aci').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        return $path;
    }

    /**
     * @return list<list<mixed>>
     */
    private function read(string $path): array
    {
        try {
            $reader = IOFactory::createReaderForFile($path);
            $reader->setReadDataOnly(true);

            return $reader->load($path)->getActiveSheet()->toArray(null, true, false, false);
        } catch (Throwable) {
            throw ValidationException::withMessages(['file' => 'Fichier illisible : envoyez un fichier Excel (.xlsx, .xls) ou CSV.']);
        }
    }

    /**
     * @param  list<mixed>  $header
     * @return array<string, int> clé de saisie => index de colonne
     */
    private function mapColumns(array $header): array
    {
        $map = [];
        foreach ($header as $index => $label) {
            $normalized = Str::of((string) $label)->ascii()->lower()
                ->replaceMatches('/\(.*?\)/', '')->replaceMatches('/[^a-z0-9]+/', '_')->trim('_')->toString();

            foreach (self::COLUMNS as $key => $aliases) {
                if (! isset($map[$key]) && in_array($normalized, $aliases, true)) {
                    $map[$key] = $index;
                }
            }
        }

        return $map;
    }

    /**
     * @param  list<mixed>  $cells
     * @param  array<string, int>  $map
     * @return array<string, mixed>
     */
    private function rowData(array $cells, array $map): array
    {
        $get = fn (string $key) => isset($map[$key]) ? $cells[$map[$key]] ?? null : null;
        $text = fn (string $key) => ($v = trim((string) $get($key))) === '' ? null : $v;
        $number = fn (string $key) => Numbers::normalize($get($key));

        $piecesCell = trim((string) $get('pieces_per_carton'));
        $isList = preg_match('/[;+]/', $piecesCell) === 1;

        $data = [
            'reference' => $text('reference') ?? '',
            'name' => $text('name') ?? '',
            'category' => $text('category'),
            'hs_code' => $text('hs_code'),
            'description' => $text('description'),
            'unit_price' => $number('unit_price'),
            'quantity_ordered' => $number('quantity_ordered'),
            'quantity_received' => $number('quantity_received'),
            'quantity_damaged' => $number('quantity_damaged') ?? '0',
            'weight_mode' => $get('total_weight') !== null && $number('total_weight') !== null ? 'total' : 'unit',
            'weight' => $number('total_weight') ?? $number('unit_weight'),
            'volume_mode' => $get('total_volume') !== null && $number('total_volume') !== null ? 'total' : 'unit',
            'volume' => $number('total_volume') ?? $number('unit_volume'),
            'carton_mode' => $isList ? CartonMode::Variable->value : CartonMode::Uniform->value,
            'uniform_carton_count' => $isList ? null : $number('carton_count'),
            'uniform_pieces_per_carton' => $isList ? null : Numbers::normalize($piecesCell),
            'cartons' => $isList ? ItemRules::parseCartonList($piecesCell) : [],
        ];

        // Le code SH lu comme un nombre perd ses zéros : on garde le texte tel quel.
        if (is_float($get('hs_code'))) {
            $data['hs_code'] = (string) $get('hs_code');
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    private function validateRow(array $data): array
    {
        $validator = Validator::make($data, ItemRules::rules(), [], ItemRules::attributes());
        $errors = $validator->errors()->all();

        if ($errors === []) {
            $received = $data['quantity_received'] ?? $data['quantity_ordered'];
            if ((int) ($data['quantity_damaged'] ?? 0) > (int) $received) {
                $errors[] = 'La quantité endommagée dépasse la quantité reçue.';
            }
        }

        return $errors;
    }
}
