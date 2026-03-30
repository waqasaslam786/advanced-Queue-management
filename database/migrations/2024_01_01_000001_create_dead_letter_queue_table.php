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
        Schema::create('dead_letter_queue', function (Blueprint $table) {
            $table->id();
            
            // Job information
            $table->string('job_class');
            $table->string('queue')->nullable();
            
            // Job payload and context
            $table->json('payload');               // Serialized job data
            $table->json('metadata')->nullable();  // Additional context
            
            // Exception details
            $table->text('exception');                    // Exception message
            $table->string('exception_class')->nullable(); // Exception class name
            $table->longText('exception_trace')->nullable(); // Full stack trace
            
            // Attempt tracking
            $table->integer('attempts')->default(0);
            
            // Status tracking
            $table->enum('status', ['pending', 'retrying', 'resolved', 'abandoned'])
                  ->default('pending');
            
            // Timestamps
            $table->timestamp('failed_at');
            $table->timestamp('retried_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            
            // Indexes for performance
            $table->index(['status', 'failed_at']);
            $table->index('job_class');
            $table->index('queue');
            $table->index('failed_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('dead_letter_queue');
    }
};
