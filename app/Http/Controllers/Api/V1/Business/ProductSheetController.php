<?php

namespace App\Http\Controllers\Api\V1\Business;

use App\Enums\FoodType;
use App\Http\Controllers\Api\V1\Business\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Support\ApiResponse;
use App\Support\SimpleXlsx;
use App\Support\TablePdf;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;
use ZipArchive;

/**
 * The menu as a file: download every product as Excel (to change prices in one
 * go) or as a PDF menu card, and upload the Excel back. The upload first shows
 * what will change; nothing is saved until the owner says "Apply".
 *
 * Rows are matched by the ID column. A row with no ID and a name + price is a
 * new product. Products missing from the file are left alone (never deleted).
 */
class ProductSheetController extends Controller
{
    use ResolvesBusiness;

    /** The Excel columns, in order. */
    private const HEAD = ['ID', 'Name', 'Category', 'Price', 'MRP', 'Food type', 'In stock', 'Visible', 'Description'];

    private const MAX_ROWS = 2000;

    /** POST /business/products/export {format: xlsx|pdf} → a 15-minute download link. */
    public function export(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $data = $request->validate(['format' => ['required', Rule::in(['xlsx', 'pdf'])]]);

        $key = Crypt::encryptString((string) json_encode([
            'kind' => 'products',
            'business' => $business->id,
            'format' => $data['format'],
            'expires' => now()->addMinutes(15)->timestamp,
        ]));

        return ApiResponse::success([
            'url' => route('products.download', ['key' => $key]),
            'filename' => $this->filename($business, $data['format']),
        ], 'Your file is ready.');
    }

    /** GET /products/download?key=… — no sign-in; the sealed link is the key. */
    public function download(Request $request): Response
    {
        try {
            $job = json_decode(Crypt::decryptString((string) $request->query('key', '')), true);
        } catch (DecryptException) {
            $job = null;
        }
        if (! is_array($job) || ($job['kind'] ?? null) !== 'products' || ($job['expires'] ?? 0) < now()->timestamp) {
            return response('This download link has expired. Download again.', 410, ['Content-Type' => 'text/plain']);
        }
        $business = Business::find($job['business']);
        if ($business === null) {
            abort(404);
        }
        $name = $this->filename($business, $job['format']);

        if ($job['format'] === 'xlsx') {
            return response($this->xlsx($business), 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="'.$name.'"',
                'Cache-Control' => 'no-store',
            ]);
        }

