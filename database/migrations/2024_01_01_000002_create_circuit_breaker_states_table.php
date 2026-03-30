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
        Schema::create('circuit_breaker_states', function (Blueprint $table) {
            $table->id();
            
            // Service identification
            $table->string('service_name')->unique();
            
            // Circuit state
            $table->enum('status', ['closed', 'open', 'half_open'])
                  ->default('closed');
            
            // Failure/success tracking
            $table->integer('failure_count')->default(0);
            $table->integer('success_count')->default(0);
            
            // Exception tracking
            $table->string('last_exception')->nullable();
            $table->text('last_exception_message')->nullable();
            
            // Timestamps
            $table->timestamp('last_failure_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('retry_at')->nullable();
            $table->timestamps();
            
            // Indexes
            $table->index(['status', 'retry_at']);
            $table->index('service_name');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('circuit_breaker_states');
    }
};
