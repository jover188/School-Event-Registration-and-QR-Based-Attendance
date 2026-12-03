<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Handles outbound transactional emails via Resend HTTP API, Brevo HTTP API,
 * or standard Laravel Mail transport fallback.
 */
class EmailDeliveryService
{
    /**
     * Generate single-use 1-click confirmation link + 6-digit OTP code,
     * cache both, and dispatch the confirmation email.
     *
     * @return array{sent: bool, confirmation_url: string}
     */
    public function issueAndSendConfirmation(User $user, ?string $initialPassword = null): array
    {
        $rawToken = bin2hex(random_bytes(32));
        $otpCode = sprintf('%06d', random_int(100000, 999999));

        Cache::put(
            'email_confirm_link_' . hash('sha256', $rawToken),
            $user->id,
            now()->addHours(24),
        );

        // Preserve OTP verification compatibility for POST /api/v1/auth/verify-email.
        Cache::put("email_verify_{$user->id}", hash('sha256', $otpCode), now()->addMinutes(15));
        Cache::put("email_verify_email_{$user->email}", [
            'code_hash' => hash('sha256', $otpCode),
            'user_id' => $user->id,
        ], now()->addMinutes(15));

        $confirmationUrl = route('verify.email.link', ['token' => $rawToken]);
        $sent = $this->sendStaffConfirmation($user, $confirmationUrl, $otpCode, $initialPassword);

        return [
            'sent' => $sent,
            'confirmation_url' => $confirmationUrl,
        ];
    }

    /**
     * Send the 1-click confirmation email for Organizer / Management accounts.
     */
    public function sendStaffConfirmation(
        User $user,
        string $confirmationUrl,
        ?string $otpCode = null,
        ?string $initialPassword = null,
    ): bool {
        $roleLabel = match ((int) $user->role_id) {
            2 => 'Organizer',
            4 => 'School Management',
            1 => 'Administrator',
            default => 'Staff',
        };

        $roleArticle = in_array(strtolower($roleLabel[0] ?? ''), ['a', 'e', 'i', 'o', 'u'], true)
            ? 'an'
            : 'a';

        $html = view('emails.staff_confirmation', [
            'roleLabel' => $roleLabel,
            'roleArticle' => $roleArticle,
            'recipientEmail' => $user->email,
            'confirmationUrl' => $confirmationUrl,
            'otpCode' => $otpCode,
            'initialPassword' => $initialPassword,
        ])->render();

        $appName = config('app.name', 'Attendify');

        return $this->sendHtml(
            toEmail: $user->email,
            subject: "Confirm your {$appName} {$roleLabel} account",
            html: $html,
        );
    }

    /**
     * Send an HTML email using the configured transport driver.
     */
    public function sendHtml(string $toEmail, string $subject, string $html): bool
    {
        $driver = $this->resolveDriver();

        return match ($driver) {
            'resend' => $this->sendViaResend($toEmail, $subject, $html),
            'brevo' => $this->sendViaBrevo($toEmail, $subject, $html),
            'google_script' => $this->sendViaGoogleScript($toEmail, $subject, $html),
            default => $this->sendViaLaravelMail($toEmail, $subject, $html),
        };
    }

    /**
     * Determine which email transport should deliver the message.
     */
    public function resolveDriver(): string
    {
        $configured = strtolower((string) config('mail.default', 'log'));

        if (in_array($configured, ['resend', 'brevo', 'google_script'], true)) {
            return $configured;
        }

        // Preserve explicit test/memory mail drivers like 'array'.
        if ($configured === 'array') {
            return 'laravel';
        }

        // In production, if MAIL_MAILER is still 'log' or default local SMTP,
        // automatically switch to configured HTTP email APIs when keys exist.
        $smtpHost = (string) config('mail.mailers.smtp.host', '');
        $smtpPass = config('mail.mailers.smtp.password');
        $isUnconfiguredSmtp = $configured === 'smtp'
            && in_array($smtpHost, ['', '127.0.0.1', 'localhost', 'mailpit'], true)
            && empty($smtpPass);

        if ($configured === 'log' || $isUnconfiguredSmtp) {
            if (! empty(config('services.google_script.url'))) {
                return 'google_script';
            }
            if (! empty(config('services.resend.key'))) {
                return 'resend';
            }
            if (! empty(config('services.brevo.key'))) {
                return 'brevo';
            }
        }

        return 'laravel';
    }