        return response($this->pdf($business), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * POST /business/products/import (multipart: file=.xlsx|.csv, apply=0|1)
     * apply=0 → the list of changes only. apply=1 → save them.
     */
    public function import(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $request->validate([
            'file' => ['required', 'file', 'max:4096'],
            'apply' => ['nullable', 'boolean'],
        ]);
        $file = $request->file('file');
        $ext = strtolower((string) $file->getClientOriginalExtension());
        if (! in_array($ext, ['xlsx', 'csv'], true)) {
            return ApiResponse::error('Upload the Excel (.xlsx) or .csv file you downloaded.', status: 422);
        }

        $rows = $ext === 'csv' ? $this->readCsv($file->getRealPath()) : $this->readXlsx($file->getRealPath());
        if ($rows === null) {
            return ApiResponse::error('Could not read this file. Download the Excel again and edit that one.', status: 422);
        }
        $plan = $this->plan($business, $rows);
        if ($plan === null) {
            return ApiResponse::error('The first row must have the column names (ID, Name, Price …). Download the Excel again and edit that one.', status: 422);
        }

        $apply = filter_var($request->input('apply', false), FILTER_VALIDATE_BOOL);
        if ($apply && $plan['errors'] === []) {
            $this->save($business, $plan, $request->user()->id);
        }

        return ApiResponse::success([
            'applied' => $apply && $plan['errors'] === [],
            'updates' => array_map(fn ($u) => array_diff_key($u, ['product' => 1, 'set' => 1]), $plan['updates']),
            'creates' => array_map(fn ($c) => array_diff_key($c, ['set' => 1]), $plan['creates']),
            'errors' => $plan['errors'],
            'unchanged' => $plan['unchanged'],
        ], $apply ? 'Menu updated.' : 'Check the changes.');
    }

    // ── Files out ───────────────────────────────────────────────────────

    private function xlsx(Business $business): string
    {
        $rows = [self::HEAD];
        foreach ($this->products($business) as $p) {
            $rows[] = [
                $p->uuid,
                $p->name,
                $p->category?->name ?? '',
                (float) $p->selling_price,
                $p->mrp !== null ? (float) $p->mrp : null,
                $p->food_type?->label() ?? '',
                $p->in_stock ? 'Yes' : 'No',
                $p->is_visible ? 'Yes' : 'No',
                (string) ($p->description ?? ''),
            ];
        }
        $help = [
            ['How to use this file'],
            ['1. Change Name, Category, Price, MRP, Food type, In stock or Visible on the Products sheet.'],
            ['2. Do not change the ID column. It tells Listee which product the row is.'],
            ['3. For a new product, leave ID empty and fill Name, Category and Price.'],
            ['4. Food type: Veg, Non-veg or Egg. In stock / Visible: Yes or No.'],
            ['5. Save, then upload it in Products → Upload Excel. You will see the changes before they are saved.'],
            ['Deleting a row here does not delete the product.'],
        ];

        return (new SimpleXlsx)
            ->sheet('Products', $rows, [38, 32, 22, 10, 10, 11, 10, 10, 50])
            ->sheet('Help', $help, [100])
            ->render();
    }

    private function pdf(Business $business): string
    {
        $pdf = new TablePdf($business->name, 'Menu · '.now()->format('d M Y'));
        $groups = $this->products($business)->filter(fn (Product $p) => $p->is_visible)
            ->groupBy(fn (Product $p) => $p->category?->name ?? 'Other');
        foreach ($groups as $category => $items) {
            $pdf->heading((string) $category);
            $pdf->table(
                [['Item', 6, 'l'], ['Type', 1.4, 'l'], ['Price', 1.6, 'r']],
                $items->map(fn (Product $p) => [
                    $p->name.($p->in_stock ? '' : '  (sold out)'),
                    $p->food_type?->label() ?? '',
                    '₹'.$this->money((float) $p->selling_price),
                ])->values()->all(),
            );
        }
        if ($groups->isEmpty()) {
            $pdf->note('No products on the menu yet.');
        }

        return $pdf->render();
    }

    /** @return \Illuminate\Support\Collection<int, Product> */
    private function products(Business $business)
    {
        return $business->products()->with('category')->get()
            ->sortBy([fn ($a, $b) => ($a->category?->position ?? 9999) <=> ($b->category?->position ?? 9999), ['position', 'asc'], ['name', 'asc']])
            ->values();
    }

    private function filename(Business $business, string $format): string
    {
        $slug = Str::slug($business->name) ?: 'shop';

        return $format === 'pdf' ? "{$slug}-menu-card.pdf" : "{$slug}-products.xlsx";
    }

    private function money(float $v): string
    {
        return fmod($v, 1.0) === 0.0 ? number_format($v, 0) : number_format($v, 2);
    }

    // ── File in ─────────────────────────────────────────────────────────

    /**
     * Compare the file with the menu.
     *
     * @param  list<list<string>>  $rows
     * @return array{updates: list<array<string, mixed>>, creates: list<array<string, mixed>>, errors: list<array{row: int, message: string}>, unchanged: int}|null
     */
    private function plan(Business $business, array $rows): ?array
    {
        $head = array_map(fn ($h) => strtolower(trim((string) $h)), $rows[0] ?? []);
        $col = [];
        foreach (['id' => 'id', 'name' => 'name', 'category' => 'category', 'price' => 'price', 'mrp' => 'mrp', 'food type' => 'food', 'in stock' => 'stock', 'visible' => 'visible', 'description' => 'description'] as $label => $key) {
            $i = array_search($label, $head, true);
            if ($i !== false) {
                $col[$key] = $i;
            }
        }
        if (! isset($col['name']) || ! isset($col['price'])) {
            return null;
        }

        $products = $business->products()->with('category')->get()->keyBy('uuid');
        $categories = $business->productCategories()->get()->keyBy(fn ($c) => mb_strtolower(trim($c->name)));
        $updates = $creates = $errors = [];
        $unchanged = 0;
        $seen = [];

        foreach (array_slice($rows, 1, self::MAX_ROWS) as $i => $row) {
            $line = $i + 2;
            $cell = fn (string $k) => isset($col[$k]) ? trim((string) ($row[$col[$k]] ?? '')) : null;
            $id = $cell('id') ?? '';
            $name = $cell('name') ?? '';
            if ($id === '' && $name === '' && trim(implode('', $row)) === '') {
                continue;
            }

            $set = [];
            $problems = [];
            if ($name !== '') {
                $set['name'] = mb_substr($name, 0, 150);
            }
            foreach (['price' => 'selling_price', 'mrp' => 'mrp'] as $k => $field) {
                $raw = $cell($k);
                if ($raw === null || ($raw === '' && $k === 'mrp')) {
                    if ($k === 'mrp' && $raw === '') {
                        $set['mrp'] = null;
                    }

                    continue;
                }
                $num = str_replace([',', '₹', 'Rs.', 'Rs', ' '], '', $raw);
                if (! is_numeric($num) || (float) $num < 0 || (float) $num > 1000000) {
                    $problems[] = ucfirst($k).' "'.$raw.'" is not a number';
                } else {
                    $set[$field] = round((float) $num, 2);
                }
            }
            if (($food = $cell('food')) !== null) {
                $f = strtolower(str_replace(['-', ' ', '_'], '', $food));
                $set['food_type'] = match ($f) {
                    '' => null,
                    'veg' => FoodType::Veg,
                    'nonveg' => FoodType::NonVeg,
                    'egg' => FoodType::Egg,
                    default => false,
                };
                if ($set['food_type'] === false) {
                    unset($set['food_type']);
                    $problems[] = 'Food type "'.$food.'" should be Veg, Non-veg or Egg';
                }
            }
            foreach (['stock' => 'in_stock', 'visible' => 'is_visible'] as $k => $field) {
                $raw = $cell($k);
                if ($raw === null || $raw === '') {
                    continue;
                }
                $yes = in_array(strtolower($raw), ['yes', 'y', '1', 'true', 'on', 'haan', 'ha'], true);
                $no = in_array(strtolower($raw), ['no', 'n', '0', 'false', 'off', 'nahi', 'na'], true);
                if (! $yes && ! $no) {
                    $problems[] = ($k === 'stock' ? 'In stock' : 'Visible').' should be Yes or No';
                } else {
                    $set[$field] = $yes;
                }
            }
            if (($desc = $cell('description')) !== null) {
                $set['description'] = $desc === '' ? null : mb_substr($desc, 0, 1000);
            }
            $categoryName = $cell('category');

            if ($problems !== []) {
                $errors[] = ['row' => $line, 'message' => ($name !== '' ? $name.': ' : '').implode('; ', $problems)];

                continue;
            }

            if ($id !== '') {
                /** @var Product|null $product */
                $product = $products->get($id);
                if ($product === null) {
                    $errors[] = ['row' => $line, 'message' => ($name ?: $id).': this ID is not in your menu. Leave ID empty for a new product.'];

                    continue;
                }
                if (isset($seen[$id])) {
                    $errors[] = ['row' => $line, 'message' => $product->name.': this product is in the file twice (row '.$seen[$id].').'];

                    continue;
                }
                $seen[$id] = $line;

                $changes = [];
                foreach ($set as $field => $value) {
                    $old = $product->{$field};
                    $same = match ($field) {
                        'selling_price', 'mrp' => ($old === null && $value === null) || ($old !== null && $value !== null && abs((float) $old - (float) $value) < 0.005),
                        'description' => (string) ($old ?? '') === (string) ($value ?? ''),
                        default => $old === $value,
                    };
                    if (! $same) {
                        $changes[] = ['field' => $this->label($field), 'from' => $this->show($old), 'to' => $this->show($value)];
                    } else {
                        unset($set[$field]);
                    }
                }
                if ($categoryName !== null && $categoryName !== '' && mb_strtolower($categoryName) !== mb_strtolower((string) $product->category?->name)) {
                    $set['category'] = $categoryName;
                    $changes[] = ['field' => 'Category', 'from' => (string) ($product->category?->name ?? '—'), 'to' => $categoryName.($categories->has(mb_strtolower($categoryName)) ? '' : ' (new)')];
                }
                if ($changes === []) {
                    $unchanged++;

                    continue;
                }
                $updates[] = ['row' => $line, 'id' => $id, 'name' => $product->name, 'changes' => $changes, 'product' => $product, 'set' => $set];

                continue;
            }

            if ($name === '' || ! isset($set['selling_price'])) {
                $errors[] = ['row' => $line, 'message' => ($name ?: 'Row '.$line).': a new product needs a Name and a Price.'];

                continue;
            }
            $cat = $categoryName !== null && $categoryName !== '' ? $categoryName : 'Other';
            $set['category'] = $cat;
            $creates[] = [
                'row' => $line,
                'name' => $set['name'],
                'price' => $this->show($set['selling_price']),
                'category' => $cat.($categories->has(mb_strtolower($cat)) ? '' : ' (new)'),
                'set' => $set,
            ];
        }

        return ['updates' => $updates, 'creates' => $creates, 'errors' => $errors, 'unchanged' => $unchanged];
    }

    /** @param array{updates: list<array<string, mixed>>, creates: list<array<string, mixed>>} $plan */
    private function save(Business $business, array $plan, int $userId): void
    {
        DB::transaction(function () use ($business, $plan, $userId): void {
            $categories = $business->productCategories()->get()->keyBy(fn ($c) => mb_strtolower(trim($c->name)));
            $category = function (string $name) use ($business, &$categories): ProductCategory {
                $key = mb_strtolower(trim($name));
                if (! $categories->has($key)) {
                    $categories->put($key, $business->productCategories()->create([
                        'name' => mb_substr(trim($name), 0, 100),
                        'position' => (int) $business->productCategories()->max('position') + 1,
                    ]));
                }

                return $categories->get($key);
            };

            foreach ($plan['updates'] as $u) {
                /** @var Product $product */
                $product = $u['product'];
                $set = $u['set'];
                if (isset($set['category'])) {
                    $set['product_category_id'] = $category($set['category'])->id;
                    unset($set['category']);
                }
                $product->fill($set + ['updated_by' => $userId])->save();
            }

            $position = (int) $business->products()->max('position');
            foreach ($plan['creates'] as $c) {
                $set = $c['set'];
                $cat = $category($set['category']);
                unset($set['category']);
                $business->products()->create($set + [
                    'product_category_id' => $cat->id,
                    'in_stock' => $set['in_stock'] ?? true,
                    'is_visible' => $set['is_visible'] ?? true,
                    'position' => ++$position,
                    'created_by' => $userId,
                    'updated_by' => $userId,
                ]);
            }
        });
    }

    private function label(string $field): string
    {
        return match ($field) {
            'selling_price' => 'Price',
            'mrp' => 'MRP',
            'food_type' => 'Food type',
            'in_stock' => 'In stock',
            'is_visible' => 'Visible',
            'description' => 'Description',
            default => 'Name',
        };
    }

    private function show(mixed $v): string
    {
        return match (true) {
            $v === null => '—',
            is_bool($v) => $v ? 'Yes' : 'No',
            $v instanceof FoodType => $v->label(),
            is_numeric($v) => '₹'.$this->money((float) $v),
            default => Str::limit((string) $v, 60),
        };
    }

    /** @return list<list<string>>|null */
    private function readCsv(string $path): ?array
    {
        $h = fopen($path, 'r');
        if ($h === false) {
            return null;
        }
        $rows = [];
        while (($r = fgetcsv($h, 0, ',', '"', '')) !== false && count($rows) <= self::MAX_ROWS) {
            $rows[] = array_map(fn ($c) => (string) $c, $r);
        }
        fclose($h);
        if (isset($rows[0][0])) {
            $rows[0][0] = preg_replace('/^\xEF\xBB\xBF/', '', $rows[0][0]) ?? $rows[0][0];
        }

        return $rows === [] ? null : $rows;
    }

    /**
     * The first sheet of an .xlsx, as rows of text. Handles shared strings,
     * inline strings and numbers; empty cells keep their column.
     *
     * @return list<list<string>>|null
     */
    private function readXlsx(string $path): ?array
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            return null;
        }
        $shared = [];
        $ss = $zip->getFromName('xl/sharedStrings.xml');
        if ($ss !== false) {
            $xml = @simplexml_load_string($ss, options: LIBXML_NONET);
            foreach ($xml?->si ?? [] as $si) {
                $text = isset($si->t) ? (string) $si->t : '';
                foreach ($si->r ?? [] as $r) {
                    $text .= (string) $r->t;
                }
                $shared[] = $text;
            }
        }
        $sheetPath = $this->firstSheetPath($zip) ?? 'xl/worksheets/sheet1.xml';
        $sheet = $zip->getFromName($sheetPath);
        $zip->close();
        if ($sheet === false) {
            return null;
        }
        $xml = @simplexml_load_string($sheet, options: LIBXML_NONET);
        if ($xml === false || ! isset($xml->sheetData)) {
            return null;
        }

