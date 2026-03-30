<?php

namespace App\Jobs\Concerns;

use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Support\Facades\Redis;

/**
 * Rate Limiting Trait
 * 
 * Prevents overwhelming external APIs by enforcing rate limits
 */
trait HasRateLimit
{
    /**
     * Create rate limit middleware
     * 
     * @param string $key Unique rate limit key
     * @param int $maxAttempts Maximum attempts per decay period
     * @param int $decaySeconds Decay period in seconds
     * @return RateLimited
     */
    protected function rateLimitMiddleware(
        string $key,
        int $maxAttempts = 100,
        int $decaySeconds = 60
    ): RateLimited {
        return new RateLimited($key);
    }
    
    /**
     * Check if rate limit is exceeded
     */
    protected function isRateLimitExceeded(string $key, int $maxAttempts, int $decaySeconds): bool
    {
        $cacheKey = "rate-limit:{$key}";
        
        try {
            // Get current count
            $current = (int) Redis::get($cacheKey);
            
            return $current >= $maxAttempts;
            
        } catch (\Throwable $e) {
            // Redis failure - allow request (fail open)
            return false;
        }
    }
    
    /**
     * Increment rate limit counter
     */
    protected function incrementRateLimit(string $key, int $decaySeconds): void
    {
        $cacheKey = "rate-limit:{$key}";
        
        try {
            // Increment counter
            $current = Redis::incr($cacheKey);
            
            // Set expiry on first increment
            if ($current === 1) {
                Redis::expire($cacheKey, $decaySeconds);
            }
            
        } catch (\Throwable $e) {
            // Redis failure - log but continue
            \Log::warning('Rate limit increment failed', [
                'key' => $key,
                'error' => $e->getMessage(),
            ]);
        }
    }
    
    /**
     * Get remaining rate limit
     */
    protected function getRemainingRateLimit(string $key, int $maxAttempts): int
    {
        $cacheKey = "rate-limit:{$key}";
        
        try {
            $current = (int) Redis::get($cacheKey);
            return max(0, $maxAttempts - $current);
            
        } catch (\Throwable $e) {
            return $maxAttempts; // Redis failure - assume full quota
        }
    }
}