    protected function sendViaResend(string $toEmail, string $subject, string $html): bool
    {
        $apiKey = (string) config('services.resend.key', '');
        if ($apiKey === '') {
            Log::warning('Resend email skipped: RESEND_API_KEY is not configured.', [
                'to' => $toEmail,
            ]);
            return false;
        }

        $fromAddress = (string) config('mail.from.address', 'onboarding@resend.dev');
        if ($fromAddress === '' || $fromAddress === 'hello@example.com') {
            $fromAddress = 'onboarding@resend.dev';
        }

        $fromName = trim((string) config('mail.from.name', config('app.name', 'Attendify')));
        $fromHeader = $fromName !== '' && ! str_contains($fromName, '<') && ! str_contains($fromName, '>')
            ? "{$fromName} <{$fromAddress}>"
            : $fromAddress;

        try {
            $response = Http::withToken($apiKey)
                ->acceptJson()
                ->timeout(10)
                ->post('https://api.resend.com/emails', [
                    'from' => $fromHeader,
                    'to' => [$toEmail],
                    'subject' => $subject,
                    'html' => $html,
                ]);

            if (! $response->successful()) {
                Log::warning('Resend API email delivery failed.', [
                    'status' => $response->status(),
                    'to' => $toEmail,
                    'body' => $response->json() ?? $response->body(),
                ]);
                return false;
            }

            return true;
        } catch (Throwable $e) {
            Log::warning('Resend API request threw an exception.', [
                'to' => $toEmail,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    protected function sendViaBrevo(string $toEmail, string $subject, string $html): bool
    {
        $apiKey = (string) config('services.brevo.key', '');
        if ($apiKey === '') {
            Log::warning('Brevo email skipped: BREVO_API_KEY is not configured.', [
                'to' => $toEmail,
            ]);
            return false;
        }

        $fromAddress = (string) config('mail.from.address', '');
        $fromName = trim((string) config('mail.from.name', config('app.name', 'Attendify')));

        if ($fromAddress === '' || $fromAddress === 'hello@example.com') {
            Log::warning('Brevo email skipped: MAIL_FROM_ADDRESS must be a verified sender address.', [
                'to' => $toEmail,
            ]);
            return false;
        }

        try {
            $response = Http::withHeaders([
                'api-key' => $apiKey,
                'accept' => 'application/json',
            ])
                ->timeout(10)
                ->post('https://api.brevo.com/v3/smtp/email', [
                    'sender' => [
                        'name' => $fromName !== '' ? $fromName : 'Attendify',
                        'email' => $fromAddress,
                    ],
                    'to' => [
                        ['email' => $toEmail],
                    ],
                    'subject' => $subject,
                    'htmlContent' => $html,
                ]);

            if (! $response->successful()) {
                Log::warning('Brevo API email delivery failed.', [
                    'status' => $response->status(),
                    'to' => $toEmail,
                    'body' => $response->json() ?? $response->body(),
                ]);
                return false;
            }

            return true;
        } catch (Throwable $e) {
            Log::warning('Brevo API request threw an exception.', [
                'to' => $toEmail,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    protected function sendViaGoogleScript(string $toEmail, string $subject, string $html): bool
    {
        $url = trim((string) config('services.google_script.url', ''));
        $secret = (string) config('services.google_script.secret', '');
        $fromName = trim((string) config('mail.from.name', config('app.name', 'Attendify')));

        if ($url === '') {
            Log::warning('Google Apps Script email skipped: GOOGLE_SCRIPT_MAIL_URL is not configured.', [
                'to' => $toEmail,
            ]);
            return false;
        }

        try {
            $response = Http::acceptJson()
                ->timeout(15)
                ->post($url, [
                    'secret' => $secret,
                    'to' => $toEmail,
                    'subject' => $subject,
                    'html' => $html,
                    'from_name' => $fromName !== '' ? $fromName : 'Attendify',
                ]);

            $json = $response->json();
            $scriptOk = is_array($json) ? (bool) ($json['ok'] ?? false) : $response->successful();

            if (! $response->successful() || ! $scriptOk) {
                Log::warning('Google Apps Script email delivery failed.', [
                    'status' => $response->status(),
                    'to' => $toEmail,
                    'body' => $json ?? $response->body(),
                ]);
                return false;
            }

            return true;
        } catch (Throwable $e) {
            Log::warning('Google Apps Script request threw an exception.', [
                'to' => $toEmail,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    protected function sendViaLaravelMail(string $toEmail, string $subject, string $html): bool
    {
        try {
            Mail::html($html, function ($message) use ($toEmail, $subject) {
                $message->to($toEmail)->subject($subject);
            });
            return true;
        } catch (Throwable $e) {
            Log::warning('Laravel Mail delivery failed.', [
                'to' => $toEmail,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }
}
