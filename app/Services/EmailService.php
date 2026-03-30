<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Email Service
 * 
 * Handles sending emails through external API (SendGrid/Mailgun/etc)
 * 
 * This service is protected by circuit breaker in the job layer.
 * If this service throws exceptions repeatedly, the circuit breaker
 * will open and stop calling this service temporarily.
 */
class EmailService
{
    /**
     * API configuration
     */
    private string $apiUrl;
    private string $apiKey;
    
    public function __construct()
    {
        $this->apiUrl = config('services.email.api_url', 'https://api.sendgrid.com/v3');
        $this->apiKey = config('services.email.api_key');
    }
    
    /**
     * Main method: Send email based on type
     * 
     * This is called from SendEmailJob, protected by circuit breaker
     * 
     * @throws \Exception When API fails
     */
    public function sendEmail(User $user, string $type, array $data = []): void
    {
        // Route to specific sender based on type
        match($type) {
            'welcome' => $this->sendWelcomeEmail($user, $data),
            'password_reset' => $this->sendPasswordResetEmail($user, $data),
            'email_verification' => $this->sendVerificationEmail($user, $data),
            'order_confirmation' => $this->sendOrderConfirmation($user, $data),
            'payment_receipt' => $this->sendPaymentReceipt($user, $data),
            'newsletter' => $this->sendNewsletter($user, $data),
            default => throw new \InvalidArgumentException("Unknown email type: {$type}"),
        };
    }
    
    /**
     * Send welcome email
     */
    public function sendWelcomeEmail(User $user, array $data): void
    {
        $emailData = [
            'to' => $user->email,
            'subject' => 'Welcome to Our Platform!',
            'template_id' => 'd-welcome-template',
            'dynamic_data' => [
                'user_name' => $user->name,
                'discount_code' => $data['discount_code'] ?? null,
                'getting_started_link' => route('getting-started'),
            ],
        ];
        
        $this->sendViaApi($emailData);
        
        Log::info('Welcome email sent', [
            'user_id' => $user->id,
            'email' => $user->email,
        ]);
    }
    
    /**
     * Send password reset email
     */
    public function sendPasswordResetEmail(User $user, array $data): void
    {
        if (!isset($data['reset_token'])) {
            throw new \InvalidArgumentException('reset_token is required');
        }
        
        $emailData = [
            'to' => $user->email,
            'subject' => 'Reset Your Password',
            'template_id' => 'd-password-reset-template',
            'dynamic_data' => [
                'user_name' => $user->name,
                'reset_link' => route('password.reset', ['token' => $data['reset_token']]),
                'expires_at' => $data['expires_at'] ?? now()->addHours(24)->format('M d, Y H:i'),
            ],
        ];
        
        $this->sendViaApi($emailData);
        
        Log::info('Password reset email sent', [
            'user_id' => $user->id,
            'email' => $user->email,
        ]);
    }
    
    /**
     * Send email verification
     */
    public function sendVerificationEmail(User $user, array $data): void
    {
        if (!isset($data['verification_url'])) {
            throw new \InvalidArgumentException('verification_url is required');
        }
        
        $emailData = [
            'to' => $user->email,
            'subject' => 'Verify Your Email Address',
            'template_id' => 'd-email-verification-template',
            'dynamic_data' => [
                'user_name' => $user->name,
                'verification_link' => $data['verification_url'],
            ],
        ];
        
        $this->sendViaApi($emailData);
        
        Log::info('Verification email sent', [
            'user_id' => $user->id,
            'email' => $user->email,
        ]);
    }
    
    /**
     * Send order confirmation
     */
    public function sendOrderConfirmation(User $user, array $data): void
    {
        $emailData = [
            'to' => $user->email,
            'subject' => 'Order Confirmation #' . ($data['order_id'] ?? 'N/A'),
            'template_id' => 'd-order-confirmation-template',
            'dynamic_data' => [
                'user_name' => $user->name,
                'order_id' => $data['order_id'] ?? null,
                'order_total' => $data['total'] ?? '0.00',
                'items' => $data['items'] ?? [],
                'tracking_link' => $data['tracking_link'] ?? null,
            ],
        ];
        
        $this->sendViaApi($emailData);
        
        Log::info('Order confirmation sent', [
            'user_id' => $user->id,
            'order_id' => $data['order_id'] ?? null,
        ]);
    }
    
