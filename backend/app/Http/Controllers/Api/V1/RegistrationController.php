<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Event;
use App\Models\EventRegistration;
use App\Services\NotificationService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RegistrationController extends Controller
{
    /**
     * Register for Event / Join Waiting List
     */
    public function register(int $eventId, Request $request): JsonResponse
    {
        $user = $request->user();
        $student = $user->student;

        if (!$student) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_STUDENT_PROFILE_REQUIRED',
                'message' => 'Only student accounts may register for events.',
            ], 403);
        }

        $event = Event::findOrFail($eventId);
        $event->checkAndTransitionStatus();

        if (!$event->isStudentEligible($student)) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_AUDIENCE_INELIGIBLE',
                'message' => 'You are not eligible to register for this event based on audience criteria.',
            ], 403);
        }

        if ($event->status !== 'published') {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_EVENT_NOT_OPEN',
                'message' => 'This event is not currently open for registration.',
            ], 422);
        }

        $tz = config('app.timezone');
        $now = Carbon::now($tz);
        if ($event->isBeforeRegistrationStart($now)) {
            $opensAt = $event->registration_start->copy()->timezone($tz)->toDayDateTimeString();
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_REGISTRATION_NOT_STARTED',
                'message' => "Registration opens on {$opensAt}.",
            ], 422);
        }

        if ($event->isAfterRegistrationEnd($now)) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_REGISTRATION_DEADLINE_PASSED',
                'message' => 'The registration cutoff deadline for this event has passed.',
            ], 422);
        }

        // Atomic registration transaction
        $result = DB::transaction(function () use ($event, $student) {
            $lockedEvent = Event::where('id', $event->id)->lockForUpdate()->firstOrFail();

            // Lock and check for duplicate registration inside the transaction
            $existing = EventRegistration::where('event_id', $lockedEvent->id)
                ->where('student_id', $student->id)
                ->lockForUpdate()
                ->first();

            if ($existing && in_array($existing->status, ['registered', 'waiting_list'])) {
                return ['duplicate' => true, 'existing' => $existing];
            }

            $isFull = $lockedEvent->isCapacityFull();

            if ($isFull) {
                // Placed on Waiting List
                $maxPosition = EventRegistration::where('event_id', $lockedEvent->id)
                    ->where('status', 'waiting_list')
                    ->lockForUpdate()
                    ->max('waiting_list_position') ?? 0;
                $nextPosition = $maxPosition + 1;

                $regData = [
                    'event_id' => $lockedEvent->id,
                    'student_id' => $student->id,
                    'status' => 'waiting_list',
                    'waiting_list_position' => $nextPosition,
                    'registered_at' => now(),
                    'cancelled_at' => null,
                ];

                $reg = $existing ? tap($existing)->update($regData) : EventRegistration::create($regData);

                NotificationService::send(
                    $student->user_id,
                    'Placed on Waiting List',
                    "You have joined the waiting list for '{$lockedEvent->title}' at position #{$nextPosition}.",
                    'waiting_list_joined',
                    ['event_id' => $lockedEvent->id, 'waiting_position' => $nextPosition]
                );

                ActivityLog::log('waiting_list_joined', 'registration', $reg->id, [
                    'event_id' => $lockedEvent->id,
                    'position' => $nextPosition,
                ]);

                return ['registration' => $reg];
            } else {
                // Normal Registration Confirmed
                $regData = [
                    'event_id' => $lockedEvent->id,
                    'student_id' => $student->id,
                    'status' => 'registered',
                    'waiting_list_position' => null,
                    'registered_at' => now(),
                    'cancelled_at' => null,
                ];

                $reg = $existing ? tap($existing)->update($regData) : EventRegistration::create($regData);

                NotificationService::send(
                    $student->user_id,
                    'Registration Confirmed',
                    "You are registered for '{$lockedEvent->title}' on {$lockedEvent->event_date->format('M d, Y')}.",
                    'registration_confirmed',
                    ['event_id' => $lockedEvent->id]
                );

                ActivityLog::log('event_registered', 'registration', $reg->id, [
                    'event_id' => $lockedEvent->id,
                ]);

                return ['registration' => $reg];
            }
        });

        if (isset($result['duplicate']) && $result['duplicate']) {
            $existing = $result['existing'];
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_DUPLICATE_REGISTRATION',
                'message' => $existing->status === 'registered' 
                    ? 'You are already registered for this event.' 
                    : "You are already on the waiting list (Position: #{$existing->waiting_list_position}).",
            ], 409);
        }

        $registration = $result['registration'];
        $isWaiting = $registration->status === 'waiting_list';

        return response()->json([
            'success' => true,
            'message' => $isWaiting 
                ? "Event capacity reached. You are at position #{$registration->waiting_list_position} on the waiting list."
                : 'Registration successful. Present your permanent QR code at the venue check-in.',
            'data' => [
                'registration_id' => $registration->id,
                'event_id' => $event->id,
                'status' => $registration->status,
                'waiting_list_position' => $registration->waiting_list_position,
                'registered_at' => $registration->registered_at->toIso8601String(),
            ],
        ], 201);
    }

    /**
     * Cancel Event Registration (Student)
     * Auto-promotes the next student on the waiting list if applicable.
     */
    public function cancelRegistration(int $eventId, Request $request): JsonResponse
    {
        $user = $request->user();
        $student = $user->student;

        if (!$student) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_STUDENT_REQUIRED',
                'message' => 'Student profile required.',
            ], 403);
        }

        $event = Event::findOrFail($eventId);
        $event->checkAndTransitionStatus();

        // Disallow cancellation once event has started
        $eventStart = Carbon::parse("{$event->event_date->format('Y-m-d')} {$event->start_time}");
        if (now()->gte($eventStart)) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_CANNOT_CANCEL_ONGOING',
                'message' => 'Registrations cannot be cancelled after the event has started.',
            ], 422);
        }

        $registration = EventRegistration::where('event_id', $event->id)
            ->where('student_id', $student->id)
            ->whereIn('status', ['registered', 'waiting_list'])
            ->first();

        if (!$registration) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_REGISTRATION_NOT_FOUND',
                'message' => 'No active registration or waiting list entry found for this event.',
            ], 404);
        }

        DB::transaction(function () use ($registration, $event) {
            Event::where('id', $event->id)->lockForUpdate()->first();
            $lockedReg = EventRegistration::where('id', $registration->id)->lockForUpdate()->first();

            if (!$lockedReg || !in_array($lockedReg->status, ['registered', 'waiting_list'], true)) {
                return;
            }

            $wasRegistered = $lockedReg->status === 'registered';
            $wasWaiting = $lockedReg->status === 'waiting_list';
            $oldPosition = $lockedReg->waiting_list_position;

            // Cancel current registration
            $lockedReg->update([
                'status' => 'cancelled',
                'waiting_list_position' => null,
                'cancelled_at' => now(),
            ]);

            ActivityLog::log('registration_cancelled', 'registration', $lockedReg->id, [
                'event_id' => $event->id,
            ]);

            // If an active registered slot was vacated, auto-promote next in line
            if ($wasRegistered) {
                $nextCandidate = EventRegistration::where('event_id', $event->id)
                    ->where('status', 'waiting_list')
                    ->orderBy('waiting_list_position', 'asc')
                    ->lockForUpdate()
                    ->first();

                if ($nextCandidate) {
                    $promotedPos = $nextCandidate->waiting_list_position;
                    $nextCandidate->update([
                        'status' => 'registered',
                        'waiting_list_position' => null,
                        'registered_at' => now(),
                    ]);

                    // Re-index remaining waiting list
                    EventRegistration::where('event_id', $event->id)
                        ->where('status', 'waiting_list')
                        ->where('waiting_list_position', '>', $promotedPos)
                        ->decrement('waiting_list_position');

                    // Notify promoted student
                    if ($nextCandidate->student?->user) {
                        NotificationService::send(
                            $nextCandidate->student->user->id,
                            "Slot Available: {$event->title}",
                            "A slot opened up! You have been promoted from the waiting list to registered attendee for '{$event->title}'.",
                            'waiting_list_promoted',
                            ['event_id' => $event->id]
                        );
                    }

                    ActivityLog::log('waiting_list_promoted', 'registration', $nextCandidate->id, [
                        'event_id' => $event->id,
                        'promoted_student_id' => $nextCandidate->student_id,
                    ]);
                }
            } elseif ($wasWaiting && !is_null($oldPosition)) {
                EventRegistration::where('event_id', $event->id)
                    ->where('status', 'waiting_list')
                    ->where('waiting_list_position', '>', $oldPosition)
                    ->decrement('waiting_list_position');
            }
        });

        return response()->json([
            'success' => true,
            'message' => 'Registration cancelled successfully.',
        ]);
    }

    /**
     * Cancel a Student's Registration by Staff (Organizer / Administrator)
     * Auto-promotes the next waiting list candidate if a registered slot was vacated.
     */
    public function cancelByStaff(int $eventId, int $registrationId, Request $request): JsonResponse
    {
        $event = Event::findOrFail($eventId);
        $event->checkAndTransitionStatus();
        $user = $request->user();

        if (!$user->isAdmin() && $event->organizer_id !== $user->id) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_FORBIDDEN',
                'message' => 'You may only manage registrations for events you organized.',
            ], 403);
        }

        $registration = EventRegistration::with('student.user')
            ->where('event_id', $event->id)
            ->findOrFail($registrationId);

        if ($registration->status === 'cancelled') {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_ALREADY_CANCELLED',
                'message' => 'This registration has already been cancelled.',
            ], 422);
        }

        DB::transaction(function () use ($registration, $event) {
            Event::where('id', $event->id)->lockForUpdate()->first();
            $lockedReg = EventRegistration::with('student.user')->where('id', $registration->id)->lockForUpdate()->first();

            if (!$lockedReg || $lockedReg->status === 'cancelled') {
                return;
            }

            $wasRegistered = $lockedReg->status === 'registered';
            $wasWaiting = $lockedReg->status === 'waiting_list';
            $oldPosition = $lockedReg->waiting_list_position;

            $lockedReg->update([
                'status' => 'cancelled',
                'waiting_list_position' => null,
                'cancelled_at' => now(),
            ]);

            if ($lockedReg->student?->user) {
                NotificationService::send(
                    $lockedReg->student->user->id,
                    "Registration Cancelled: {$event->title}",
                    "Your registration for '{$event->title}' has been cancelled by event staff.",
                    'event_updates',
                    ['event_id' => $event->id]
                );
            }

            ActivityLog::log('registration_cancelled_by_staff', 'registration', $lockedReg->id, [
                'event_id' => $event->id,
                'student_id' => $lockedReg->student_id,
            ]);

            if ($wasRegistered) {
                $nextCandidate = EventRegistration::with('student.user')
                    ->where('event_id', $event->id)
                    ->where('status', 'waiting_list')
                    ->orderBy('waiting_list_position', 'asc')
                    ->lockForUpdate()
                    ->first();

                if ($nextCandidate) {
                    $promotedPos = $nextCandidate->waiting_list_position;
                    $nextCandidate->update([
                        'status' => 'registered',
                        'waiting_list_position' => null,
                        'registered_at' => now(),
                    ]);

                    EventRegistration::where('event_id', $event->id)
                        ->where('status', 'waiting_list')
                        ->where('waiting_list_position', '>', $promotedPos)
                        ->decrement('waiting_list_position');

                    if ($nextCandidate->student?->user) {
                        NotificationService::send(
                            $nextCandidate->student->user->id,
                            "Slot Available: {$event->title}",
                            "A slot opened up! You have been promoted from the waiting list to registered attendee for '{$event->title}'.",
                            'waiting_list_promoted',
                            ['event_id' => $event->id]
                        );
                    }

                    ActivityLog::log('waiting_list_promoted', 'registration', $nextCandidate->id, [
                        'event_id' => $event->id,
                        'promoted_student_id' => $nextCandidate->student_id,
                    ]);
                }
            } elseif ($wasWaiting && !is_null($oldPosition)) {
                EventRegistration::where('event_id', $event->id)
                    ->where('status', 'waiting_list')
                    ->where('waiting_list_position', '>', $oldPosition)
                    ->decrement('waiting_list_position');
            }
        });

        return response()->json([
            'success' => true,
            'message' => 'Student registration cancelled successfully.',
        ]);
    }

    /**
     * List Attendees for an Event (Organizer/Admin/Management)
     */
    public function index(int $eventId, Request $request): JsonResponse
    {
        $event = Event::findOrFail($eventId);
        $event->checkAndTransitionStatus();
        $user = $request->user();

        if (!$user->isAdmin() && !$user->isManagement() && $event->organizer_id !== $user->id) {
            return response()->json([
                'success' => false,
                'error_code' => 'ERR_FORBIDDEN',
                'message' => 'You do not have permission to view registrations for this event.',
            ], 403);
        }

        $query = $event->registrations()->with(['student.user', 'attendance']);

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        $registrations = $query->paginate($request->query('per_page', 25));

        return response()->json([
            'success' => true,
            'data' => $registrations->items(),
            'meta' => [
                'current_page' => $registrations->currentPage(),
                'last_page' => $registrations->lastPage(),
                'total' => $registrations->total(),
            ],
        ]);
    }

    /**
     * Authenticated Student's Event Registrations
     */
    public function studentRegistrations(Request $request): JsonResponse
    {
        Event::syncExpiredEvents();

        $student = $request->user()->student;

        if (!$student) {
            return response()->json([
                'success' => false,
                'data' => [],
            ]);
        }

        $registrations = EventRegistration::with(['event', 'attendance'])
            ->where('student_id', $student->id)
            ->orderBy('created_at', 'desc')
            ->paginate($request->query('per_page', 15));

        return response()->json([
            'success' => true,
            'data' => $registrations->items(),
            'meta' => [
                'current_page' => $registrations->currentPage(),
                'last_page' => $registrations->lastPage(),
                'total' => $registrations->total(),
            ],
        ]);
    }
}
