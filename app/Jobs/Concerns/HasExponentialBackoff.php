<?php

namespace App\Jobs\Concerns;

/**
 * Exponential Backoff with Jitter Trait
 * 
 * Prevents thundering herd by spreading retry attempts over time
 */
trait HasExponentialBackoff
{
    /**
     * Base delay in seconds (default: 60 seconds)
     */
    protected $baseDelay = 60;
    
    /**
     * Maximum delay in seconds (default: 1 hour)
     */
    protected $maxDelay = 3600;
    
    /**
     * Jitter percentage (default: 10%)
     */
    protected $jitterPercentage = 10;
    
    /**
     * Backoff strategy: exponential, linear, or fibonacci
     */
    protected $backoffStrategy = 'exponential';
    
    /**
     * Calculate backoff sequence for all attempts
     * 
     * Returns array of delays in seconds with jitter applied
     * Example: [60, 300, 900, 1800, 3600]
     */
    public function calculateBackoffSequence(): array
    {
        $sequence = [];
        $maxAttempts = $this->tries ?? 5;
        
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $delay = $this->calculateDelayForAttempt($attempt);
            $sequence[] = $this->applyJitter($delay);
        }
        
        return $sequence;
    }
    
    /**
     * Calculate delay for specific attempt
     */
    protected function calculateDelayForAttempt(int $attempt): int
    {
        $delay = match($this->backoffStrategy) {
            'exponential' => $this->exponentialDelay($attempt),
            'linear' => $this->linearDelay($attempt),
            'fibonacci' => $this->fibonacciDelay($attempt),
            default => $this->exponentialDelay($attempt),
        };
        
        // Cap at max delay
        return min($delay, $this->maxDelay);
    }
    
    /**
     * Exponential backoff: delay = baseDelay * 2^(attempt-1)
     */
    protected function exponentialDelay(int $attempt): int
    {
        // Prevent integer overflow
        $exponent = min($attempt - 1, 20);
        return (int) ($this->baseDelay * pow(2, $exponent));
    }
    
    /**
     * Linear backoff: delay = baseDelay * attempt
     */
    protected function linearDelay(int $attempt): int
    {
        return $this->baseDelay * $attempt;
    }
    
    /**
     * Fibonacci backoff: delay = baseDelay * fibonacci(attempt)
     */
    protected function fibonacciDelay(int $attempt): int
    {
        return $this->baseDelay * $this->fibonacci($attempt);
    }
    
    /**
     * Calculate Fibonacci number
     */
    protected function fibonacci(int $n): int
    {
        if ($n <= 1) return 1;
        if ($n === 2) return 2;
        
        $prev = 1;
        $curr = 2;
        
        for ($i = 3; $i <= $n; $i++) {
            $temp = $curr;
            $curr = $prev + $curr;
            $prev = $temp;
        }
        
        return $curr;
    }
    
    /**
     * Apply random jitter to delay
     * 
     * Adds ±jitterPercentage random variance
     */
    protected function applyJitter(int $delay): int
    {
        $jitter = $delay * ($this->jitterPercentage / 100);
        $randomJitter = mt_rand(-$jitter, $jitter);
        
        $finalDelay = $delay + $randomJitter;
        
        // Ensure non-negative
        return max(1, (int) $finalDelay);
    }
    
    /**
     * Get human-readable backoff schedule
     */
    public function getBackoffSchedule(): string
    {
        $sequence = $this->calculateBackoffSequence();
        $schedule = [];
        
        foreach ($sequence as $index => $delay) {
            $attempt = $index + 1;
            $schedule[] = "Attempt {$attempt}: " . $this->formatDelay($delay);
        }
        
        return implode(', ', $schedule);
    }
    
    /**
     * Format delay in human-readable format
     */
    protected function formatDelay(int $seconds): string
    {
        if ($seconds < 60) {
            return "{$seconds}s";
        }
        
        if ($seconds < 3600) {
            $minutes = floor($seconds / 60);
            return "{$minutes}m";
        }
        
        $hours = floor($seconds / 3600);
        $minutes = floor(($seconds % 3600) / 60);
        
        if ($minutes === 0) {
            return "{$hours}h";
        }
        
        return "{$hours}h {$minutes}m";
    }
}