    /**
     * Send payment receipt
     */
    public function sendPaymentReceipt(User $user, array $data): void
    {
        $emailData = [
            'to' => $user->email,
            'subject' => 'Payment Receipt',
            'template_id' => 'd-payment-receipt-template',
            'dynamic_data' => [
                'user_name' => $user->name,
                'amount' => $data['amount'] ?? '0.00',
                'payment_method' => $data['payment_method'] ?? 'Card',
                'transaction_id' => $data['transaction_id'] ?? null,
                'receipt_pdf_link' => $data['receipt_link'] ?? null,
            ],
        ];
        
        $this->sendViaApi($emailData);
        
        Log::info('Payment receipt sent', [
            'user_id' => $user->id,
            'amount' => $data['amount'] ?? null,
        ]);
    }
    
    /**
     * Send newsletter
     */
    public function sendNewsletter(User $user, array $data): void
    {
        $emailData = [
            'to' => $user->email,
            'subject' => $data['subject'] ?? 'Newsletter',
            'template_id' => $data['template_id'] ?? 'd-newsletter-template',
            'dynamic_data' => [
                'user_name' => $user->name,
                'content' => $data['content'] ?? '',
                'unsubscribe_link' => route('newsletter.unsubscribe', ['token' => $user->id]),
            ],
        ];
        
        $this->sendViaApi($emailData);
        
        Log::info('Newsletter sent', [
            'user_id' => $user->id,
        ]);
    }
    
    /**
     * Send email via external API (SendGrid/Mailgun/etc)
     * 
     * This is where the actual API call happens.
     * If this throws an exception, it bubbles up to the circuit breaker.
     * 
     * @throws \Illuminate\Http\Client\RequestException
     * @throws \Exception
     */
    private function sendViaApi(array $emailData): void
    {
        try {
            // Make HTTP request to email API
            $response = Http::timeout(10)
                ->retry(2, 100) // Retry twice with 100ms delay
                ->withHeaders([
                    'Authorization' => 'Bearer ' . $this->apiKey,
                    'Content-Type' => 'application/json',
                ])
                ->post($this->apiUrl . '/mail/send', [
                    'personalizations' => [
                        [
                            'to' => [['email' => $emailData['to']]],
                            'dynamic_template_data' => $emailData['dynamic_data'] ?? [],
                        ]
                    ],
                    'from' => [
                        'email' => config('mail.from.address'),
                        'name' => config('mail.from.name'),
                    ],
                    'subject' => $emailData['subject'],
                    'template_id' => $emailData['template_id'],
                ]);
            
            // Check if request was successful
            if ($response->failed()) {
                throw new \Exception(
                    "Email API failed with status {$response->status()}: " . 
                    $response->body()
                );
            }
            
            // Log success
            Log::debug('Email API call successful', [
                'to' => $emailData['to'],
                'status' => $response->status(),
            ]);
            
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            // Network/connection error
            Log::error('Email API connection failed', [
                'error' => $e->getMessage(),
                'to' => $emailData['to'],
            ]);
            
            throw new \Exception('Email service unreachable: ' . $e->getMessage(), 0, $e);
            
        } catch (\Illuminate\Http\Client\RequestException $e) {
            // HTTP error (4xx, 5xx)
            Log::error('Email API request failed', [
                'status' => $e->response->status(),
                'error' => $e->response->body(),
                'to' => $emailData['to'],
            ]);
            
            // Check if it's a rate limit error (429)
            if ($e->response->status() === 429) {
                throw new \Exception('Email API rate limit exceeded', 0, $e);
            }
            
            throw new \Exception('Email API error: ' . $e->getMessage(), 0, $e);
            
        } catch (\Exception $e) {
            // Any other error
            Log::error('Email sending failed', [
                'error' => $e->getMessage(),
                'to' => $emailData['to'],
            ]);
            
            throw $e;
        }
    }
    
    /**
     * Check if email service is healthy
     * 
     * Used for health checks and monitoring
     */
    public function isHealthy(): bool
    {
        try {
            $response = Http::timeout(5)
                ->withHeaders([
                    'Authorization' => 'Bearer ' . $this->apiKey,
                ])
                ->get($this->apiUrl . '/mail/settings');
            
            return $response->successful();
            
        } catch (\Exception $e) {
            return false;
        }
    }
}
