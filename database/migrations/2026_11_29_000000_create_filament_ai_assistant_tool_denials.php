<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('filament_ai_assistant_tool_denials', function (Blueprint $table): void {
            $table->char('scope', 64);
            $table->string('role', 150);
            $table->string('tool', 64);
            $table->primary(['scope', 'role', 'tool'], 'assistant_tool_denials_pk');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('filament_ai_assistant_tool_denials');
    }
};
