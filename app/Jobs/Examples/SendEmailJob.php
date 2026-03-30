<?php

namespace App\Jobs\Examples;

use App\Jobs\Concerns\HasDeadLetterQueue;
use App\Jobs\Concerns\HasExponentialBackoff;
use App\Jobs\Concerns\HasCircuitBreaker;
use App\Jobs\Concerns\HasRateLimit;
use App\Models\User;
use App\Services\EmailService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;

/**
 * Complete Working Example: Send Email Job
 * 
 * This job demonstrates ALL 5 patterns working together:
 * 1. Dead Letter Queue - Never lose failed jobs
 * 2. Exponential Backoff - Smart retry timing
 * 3. Circuit Breaker - Fast-fail when service is down
 * 4. Priority Queues - Critical emails processed first
 * 5. Rate Limiting - Respect API limits
 * 
 * Usage:
 * SendEmailJob::dispatch($user, 'welcome', ['discount_code' => 'WELCOME10']);
 */
class SendEmailJob implements ShouldQueue
{
    use Dispatchable, 
        InteractsWithQueue, 
        Queueable, 
        SerializesModels;
    
    // ========================================
    // PATTERN 1: Dead Letter Queue
    // ========================================
    use HasDeadLetterQueue;
    
    // ========================================
    // PATTERN 2: Exponential Backoff
    // ========================================
    use HasExponentialBackoff;
    
    // ========================================
    // PATTERN 3: Circuit Breaker
    // ========================================
    use HasCircuitBreaker;
    
    // ========================================
    // PATTERN 5: Rate Limiting
    // ========================================
    use HasRateLimit;
    
    // ========================================
    // Job Configuration
    // ========================================
    
    /**
     * Maximum number of attempts before giving up
     */
    public $tries = 5;
    
    /**
     * Maximum execution time (2 minutes)
     */
    public $timeout = 120;
    
    /**
     * Maximum number of exceptions before failing
     */
    public $maxExceptions = 3;
    
    // ========================================
    // Exponential Backoff Configuration
    // ========================================
    
    /**
     * Base delay for first retry (60 seconds)
     */
    protected $baseDelay = 60;
    
    /**
     * Maximum delay cap (1 hour)
     */
    protected $maxDelay = 3600;
    
    /**
     * Jitter percentage (±10%)
     */
    protected $jitterPercentage = 10;
    
    /**
     * Backoff strategy: exponential, linear, or fibonacci
     */
    protected $backoffStrategy = 'exponential';
    
    // ========================================
    // Job Properties
    // ========================================
    
    /**
     * User to send email to
     */
    public User $user;
    
    /**
     * Type of email to send
     */
    public string $emailType;
    
    /**
     * Additional email data
     */
    public array $data;
    
    /**
     * Create a new job instance.
     */
    public function __construct(User $user, string $emailType, array $data = [])
    {
        $this->user = $user;
        $this->emailType = $emailType;
        $this->data = $data;
        
        // ========================================
        // PATTERN 4: Priority Queue Auto-Routing
        // ========================================
        $this->onQueue($this->determineQueuePriority($emailType));
    }
    
    /**
     * Determine queue priority based on email type
     * 
     * This implements PATTERN 4: Priority Queues
     */
    private function determineQueuePriority(string $emailType): string
    {
        return match($emailType) {
            // CRITICAL: Password resets, account verification
            'password_reset', 
            'email_verification',
            'two_factor_code' => 'critical',
            
            // HIGH: Transactional emails
            'order_confirmation',
            'payment_receipt',
            'shipping_notification' => 'high',
            
            // LOW: Marketing emails
            'newsletter',
            'promotional',
            'marketing' => 'low',
            
            // DEFAULT: Everything else
            default => 'default',
        };
    }
    
    /**
     * Get the middleware the job should pass through.
     * 
     * This implements PATTERN 5: Rate Limiting
     */
    public function middleware(): array
    {
        return [
            // ========================================
            // PATTERN 5A: Global API Rate Limiting
            // ========================================
            // Limit: 100 emails per minute globally
            $this->rateLimitMiddleware(
                key: 'email-api',
                maxAttempts: 100,
                decaySeconds: 60
            ),
            
            // ========================================
            // PATTERN 5B: Per-User Rate Limiting
            // ========================================
            // Prevent duplicate emails to same user
            // Lock for 5 minutes per user
            (new WithoutOverlapping("email-{$this->user->id}"))
                ->expireAfter(300)
                ->dontRelease(),
        ];
    }
    
    /**
     * Calculate backoff delays for each retry attempt
     * 
     * This implements PATTERN 2: Exponential Backoff with Jitter
     * 
     * Returns array of delays: [60s, 300s, 900s, 1800s, 3600s]
     * Each with ±10% random jitter
     */
    public function backoff(): array
    {
        return $this->calculateBackoffSequence();
    }
    
    /**
     * Execute the job.
     * 
     * This is where ALL PATTERNS come together!
     */
    public function handle(EmailService $emailService): void
    {
        // ========================================
        // PATTERN 3: Circuit Breaker
        // ========================================
        // Wrap API call in circuit breaker
        // If email service is down, fail fast
        
        try {
            $this->executeWithCircuitBreaker(
                callback: function() use ($emailService) {
                    
                    // ========================================
                    // Actual email sending (protected by circuit breaker)
                    // ========================================
                    $emailService->sendEmail(
                        user: $this->user,
                        type: $this->emailType,
                        data: $this->data
                    );
                    
                },
                serviceName: 'email-api',
                options: [
                    'threshold' => 5,           // Open circuit after 5 failures
                    'timeout' => 60,            // Test recovery after 60 seconds
                    'half_open_requests' => 3,  // Need 3 successes to close
                ]
            );
            
            // ========================================
            // Success - Log it
            // ========================================
            logger()->info('Email sent successfully', [
                'user_id' => $this->user->id,
                'email_type' => $this->emailType,
                'attempt' => $this->attempts(),
                'queue' => $this->queue,
            ]);
            
        } catch (\Throwable $exception) {
            // ========================================
            // Failure Handling
            // ========================================
            
            logger()->warning('Email send failed', [
                'user_id' => $this->user->id,
                'email_type' => $this->emailType,
                'attempt' => $this->attempts(),
                'max_tries' => $this->tries,
                'error' => $exception->getMessage(),
            ]);
            
            // Check if this is the last attempt
            if ($this->attempts() >= $this->tries) {
                // ========================================
                // PATTERN 1: Dead Letter Queue
                // ========================================
                // This will be called automatically via failed() method
                // provided by HasDeadLetterQueue trait
                
                logger()->error('Email job exhausted all retries', [
                    'user_id' => $this->user->id,
                    'email_type' => $this->emailType,
                    'will_move_to_dlq' => true,
                ]);
            }
            
            // Re-throw to trigger retry with exponential backoff
            throw $exception;
        }
    }
    
    /**
     * Get tags for Laravel Horizon
     */
    public function tags(): array
    {
        return [
            'email',
            $this->emailType,
            "user:{$this->user->id}",
            "queue:{$this->queue}",
        ];
    }
    
    /**
     * Get display name for the job
     */
    public function displayName(): string
    {
        return "Send {$this->emailType} email to {$this->user->email}";
    }
}
