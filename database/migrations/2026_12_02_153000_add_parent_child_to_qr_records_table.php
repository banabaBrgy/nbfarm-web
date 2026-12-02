<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('qr_records', function (Blueprint $table) {
            $table->unsignedBigInteger('parent_id')->nullable()->after('id');
            $table->string('qr_kind', 16)->default('legacy')->after('qr_code');
            $table->timestamp('harvested_at')->nullable()->after('eggs_per_tray');
            $table->timestamp('dispatched_at')->nullable()->after('harvested_at');
            $table->index('qr_kind');
            $table->index('harvested_at');
            $table->index('dispatched_at');
            $table->foreign('parent_id')
                ->references('id')
                ->on('qr_records')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('qr_records', function (Blueprint $table) {
            $table->dropForeign(['parent_id']);
            $table->dropIndex(['qr_kind']);
            $table->dropIndex(['harvested_at']);
            $table->dropIndex(['dispatched_at']);
            $table->dropColumn(['parent_id', 'qr_kind', 'harvested_at', 'dispatched_at']);
        });
    }
};
