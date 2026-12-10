<?php

namespace App\Http\Controllers;

use App\Models\Production;
use App\Models\QrRecord;
use App\Models\QrTransaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use ZipArchive;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

class QrRecordController extends Controller
{
    public function index()
    {
        $records = QrRecord::printOrder()->get();

        return view('qr.list', compact('records'));
    }

    public function overview(Request $request)
    {
        abort_unless(in_array(User::routeRole(), ['staff', 'manager'], true), 403);

        $eggSize = $this->resolvedEggSize($request->input('egg_size'));
        $batchId = $this->resolvedBatchId($request->input('batch_id'));
        $search = mb_substr(trim((string) $request->input('search', '')), 0, 80);

        $todayProductionIds = Production::query()
            ->whereDate('production_date', today())
            ->pluck('production_id');

        $query = QrRecord::query()
            ->overviewCodes()
            ->with(['transactions' => function ($relation) use ($todayProductionIds) {
                $relation->whereIn('production_id', $todayProductionIds);
            }, 'children', 'familySizes'])
            ->whereIn('batch_id', QrRecord::BATCH_IDS);

        if ($eggSize) {
            $query->where(function ($inner) use ($eggSize) {
                $inner->where(function ($sizeCode) use ($eggSize) {
                    $sizeCode->whereIn('qr_code', QrRecord::sizeCodeList())
                        ->where('egg_size', $eggSize);
                })->orWhere(function ($parent) use ($eggSize) {
                    $parent->where('qr_kind', QrRecord::KIND_PARENT)
                        ->whereHas('familySizes', fn ($sizes) => $sizes->where('egg_size', $eggSize));
                });
            });
        } else {
            $query->where(function ($inner) {
                $inner->whereIn('egg_size', array_keys(QrRecord::SIZE_PREFIXES))
                    ->orWhere('qr_kind', QrRecord::KIND_PARENT);
            });
        }

        if ($batchId) {
            $query->where('batch_id', $batchId);
        }

        // Retrieve and prepare all displayed QR records.
        $allRows = $query
            ->orderBy('batch_id')
            ->orderByRaw("CASE qr_kind WHEN 'parent' THEN 0 ELSE 1 END")
            ->orderByRaw("CASE egg_size WHEN 'Small' THEN 1 WHEN 'Medium' THEN 2 WHEN 'Large' THEN 3 WHEN 'Extra Large' THEN 4 ELSE 5 END")
            ->orderBy('qr_code')
            ->get()
            ->map(function (QrRecord $record) use ($eggSize, $todayProductionIds) {
                $eggs = (int) $record->transactions->sum('total_eggs');
                $displaySize = (string) $record->egg_size;

                if ($record->isParent()) {
                    $childIds = $record->children
                        ->when($eggSize, fn ($children) => $children->where('egg_size', $eggSize))
                        ->pluck('id');

                    $sizeCodes = $record->familySizes
                        ->when($eggSize, fn ($rows) => $rows->where('egg_size', $eggSize))
                        ->map(fn ($row) => QrRecord::sizeCode((int) $record->batch_id, (string) $row->egg_size));

                    $sizeIds = $sizeCodes->isNotEmpty()
                        ? QrRecord::query()->whereIn('qr_code', $sizeCodes->all())->pluck('id')
                        : collect();

                    $relatedIds = $childIds->merge($sizeIds)->unique()->filter();

                    if ($relatedIds->isNotEmpty()) {
                        $eggs += (int) QrTransaction::query()
                            ->whereIn('qr_record_id', $relatedIds)
                            ->whereIn('production_id', $todayProductionIds)
                            ->sum('total_eggs');
                    }

                    $childSizes = $record->children
                        ->when($eggSize, fn ($children) => $children->where('egg_size', $eggSize))
                        ->pluck('egg_size')
                        ->unique()
                        ->values();

                    $displaySize = $eggSize
                        ?: (string) $record->egg_size
                        ?: ($childSizes->count() === 1 ? (string) $childSizes->first() : 'Mixed');
                }

                $perTray = max(1, (int) $record->eggs_per_tray);

                return [
                    'qr_code' => (string) $record->qr_code,
                    'batch_id' => (int) $record->batch_id,
                    'egg_size' => $displaySize,
                    'trays' => intdiv($eggs, $perTray),
                    'eggs' => $eggs,
                ];
            })
            ->values();

        // Search across all displayed table columns.
        if ($search !== '') {
            $allRows = $allRows->filter(function (array $row) use ($search) {
                foreach ([
                    'qr_code',
                    'batch_id',
                    'egg_size',
                    'trays',
                    'eggs',
                ] as $field) {
                    if (mb_stripos((string) $row[$field], $search) !== false) {
                        return true;
                    }
                }

                return false;
            })->values();
        }

        // Paginate the filtered results.
        $perPage = 12;
        $currentPage = LengthAwarePaginator::resolveCurrentPage();

        $rows = new LengthAwarePaginator(
            $allRows->forPage($currentPage, $perPage)->values(),
            $allRows->count(),
            $perPage,
            $currentPage,
            [
                'path' => $request->url(),
                'query' => $request->query(),
            ]
        );

        return view('qr.overview', [
            'rows' => $rows,
            'sizes' => array_keys(QrRecord::SIZE_PREFIXES),
            'batches' => QrRecord::BATCH_IDS,
            'eggSize' => $eggSize,
            'batchId' => $batchId,
            'search' => $search,
        ]);
    }

