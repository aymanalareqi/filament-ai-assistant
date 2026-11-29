<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('filament_ai_assistant_confirmations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('expires')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('filament_ai_assistant_confirmations');
    }
};
