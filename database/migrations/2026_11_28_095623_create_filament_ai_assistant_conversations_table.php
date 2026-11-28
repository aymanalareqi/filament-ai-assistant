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
        Schema::create('filament_ai_assistant_conversations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->char('scope', 64);
            $table->text('title');
            $table->longText('state');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps(6);
            $table->index(['scope', 'updated_at', 'id'], 'fia_conversations_scope_updated_index');
        });

        Schema::create('filament_ai_assistant_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('conversation_id')->constrained('filament_ai_assistant_conversations', indexName: 'fia_messages_conversation_fk')->cascadeOnDelete();
            $table->string('role', 16);
            $table->text('content');
            $table->index(['conversation_id', 'id'], 'fia_messages_conversation_order_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('filament_ai_assistant_messages');
        Schema::dropIfExists('filament_ai_assistant_conversations');
    }
};
