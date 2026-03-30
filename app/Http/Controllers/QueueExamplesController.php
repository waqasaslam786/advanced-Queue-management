<?php

namespace App\Http\Controllers;

use App\Jobs\Examples\SendEmailJob;
use App\Models\User;
use App\Models\DeadLetterQueue;
use App\Models\CircuitBreakerState;
use Illuminate\Http\Request;

/**
 * Complete Usage Examples
 * 
 * This controller demonstrates how to use the queue architecture
 * in real-world scenarios.
 */
class QueueExamplesController extends Controller
{
    // ========================================
    // EXAMPLE 1: Dispatch Single Email Job
    // ========================================
    
    /**
     * Send welcome email after user registration
     * 
     * This demonstrates:
     * - Basic job dispatch
     * - Automatic priority queue routing
     * - All 5 patterns active automatically
     */
    public function sendWelcomeEmail(User $user)
    {
        // Dispatch the job - that's it!
        // Everything else is handled automatically:
        // ✓ Goes to 'high' queue (automatic routing)
        // ✓ Protected by circuit breaker
        // ✓ Rate limited (100/minute)
        // ✓ Exponential backoff on failure
        // ✓ DLQ storage if all retries fail
        
        SendEmailJob::dispatch($user, 'welcome', [
            'discount_code' => 'WELCOME10',
        ]);
        
        return response()->json([
            'message' => 'Welcome email queued',
            'user_id' => $user->id,
        ]);
    }
    
    // ========================================
    // EXAMPLE 2: Password Reset (Critical Priority)
    // ========================================
    
    /**
     * Send password reset email
     * 
     * This demonstrates:
     * - Critical priority queue (processed immediately)
     * - Dynamic data passing
     */
    public function sendPasswordReset(Request $request)
    {
        $user = User::where('email', $request->email)->firstOrFail();
        
        // Generate reset token
        $token = \Str::random(64);
        
        // Store token in database
        \DB::table('password_reset_tokens')->insert([
            'email' => $user->email,
            'token' => $token,
            'created_at' => now(),
        ]);
        
        // Dispatch job to CRITICAL queue
        // This will be processed before all other queues
        SendEmailJob::dispatch($user, 'password_reset', [
            'reset_token' => $token,
            'expires_at' => now()->addHours(24)->format('M d, Y H:i'),
        ]);
        
        return response()->json([
            'message' => 'Password reset email sent',
        ]);
    }
    
    // ========================================
    // EXAMPLE 3: Bulk Email Campaign (Low Priority)
    // ========================================
    
    /**
     * Send newsletter to all subscribers
     * 
     * This demonstrates:
     * - Bulk processing
     * - Low priority queue (won't block critical emails)
     * - Rate limiting automatically prevents API overload
     */
    public function sendNewsletter(Request $request)
    {
        $subscribers = User::where('newsletter_subscribed', true)->get();
        
        $subject = $request->input('subject');
        $content = $request->input('content');
        
        // Dispatch individual jobs for each subscriber
        // All go to LOW priority queue
        // Rate limiting ensures we don't hit API limits
        foreach ($subscribers as $user) {
            SendEmailJob::dispatch($user, 'newsletter', [
                'subject' => $subject,
                'content' => $content,
            ]);
        }
        
        return response()->json([
            'message' => "Newsletter queued for {$subscribers->count()} subscribers",
            'estimated_time' => ceil($subscribers->count() / 100) . ' minutes',
        ]);
    }
    
    // ========================================
    // EXAMPLE 4: Order Confirmation (High Priority)
    // ========================================
    
    /**
     * Send order confirmation after purchase
     * 
     * This demonstrates:
     * - High priority (transactional email)
     * - Complex data passing
     */
    public function sendOrderConfirmation($orderId)
    {
        $order = \App\Models\Order::with('items', 'user')->findOrFail($orderId);
        
        SendEmailJob::dispatch($order->user, 'order_confirmation', [
            'order_id' => $order->id,
            'total' => number_format($order->total, 2),
            'items' => $order->items->map(function($item) {
                return [
                    'name' => $item->name,
                    'quantity' => $item->quantity,
                    'price' => number_format($item->price, 2),
                ];
            })->toArray(),
            'tracking_link' => route('order.track', ['order' => $order->id]),
        ]);
        
        return response()->json([
            'message' => 'Order confirmation queued',
            'order_id' => $order->id,
        ]);
    }
    
