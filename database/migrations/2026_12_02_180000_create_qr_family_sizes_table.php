<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('qr_family_sizes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('parent_id');
            $table->string('egg_size', 32);
            $table->unsignedInteger('tray_count');
            $table->unsignedInteger('dispatched_trays')->default(0);
            $table->timestamps();

            $table->unique(['parent_id', 'egg_size']);
            $table->foreign('parent_id')
                ->references('id')
                ->on('qr_records')
                ->cascadeOnDelete();
        });

        $parents = DB::table('qr_records')->where('qr_kind', 'parent')->get();

        foreach ($parents as $parent) {
            $sizes = DB::table('qr_records')
                ->where('parent_id', $parent->id)
                ->where('qr_kind', 'child')
                ->distinct()
                ->pluck('egg_size');

            foreach ($sizes as $eggSize) {
                $children = DB::table('qr_records')
                    ->where('parent_id', $parent->id)
                    ->where('egg_size', $eggSize)
                    ->where('qr_kind', 'child')
                    ->orderBy('qr_code')
                    ->get();

                if ($children->isEmpty()) {
                    continue;
                }

                $allOnes = $children->every(fn ($child) => (int) $child->tray_count === 1);
                $trayCount = $allOnes
                    ? $children->count()
                    : ((int) $children->max('tray_count') + 1);
                $dispatched = $allOnes
                    ? $children->whereNotNull('dispatched_at')->count()
                    : (int) $children->whereNotNull('dispatched_at')->sum('tray_count');

                DB::table('qr_family_sizes')->insert([
                    'parent_id' => $parent->id,
                    'egg_size' => $eggSize,
                    'tray_count' => max(1, $trayCount),
                    'dispatched_trays' => min($dispatched, max(1, $trayCount)),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                if (! $allOnes || $trayCount <= 1) {
                    continue;
                }

                $sequence = 1;
                foreach ($children as $child) {
                    if ($sequence < $trayCount) {
                        DB::table('qr_records')->where('id', $child->id)->update([
                            'tray_count' => $sequence,
                        ]);
                        $sequence++;
                    } else {
                        DB::table('qr_records')->where('id', $child->id)->delete();
                    }
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('qr_family_sizes');
    }
};
