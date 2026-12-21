<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('office_tasks', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->restrictOnDelete();
            $table->string('board', 20);
            $table->string('kind', 20);
            $table->string('title', 120);
            $table->text('notes')->nullable();
            $table->string('next_step', 250)->nullable();
            $table->string('assignee', 50)->nullable();
            $table->date('due_date')->nullable();
            $table->string('status', 20)->default('todo');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'board', 'deleted_at', 'status', 'due_date'], 'office_task_board_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('office_tasks');
    }
};
