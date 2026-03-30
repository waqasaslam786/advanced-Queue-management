<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/**
 * Dead Letter Queue Model
 * 
 * Stores all failed jobs that have exhausted their retries.
 * Allows manual review and retry.
 * 
 * Database table: dead_letter_queue
 */
class DeadLetterQueue extends Model
{
    use HasFactory;

    protected $table = 'dead_letter_queue';

    protected $fillable = [
        'job_class',
        'queue',
        'payload',
        'exception',
        'exception_class',
        'exception_trace',
        'attempts',
        'failed_at',
        'retried_at',
        'resolved_at',
        'status',
        'metadata',
    ];

    protected $casts = [
        'payload' => 'array',
        'metadata' => 'array',
        'failed_at' => 'datetime',
        'retried_at' => 'datetime',
        'resolved_at' => 'datetime',
    ];

    /**
     * Status constants
     */
    const STATUS_PENDING = 'pending';      // Waiting for manual review
    const STATUS_RETRYING = 'retrying';    // Currently being retried
    const STATUS_RESOLVED = 'resolved';    // Successfully retried
    const STATUS_ABANDONED = 'abandoned';  // Marked as won't fix

    // ========================================
    // Scopes
    // ========================================

    /**
     * Get only pending jobs
     */
    public function scopePending($query)
    {
        return $query->where('status', self::STATUS_PENDING);
    }

    /**
     * Get only retrying jobs
     */
    public function scopeRetrying($query)
    {
        return $query->where('status', self::STATUS_RETRYING);
    }

    /**
     * Get only resolved jobs
     */
    public function scopeResolved($query)
    {
        return $query->where('status', self::STATUS_RESOLVED);
    }

    /**
     * Get only abandoned jobs
     */
    public function scopeAbandoned($query)
    {
        return $query->where('status', self::STATUS_ABANDONED);
    }

    /**
     * Get jobs older than X days
     */
    public function scopeOlderThan($query, int $days)
    {
        return $query->where('failed_at', '<', now()->subDays($days));
    }

    /**
     * Get jobs for specific job class
     */
    public function scopeForJobClass($query, string $jobClass)
    {
        return $query->where('job_class', $jobClass);
    }

    // ========================================
    // Status Management
    // ========================================

    /**
     * Mark job as retrying
     */
    public function markAsRetrying(): void
    {
        $this->update([
            'status' => self::STATUS_RETRYING,
            'retried_at' => now(),
        ]);
    }

    /**
     * Mark job as resolved (successfully retried)
     */
    public function markAsResolved(): void
    {
        $this->update([
            'status' => self::STATUS_RESOLVED,
            'resolved_at' => now(),
        ]);
    }

    /**
     * Mark job as abandoned (won't fix)
     */
    public function markAsAbandoned(): void
    {
        $this->update([
            'status' => self::STATUS_ABANDONED,
        ]);
    }

    // ========================================
    // Retry Logic
    // ========================================

    /**
     * Retry this job
     * 
     * Reconstructs the job from stored payload and dispatches it
     */
    public function retry(): bool
    {
        try {
            // Mark as retrying
            $this->markAsRetrying();

            // Reconstruct and dispatch the job
            $job = $this->reconstructJob();
            
            if ($job) {
                dispatch($job);
                
                logger()->info('DLQ job retried', [
                    'dlq_id' => $this->id,
                    'job_class' => $this->job_class,
                ]);
                
                return true;
            }
            
            logger()->error('Failed to reconstruct DLQ job', [
                'dlq_id' => $this->id,
                'job_class' => $this->job_class,
            ]);
            
            return false;

        } catch (\Throwable $e) {
            logger()->error('DLQ retry failed', [
                'dlq_id' => $this->id,
                'error' => $e->getMessage(),
            ]);
            
            // Revert to pending status
            $this->update(['status' => self::STATUS_PENDING]);
            
            return false;
        }
    }

    /**
     * Reconstruct job from stored payload
     * 
     * This attempts to recreate the original job object
     */
    private function reconstructJob()
    {
        try {
            $jobClass = $this->job_class;
            
            // Check if class exists
            if (!class_exists($jobClass)) {
                throw new \Exception("Job class {$jobClass} not found");
            }

            $payload = $this->payload;

            // Try to reconstruct based on payload structure
            // This is simplified - you may need to adjust based on your job structure
            
            // If payload has a 'user' key, try to load the user
            if (isset($payload['user']['_id'])) {
                $user = \App\Models\User::find($payload['user']['_id']);
                if (!$user) {
                    throw new \Exception("User not found: {$payload['user']['_id']}");
                }
            }

            // Reconstruct job
            // This assumes job constructor takes ($user, $type, $data)
            // Adjust based on your actual job signatures
            if (isset($user)) {
                return new $jobClass(
                    $user,
                    $payload['emailType'] ?? 'default',
                    $payload['data'] ?? []
                );
            }

            // If we can't reconstruct, return null
            return null;

        } catch (\Throwable $e) {
            logger()->error("Failed to reconstruct job from DLQ", [
                'dlq_id' => $this->id,
                'job_class' => $this->job_class,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    // ========================================
    // Helper Methods
    // ========================================

    /**
     * Get human-readable time since failure
     */
    public function getTimeSinceFailureAttribute(): string
    {
        return $this->failed_at->diffForHumans();
    }

    /**
     * Check if job is stale (older than X days)
     */
    public function isStale(int $days = 30): bool
    {
        return $this->failed_at->lt(now()->subDays($days));
    }

    /**
     * Get summary for display
     */
    public function getSummary(): array
    {
        return [
            'id' => $this->id,
            'job_class' => class_basename($this->job_class),
            'queue' => $this->queue,
            'attempts' => $this->attempts,
            'status' => $this->status,
            'failed_at' => $this->failed_at->format('Y-m-d H:i:s'),
            'time_ago' => $this->time_since_failure,
            'exception' => substr($this->exception, 0, 100) . '...',
        ];
    }

    // ========================================
    // Statistics
    // ========================================

    /**
     * Get statistics for DLQ
     */
    public static function getStatistics(): array
    {
        return [
            'total' => self::count(),
            'pending' => self::pending()->count(),
            'retrying' => self::retrying()->count(),
            'resolved' => self::resolved()->count(),
            'abandoned' => self::abandoned()->count(),
            'oldest_pending' => self::pending()->oldest('failed_at')->first(),
            'recent_failures' => self::where('failed_at', '>', now()->subHours(24))->count(),
        ];
    }
}
