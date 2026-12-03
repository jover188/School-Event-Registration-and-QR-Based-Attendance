<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;

class EmailConfirmationController extends Controller
{
    /**
     * Handle 1-click email confirmation links for newly created staff accounts.
     */
    public function __invoke(Request $request): Response
    {
        $token = trim((string) $request->query('token', ''));

        if ($token === '' || ! ctype_xdigit($token)) {
            return response()->view('auth.email_confirmed', [
                'success' => false,
                'title' => 'Invalid Confirmation Link',
                'message' => 'This confirmation link is incomplete or malformed. Please open the full link from your email.',
                'email' => null,
                'roleLabel' => null,
                'appUrl' => url('/app'),
            ], 400);
        }

        $userId = Cache::pull('email_confirm_link_' . hash('sha256', $token));

        if (! $userId) {
            return response()->view('auth.email_confirmed', [
                'success' => false,
                'title' => 'Confirmation Link Expired',
                'message' => 'This confirmation link has already been used or has expired. You can request a new confirmation email from the sign-in screen or ask an administrator to resend it.',
                'email' => null,
                'roleLabel' => null,
                'appUrl' => url('/app'),
            ], 400);
        }

        $user = User::with('role')->find($userId);

        if (! $user) {
            return response()->view('auth.email_confirmed', [
                'success' => false,
                'title' => 'Account Not Found',
                'message' => 'The account associated with this confirmation link no longer exists.',
                'email' => null,
                'roleLabel' => null,
                'appUrl' => url('/app'),
            ], 404);
        }

        if ($user->status === 'inactive') {
            return response()->view('auth.email_confirmed', [
                'success' => false,
                'title' => 'Account Deactivated',
                'message' => 'This account has been deactivated. Please contact an administrator.',
                'email' => $user->email,
                'roleLabel' => $user->role?->name,
                'appUrl' => url('/app'),
            ], 403);
        }

        if ($user->status !== 'active' || $user->email_verified_at === null) {
            $user->update([
                'status' => 'active',
                'email_verified_at' => now(),
            ]);

            Cache::forget("email_verify_{$user->id}");
            Cache::forget("email_verify_email_{$user->email}");

            ActivityLog::log('email_verified', 'auth', $user->id, [
                'email' => $user->email,
                'method' => '1_click_link',
            ], $user->id);
        }

        $roleLabel = match ((int) $user->role_id) {
            2 => 'Organizer',
            4 => 'School Management',
            1 => 'Administrator',
            default => $user->role?->name ?? 'Staff',
        };

        return response()->view('auth.email_confirmed', [
            'success' => true,
            'title' => 'Account Confirmed',
            'message' => 'Your email address has been verified and your account is now active. You can now sign in to Attendify.',
            'email' => $user->email,
            'roleLabel' => $roleLabel,
            'appUrl' => url('/app'),
        ], 200);
    }
}