        $rows = [];
        foreach ($xml->sheetData->row as $row) {
            $cells = [];
            foreach ($row->c as $c) {
                $ref = (string) $c['r'];
                $letters = preg_replace('/\d+/', '', $ref) ?: '';
                $idx = 0;
                foreach (str_split(strtoupper($letters)) as $ch) {
                    $idx = $idx * 26 + (ord($ch) - 64);
                }
                $idx = $letters === '' ? count($cells) : $idx - 1;
                $type = (string) $c['t'];
                $value = match ($type) {
                    's' => $shared[(int) $c->v] ?? '',
                    'inlineStr' => (string) ($c->is->t ?? ''),
                    'b' => ((string) $c->v) === '1' ? 'Yes' : 'No',
                    default => (string) $c->v,
                };
                $cells[$idx] = $value;
            }
            if ($cells === []) {
                $rows[] = [];

                continue;
            }
            $line = array_fill(0, max(array_keys($cells)) + 1, '');
            foreach ($cells as $k => $v) {
                $line[$k] = $v;
            }
            $rows[] = $line;
            if (count($rows) > self::MAX_ROWS) {
                break;
            }
        }

        return $rows === [] ? null : $rows;
    }

    private function firstSheetPath(ZipArchive $zip): ?string
    {
        $wb = $zip->getFromName('xl/workbook.xml');
        $rels = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($wb === false || $rels === false) {
            return null;
        }
        if (! preg_match('/<sheet\b[^>]*\br:id="([^"]+)"/', $wb, $m)) {
            return null;
        }
        if (! preg_match('/<Relationship\b[^>]*\bId="'.preg_quote($m[1], '/').'"[^>]*\bTarget="([^"]+)"/', $rels, $t)
            && ! preg_match('/<Relationship\b[^>]*\bTarget="([^"]+)"[^>]*\bId="'.preg_quote($m[1], '/').'"/', $rels, $t)) {
            return null;
        }
        $target = ltrim($t[1], '/');

        return str_starts_with($target, 'xl/') ? $target : 'xl/'.$target;
    }
}
