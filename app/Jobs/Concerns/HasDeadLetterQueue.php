<?php

namespace App\Jobs\Concerns;

use App\Models\DeadLetterQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Dead Letter Queue Trait
 * 
 * Automatically stores failed jobs for manual review and retry.
 * Never lose data when jobs fail.
 */
trait HasDeadLetterQueue
{
    /**
     * Handle job failure - store in Dead Letter Queue
     * 
     * This is called automatically by Laravel when a job fails
     */
    public function failed(\Throwable $exception): void
    {
        try {
            // Extract safe payload
            $payload = $this->extractSafePayload();
            
            // Store in Dead Letter Queue
            $this->storeInDeadLetterQueue($exception, $payload);
            
            // Log the failure
            $this->logFailure($exception, $payload);
            
        } catch (\Throwable $e) {
            // Even DLQ storage failed - emergency logging
            $this->emergencyLog($exception, $e);
        }
    }
    
    /**
     * Extract job payload safely
     * 
     * Handles circular references, un-serializable objects, etc.
     */
    protected function extractSafePayload(): array
    {
        $payload = [];
        
        try {
            // Get all public properties
            $reflection = new \ReflectionClass($this);
            $properties = $reflection->getProperties(\ReflectionProperty::IS_PUBLIC);
            
            foreach ($properties as $property) {
                $name = $property->getName();
                
                // Skip Laravel internal properties
                if (in_array($name, ['job', 'connection', 'queue', 'chainConnection', 'chainQueue', 'chainCatchCallbacks', 'chained'])) {
                    continue;
                }
                
                try {
                    $value = $property->getValue($this);
                    $payload[$name] = $this->sanitizeValue($value);
                } catch (\Throwable $e) {
                    $payload[$name] = '[EXTRACTION_FAILED: ' . $e->getMessage() . ']';
                }
            }
            
        } catch (\Throwable $e) {
            $payload['_extraction_error'] = $e->getMessage();
        }
        
        return $payload;
    }
    
    /**
     * Sanitize value for storage
     */
    protected function sanitizeValue($value)
    {
        // Null, scalar, array - safe
        if ($value === null || is_scalar($value) || is_array($value)) {
            return $value;
        }
        
        // Eloquent Model - store ID
        if ($value instanceof \Illuminate\Database\Eloquent\Model) {
            return [
                '_type' => 'Model',
                '_class' => get_class($value),
                '_id' => $value->getKey(),
                '_attributes' => $value->getAttributes(),
            ];
        }
        
        // Collection - convert to array
        if ($value instanceof \Illuminate\Support\Collection) {
            return [
                '_type' => 'Collection',
                '_items' => $value->toArray(),
            ];
        }
        
        // DateTime - convert to string
        if ($value instanceof \DateTimeInterface) {
            return [
                '_type' => 'DateTime',
                '_value' => $value->format('Y-m-d H:i:s'),
                '_timezone' => $value->getTimezone()->getName(),
            ];
        }
        
        // Object - try to serialize
        if (is_object($value)) {
            try {
                return [
                    '_type' => 'Object',
                    '_class' => get_class($value),
                    '_serialized' => serialize($value),
                ];
            } catch (\Throwable $e) {
                return [
                    '_type' => 'Un-serializable Object',
                    '_class' => get_class($value),
                    '_error' => $e->getMessage(),
                ];
            }
        }
        
        // Resource or unknown
        return '[UNSUPPORTED_TYPE: ' . gettype($value) . ']';
    }
    
    /**
     * Store in Dead Letter Queue database
     */
    protected function storeInDeadLetterQueue(\Throwable $exception, array $payload): void
    {
        try {
            DB::transaction(function() use ($exception, $payload) {
                DeadLetterQueue::create([
                    'job_class' => get_class($this),
                    'queue' => $this->queue ?? 'default',
                    'payload' => $payload,
                    'exception' => $exception->getMessage(),
                    'exception_class' => get_class($exception),
                    'exception_trace' => $exception->getTraceAsString(),
                    'attempts' => $this->attempts() ?? 0,
                    'failed_at' => now(),
                    'status' => 'pending',
                    'metadata' => [
                        'job_id' => $this->job?->getJobId(),
                        'connection' => $this->connection ?? null,
                        'timestamp' => now()->toIso8601String(),
                    ],
                ]);
            });
            
            Log::info('Job stored in Dead Letter Queue', [
                'job_class' => get_class($this),
                'exception' => $exception->getMessage(),
            ]);
            
        } catch (\Throwable $e) {
            // Database storage failed - try file system
            $this->storeInFileSystem($exception, $payload, $e);
        }
    }
    
    /**
     * Emergency file system storage when database fails
     */
    protected function storeInFileSystem(\Throwable $exception, array $payload, \Throwable $dbError): void
    {
        try {
            $logPath = storage_path('logs/dead-letter-queue');
            
            if (!is_dir($logPath)) {
                mkdir($logPath, 0755, true);
            }
            
            $filename = date('Y-m-d') . '_' . Str::random(8) . '.json';
            $filepath = $logPath . '/' . $filename;
            
            $data = [
                'job_class' => get_class($this),
                'queue' => $this->queue ?? 'default',
                'payload' => $payload,
                'exception' => $exception->getMessage(),
                'exception_trace' => $exception->getTraceAsString(),
                'database_error' => $dbError->getMessage(),
                'timestamp' => now()->toIso8601String(),
            ];
            
            file_put_contents($filepath, json_encode($data, JSON_PRETTY_PRINT));
            
            Log::warning('DLQ stored in file system (DB failed)', [
                'filepath' => $filepath,
                'job_class' => get_class($this),
            ]);
            
        } catch (\Throwable $e) {
            // Even file system failed - last resort logging
            Log::critical('DLQ storage completely failed', [
                'job_class' => get_class($this),
                'exception' => $exception->getMessage(),
                'db_error' => $dbError->getMessage(),
                'fs_error' => $e->getMessage(),
            ]);
        }
    }
    
    /**
     * Log failure
     */
    protected function logFailure(\Throwable $exception, array $payload): void
    {
        Log::error('Job failed and moved to DLQ', [
            'job_class' => get_class($this),
            'exception_class' => get_class($exception),
            'exception_message' => $exception->getMessage(),
            'attempts' => $this->attempts() ?? 0,
            'queue' => $this->queue ?? 'default',
            'payload_keys' => array_keys($payload),
        ]);
    }
    
    /**
     * Emergency logging when everything else fails
     */
    protected function emergencyLog(\Throwable $originalException, \Throwable $dlqException): void
    {
        Log::critical('CRITICAL: Job failed AND DLQ storage failed', [
            'job_class' => get_class($this),
            'original_exception' => $originalException->getMessage(),
            'dlq_exception' => $dlqException->getMessage(),
            'attempts' => $this->attempts() ?? 0,
        ]);
    }
}
