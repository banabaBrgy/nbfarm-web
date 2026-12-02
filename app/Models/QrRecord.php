<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class QrRecord extends Model
{
    protected $table = 'qr_records';

    public const BATCH_IDS = [1, 2, 3];

    public const SIZE_PREFIXES = [
        'Small' => 'QRS',
        'Medium' => 'QRM',
        'Large' => 'QRL',
        'Extra Large' => 'QRXL',
    ];

    public const PARENT_SUFFIXES = [
        'Small' => 'S',
        'Medium' => 'M',
        'Large' => 'L',
        'Extra Large' => 'XL',
    ];

    public const KIND_PARENT = 'parent';

    public const KIND_CHILD = 'child';

    public const KIND_SIZE = 'size';

    public const KIND_LEGACY = 'legacy';

    protected $fillable = [
        'production_id',
        'parent_id',
        'batch_id',
        'qr_code',
        'qr_kind',
        'qr_date',
        'egg_size',
        'tray_count',
        'eggs_per_tray',
        'harvested_at',
        'dispatched_at',
    ];

    protected $casts = [
        'qr_date' => 'date',
        'harvested_at' => 'datetime',
        'dispatched_at' => 'datetime',
    ];

    public function production()
    {
        return $this->belongsTo(Production::class,'production_id','production_id');
    }

    public function parent()
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children()
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('qr_code');
    }

    public function familySizes()
    {
        return $this->hasMany(QrFamilySize::class, 'parent_id');
    }

    public static function childQrCountForTrays(int $trays): int
    {
        return max(0, $trays);
    }

    public static function generateHint(int $trays, string $eggSize): string
    {
        $sizeName = $eggSize === 'Extra Large' ? 'XL' : $eggSize;
        $children = self::childQrCountForTrays($trays);

        if ($trays < 1) {
            return '1 batch QR + 0 tray QRs ('.$sizeName.')';
        }

        return '1 batch QR ('.$trays.' tray'.($trays === 1 ? '' : 's').') + '.$children.' tray QR'.($children === 1 ? '' : 's').' ('.$sizeName.')';
    }

    public function sizeTotal(?string $eggSize = null): int
    {
        $query = $this->familySizes();

        if ($eggSize) {
            return (int) $query->where('egg_size', $eggSize)->value('tray_count');
        }

        return (int) $query->sum('tray_count');
    }

    public function sizeRemaining(?string $eggSize = null): int
    {
        $rows = $eggSize
            ? $this->familySizes()->where('egg_size', $eggSize)->get()
            : $this->familySizes()->get();

        return (int) $rows->sum(fn (QrFamilySize $row) => $row->remaining());
    }

    public function transactions()
    {
        return $this->hasMany(QrTransaction::class,'qr_record_id');
    }

    public function drafts()
    {
        return $this->hasMany(QrScanDraft::class, 'qr_record_id');
    }

    public static function clientCode(string $prefix, int $batchId, int $sequence): string
    {
        return sprintf('%s-B%d-%03d', $prefix, $batchId, $sequence);
    }

    public static function isClientCode(string $qrCode): bool
    {
        return (bool) preg_match('/^(QRS|QRM|QRL|QRXL)-B\d+-\d{3}$/', $qrCode);
    }

    public static function isBatchLabel(string $qrCode): bool
    {
        return (bool) preg_match('/^(QRS|QRM|QRL|QRXL)-B[1-3]-\d{8}-\d{3}$/', $qrCode);
    }

    public static function parentCode(int $batchId, ?string $eggSize = null): string
    {
        if ($eggSize && isset(self::PARENT_SUFFIXES[$eggSize])) {
            return sprintf('QR-B%d-%s', $batchId, self::PARENT_SUFFIXES[$eggSize]);
        }

        return sprintf('QR-B%d', $batchId);
    }

    public static function isParentCode(string $qrCode): bool
    {
        return (bool) preg_match('/^QR-B[1-3](-S|-M|-L|-XL)?$/', $qrCode);
    }

    public static function isBatchParentCode(string $qrCode): bool
    {
        return (bool) preg_match('/^QR-B[1-3]$/', $qrCode);
    }

    public static function childCode(int $batchId, string $eggSize, int $sequence): string
    {
        return sprintf('%s-B%d-T%03d', self::SIZE_PREFIXES[$eggSize], $batchId, $sequence);
    }

    public static function isChildCode(string $qrCode): bool
    {
        return (bool) preg_match('/^(QRS|QRM|QRL|QRXL)-B[1-3]-T\d{3}$/', $qrCode);
    }

    public function isParent(): bool
    {
        return $this->qr_kind === self::KIND_PARENT || self::isParentCode((string) $this->qr_code);
    }

    public function isChild(): bool
    {
        return $this->qr_kind === self::KIND_CHILD || self::isChildCode((string) $this->qr_code);
    }

    public function familyParent(): ?self
    {
        if ($this->isParent()) {
            return $this;
        }

        if ($this->isChild()) {
            return $this->parent;
        }

        return null;
    }

    /**
     * @return \Illuminate\Support\Collection<int, self>
     */
    public function unharvestedChildren(?string $eggSize = null)
    {
        $query = $this->children()->whereNull('harvested_at');

        if ($eggSize) {
            $query->where('egg_size', $eggSize);
        }

        return $query->orderBy('qr_code')->get();
    }

    /**
     * @return \Illuminate\Support\Collection<int, self>
     */
    public function undispatchedChildren(?string $eggSize = null)
    {
        $query = $this->children()->whereNull('dispatched_at');

        if ($eggSize) {
            $query->where('egg_size', $eggSize);
        }

        return $query->orderBy('qr_code')->get();
    }

    public function mixedParentScanMessage($sizes = null, $children = null): string
    {
        $children = $children ?: $this->undispatchedChildren();
        $sizes = $sizes ?: $children->pluck('egg_size')->unique()->values();
        $sizeList = $sizes->implode(' and ');
        $examples = $children
            ->groupBy('egg_size')
            ->map(fn ($rows) => optional($rows->first())->qr_code)
            ->filter()
            ->implode(' or ');

        $exampleBit = $examples !== '' ? ' ('.$examples.')' : '';

        return 'You scanned the batch QR ('.$this->qr_code.'). This batch still has '.$sizeList.' trays. Scan a tray QR for the tray count you need'.$exampleBit.', not the batch QR.';
    }

    public function scanEggSize(): ?string
    {
        if ($this->isParent() && $this->egg_size) {
            return (string) $this->egg_size;
        }

        if ($this->isParent()) {
            $sizes = $this->remainingSizeLabels();

            return $sizes->count() === 1 ? (string) $sizes->first() : null;
        }

        return $this->egg_size ? (string) $this->egg_size : null;
    }

    public function scanSizeLabel(): string
    {
        if ($this->isParent() && $this->egg_size) {
            return (string) $this->egg_size;
        }

        if ($this->isParent()) {
            $sizes = $this->remainingSizeLabels();

            return $sizes->isNotEmpty() ? $sizes->implode(' + ') : (string) $this->egg_size;
        }

        return (string) ($this->scanEggSize() ?: $this->egg_size);
    }

    /**
     * @return \Illuminate\Support\Collection<int, string>
     */
    public function remainingSizeLabels()
    {
        $order = array_keys(self::SIZE_PREFIXES);

        return $this->familySizes()
            ->get()
            ->filter(fn (QrFamilySize $row) => (int) $row->tray_count > 0)
            ->pluck('egg_size')
            ->unique()
            ->values()
            ->sortBy(function ($size) use ($order) {
                $index = array_search($size, $order, true);

                return $index === false ? 99 : $index;
            })
            ->values();
    }

    /** One permanent code per batch and egg size, reused every harvest. */
    public static function sizeCode(int $batchId, string $eggSize): string
    {
        return sprintf('%s-B%d', self::SIZE_PREFIXES[$eggSize], $batchId);
    }

    public static function isSizeCode(string $qrCode): bool
    {
        return (bool) preg_match('/^(QRS|QRM|QRL|QRXL)-B[1-3]$/', $qrCode);
    }

    /** @return list<string> */
    public static function sizeCodeList(): array
    {
        $codes = [];

        foreach (self::BATCH_IDS as $batchId) {
            foreach (array_keys(self::SIZE_PREFIXES) as $eggSize) {
                $codes[] = self::sizeCode($batchId, $eggSize);
            }
        }

        return $codes;
    }

    public function isReusable(): bool
    {
        return self::isSizeCode((string) $this->qr_code);
    }

    /** A generated dated label counts on the date stored with it. Size codes and stickers count when scanned. */
    public function appliesOnRecordedDate(): bool
    {
        return self::isBatchLabel((string) $this->qr_code) && $this->qr_date !== null;
    }

    public function eggCount(): int
    {
        return (int) $this->tray_count * (int) $this->eggs_per_tray;
    }

    /**
     * One QR per batch and size. Generate again returns the same code for printing copies.
     */
    public static function issueSizeCode(int $batchId, string $eggSize, int $trays): self
    {
        $code = self::sizeCode($batchId, $eggSize);

        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                return DB::transaction(function () use ($code, $batchId, $eggSize, $trays) {
                    $record = self::query()
                        ->where('qr_code', $code)
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->first();

                    $values = [
                        'batch_id' => $batchId,
                        'egg_size' => $eggSize,
                        'tray_count' => $trays,
                        'eggs_per_tray' => Production::EGGS_PER_TRAY,
                        'qr_kind' => self::KIND_SIZE,
                    ];

                    if ($record) {
                        $record->update($values);

                        return $record->fresh();
                    }

                    return self::create($values + [
                        'qr_code' => $code,
                        'qr_date' => today()->toDateString(),
                    ]);
                });
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt === 2) {
                    throw $exception;
                }
            }
        }

        throw new \RuntimeException('Unable to issue a QR code.');
    }

    public function scopeSizeCodes($query)
    {
        return $query->whereIn('qr_code', self::sizeCodeList());
    }

    public function scopeOverviewCodes($query)
    {
        return $query->where(function ($inner) {
            $inner->where('qr_kind', self::KIND_PARENT)
                ->orWhere(function ($sizeCode) {
                    $sizeCode->whereIn('qr_code', self::sizeCodeList())
                        ->whereNotIn('batch_id', function ($batches) {
                            $batches->select('batch_id')
                                ->from('qr_records')
                                ->where('qr_kind', self::KIND_PARENT);
                        });
                });
        });
    }

    /**
     * One parent QR per batch and size. For N trays: Parent = N trays of that size,
     * and N tray QRs of 1 tray each. Generating again syncs that size.
     */
    public static function issueBatchFamily(int $batchId, string $eggSize, int $trays): self
    {
        $parentCode = self::parentCode($batchId, $eggSize);

        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                return DB::transaction(function () use ($parentCode, $batchId, $eggSize, $trays) {
                    $parent = self::query()
                        ->where('qr_code', $parentCode)
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->first();

                    if (! $parent) {
                        $parent = self::create([
                            'batch_id' => $batchId,
                            'qr_code' => $parentCode,
                            'qr_kind' => self::KIND_PARENT,
                            'qr_date' => today()->toDateString(),
                            'egg_size' => $eggSize,
                            'tray_count' => 0,
                            'eggs_per_tray' => Production::EGGS_PER_TRAY,
                        ]);
                    } else {
                        $parent->update([
                            'egg_size' => $eggSize,
                            'qr_kind' => self::KIND_PARENT,
                            'eggs_per_tray' => Production::EGGS_PER_TRAY,
                        ]);
                    }

                    $legacy = self::query()
                        ->where('qr_code', self::parentCode($batchId))
                        ->where('qr_kind', self::KIND_PARENT)
                        ->lockForUpdate()
                        ->first();

                    if ($legacy && (int) $legacy->id !== (int) $parent->id) {
                        self::query()
                            ->where('parent_id', $legacy->id)
                            ->where('egg_size', $eggSize)
                            ->where('qr_kind', self::KIND_CHILD)
                            ->update(['parent_id' => $parent->id]);

                        $legacySize = QrFamilySize::query()
                            ->where('parent_id', $legacy->id)
                            ->where('egg_size', $eggSize)
                            ->first();

                        if ($legacySize) {
                            QrFamilySize::query()->updateOrCreate(
                                [
                                    'parent_id' => $parent->id,
                                    'egg_size' => $eggSize,
                                ],
                                [
                                    'tray_count' => (int) $legacySize->tray_count,
                                    'dispatched_trays' => (int) $legacySize->dispatched_trays,
                                ]
                            );
                            $legacySize->delete();
                        }
                    }

                    self::issueSizeCode($batchId, $eggSize, $trays);

                    $familySize = QrFamilySize::query()->updateOrCreate(
                        [
                            'parent_id' => $parent->id,
                            'egg_size' => $eggSize,
                        ],
                        [
                            'tray_count' => $trays,
                        ]
                    );
                    $familySize->update([
                        'dispatched_trays' => min((int) $familySize->dispatched_trays, $trays),
                    ]);

                    $target = self::childQrCountForTrays($trays);
                    $existing = self::query()
                        ->where('parent_id', $parent->id)
                        ->where('egg_size', $eggSize)
                        ->where('qr_kind', self::KIND_CHILD)
                        ->lockForUpdate()
                        ->orderBy('qr_code')
                        ->get()
                        ->keyBy(function (self $row): int {
                            if (preg_match('/-T(\d{3})$/', (string) $row->qr_code, $matches)) {
                                return (int) $matches[1];
                            }

                            return 0;
                        });

                    for ($sequence = 1; $sequence <= $target; $sequence++) {
                        if ($sequence > 999) {
                            throw new \OverflowException('QR sequence exhausted.');
                        }

                        $child = $existing->get($sequence);

                        if ($child) {
                            $child->update([
                                'tray_count' => 1,
                                'eggs_per_tray' => Production::EGGS_PER_TRAY,
                                'qr_kind' => self::KIND_CHILD,
                            ]);

                            continue;
                        }

                        self::create([
                            'parent_id' => $parent->id,
                            'batch_id' => $batchId,
                            'qr_code' => self::childCode($batchId, $eggSize, $sequence),
                            'qr_kind' => self::KIND_CHILD,
                            'qr_date' => today()->toDateString(),
                            'egg_size' => $eggSize,
                            'tray_count' => 1,
                            'eggs_per_tray' => Production::EGGS_PER_TRAY,
                        ]);
                    }

                    foreach ($existing as $sequence => $child) {
                        if ($sequence > $target && ! $child->dispatched_at) {
                            $child->delete();
                        }
                    }

                    $parent->update([
                        'egg_size' => $eggSize,
                        'tray_count' => $trays,
                    ]);

                    return $parent->fresh(['children', 'familySizes']);
                });
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt === 2) {
                    throw $exception;
                }
            }
        }

        throw new \RuntimeException('Unable to issue a QR code.');
    }

    /**
     * One new label for a batch, date, and size. The next generate gets the next sequence.
     */
    public static function issueBatchLabel(
        int $batchId,
        string $eggSize,
        string $date,
        int $trays,
        ?int $productionId
    ): self {
        $date = Carbon::parse($date)->toDateString();
        $prefix = self::SIZE_PREFIXES[$eggSize];
        $stem = sprintf('%s-B%d-%s-', $prefix, $batchId, Carbon::parse($date)->format('Ymd'));

        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                return DB::transaction(function () use ($stem, $batchId, $eggSize, $date, $trays, $productionId) {
                    $latest = self::query()
                        ->where('qr_code', 'like', $stem.'%')
                        ->lockForUpdate()
                        ->orderByDesc('qr_code')
                        ->value('qr_code');

                    $sequence = 1;

                    if (is_string($latest) && preg_match('/-(\d{3})$/', $latest, $matches)) {
                        $sequence = (int) $matches[1] + 1;
                    }

                    if ($sequence > 999) {
                        throw new \OverflowException('QR sequence exhausted.');
                    }

                    return self::create([
                        'production_id' => $productionId,
                        'batch_id' => $batchId,
                        'qr_code' => $stem.sprintf('%03d', $sequence),
                        'qr_date' => $date,
                        'egg_size' => $eggSize,
                        'tray_count' => $trays,
                        'eggs_per_tray' => Production::EGGS_PER_TRAY,
                    ]);
                });
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt === 2) {
                    throw $exception;
                }
            }
        }

        throw new \RuntimeException('Unable to issue a QR code.');
    }

    /** Create QRS/QRM/QRL/QRXL-B{n}-001 … 010 for the farm batches. */
    public static function ensurePrintedCodes(?int $batchId = null, ?int $productionId = null): void
    {
        $batches = $batchId ? [$batchId] : self::BATCH_IDS;
        $hasQrDate = Schema::hasColumn('qr_records', 'qr_date');

        foreach ($batches as $id) {
            foreach (self::SIZE_PREFIXES as $eggSize => $prefix) {
                for ($i = 1; $i <= 10; $i++) {
                    $data = [
                        'batch_id' => $id,
                        'egg_size' => $eggSize,
                        'tray_count' => 10,
                        'eggs_per_tray' => 30,
                    ];

                    if ($productionId) {
                        $data['production_id'] = $productionId;
                    }

                    if ($hasQrDate) {
                        $data['qr_date'] = now()->toDateString();
                    }

                    self::firstOrCreate(
                        ['qr_code' => self::clientCode($prefix, $id, $i)],
                        $data
                    );
                }
            }
        }
    }

    public function scopePrintOrder($query)
    {
        return $query
            ->where(function ($inner) {
                $inner->whereIn('qr_kind', [self::KIND_PARENT, self::KIND_CHILD, self::KIND_SIZE])
                    ->orWhereIn('qr_code', self::sizeCodeList());
            })
            ->orderBy('batch_id')
            ->orderByRaw("CASE qr_kind WHEN 'parent' THEN 0 WHEN 'child' THEN 1 ELSE 2 END")
            ->orderByRaw("CASE egg_size WHEN 'Small' THEN 1 WHEN 'Medium' THEN 2 WHEN 'Large' THEN 3 WHEN 'Extra Large' THEN 4 ELSE 5 END")
            ->orderBy('qr_code');
    }
}