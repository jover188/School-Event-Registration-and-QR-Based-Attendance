<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\NotificationPreference;
use App\Models\Student;
use App\Models\User;
use App\Services\EmailDeliveryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class AdminController extends Controller
{
    /**
     * List Users with Role/Status Filters
     */
    public function listUsers(Request $request): JsonResponse
    {
        $query = User::with(['role', 'student']);

        if ($request->filled('role')) {
            $roleSlug = $request->query('role');
            $query->whereHas('role', function ($q) use ($roleSlug) {
                $q->where('slug', $roleSlug);
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('search')) {
            $search = $request->query('search');
            $query->where(function ($q) use ($search) {
                $q->where('email', 'like', "%{$search}%")
                  ->orWhereHas('student', function ($sq) use ($search) {
                      $sq->where('first_name', 'like', "%{$search}%")
                         ->orWhere('last_name', 'like', "%{$search}%")
                         ->orWhere('student_id_number', 'like', "%{$search}%");
                  });
            });
        }

        $users = $query->orderBy('created_at', 'desc')->paginate($request->query('per_page', 20));

        return response()->json([
            'success' => true,
            'data' => $users->items(),
            'meta' => [
                'current_page' => $users->currentPage(),
                'last_page' => $users->lastPage(),
                'total' => $users->total(),
            ],
        ]);
    }

    /**
     * Create Organizer or School Management User Account
     */
    public function createUser(Request $request, EmailDeliveryService $emailDelivery): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email', 'max:191', 'unique:users,email'],
            'password' => ['required', 'string', Password::min(8)],
            'role_id' => ['required', 'integer', 'in:1,2,4'], // Admin, Organizer, Management
        ]);

        $requiresConfirmation = in_array((int) $validated['role_id'], [2, 4], true);

        $user = User::create([
            'role_id' => $validated['role_id'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'status' => $requiresConfirmation ? 'pending' : 'active',
            'email_verified_at' => $requiresConfirmation ? null : now(),
        ]);

        NotificationPreference::create(['user_id' => $user->id]);

        $emailSent = false;
        if ($requiresConfirmation) {
            $delivery = $emailDelivery->issueAndSendConfirmation($user, $validated['password']);
            $emailSent = $delivery['sent'];
        }

        ActivityLog::log('user_created_by_admin', 'admin', $user->id, [
            'email' => $user->email,
            'role_id' => $user->role_id,
            'status' => $user->status,
            'confirmation_email_sent' => $emailSent,
        ]);

        $message = $requiresConfirmation
            ? ($emailSent
                ? "Staff account created. A 1-click confirmation email was sent to {$user->email}."
                : 'Staff account created as pending confirmation, but email delivery failed. Check mail configuration and resend confirmation.')
            : 'User account created successfully.';

        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $user->load('role'),
        ], 201);
    }

    /**
     * Toggle Account Active/Inactive Status
     */
    public function toggleStatus(int $id, Request $request): JsonResponse
    {
        $user = User::findOrFail($id);

        if ($user->id === $request->user()->id) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_CANNOT_DEACTIVATE_SELF',
                'message' => 'You cannot deactivate your own administrative account.',
            ], 422);
        }

        $newStatus = $user->status === 'active' ? 'inactive' : 'active';
        $user->update(['status' => $newStatus]);

        if ($newStatus === 'inactive') {
            // Invalidate all tokens
            $user->tokens()->delete();
            $user->update(['active_session_id' => null]);
        }

        ActivityLog::log('user_status_changed', 'admin', $user->id, [
            'new_status' => $newStatus,
        ]);

        return response()->json([
            'success' => true,
            'message' => "User status updated to {$newStatus}.",
            'data' => ['status' => $user->status],
        ]);
    }

    /**
     * Admin Manual Password Reset
     */
    public function resetPassword(int $id, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'password' => ['required', 'string', Password::min(8)],
        ]);

        $user = User::findOrFail($id);
        $user->update([
            'password' => Hash::make($validated['password']),
        ]);

        // Revoke active sessions for security
        $user->tokens()->delete();
        $user->update(['active_session_id' => null]);

        ActivityLog::log('admin_password_reset', 'admin', $user->id, [
            'email' => $user->email,
        ]);

        return response()->json([
            'success' => true,
            'message' => "Password reset successfully for {$user->email}. Prior sessions terminated.",
        ]);
    }

    /**
     * Query System Activity Logs
     */
    public function activityLogs(Request $request): JsonResponse
    {
        $query = ActivityLog::with('user:id,email');

        if ($request->filled('module')) {
            $query->where('module', $request->query('module'));
        }

        if ($request->filled('action')) {
            $query->where('action', $request->query('action'));
        }

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->query('user_id'));
        }

        $logs = $query->orderBy('created_at', 'desc')->paginate($request->query('per_page', 25));

        return response()->json([
            'success' => true,
            'data' => $logs->items(),
            'meta' => [
                'current_page' => $logs->currentPage(),
                'last_page' => $logs->lastPage(),
                'total' => $logs->total(),
            ],
        ]);
    }

    /**
     * Send System-Wide or Role-Targeted Admin Announcement
     */
    public function sendAnnouncement(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'message' => ['required', 'string', 'max:2000'],
            'target_role' => ['nullable', 'in:all,student,organizer,management'],
        ]);

        $targetRole = $validated['target_role'] ?? 'all';
        $query = User::where('status', 'active');

        if ($targetRole !== 'all') {
            $query->whereHas('role', function ($q) use ($targetRole) {
                $q->where('slug', $targetRole);
            });
        }

        $userIds = $query->pluck('id');

        $sentCount = \App\Services\NotificationService::sendToMany(
            $userIds,
            $validated['title'],
            $validated['message'],
            'admin_announcement',
            ['target_role' => $targetRole]
        );

        ActivityLog::log('admin_announcement_sent', 'admin', null, [
            'title' => $validated['title'],
            'target_role' => $targetRole,
            'sent_count' => $sentCount,
        ]);

        return response()->json([
            'success' => true,
            'message' => "Announcement sent to {$sentCount} user(s).",
            'data' => [
                'sent_count' => $sentCount,
            ],
        ]);
    }

    /**
     * Update Student Profile Information (Administrator only)
     * Updates only editable demographic fields; student_id_number and email are immutable.
     */
    public function updateStudentProfile(int $id, Request $request): JsonResponse
    {
        $student = Student::findOrFail($id);

        $validated = $request->validate([
            'first_name' => ['sometimes', 'string', 'max:100'],
            'middle_name' => ['nullable', 'string', 'max:100'],
            'last_name' => ['sometimes', 'string', 'max:100'],
            'course' => ['sometimes', 'string', 'max:100'],
            'year_level' => ['sometimes', 'string', 'max:20'],
            'section' => ['sometimes', 'string', 'max:50'],
            'department' => ['sometimes', 'string', 'max:100'],
            'contact_number' => ['nullable', 'string', 'max:25'],
        ]);

        $updatableFields = [
            'first_name',
            'middle_name',
            'last_name',
            'course',
            'year_level',
            'section',
            'department',
            'contact_number',
        ];

        foreach ($updatableFields as $field) {
            if (array_key_exists($field, $validated)) {
                $student->{$field} = $validated[$field];
            }
        }

        $student->save();

        ActivityLog::log('admin_updated_student_profile', 'students', $student->id, [
            'updated_by' => $request->user()->id,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Student profile updated successfully.',
            'data' => [
                'student_profile' => [
                    'id' => $student->id,
                    'student_id_number' => $student->student_id_number,
                    'full_name' => $student->full_name,
                    'first_name' => $student->first_name,
                    'middle_name' => $student->middle_name,
                    'last_name' => $student->last_name,
                    'course' => $student->course,
                    'year_level' => $student->year_level,
                    'section' => $student->section,
                    'department' => $student->department,
                    'contact_number' => $student->contact_number,
                    'profile_photo_url' => $student->profile_photo_url,
                ],
            ],
        ]);
    }
}

