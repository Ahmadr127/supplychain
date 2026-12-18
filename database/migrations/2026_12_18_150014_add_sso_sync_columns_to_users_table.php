<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'sso_id')) {
                $table->unsignedBigInteger('sso_id')->nullable()->unique()->after('id');
            }
            if (! Schema::hasColumn('users', 'sso_sync_version')) {
                $table->unsignedBigInteger('sso_sync_version')->nullable()->after('sso_id');
            }
            if (! Schema::hasColumn('users', 'sso_synced_at')) {
                $table->timestamp('sso_synced_at')->nullable()->after('sso_sync_version');
            }
            if (! Schema::hasColumn('users', 'deleted_at')) {
                $table->softDeletes();
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $columns = array_filter(['sso_id', 'sso_sync_version', 'sso_synced_at', 'deleted_at'], fn ($c) => Schema::hasColumn('users', $c));
            if ($columns) {
                $table->dropColumn(array_values($columns));
            }
        });
    }
};