    public function print(Request $request)
    {
        $printAll = $request->boolean('all');
        $eggSize = $this->resolvedEggSize($request->input('egg_size'));
        $batchId = $this->resolvedBatchId($request->input('batch_id'));

        $query = QrRecord::printOrder();

        if ($eggSize) {
            $query->where(function ($inner) use ($eggSize) {
                $inner->where(function ($child) use ($eggSize) {
                    $child->where('qr_kind', QrRecord::KIND_CHILD)
                        ->where('egg_size', $eggSize);
                })->orWhere(function ($parent) use ($eggSize) {
                    $parent->where('qr_kind', QrRecord::KIND_PARENT)
                        ->where('egg_size', $eggSize);
                })->orWhere(function ($sizeCode) use ($eggSize) {
                    $sizeCode->where('egg_size', $eggSize)
                        ->whereIn('qr_code', QrRecord::sizeCodeList());
                });
            });
        }

        if ($batchId) {
            $query->where('batch_id', $batchId);
        }

        $records = $query->get();
        $groups = $this->groupRecords($records);
        $sizes = array_keys(QrRecord::SIZE_PREFIXES);
        $batches = QrRecord::BATCH_IDS;

        return view('qr.print', compact(
            'records',
            'groups',
            'printAll',
            'eggSize',
            'batchId',
            'sizes',
            'batches'
        ));
    }

    public function create(Request $request)
    {
        $this->ensureStaff();

        $record = $request->filled('record')
            ? QrRecord::query()->with('parent', 'children')->find($request->integer('record'))
            : null;

        $eggSize = $this->resolvedEggSize($request->input('egg_size'))
            ?? ($record && $record->isChild() ? $record->egg_size : null)
            ?? ($record && $record->isParent() ? $record->egg_size : null)
            ?? 'Small';

        $batchId = $record?->batch_id
            ?? $this->resolvedBatchId($request->input('batch_id'))
            ?? QrRecord::BATCH_IDS[0];

        $sizeParents = QrRecord::query()
            ->where('qr_kind', QrRecord::KIND_PARENT)
            ->where('batch_id', $batchId)
            ->get()
            ->filter(fn (QrRecord $row) => ! QrRecord::isBatchParentCode((string) $row->qr_code))
            ->keyBy('egg_size');

        $parent = $sizeParents->get($eggSize);
        if ($parent) {
            $parent->loadMissing(['children', 'familySizes']);
        }

        $sizeCounts = [];
        foreach (array_keys(QrRecord::SIZE_PREFIXES) as $size) {
            $sizeCounts[$size] = (int) ($sizeParents->get($size)?->tray_count ?? 0);
        }

        $existingForSize = $sizeCounts[$eggSize] ?? 0;
        $requestedTrays = is_numeric($request->input('trays')) ? (int) $request->input('trays') : null;
        $trays = $requestedTrays ?? ($existingForSize > 0 ? $existingForSize : 10);

        $children = $parent
            ? $parent->children()
                ->where('egg_size', $eggSize)
                ->orderBy('qr_code')
                ->get()
            : collect();

        return view('qr.generate', [
            'batches' => QrRecord::BATCH_IDS,
            'sizes' => array_keys(QrRecord::SIZE_PREFIXES),
            'eggsPerTray' => Production::EGGS_PER_TRAY,
            'record' => $record,
            'parent' => $parent,
            'children' => $children,
            'sizeCounts' => $sizeCounts,
            'batchId' => $batchId,
            'trays' => $trays,
            'eggSize' => $eggSize,
            'totalChildCount' => $parent ? $parent->children->count() : 0,
        ]);
    }

