<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('question', 300);
            $table->string('intent', 20);
            $table->decimal('similarity', 7, 6);
            $table->timestamp('created_at')->useCurrent();

            $table->index(['user_id', 'intent']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_logs');
    }
};
