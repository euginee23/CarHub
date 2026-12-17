<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('verification_documents', function (Blueprint $table) {
            $table->string('back_path')->nullable()->after('original_name');
            $table->string('back_original_name')->nullable()->after('back_path');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('verification_documents', function (Blueprint $table) {
            $table->dropColumn(['back_path', 'back_original_name']);
        });
    }
};