    public function generate(Request $request)
    {
        $this->ensureStaff();

        $data = $request->validate([
            'batch_id' => ['required', 'integer', Rule::in(QrRecord::BATCH_IDS)],
            'trays' => ['required', 'integer', 'min:1', 'max:999'],
            'egg_size' => ['required', 'string', Rule::in(array_keys(QrRecord::SIZE_PREFIXES))],
        ]);

        $batchId = (int) $data['batch_id'];
        $trays = (int) $data['trays'];
        $eggSize = $data['egg_size'];
        $parentCode = QrRecord::parentCode($batchId, $eggSize);
        $parentExisted = QrRecord::query()->where('qr_code', $parentCode)->exists();
        $existingChildren = 0;

        if ($parentExisted) {
            $existingChildren = (int) QrRecord::query()
                ->where('qr_code', $parentCode)
                ->first()
                ?->children()
                ->where('egg_size', $eggSize)
                ->count();
        }

        $parent = QrRecord::issueBatchFamily($batchId, $eggSize, $trays);
        $childQrs = QrRecord::childQrCountForTrays($trays);
        $created = max(0, $childQrs - $existingChildren);

        if ($parentExisted && $created === 0) {
            $message = 'Batch '.$batchId.' already has a batch QR ('.$trays.' '.$eggSize.' trays) and '.$childQrs.' tray QR'.($childQrs === 1 ? '' : 's').'. Tray QRs are for owner dispatch.';
        } elseif ($parentExisted) {
            $message = 'Updated Batch '.$batchId.' '.$eggSize.' to '.$trays.' trays ('.$childQrs.' tray QR'.($childQrs === 1 ? '' : 's').').';
        } else {
            $message = 'Batch QR '.$parent->qr_code.' is ready: '.$trays.' '.$eggSize.' trays and '.$childQrs.' tray QR'.($childQrs === 1 ? '' : 's').'.';
        }

        return redirect()
            ->route(User::routeRole().'.qr.create', [
                'record' => $parent->id,
                'egg_size' => $eggSize,
            ])
            ->with('success', $message);
    }

    public function download(QrRecord $record)
    {
        $this->ensureStaff();

        $svg = (string) QrCode::format('svg')
            ->size(640)
            ->margin(2)
            ->generate($record->qr_code);

        return response($svg, 200, [
            'Content-Type' => 'image/svg+xml; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$record->qr_code.'.svg"',
        ]);
    }

    public function downloadTrays(QrRecord $record, Request $request)
    {
        $this->ensureStaff();

        $parent = $record->isParent() ? $record : $record->familyParent();
        abort_unless($parent, 404);

        $eggSize = $this->resolvedEggSize($request->input('egg_size'))
            ?? (string) $parent->egg_size;

        $children = $parent->children()
            ->where('egg_size', $eggSize)
            ->orderBy('qr_code')
            ->get();

        abort_if($children->isEmpty(), 404);

        $zip = new ZipArchive();
        $path = tempnam(sys_get_temp_dir(), 'qr-trays-');
        $zipName = $path.'.zip';
        @unlink($path);

        abort_unless($zip->open($zipName, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true, 500);

        foreach ($children as $child) {
            $svg = (string) QrCode::format('svg')
                ->size(640)
                ->margin(2)
                ->generate($child->qr_code);
            $zip->addFromString($child->qr_code.'.svg', $svg);
        }

        $zip->close();

        return response()->download($zipName, $parent->qr_code.'-'.$eggSize.'-trays.zip')->deleteFileAfterSend(true);
    }

    public function label(QrRecord $record, Request $request)
    {
        $this->ensureStaff();

        $parent = $record->familyParent();
        $family = $request->boolean('family') && $parent;
        $eggSize = $this->resolvedEggSize($request->input('egg_size'))
            ?? ($record->isChild() ? $record->egg_size : null);

        if ($family) {
            $children = $parent->children()
                ->when($eggSize, fn ($query) => $query->where('egg_size', $eggSize))
                ->orderBy('qr_code')
                ->get();

            $records = $request->boolean('trays')
                ? $children
                : collect([$parent])->merge($children);
            $copies = 1;
        } else {
            $records = collect([$record]);
            $copies = max(1, min(50, $request->integer('copies', 1)));
        }

        return view('qr.label', [
            'record' => $records->first(),
            'records' => $records,
            'copies' => $copies,
            'family' => $family,
        ]);
    }

    private function ensureStaff(): void
    {
        abort_unless(User::routeRole() === 'staff', 403);
    }

    private function dateInput(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    private function resolvedEggSize(mixed $eggSize): ?string
    {
        if (! is_string($eggSize) || $eggSize === '') {
            return null;
        }

        return array_key_exists($eggSize, QrRecord::SIZE_PREFIXES) ? $eggSize : null;
    }

    private function resolvedBatchId(mixed $batchId): ?int
    {
        if ($batchId === null || $batchId === '') {
            return null;
        }

        $id = (int) $batchId;

        return in_array($id, QrRecord::BATCH_IDS, true) ? $id : null;
    }

    /**
     * @return Collection<int, array{batch_id:int, egg_size:string, title:string, records:Collection<int, QrRecord>}>
     */
    private function groupRecords(Collection $records): Collection
    {
        return $records
            ->groupBy(function (QrRecord $record) {
                return $record->batch_id.'|'.$record->egg_size;
            })
            ->map(function (Collection $items) {
                $first = $items->first();

                return [
                    'batch_id' => (int) $first->batch_id,
                    'egg_size' => (string) $first->egg_size,
                    'title' => 'Batch '.$first->batch_id.' '.$first->egg_size,
                    'records' => $items->values(),
                ];
            })
            ->values();
    }
}
