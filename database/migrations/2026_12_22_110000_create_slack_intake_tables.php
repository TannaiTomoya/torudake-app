<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('slack_connections', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->unique()->constrained('companies')->restrictOnDelete();
            $table->string('team_id', 40)->unique();
            $table->string('app_id', 40);
            $table->string('bot_user_id', 40);
            $table->text('bot_token');
            $table->text('signing_secret');
            $table->timestamps();
        });

        Schema::create('slack_links', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('connection_id')->constrained('slack_connections')->cascadeOnDelete();
            $table->foreignUuid('membership_id')->unique()->constrained('memberships')->cascadeOnDelete();
            $table->char('code_digest', 64)->nullable()->unique();
            $table->timestamp('expires_at')->nullable();
            $table->string('slack_user_id', 40)->nullable();
            $table->unique(['connection_id', 'slack_user_id']);
            $table->timestamps();
        });

        Schema::create('slack_receipts', function (Blueprint $table): void {
            // 署名済みイベントの再配信用。本文・ファイル名・コードは保管しない。
            $table->char('digest', 64)->primary();
            $table->timestamp('created_at')->index();
        });

        Schema::table('office_tasks', function (Blueprint $table): void {
            $table->foreignUuid('slack_source_id')->nullable()->unique()->constrained('source_records')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('office_tasks', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('slack_source_id');
        });
        Schema::dropIfExists('slack_receipts');
        Schema::dropIfExists('slack_links');
        Schema::dropIfExists('slack_connections');
    }
};
