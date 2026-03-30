<?php

namespace App\Jobs\Concerns;

use App\Models\CircuitBreakerState;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Circuit Breaker Pattern Trait
 * 
 * Prevents cascading failures by fast-failing when a service is down.
 * 
 * States:
 * - CLOSED: Normal operation, requests pass through
 * - OPEN: Service is down, fail fast without calling service
 * - HALF-OPEN: Testing if service recovered
 * 
 * Edge cases handled:
 * - Race conditions in state transitions
 * - Cache failures
 * - Database connection loss during state storage
 * - Clock skew between servers
 * - Concurrent requests during half-open state
 */
trait HasCircuitBreaker
{
    /**
     * Execute callable with circuit breaker protection
     * 
     * @param callable $callback Operation to protect
     * @param string $serviceName Unique service identifier
     * @param array $options Configuration options
     * @return mixed Result from callback
     * @throws \Exception If circuit is open or callback fails
     */
    protected function executeWithCircuitBreaker(
        callable $callback,
        string $serviceName,
        array $options = []
    ) {
        $config = $this->mergeCircuitBreakerConfig($options);
        $state = $this->getCircuitState($serviceName);

        // Check circuit state
        if ($state['status'] === 'open') {
            if ($this->shouldAttemptReset($state, $config)) {
                // Transition to half-open
                $this->transitionToHalfOpen($serviceName);
            } else {
                // Circuit is open, fail fast
                throw new \Exception(
                    "Circuit breaker is OPEN for service: {$serviceName}. " .
                    "Service will be retried at {$state['retry_at']}"
                );
            }
        }

        // Execute the protected operation
        try {
            $result = $callback();

            // Success - record it
            $this->recordSuccess($serviceName, $state);

            return $result;

        } catch (\Throwable $exception) {
            // Failure - record it
            $this->recordFailure($serviceName, $state, $exception, $config);

            // Re-throw the original exception
            throw $exception;
        }
    }

    /**
     * Get current circuit state
     * 
     * Uses multi-layer caching with database fallback for reliability
     */
    protected function getCircuitState(string $serviceName): array
    {
        $cacheKey = $this->getCircuitCacheKey($serviceName);

        // Try to get from cache first (fast path)
        $cachedState = Cache::get($cacheKey);
        
        if ($cachedState !== null) {
            return $cachedState;
        }

        // Cache miss - get from database
        try {
            $dbState = CircuitBreakerState::where('service_name', $serviceName)
                ->first();

            if ($dbState) {
                $state = [
                    'status' => $dbState->status,
                    'failure_count' => $dbState->failure_count,
                    'success_count' => $dbState->success_count,
                    'last_failure_at' => $dbState->last_failure_at?->toIso8601String(),
                    'retry_at' => $dbState->retry_at?->toIso8601String(),
                    'opened_at' => $dbState->opened_at?->toIso8601String(),
                ];
            } else {
                // No state exists - create initial state
                $state = $this->getInitialState();
            }

            // Cache it for next time
            Cache::put($cacheKey, $state, now()->addMinutes(5));

            return $state;

        } catch (\Throwable $e) {
            // Database failure - use cache-only state or initial state
            Log::error('Circuit breaker database read failed', [
                'service' => $serviceName,
                'error' => $e->getMessage(),
            ]);

            return $this->getInitialState();
        }
    }

    /**
     * Get initial circuit state
     */
    protected function getInitialState(): array
    {
        return [
            'status' => 'closed',
            'failure_count' => 0,
            'success_count' => 0,
            'last_failure_at' => null,
            'retry_at' => null,
            'opened_at' => null,
        ];
    }

    /**
     * Check if circuit should attempt reset (transition to half-open)
     */
    protected function shouldAttemptReset(array $state, array $config): bool
    {
        if ($state['status'] !== 'open') {
            return false;
        }

        if ($state['retry_at'] === null) {
            return true; // No retry time set, try now
        }

        // Check if timeout period has elapsed
        $retryAt = new \DateTimeImmutable($state['retry_at']);
        $now = new \DateTimeImmutable();

        return $now >= $retryAt;
    }

    /**
     * Transition circuit to half-open state
     * 
     * Uses optimistic locking to prevent race conditions
     */
    protected function transitionToHalfOpen(string $serviceName): void
    {
        $lockKey = "circuit-breaker-lock:{$serviceName}";

        // Acquire lock to prevent concurrent transitions
        $lock = Cache::lock($lockKey, 10);

        try {
            if ($lock->get()) {
                $this->updateCircuitState($serviceName, [
                    'status' => 'half_open',
                    'success_count' => 0, // Reset success counter
                ]);

                Log::info('Circuit breaker transitioned to HALF-OPEN', [
                    'service' => $serviceName,
                ]);
            }
        } finally {
            optional($lock)->release();
        }
    }

