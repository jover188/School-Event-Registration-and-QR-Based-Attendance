<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Attendance;
use App\Models\AttendanceCorrection;
use App\Models\Event;
use App\Models\EventRegistration;
use App\Models\Student;
use App\Models\StudentQR;
use App\Services\AttendanceTimeoutService;
use App\Services\NotificationService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AttendanceController extends Controller
{
    /**
     * QR Attendance Scanner Endpoint (Option C: Auto Check-In / Check-Out + Explicit Modes)
     * Handles Check-In (with automatic late detection & walk-in handling) and Check-Out.
     * Returns student photo and verification details for on-screen physical identity confirmation.
     */
    public function scan(int $eventId, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'qr_token' => ['required', 'string', 'size:64'],
            'mode' => ['nullable', 'in:auto,check_in,check_out'],
        ]);
        $requestedMode = $validated['mode'] ?? 'auto';

        $event = Event::findOrFail($eventId);
        $scannerUser = $request->user();

        if (!$scannerUser->isAdmin() && $event->organizer_id !== $scannerUser->id) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_FORBIDDEN',
                'message' => 'You do not have permission to scan attendance for this event.',
            ], 403);
        }

        $tz = config('app.timezone', 'Asia/Manila');
        $now = Carbon::now($tz);
        $event->checkAndTransitionStatus($now);

        if (!in_array($event->status, ['published', 'ongoing'], true) || $event->hasEnded($now)) {
            return $this->eventNotActiveResponse($event, $now);
        }

        if (!$event->hasStarted($now)) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_EVENT_NOT_STARTED',
                'message' => 'Attendance scanning will open when the event starts.',
            ], 422);
        }

        // Identify Student by active permanent QR Token
        $qrRecord = StudentQR::with('student.user')
            ->where('qr_token', $validated['qr_token'])
            ->first();

        if (!$qrRecord || $qrRecord->status !== 'active') {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_QR_INVALID_OR_REVOKED',
                'message' => 'The scanned QR code is invalid, inactive, or has been revoked.',
            ], 422);
        }

        $student = $qrRecord->student;
        if (!$student) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_STUDENT_NOT_FOUND',
                'message' => 'No active student is associated with this QR token.',
            ], 404);
        }

        $outcome = DB::transaction(function () use ($event, $student, $requestedMode, $scannerUser, $tz) {
            $lockedEvent = Event::where('id', $event->id)->lockForUpdate()->first();
            $txNow = Carbon::now($tz);

            if (!$lockedEvent || !in_array($lockedEvent->status, ['published', 'ongoing'], true) || $lockedEvent->hasEnded($txNow)) {
                if ($lockedEvent && in_array($lockedEvent->status, ['published', 'ongoing'], true) && $lockedEvent->hasEnded($txNow)) {
                    $lockedEvent->update(['status' => 'completed']);
                    $lockedEvent->status = 'completed';
                }

                $scheduledEnd = $lockedEvent?->endDateTime();
                if (
                    $lockedEvent
                    && in_array($lockedEvent->status, ['published', 'ongoing', 'completed'], true)
                    && $scheduledEnd
                    && $txNow->gte($scheduledEnd)
                ) {
                    AttendanceTimeoutService::processEventAutoCheckout($lockedEvent, $txNow);
                }

                return ['error' => 'ERR_EVENT_NOT_ACTIVE', 'event' => $lockedEvent ?? $event, 'now' => $txNow];
            }

            if (!$lockedEvent->hasStarted($txNow)) {
                return ['error' => 'ERR_EVENT_NOT_STARTED', 'event' => $lockedEvent, 'now' => $txNow];
            }

            $existing = Attendance::where('event_id', $lockedEvent->id)
                ->where('student_id', $student->id)
                ->lockForUpdate()
                ->first();

            if ($requestedMode === 'check_out') {
                return $this->processLockedCheckOut($existing, $lockedEvent, $student, $txNow);
            }

            if ($requestedMode === 'check_in') {
                if ($existing) {
                    return ['error' => 'ERR_DUPLICATE_CHECK_IN', 'attendance' => $existing, 'now' => $txNow];
                }

                return $this->processLockedCheckIn($lockedEvent, $student, $scannerUser, $txNow, $tz);
            }

            // Option C: 'auto' mode
            if (!$existing) {
                return $this->processLockedCheckIn($lockedEvent, $student, $scannerUser, $txNow, $tz);
            }

            if (!is_null($existing->check_in_time) && is_null($existing->check_out_time)) {
                return $this->processLockedCheckOut($existing, $lockedEvent, $student, $txNow);
            }

            if (!is_null($existing->check_out_time)) {
                return ['error' => 'ERR_ALREADY_CHECKED_OUT', 'attendance' => $existing, 'now' => $txNow];
            }

            return ['error' => 'ERR_DUPLICATE_CHECK_IN', 'attendance' => $existing, 'now' => $txNow];
        });

        if (isset($outcome['error'])) {
            return $this->scanErrorResponse($outcome, $student, $outcome['now'] ?? $now, $tz);
        }

        $attendance = $outcome['attendance'];

        if ($outcome['action'] === 'checked_out') {
            return response()->json([
                'success' => true,
                'message' => "Checked out successfully for {$student->full_name}.",
                'data' => [
                    'attendance_id' => $attendance->id,
                    'mode' => 'check_out',
                    'action' => 'checked_out',
                    'status' => $attendance->status,
                    'check_in_time' => $attendance->check_in_time?->toIso8601String(),
                    'check_out_time' => $attendance->check_out_time->toIso8601String(),
                    'auto_checked_out' => (bool) $attendance->auto_checked_out,
                    'student' => $this->formatStudentPayload($student),
                ],
            ]);
        }

        $statusLabel = strtoupper($attendance->status);
        $message = "Checked in successfully as {$statusLabel} for {$student->full_name}.";
        if ($attendance->status === 'late') {
            $message .= " (Exceeded {$event->late_grace_period_minutes}-minute grace period).";
        } elseif ($attendance->status === 'walk_in') {
            $message .= ' (Walk-in attendee).';
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => [
                'attendance_id' => $attendance->id,
                'mode' => 'check_in',
                'action' => 'checked_in',
                'status' => $attendance->status,
                'check_in_time' => $attendance->check_in_time->toIso8601String(),
                'check_out_time' => null,
                'auto_checked_out' => false,
                'student' => $this->formatStudentPayload($student),
            ],
        ]);
    }

    private function processLockedCheckIn(Event $event, Student $student, $scannerUser, Carbon $now, string $tz): array
    {
        $regRecord = EventRegistration::where('event_id', $event->id)
            ->where('student_id', $student->id)
            ->lockForUpdate()
            ->first();

        $isWalkIn = false;
        if (!$regRecord || $regRecord->status !== 'registered') {
            if (!$event->walk_in_allowed) {
                return ['error' => 'ERR_WALK_IN_NOT_ALLOWED'];
            }

            if (!$event->isStudentEligible($student)) {
                return ['error' => 'ERR_AUDIENCE_INELIGIBLE'];
            }

            $isWalkIn = true;
            $attendanceStatus = 'walk_in';
        } else {
            $eventStart = $event->startDateTime()
                ?? Carbon::parse("{$event->event_date->format('Y-m-d')} {$event->start_time}", $tz);
            $graceLimit = $eventStart->copy()->addMinutes($event->late_grace_period_minutes);
            $attendanceStatus = $now->gt($graceLimit) ? 'late' : 'present';
        }

        if ($isWalkIn) {
            $wasWaiting = $regRecord && $regRecord->status === 'waiting_list';
            $oldPosition = $wasWaiting ? $regRecord->waiting_list_position : null;

            $regRecord = EventRegistration::updateOrCreate(
                ['event_id' => $event->id, 'student_id' => $student->id],
                [
                    'status' => 'walk_in',
                    'waiting_list_position' => null,
                    'registered_at' => $now,
                    'cancelled_at' => null,
                ]
            );

            if ($wasWaiting && !is_null($oldPosition)) {
                EventRegistration::where('event_id', $event->id)
                    ->where('status', 'waiting_list')
                    ->where('waiting_list_position', '>', $oldPosition)
                    ->decrement('waiting_list_position');
            }
        }

        $createdAttendance = Attendance::create([
            'event_id' => $event->id,
            'student_id' => $student->id,
            'event_registration_id' => $regRecord->id,
            'check_in_time' => $now,
            'auto_checked_out' => false,
            'status' => $attendanceStatus,
            'scanner_id' => $scannerUser->id,
        ]);

        if ($student->user) {
            NotificationService::send(
                $student->user->id,
                'Attendance Recorded',
                "Your attendance for '{$event->title}' has been recorded as " . strtoupper($attendanceStatus) . '.',
                'attendance_recorded',
                [
                    'event_id' => $event->id,
                    'status' => $attendanceStatus,
                ]
            );
        }

        ActivityLog::log('attendance_recorded', 'attendance', $createdAttendance->id, [
            'event_id' => $event->id,
            'student_id' => $student->id,
            'status' => $attendanceStatus,
        ]);

        return [
            'action' => 'checked_in',
            'attendance' => $createdAttendance,
        ];
    }

    private function processLockedCheckOut(?Attendance $attendance, Event $event, Student $student, Carbon $now): array
    {
        if (!$attendance || is_null($attendance->check_in_time)) {
            return ['error' => 'ERR_NO_CHECK_IN_RECORD'];
        }

        if (!is_null($attendance->check_out_time)) {
            return [
                'error' => 'ERR_ALREADY_CHECKED_OUT',
                'attendance' => $attendance,
            ];
        }

        $attendance->update([
            'check_out_time' => $now,
            'auto_checked_out' => false,
        ]);

        ActivityLog::log('attendance_check_out', 'attendance', $attendance->id, [
            'event_id' => $event->id,
            'student_id' => $student->id,
        ]);

        return [
            'action' => 'checked_out',
            'attendance' => $attendance->fresh(),
        ];
    }

    private function eventNotActiveResponse(Event $event, Carbon $now): JsonResponse
    {
        $endedMessage = ($event->status === 'completed' || $event->hasEnded($now))
            ? 'This event has ended. Attendance scanning is closed.'
            : "Attendance cannot be recorded for an event in '{$event->status}' status.";

        return response()->json([
            'success' => false,
            'error_code' => 'ERR_EVENT_NOT_ACTIVE',
            'message' => $endedMessage,
        ], 422);
    }

    private function scanErrorResponse(array $outcome, Student $student, Carbon $now, string $tz): JsonResponse
    {
        $error = $outcome['error'];

        if ($error === 'ERR_EVENT_NOT_ACTIVE') {
            return $this->eventNotActiveResponse($outcome['event'], $now);
        }

        if ($error === 'ERR_EVENT_NOT_STARTED') {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_EVENT_NOT_STARTED',
                'message' => 'Attendance scanning will open when the event starts.',
            ], 422);
        }

        if ($error === 'ERR_NO_CHECK_IN_RECORD') {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_NO_CHECK_IN_RECORD',
                'message' => "Cannot check out: {$student->full_name} does not have an existing check-in record for this event.",
            ], 422);
        }

        if ($error === 'ERR_ALREADY_CHECKED_OUT') {
            /** @var Attendance $attendance */
            $attendance = $outcome['attendance'];
            $checkOutTime = $attendance->check_out_time->copy()->timezone($tz);

            return response()->json([
                'success' => false,
                'error_code' => 'ERR_ALREADY_CHECKED_OUT',
                'message' => "{$student->full_name} has already checked out at {$checkOutTime->format('h:i A')}.",
                'data' => [
                    'attendance_id' => $attendance->id,
                    'status' => $attendance->status,
                    'check_in_time' => $attendance->check_in_time?->toIso8601String(),
                    'check_out_time' => $checkOutTime->toIso8601String(),
                    'auto_checked_out' => (bool) $attendance->auto_checked_out,
                    'student' => [
                        'id' => $student->id,
                        'student_id_number' => $student->student_id_number,
                        'full_name' => $student->full_name,
                        'profile_photo_url' => $student->profile_photo_url,
                    ],
                ],
            ], 409);
        }

        if ($error === 'ERR_DUPLICATE_CHECK_IN') {
            /** @var Attendance $existingAttendance */
            $existingAttendance = $outcome['attendance'];
            $checkInLabel = $existingAttendance->check_in_time
                ? "Check-in was already recorded for {$student->full_name} at {$existingAttendance->check_in_time->copy()->timezone($tz)->format('h:i A')}"
                : "Attendance record already exists for {$student->full_name}";

            return response()->json([
                'success' => false,
                'error_code' => 'ERR_DUPLICATE_CHECK_IN',
                'message' => "{$checkInLabel} (Status: " . strtoupper($existingAttendance->status) . ').',
                'data' => [
                    'check_in_time' => $existingAttendance->check_in_time?->toIso8601String(),
                    'status' => $existingAttendance->status,
                    'student' => [
                        'id' => $student->id,
                        'student_id_number' => $student->student_id_number,
                        'full_name' => $student->full_name,
                        'profile_photo_url' => $student->profile_photo_url,
                    ],
                ],
            ], 409);
        }

        if ($error === 'ERR_WALK_IN_NOT_ALLOWED') {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_WALK_IN_NOT_ALLOWED',
                'message' => "{$student->full_name} is not registered for this event, and walk-in attendance is not permitted.",
                'data' => [
                    'student' => [
                        'student_id_number' => $student->student_id_number,
                        'full_name' => $student->full_name,
                    ],
                ],
            ], 403);
        }

        return response()->json([
            'success' => false,
            'error_code' => 'ERR_AUDIENCE_INELIGIBLE',
            'message' => "{$student->full_name} is not eligible for this event based on audience criteria.",
            'data' => [
                'student' => [
                    'student_id_number' => $student->student_id_number,
                    'full_name' => $student->full_name,
                ],
            ],
        ], 403);
    }

    private function formatStudentPayload(Student $student): array
    {
        return [
            'id' => $student->id,
            'student_id_number' => $student->student_id_number,
            'full_name' => $student->full_name,
            'course' => $student->course,
            'year_level' => $student->year_level,
            'section' => $student->section,
            'department' => $student->department,
            'profile_photo_url' => $student->profile_photo_url,
        ];
    }

    /**
     * Manual Attendance Mark for Registered / Unscanned Student (Admin / Organizer)
     */
    public function mark(int $eventId, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'student_id' => ['required_without:student_id_number', 'nullable', 'integer'],
            'student_id_number' => ['required_without:student_id', 'nullable', 'string', 'max:30'],
            'status' => ['required', 'in:present,absent,late,excused,walk_in'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $event = Event::findOrFail($eventId);
        $user = $request->user();

        if (!$user->isAdmin() && $event->organizer_id !== $user->id) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_FORBIDDEN',
                'message' => 'You do not have permission to mark attendance for this event.',
            ], 403);
        }

        $tz = config('app.timezone', 'Asia/Manila');
        $now = Carbon::now($tz);
        $event->checkAndTransitionStatus($now);

        if (!in_array($event->status, ['published', 'ongoing', 'completed'], true)) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_EVENT_NOT_ACTIVE',
                'message' => "Attendance cannot be marked for an event in '{$event->status}' status.",
            ], 422);
        }

        // Resolve by internal student PK first, or by institutional student_id_number
        // (supports callers passing either students.id or students.student_id_number).
        $student = null;
        if (!empty($validated['student_id_number'])) {
            $student = Student::with('user')
                ->where('student_id_number', trim((string) $validated['student_id_number']))
                ->first();
        } elseif (isset($validated['student_id'])) {
            $student = Student::with('user')->find((int) $validated['student_id']);
            if (!$student) {
                $student = Student::with('user')
                    ->where('student_id_number', (string) $validated['student_id'])
                    ->first();
            }
        }

        if (!$student) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_VALIDATION_FAILED',
                'message' => 'The selected student id is invalid.',
                'errors' => [
                    'student_id' => ['The selected student id is invalid.'],
                ],
            ], 422);
        }

        if (!$event->isStudentEligible($student)) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_AUDIENCE_INELIGIBLE',
                'message' => 'The student is not eligible for this event based on audience criteria.',
            ], 403);
        }

        $markResult = DB::transaction(function () use ($event, $student, $validated, $user, $tz) {
            $lockedEvent = Event::where('id', $event->id)->lockForUpdate()->first();
            $txNow = Carbon::now($tz);

            if (!$lockedEvent || !in_array($lockedEvent->status, ['published', 'ongoing', 'completed'], true)) {
                return ['error' => 'ERR_EVENT_NOT_ACTIVE', 'event' => $lockedEvent ?? $event];
            }

            if (in_array($lockedEvent->status, ['published', 'ongoing'], true) && $lockedEvent->hasEnded($txNow)) {
                $lockedEvent->update(['status' => 'completed']);
                $lockedEvent->status = 'completed';
            }

            $scheduledEnd = $lockedEvent->endDateTime();
            $hasPassedScheduledEnd = $scheduledEnd !== null && $txNow->gte($scheduledEnd);
            if ($hasPassedScheduledEnd) {
                AttendanceTimeoutService::processEventAutoCheckout($lockedEvent, $txNow);
            }

            $reg = EventRegistration::where('event_id', $lockedEvent->id)
                ->where('student_id', $student->id)
                ->lockForUpdate()
                ->first();

            $isActivelyRegistered = $reg && in_array($reg->status, ['registered', 'walk_in'], true);

            if (!$isActivelyRegistered) {
                if (!$lockedEvent->walk_in_allowed) {
                    return ['error' => 'ERR_WALK_IN_NOT_ALLOWED'];
                }

                if ($validated['status'] !== 'walk_in') {
                    return ['error' => 'ERR_NOT_REGISTERED'];
                }

                $wasWaiting = $reg && $reg->status === 'waiting_list';
                $oldPosition = $wasWaiting ? $reg->waiting_list_position : null;

                $reg = EventRegistration::updateOrCreate(
                    ['event_id' => $lockedEvent->id, 'student_id' => $student->id],
                    [
                        'status' => 'walk_in',
                        'waiting_list_position' => null,
                        'registered_at' => $txNow,
                        'cancelled_at' => null,
                    ]
                );

                if ($wasWaiting && !is_null($oldPosition)) {
                    EventRegistration::where('event_id', $lockedEvent->id)
                        ->where('status', 'waiting_list')
                        ->where('waiting_list_position', '>', $oldPosition)
                        ->decrement('waiting_list_position');
                }
            }

            $existing = Attendance::where('event_id', $lockedEvent->id)
                ->where('student_id', $student->id)
                ->lockForUpdate()
                ->first();

            $originalStatus = $existing ? $existing->status : 'absent';

            if ($validated['status'] === 'absent') {
                // Re-marking a student absent must clear any prior check-in/out and auto-checkout flag.
                $checkInTime = null;
                $checkOutTime = null;
                $autoCheckedOut = false;
            } elseif ($validated['status'] === 'excused') {
                // Keep existing timestamps only if the student actually checked in earlier;
                // un-scanned excused records stay null so reports and auto-timeout ignore them.
                $checkInTime = $existing?->check_in_time;
                $checkOutTime = $checkInTime ? $existing?->check_out_time : null;
                $autoCheckedOut = $checkInTime ? (bool) ($existing?->auto_checked_out ?? false) : false;

                if ($checkInTime && is_null($checkOutTime) && $hasPassedScheduledEnd) {
                    $checkOutTime = $scheduledEnd->copy();
                    $autoCheckedOut = true;
                }
            } else {
                // For present/late/walk_in marked after scheduled end_time, cap check_in_time at
                // scheduledEnd and finalize check_out_time = scheduledEnd so processEventAutoCheckout()
                // never produces an inverted check_out_time < check_in_time.
                $checkInTime = $existing?->check_in_time
                    ?? ($hasPassedScheduledEnd ? $scheduledEnd->copy() : $txNow->copy());
                $checkOutTime = $existing?->check_out_time;
                $autoCheckedOut = (bool) ($existing?->auto_checked_out ?? false);

                if (is_null($checkOutTime) && $hasPassedScheduledEnd) {
                    $checkOutTime = $scheduledEnd->copy();
                    $autoCheckedOut = true;
                }
            }

            $att = Attendance::updateOrCreate(
                ['event_id' => $lockedEvent->id, 'student_id' => $student->id],
                [
                    'event_registration_id' => $reg->id,
                    'check_in_time' => $checkInTime,
                    'check_out_time' => $checkOutTime,
                    'auto_checked_out' => $autoCheckedOut,
                    'status' => $validated['status'],
                    'scanner_id' => $user->id,
                ]
            );

            AttendanceCorrection::create([
                'attendance_id' => $att->id,
                'corrected_by' => $user->id,
                'original_status' => $originalStatus,
                'new_status' => $validated['status'],
                'reason' => $validated['reason'],
            ]);

            if ($student->user) {
                NotificationService::send(
                    $student->user->id,
                    'Attendance Recorded',
                    "Your attendance for '{$lockedEvent->title}' has been marked as " . strtoupper($validated['status']) . '.',
                    'attendance_recorded',
                    [
                        'event_id' => $lockedEvent->id,
                        'status' => $validated['status'],
                    ]
                );
            }

            ActivityLog::log('attendance_manually_marked', 'attendance', $att->id, [
                'event_id' => $lockedEvent->id,
                'student_id' => $student->id,
                'original_status' => $originalStatus,
                'new_status' => $validated['status'],
                'reason' => $validated['reason'],
            ]);

            return ['attendance' => $att];
        });

        if (isset($markResult['error'])) {
            if ($markResult['error'] === 'ERR_EVENT_NOT_ACTIVE') {
                $status = $markResult['event']->status;
                return response()->json([
                    'success' => false,
                    'error_code' => 'ERR_EVENT_NOT_ACTIVE',
                    'message' => "Attendance cannot be marked for an event in '{$status}' status.",
                ], 422);
            }

            if ($markResult['error'] === 'ERR_WALK_IN_NOT_ALLOWED') {
                return response()->json([
                    'success' => false,
                    'error_code' => 'ERR_WALK_IN_NOT_ALLOWED',
                    'message' => "{$student->full_name} is not registered for this event, and walk-in attendance is not permitted.",
                ], 403);
            }

            return response()->json([
                'success' => false,
                'error_code' => 'ERR_NOT_REGISTERED',
                'message' => "{$student->full_name} is not registered for this event. Select 'walk_in' status if walk-in attendance is permitted.",
            ], 422);
        }

        $attendance = $markResult['attendance'];

        return response()->json([
            'success' => true,
            'message' => "Attendance manually marked as '{$validated['status']}' for {$student->full_name}.",
            'data' => [
                'attendance_id' => $attendance->id,
                'event_id' => $event->id,
                'student_id' => $student->id,
                'status' => $attendance->status,
                'check_in_time' => $attendance->check_in_time?->toIso8601String(),
            ],
        ]);
    }

    /**
     * Real-Time Attendance Monitoring (Organizer/Admin/Management)
     */
    public function index(int $eventId, Request $request): JsonResponse
    {
        $event = Event::findOrFail($eventId);
        $user = $request->user();

        if (!$user->isAdmin() && !$user->isManagement() && $event->organizer_id !== $user->id) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_FORBIDDEN',
                'message' => 'You do not have permission to view attendance for this event.',
            ], 403);
        }

        $event->checkAndTransitionStatus();

        $query = $event->attendances()->with(['student.user', 'scanner:id,email']);

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('search')) {
            $search = $request->query('search');
            $query->whereHas('student', function ($q) use ($search) {
                $q->where('first_name', 'like', "%{$search}%")
                  ->orWhere('last_name', 'like', "%{$search}%")
                  ->orWhere('student_id_number', 'like', "%{$search}%");
            });
        }

        $attendances = $query->orderBy('check_in_time', 'desc')
            ->paginate($request->query('per_page', 25));

        $neverCheckedInRegistrations = EventRegistration::with('student')
            ->where('event_id', $event->id)
            ->where('status', 'registered')
            ->where(function ($q) {
                $q->whereDoesntHave('attendance')
                  ->orWhereHas('attendance', fn ($att) => $att->whereNull('check_in_time'));
            })
            ->orderBy('registered_at', 'asc')
            ->get();

        $neverCheckedIn = $neverCheckedInRegistrations->map(function (EventRegistration $reg) {
            return [
                'registration_id' => $reg->id,
                'student_id' => $reg->student_id,
                'registered_at' => $reg->registered_at?->toIso8601String(),
                'status' => 'never_checked_in',
                'student' => $reg->student ? $this->formatStudentPayload($reg->student) : null,
            ];
        })->values();

        // Summary counts
        $counts = [
            'total_checked_in' => $event->attendances()->whereNotNull('check_in_time')->count(),
            'present' => $event->attendances()->where('status', 'present')->count(),
            'late' => $event->attendances()->where('status', 'late')->count(),
            'walk_in' => $event->attendances()->where('status', 'walk_in')->count(),
            'excused' => $event->attendances()->where('status', 'excused')->count(),
            'checked_out' => $event->attendances()->whereNotNull('check_out_time')->count(),
            'auto_checked_out' => $event->attendances()->whereNotNull('check_out_time')->where('auto_checked_out', true)->count(),
            'never_checked_in_count' => $neverCheckedIn->count(),
        ];

        return response()->json([
            'success' => true,
            'data' => $attendances->items(),
            'summary' => $counts,
            'never_checked_in' => $neverCheckedIn,
            'meta' => [
                'current_page' => $attendances->currentPage(),
                'last_page' => $attendances->lastPage(),
                'total' => $attendances->total(),
            ],
        ]);
    }

    /**
     * Correct Attendance Record (Admin / Organizer)
     */
    public function correct(int $id, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'new_status' => ['required', 'in:present,absent,late,excused,walk_in'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $attendance = Attendance::with(['event', 'student'])->findOrFail($id);
        $user = $request->user();

        // Check permission: Admin or organizer of the event
        if (!$user->isAdmin() && $attendance->event->organizer_id !== $user->id) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_FORBIDDEN',
                'message' => 'You do not have permission to correct attendance for this event.',
            ], 403);
        }

        $originalStatus = $attendance->status;

        DB::transaction(function () use ($attendance, $validated, $user, $originalStatus) {
            $lockedAttendance = Attendance::where('id', $attendance->id)->lockForUpdate()->first();
            $lockedAttendance->update([
                'status' => $validated['new_status'],
            ]);

            AttendanceCorrection::create([
                'attendance_id' => $lockedAttendance->id,
                'corrected_by' => $user->id,
                'original_status' => $originalStatus,
                'new_status' => $validated['new_status'],
                'reason' => $validated['reason'],
            ]);

            ActivityLog::log('attendance_corrected', 'attendance', $lockedAttendance->id, [
                'original_status' => $originalStatus,
                'new_status' => $validated['new_status'],
                'reason' => $validated['reason'],
                'student_id' => $lockedAttendance->student_id,
                'event_id' => $lockedAttendance->event_id,
            ]);
        });

        return response()->json([
            'success' => true,
            'message' => "Attendance status updated from '{$originalStatus}' to '{$validated['new_status']}'.",
            'data' => [
                'attendance_id' => $attendance->id,
                'status' => $attendance->status,
            ],
        ]);
    }

    /**
     * Student's Personal Attendance History
     */
    public function studentHistory(Request $request): JsonResponse
    {
        Event::syncExpiredEvents();

        $student = $request->user()->student;

        if (!$student) {
            return response()->json([
                'success' => false,
                'data' => [],
            ]);
        }

        $attendances = Attendance::with('event')
            ->where('student_id', $student->id)
            ->orderBy('check_in_time', 'desc')
            ->paginate($request->query('per_page', 15));

        return response()->json([
            'success' => true,
            'data' => $attendances->items(),
            'meta' => [
                'current_page' => $attendances->currentPage(),
                'last_page' => $attendances->lastPage(),
                'total' => $attendances->total(),
            ],
        ]);
    }
}
