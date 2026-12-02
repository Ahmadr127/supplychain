<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ts_status hanya bermakna ketika item membutuhkan Technical Expert.
     * Step approval yang tidak membutuhkan TS menulis null, jadi kolom ini
     * harus nullable.
     */
    public function up(): void
    {
        Schema::table('approval_request_items', function (Blueprint $table) {
            $table->string('ts_status')->nullable()->default(null)->change();
        });
    }

    public function down(): void
    {
        DB::table('approval_request_items')
            ->whereNull('ts_status')
            ->update(['ts_status' => 'pending']);

        Schema::table('approval_request_items', function (Blueprint $table) {
            $table->string('ts_status')->nullable(false)->default('pending')->change();
        });
    }
};