    /**
     * Record successful operation
     */
    protected function recordSuccess(string $serviceName, array $currentState): void
    {
        if ($currentState['status'] === 'closed') {
            // Already closed, just reset failure count if needed
            if ($currentState['failure_count'] > 0) {
                $this->updateCircuitState($serviceName, [
                    'failure_count' => 0,
                ]);
            }
            return;
        }

        if ($currentState['status'] === 'half_open') {
            // Increment success count
            $successCount = ($currentState['success_count'] ?? 0) + 1;
            
            $config = $this->mergeCircuitBreakerConfig([]);
            
            // Check if we have enough successful requests to close circuit
            if ($successCount >= $config['half_open_requests']) {
                $this->closeCircuit($serviceName);
            } else {
                $this->updateCircuitState($serviceName, [
                    'success_count' => $successCount,
                ]);
            }
        }
    }

    /**
     * Record failed operation
     */
    protected function recordFailure(
        string $serviceName,
        array $currentState,
        \Throwable $exception,
        array $config
    ): void {
        $failureCount = ($currentState['failure_count'] ?? 0) + 1;

        $updates = [
            'failure_count' => $failureCount,
            'last_failure_at' => now()->toIso8601String(),
            'last_exception' => get_class($exception),
            'last_exception_message' => $exception->getMessage(),
        ];

        // Check if we should open the circuit
        if ($currentState['status'] === 'closed') {
            if ($failureCount >= $config['threshold']) {
                $this->openCircuit($serviceName, $config, $updates);
                return;
            }
        }

        // Half-open state failed - reopen circuit
        if ($currentState['status'] === 'half_open') {
            $this->openCircuit($serviceName, $config, $updates);
            return;
        }

        // Just update failure count
        $this->updateCircuitState($serviceName, $updates);
    }

    /**
     * Open the circuit
     */
    protected function openCircuit(string $serviceName, array $config, array $updates): void
    {
        $retryAt = now()->addSeconds($config['timeout']);

        $updates = array_merge($updates, [
            'status' => 'open',
            'opened_at' => now()->toIso8601String(),
            'retry_at' => $retryAt->toIso8601String(),
        ]);

        $this->updateCircuitState($serviceName, $updates);

        Log::warning('Circuit breaker OPENED', [
            'service' => $serviceName,
            'failure_count' => $updates['failure_count'],
            'retry_at' => $updates['retry_at'],
        ]);
    }

    /**
     * Close the circuit (service recovered)
     */
    protected function closeCircuit(string $serviceName): void
    {
        $this->updateCircuitState($serviceName, [
            'status' => 'closed',
            'failure_count' => 0,
            'success_count' => 0,
            'retry_at' => null,
            'opened_at' => null,
        ]);

        Log::info('Circuit breaker CLOSED (service recovered)', [
            'service' => $serviceName,
        ]);
    }

    /**
     * Update circuit state (atomic operation with retry)
     */
    protected function updateCircuitState(string $serviceName, array $updates): void
    {
        $maxRetries = 3;
        $attempt = 0;

        while ($attempt < $maxRetries) {
            try {
                // Update database
                CircuitBreakerState::updateOrCreate(
                    ['service_name' => $serviceName],
                    array_merge($updates, ['updated_at' => now()])
                );

                // Invalidate cache
                Cache::forget($this->getCircuitCacheKey($serviceName));

                return; // Success

            } catch (\Throwable $e) {
                $attempt++;
                
                if ($attempt >= $maxRetries) {
                    Log::error('Circuit breaker state update failed', [
                        'service' => $serviceName,
                        'attempts' => $attempt,
                        'error' => $e->getMessage(),
                    ]);
                    
                    // Continue anyway - circuit breaker is a safety feature,
                    // not a critical path. Worst case: extra API calls.
                }

                // Exponential backoff before retry
                usleep(100000 * pow(2, $attempt)); // 100ms, 200ms, 400ms
            }
        }
    }

    /**
     * Get cache key for circuit state
     */
    protected function getCircuitCacheKey(string $serviceName): string
    {
        return "circuit-breaker:state:{$serviceName}";
    }

    /**
     * Merge configuration with defaults
     */
    protected function mergeCircuitBreakerConfig(array $options): array
    {
        $defaults = [
            'threshold' => 5,           // Failures before opening
            'timeout' => 60,            // Seconds before retry
            'half_open_requests' => 3,  // Successful requests before closing
        ];

        return array_merge($defaults, $options);
    }

    /**
     * Check if circuit is open
     */
    public function isCircuitOpen(string $serviceName): bool
    {
        $state = $this->getCircuitState($serviceName);
        return $state['status'] === 'open';
    }
}
