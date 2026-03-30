<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Circuit Breaker State Model
 * 
 * Tracks the health state of external services
 * 
 * States:
 * - CLOSED: Service is healthy, requests pass through
 * - OPEN: Service is down, fail fast
 * - HALF_OPEN: Testing if service has recovered
 * 
 * Database table: circuit_breaker_states
 */
class CircuitBreakerState extends Model
{
    protected $table = 'circuit_breaker_states';

    protected $fillable = [
        'service_name',
        'status',
        'failure_count',
        'success_count',
        'last_failure_at',
        'last_success_at',
        'last_exception',
        'last_exception_message',
        'opened_at',
        'retry_at',
    ];

    protected $casts = [
        'last_failure_at' => 'datetime',
        'last_success_at' => 'datetime',
        'opened_at' => 'datetime',
        'retry_at' => 'datetime',
    ];

    /**
     * Status constants
     */
    const STATUS_CLOSED = 'closed';        // Normal operation
    const STATUS_OPEN = 'open';            // Service is down
    const STATUS_HALF_OPEN = 'half_open';  // Testing recovery

    // ========================================
    // Scopes
    // ========================================

    /**
     * Get only open circuits
     */
    public function scopeOpen($query)
    {
        return $query->where('status', self::STATUS_OPEN);
    }

    /**
     * Get only closed circuits
     */
    public function scopeClosed($query)
    {
        return $query->where('status', self::STATUS_CLOSED);
    }

    /**
     * Get only half-open circuits
     */
    public function scopeHalfOpen($query)
    {
        return $query->where('status', self::STATUS_HALF_OPEN);
    }

    /**
     * Get circuits ready for retry
     */
    public function scopeReadyForRetry($query)
    {
        return $query->where('status', self::STATUS_OPEN)
            ->where('retry_at', '<=', now());
    }

    // ========================================
    // Status Checks
    // ========================================

    /**
     * Check if circuit is open
     */
    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN;
    }

    /**
     * Check if circuit is closed
     */
    public function isClosed(): bool
    {
        return $this->status === self::STATUS_CLOSED;
    }

    /**
     * Check if circuit is half-open
     */
    public function isHalfOpen(): bool
    {
        return $this->status === self::STATUS_HALF_OPEN;
    }

    /**
     * Check if circuit should attempt reset
     */
    public function shouldAttemptReset(): bool
    {
        if (!$this->isOpen()) {
            return false;
        }

        if ($this->retry_at === null) {
            return true;
        }

        return now()->gte($this->retry_at);
    }

    // ========================================
    // State Transitions
    // ========================================

    /**
     * Open the circuit (service is down)
     */
    public function open(int $timeout = 60): void
    {
        $this->update([
            'status' => self::STATUS_OPEN,
            'opened_at' => now(),
            'retry_at' => now()->addSeconds($timeout),
        ]);

        logger()->warning('Circuit breaker OPENED', [
            'service' => $this->service_name,
            'failure_count' => $this->failure_count,
            'retry_at' => $this->retry_at->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Close the circuit (service recovered)
     */
    public function close(): void
    {
        $this->update([
            'status' => self::STATUS_CLOSED,
            'failure_count' => 0,
            'success_count' => 0,
            'opened_at' => null,
            'retry_at' => null,
        ]);

        logger()->info('Circuit breaker CLOSED', [
            'service' => $this->service_name,
        ]);
    }

    /**
     * Transition to half-open (testing recovery)
     */
    public function halfOpen(): void
    {
        $this->update([
            'status' => self::STATUS_HALF_OPEN,
            'success_count' => 0,
        ]);

        logger()->info('Circuit breaker HALF-OPEN', [
            'service' => $this->service_name,
        ]);
    }

    // ========================================
    // Failure/Success Tracking
    // ========================================

    /**
     * Record a failure
     */
    public function recordFailure(\Throwable $exception): void
    {
        $this->increment('failure_count');
        
        $this->update([
            'last_failure_at' => now(),
            'last_exception' => get_class($exception),
            'last_exception_message' => $exception->getMessage(),
        ]);
    }

    /**
     * Record a success
     */
    public function recordSuccess(): void
    {
        $this->increment('success_count');
        
        $this->update([
            'last_success_at' => now(),
        ]);

        // Reset failure count on success
        if ($this->isClosed() && $this->failure_count > 0) {
            $this->update(['failure_count' => 0]);
        }
    }

    // ========================================
    // Helper Methods
    // ========================================

    /**
     * Get time until retry
     */
    public function getTimeUntilRetry(): ?string
    {
        if (!$this->isOpen() || !$this->retry_at) {
            return null;
        }

        if ($this->shouldAttemptReset()) {
            return 'now';
        }

        return $this->retry_at->diffForHumans();
    }

    /**
     * Get health summary
     */
    public function getHealthSummary(): array
    {
        return [
            'service' => $this->service_name,
            'status' => $this->status,
            'failure_count' => $this->failure_count,
            'success_count' => $this->success_count,
            'last_failure' => $this->last_failure_at?->diffForHumans(),
            'last_success' => $this->last_success_at?->diffForHumans(),
            'retry_in' => $this->getTimeUntilRetry(),
            'last_error' => $this->last_exception_message,
        ];
    }

    // ========================================
    // Statistics
    // ========================================

    /**
     * Get overall circuit breaker statistics
     */
    public static function getStatistics(): array
    {
        return [
            'total_services' => self::count(),
            'open_circuits' => self::open()->count(),
            'closed_circuits' => self::closed()->count(),
            'half_open_circuits' => self::halfOpen()->count(),
            'ready_for_retry' => self::readyForRetry()->count(),
            'services' => self::all()->map->getHealthSummary(),
        ];
    }
}
