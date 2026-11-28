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
        Schema::create('filament_ai_assistant_token_usage', function (Blueprint $table) {
            $table->char('scope', 64);
            $table->date('usage_date');
            $table->unsignedBigInteger('tokens')->default(0);
            $table->primary(['scope', 'usage_date']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('filament_ai_assistant_token_usage');
    }
};
