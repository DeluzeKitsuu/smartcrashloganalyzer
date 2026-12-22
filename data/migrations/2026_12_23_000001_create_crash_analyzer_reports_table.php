<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crash_analyzer_reports', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('server_id')->index();
            $table->unsignedInteger('triggered_by')->nullable();
            $table->string('rule_key', 64);
            $table->enum('severity', ['critical', 'warning', 'info'])->default('critical');
            $table->string('title', 200);
            $table->text('summary');
            $table->text('matched_log')->nullable();
            $table->json('suggestions');
            $table->boolean('is_resolved')->default(false);
            $table->timestamps();

            $table->foreign('server_id')
                ->references('id')
                ->on('servers')
                ->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crash_analyzer_reports');
    }
};