    // ========================================
    // EXAMPLE 5: Check Circuit Breaker Status
    // ========================================
    
    /**
     * Check if email service is healthy
     * 
     * This demonstrates:
     * - Monitoring circuit breaker state
     * - Health check endpoint
     */
    public function checkEmailServiceHealth()
    {
        $circuit = CircuitBreakerState::where('service_name', 'email-api')->first();
        
        if (!$circuit) {
            return response()->json([
                'status' => 'unknown',
                'message' => 'No circuit breaker data yet',
            ]);
        }
        
        $health = $circuit->getHealthSummary();
        
        return response()->json([
            'status' => $circuit->status,
            'healthy' => $circuit->isClosed(),
            'details' => $health,
        ]);
    }
    
    // ========================================
    // EXAMPLE 6: View Dead Letter Queue
    // ========================================
    
    /**
     * View failed jobs in DLQ
     * 
     * This demonstrates:
     * - Monitoring failed jobs
     * - DLQ statistics
     */
    public function viewDeadLetterQueue()
    {
        $jobs = DeadLetterQueue::pending()
            ->latest('failed_at')
            ->limit(50)
            ->get()
            ->map->getSummary();
        
        $stats = DeadLetterQueue::getStatistics();
        
        return response()->json([
            'statistics' => $stats,
            'recent_failures' => $jobs,
        ]);
    }
    
    // ========================================
    // EXAMPLE 7: Retry Failed Job from DLQ
    // ========================================
    
    /**
     * Retry a specific failed job
     * 
     * This demonstrates:
     * - Manual job recovery
     * - DLQ retry mechanism
     */
    public function retryFailedJob($dlqId)
    {
        $dlqJob = DeadLetterQueue::findOrFail($dlqId);
        
        if ($dlqJob->status !== 'pending') {
            return response()->json([
                'error' => 'Job is not in pending status',
                'current_status' => $dlqJob->status,
            ], 400);
        }
        
        $success = $dlqJob->retry();
        
        if ($success) {
            return response()->json([
                'message' => 'Job re-queued successfully',
                'dlq_id' => $dlqId,
                'job_class' => $dlqJob->job_class,
            ]);
        }
        
        return response()->json([
            'error' => 'Failed to retry job',
            'dlq_id' => $dlqId,
        ], 500);
    }
    
    // ========================================
    // EXAMPLE 8: Retry All Pending DLQ Jobs
    // ========================================
    
    /**
     * Retry all pending jobs in DLQ
     * 
     * This demonstrates:
     * - Bulk retry after service recovery
     */
    public function retryAllFailedJobs()
    {
        $pendingJobs = DeadLetterQueue::pending()->get();
        
        $successCount = 0;
        $failureCount = 0;
        
        foreach ($pendingJobs as $job) {
            if ($job->retry()) {
                $successCount++;
            } else {
                $failureCount++;
            }
        }
        
        return response()->json([
            'message' => 'Batch retry completed',
            'total' => $pendingJobs->count(),
            'success' => $successCount,
            'failed' => $failureCount,
        ]);
    }
    
    // ========================================
    // EXAMPLE 9: Force Reset Circuit Breaker
    // ========================================
    
    /**
     * Manually reset circuit breaker
     * 
     * This demonstrates:
     * - Manual circuit breaker control
     * - Useful after confirming service is back online
     */
    public function resetCircuitBreaker($serviceName)
    {
        $circuit = CircuitBreakerState::where('service_name', $serviceName)
            ->firstOrFail();
        
        $circuit->close();
        
        return response()->json([
            'message' => 'Circuit breaker reset',
            'service' => $serviceName,
            'new_status' => 'closed',
        ]);
    }
    
    // ========================================
    // EXAMPLE 10: Complete System Status
    // ========================================
    
    /**
     * Get complete queue system status
     * 
     * This demonstrates:
     * - Overall system health monitoring
     * - Combined statistics
     */
    public function systemStatus()
    {
        return response()->json([
            'dead_letter_queue' => DeadLetterQueue::getStatistics(),
            'circuit_breakers' => CircuitBreakerState::getStatistics(),
            'queue_sizes' => [
                'critical' => \Redis::llen('queues:critical'),
                'high' => \Redis::llen('queues:high'),
                'default' => \Redis::llen('queues:default'),
                'low' => \Redis::llen('queues:low'),
            ],
            'timestamp' => now()->toIso8601String(),
        ]);
    }
}
