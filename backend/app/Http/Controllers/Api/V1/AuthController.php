<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\NotificationPreference;
use App\Models\Student;
use App\Models\StudentQR;
use App\Models\User;
use App\Services\EmailDeliveryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class AuthController extends Controller
{
    /**
     * User Login (Supports either Student ID Number OR School Email)
     * Strictly enforces a single active session per student account.
     */
    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'login' => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        $loginInput = trim($validated['login']);
        $user = null;

        // If numeric, check student_id_number first
        if (ctype_digit($loginInput)) {
            $student = Student::where('student_id_number', $loginInput)->first();
            if ($student) {
                $user = $student->user;
            }
        }

        // If not found via student ID, check email
        if (!$user) {
            $user = User::where('email', $loginInput)->first();
        }

        if (!$user || !Hash::check($validated['password'], $user->password)) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_INVALID_CREDENTIALS',
                'message' => 'Invalid credentials provided.',
            ], 401);
        }

        if ($user->status === 'inactive') {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_ACCOUNT_INACTIVE',
                'message' => 'Your account has been deactivated. Please contact an administrator.',
            ], 403);
        }

        if ($user->status === 'pending') {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_EMAIL_UNVERIFIED',
                'message' => 'Please verify your school email before logging in.',
            ], 403);
        }

        // Single Session Enforcement:
        // Invalidate and delete any existing active tokens for this user
        $user->tokens()->delete();

        $sessionUuid = Str::uuid()->toString();
        $user->update(['active_session_id' => $sessionUuid]);

        // Create new Sanctum Bearer token tagged with the session UUID
        $token = $user->createToken("session-{$sessionUuid}")->plainTextToken;

        // Log login
        ActivityLog::log('user_logged_in', 'auth', $user->id, [
            'role' => $user->role?->slug,
        ], $user->id);

        $responsePayload = [
            'token' => $token,
            'user' => [
                'id' => $user->id,
                'email' => $user->email,
                'role' => $user->role?->slug,
                'status' => $user->status,
            ],
        ];

        if ($user->isStudent() && $user->student) {
            $student = $user->student;
            $responsePayload['student_profile'] = [
                'id' => $student->id,
                'student_id_number' => $student->student_id_number,
                'full_name' => $student->full_name,
                'course' => $student->course,
                'year_level' => $student->year_level,
                'section' => $student->section,
                'department' => $student->department,
                'contact_number' => $student->contact_number,
                'profile_photo_url' => $student->profile_photo_url,
            ];
        }

        return response()->json([
            'success' => true,
            'message' => 'Login successful.',
            'data' => $responsePayload,
        ]);
    }

    /**
     * Logout
     */
    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user) {
            $user->currentAccessToken()?->delete();
            $user->update(['active_session_id' => null]);

            ActivityLog::log('user_logged_out', 'auth', $user->id, [], $user->id);
        }

        return response()->json([
            'success' => true,
            'message' => 'Logged out successfully. Device session terminated.',
        ]);
    }

    /**
     * Get Authenticated User Profile
     */
    public function profile(Request $request): JsonResponse
    {
        $user = $request->user()->load(['role', 'student.activeQr', 'notificationPreference']);

        return response()->json([
            'success' => true,
            'data' => [
                'user' => [
                    'id' => $user->id,
                    'email' => $user->email,
                    'role' => $user->role?->slug,
                    'role_name' => $user->role?->name,
                    'status' => $user->status,
                    'email_verified_at' => $user->email_verified_at,
                ],
                'student_profile' => $user->student ? [
                    'id' => $user->student->id,
                    'student_id_number' => $user->student->student_id_number,
                    'full_name' => $user->student->full_name,
                    'first_name' => $user->student->first_name,
                    'middle_name' => $user->student->middle_name,
                    'last_name' => $user->student->last_name,
                    'course' => $user->student->course,
                    'year_level' => $user->student->year_level,
                    'section' => $user->student->section,
                    'department' => $user->student->department,
                    'contact_number' => $user->student->contact_number,
                    'profile_photo_url' => $user->student->profile_photo_url,
                    'has_active_qr' => (bool) $user->student->activeQr,
                ] : null,
                'notification_preferences' => $user->notificationPreference,
            ],
        ]);
    }

    /**
     * Update Profile (Editable fields per SRS USER-006; student_id_number & email are immutable; students are read-only)
     */
    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->isStudent() || $user->role?->slug === 'student') {
            ActivityLog::log('unauthorized_profile_update_attempt', 'auth', $user->id, [
                'ip' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'payload' => $request->except(['profile_photo']),
            ], $user->id);

            return response()->json([
                'success' => false,
                'error_code' => 'ERR_STUDENT_PROFILE_IMMUTABLE',
                'message' => 'Students are not permitted to modify institutional profile information. Profile changes must be requested through the school registrar or administrator.',
            ], 403);
        }

        $validated = $request->validate([
            'first_name' => ['sometimes', 'string', 'max:100'],
            'middle_name' => ['nullable', 'string', 'max:100'],
            'last_name' => ['sometimes', 'string', 'max:100'],
            'course' => ['sometimes', 'string', 'max:100'],
            'year_level' => ['sometimes', 'string', 'max:20'],
            'section' => ['sometimes', 'string', 'max:50'],
            'department' => ['sometimes', 'string', 'max:100'],
            'profile_photo' => ['nullable', 'image', 'mimes:jpeg,png,jpg', 'max:2048'],
        ]);

        if ($user->student) {
            $student = $user->student;

            foreach (['first_name', 'middle_name', 'last_name', 'course', 'year_level', 'section', 'department'] as $field) {
                if (array_key_exists($field, $validated)) {
                    $student->{$field} = $validated[$field];
                }
            }

            if ($request->hasFile('profile_photo')) {
                $photoPath = $request->file('profile_photo')->store('profiles', 'public');
                $student->profile_photo_path = $photoPath;
            }

            $student->save();
        }

        ActivityLog::log('profile_updated', 'auth', $user->id, [], $user->id);

        return response()->json([
            'success' => true,
            'message' => 'Profile updated successfully.',
            'data' => [
                'profile_photo_url' => $user->student?->profile_photo_url,
                'contact_number' => $user->student?->contact_number,
                'student_profile' => $user->student ? [
                    'id' => $user->student->id,
                    'student_id_number' => $user->student->student_id_number,
                    'full_name' => $user->student->full_name,
                    'first_name' => $user->student->first_name,
                    'middle_name' => $user->student->middle_name,
                    'last_name' => $user->student->last_name,
                    'course' => $user->student->course,
                    'year_level' => $user->student->year_level,
                    'section' => $user->student->section,
                    'department' => $user->student->department,
                    'contact_number' => $user->student->contact_number,
                    'profile_photo_url' => $user->student->profile_photo_url,
                ] : null,
            ],
        ]);
    }

    /**
     * Change Password
     */
    public function changePassword(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->isStudent() || $user->role?->slug === 'student') {
            ActivityLog::log('unauthorized_password_change_attempt', 'auth', $user->id, [
                'ip' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ], $user->id);

            return response()->json([
                'success' => false,
                'error_code' => 'ERR_STUDENT_PASSWORD_CHANGE_DISABLED',
                'message' => 'Student password changes are managed by institutional administration or SIS synchronization. Contact your administrator to reset credentials.',
            ], 403);
        }

        $passwordRules = ['required', 'string', Password::min(8)->mixedCase()->numbers(), 'confirmed'];

        if ($request->has('new_password') && !$request->has('password')) {
            $validated = $request->validate([
                'current_password' => ['required', 'string'],
                'new_password' => $passwordRules,
            ]);
            $newPassword = $validated['new_password'];
        } else {
            $validated = $request->validate([
                'current_password' => ['required', 'string'],
                'password' => $passwordRules,
            ]);
            $newPassword = $validated['password'];
        }

        if (!Hash::check($validated['current_password'], $user->password)) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_CURRENT_PASSWORD_INCORRECT',
                'message' => 'The provided current password does not match.',
            ], 422);
        }

        $user->update([
            'password' => Hash::make($newPassword),
        ]);

        ActivityLog::log('password_changed', 'auth', $user->id, [], $user->id);

        return response()->json([
            'success' => true,
            'message' => 'Password updated successfully.',
        ]);
    }

    /**
     * Resend Email Verification Code
     */
    public function resendVerification(Request $request, EmailDeliveryService $emailDelivery): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
        ]);

        $user = User::where('email', $validated['email'])->first();

        if (!$user) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_USER_NOT_FOUND',
                'message' => 'No user account found with that email address.',
            ], 404);
        }

        if ($user->status === 'inactive') {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_ACCOUNT_INACTIVE',
                'message' => 'Your account has been deactivated. Please contact an administrator.',
            ], 403);
        }

        if ($user->status === 'active') {
            return response()->json([
                'success' => true,
                'message' => 'Email is already verified. Your account is active.',
                'data' => [
                    'user_id' => $user->id,
                    'email' => $user->email,
                    'status' => $user->status,
                ],
            ]);
        }

        $delivery = $emailDelivery->issueAndSendConfirmation($user);

        ActivityLog::log('verification_code_sent', 'auth', $user->id, [
            'email' => $user->email,
            'confirmation_email_sent' => $delivery['sent'],
        ], $user->id);

        if (! $delivery['sent']) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_EMAIL_DELIVERY_FAILED',
                'message' => 'Unable to send confirmation email right now. Please verify email server configuration.',
            ], 502);
        }

        return response()->json([
            'success' => true,
            'message' => 'Confirmation email sent to your inbox.',
        ]);
    }

    /**
     * Verify School Email / Activate Pending Account
     */
    public function verifyEmail(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'code' => ['nullable', 'string'],
            'token' => ['nullable', 'string'],
        ]);

        $code = $validated['code'] ?? $validated['token'] ?? null;
        if (empty($code)) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_INVALID_TOKEN',
                'message' => 'A verification code or token is required to activate your account.',
            ], 422);
        }

        $user = User::where('email', $validated['email'])->first();

        if (!$user) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_USER_NOT_FOUND',
                'message' => 'No user account found with that email address.',
            ], 404);
        }

        if ($user->status === 'inactive') {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_ACCOUNT_INACTIVE',
                'message' => 'Your account has been deactivated. Please contact an administrator.',
            ], 403);
        }

        if ($user->status === 'active') {
            return response()->json([
                'success' => true,
                'message' => 'Email is already verified. Your account is active.',
                'data' => [
                    'user_id' => $user->id,
                    'email' => $user->email,
                    'status' => $user->status,
                ],
            ]);
        }

        $cachedHash = Cache::get("email_verify_{$user->id}");
        if (!$cachedHash) {
            $emailCache = Cache::get("email_verify_email_{$user->email}");
            if ($emailCache && isset($emailCache['code_hash'])) {
                $cachedHash = $emailCache['code_hash'];
            }
        }

        if (!$cachedHash) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_TOKEN_EXPIRED',
                'message' => 'Verification code has expired or was not requested.',
            ], 422);
        }

        if (!hash_equals($cachedHash, hash('sha256', $code))) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_INVALID_TOKEN',
                'message' => 'The verification code provided is invalid.',
            ], 422);
        }

        Cache::forget("email_verify_{$user->id}");
        Cache::forget("email_verify_email_{$user->email}");

        $user->update([
            'status' => 'active',
            'email_verified_at' => $user->email_verified_at ?? now(),
        ]);

        ActivityLog::log('email_verified', 'auth', $user->id, [
            'email' => $user->email,
        ], $user->id);

        return response()->json([
            'success' => true,
            'message' => 'Email verified successfully. Your account is now active.',
            'data' => [
                'user_id' => $user->id,
                'email' => $user->email,
                'status' => $user->status,
            ],
        ]);
    }

    /**
     * Submit Profile Correction Request
     * Logs request to activity_logs for administrative/management review without directly altering data.
     */
    public function requestProfileCorrection(Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user->student) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_STUDENT_PROFILE_NOT_FOUND',
                'message' => 'Student profile not found.',
            ], 404);
        }

        $validated = $request->validate([
            'fields' => ['required', 'array', 'min:1'],
            'fields.*' => ['required', 'string', 'max:100'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ]);

        ActivityLog::log('profile_correction_requested', 'students', $user->student->id, [
            'fields' => $validated['fields'],
            'reason' => $validated['reason'],
            'student_id_number' => $user->student->student_id_number,
        ], $user->id);

        return response()->json([
            'success' => true,
            'message' => 'Your correction request has been submitted. Management will review it.',
        ]);
    }
}

