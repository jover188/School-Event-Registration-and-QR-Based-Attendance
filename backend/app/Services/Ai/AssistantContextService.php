<?php

namespace App\Services\Ai;

use App\Models\Event;
use App\Models\EventRegistration;
use App\Models\Student;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class AssistantContextService
{
    /**
     * Explicit existing columns on the `events` table.
     * Note: `target_departments` does not exist in the DB schema and is intentionally omitted.
     */
    private const EVENT_COLUMNS = [
        'id',
        'organizer_id',
        'title',
        'description',
        'category',
        'venue',
        'event_date',
        'start_time',
        'end_time',
        'registration_start',
        'registration_end',
        'max_participants',
        'late_grace_period_minutes',
        'walk_in_allowed',
        'target_audience_type',
        'target_courses',
        'target_year_levels',
        'target_sections',
        'target_rules',
        'status',
    ];

    /**
     * Build strictly read-only, anonymized assistant context for the authenticated user.
     */
    public function buildContext(User $user, ?int $eventId = null, ?Carbon $now = null): array
    {
        $tz = config('app.timezone', 'Asia/Manila');
        $now = $now ? $now->copy()->timezone($tz) : Carbon::now($tz);
        $weekEnd = $now->copy()->addDays(7)->endOfDay();

        $roleSlug = $user->role?->slug ?? 'student';
        $student = $roleSlug === 'student' ? $user->student : null;

        $studentRegistrationsByEventId = $this->loadStudentRegistrations($student);

        $focusedEvent = null;
        if ($eventId !== null) {
            $focusedEvent = $this->loadFocusedEvent(
                $user,
                $roleSlug,
                $student,
                $eventId,
                $now,
                $tz,
                $studentRegistrationsByEventId
            );
        }

        $upcomingEvents = $this->loadUpcomingEvents(
            $user,
            $roleSlug,
            $student,
            $now,
            $tz,
            $studentRegistrationsByEventId
        );

        $myRegistrations = $this->formatStudentRegistrations($studentRegistrationsByEventId, $now, $tz);

        return [
            'role' => $roleSlug,
            'now_manila' => $now->toIso8601String(),
            'week_end_manila' => $weekEnd->toIso8601String(),
            'guide' => $this->guideForRole($roleSlug),
            'focused_event' => $focusedEvent,
            'upcoming_events' => $upcomingEvents,
            'my_registrations' => $myRegistrations,
        ];
    }

    public function suggestionsForRole(string $role): array
    {
        return match ($role) {
            'administrator' => [
                'What events are pending approval?',
                'What events are upcoming this week?',
                'How do I approve or cancel an event?',
                'How do I inspect or reissue a student QR code?',
            ],
            'organizer' => [
                'What events are upcoming this week?',
                'How do I submit a draft event for approval?',
                'How does QR attendance scanning work?',
                'How do I correct an attendance record?',
            ],
            'management' => [
                'What events are upcoming this week?',
                'Which events are currently open for registration?',
                'How do I view attendance and participation reports?',
            ],
            default => [
                'Which events can I join?',
                'What events are upcoming this week?',
                'What are my registered events?',
                'How do I register for an event?',
                'How does my permanent QR code work?',
            ],
        };
    }

    private function guideForRole(string $role): array
    {
        return match ($role) {
            'administrator' => [
                'Review pending_approval events and approve or reject them from Admin Event Approvals.',
                'Review cancellation requests before cancelling published events.',
                'Inspect or reissue student permanent QR tokens and monitor activity logs.',
            ],
            'organizer' => [
                'Create events in draft status, then submit them for administrator approval before publishing.',
                'Scan student permanent QR codes during published or ongoing events to record check-in/out.',
                'Correct attendance records with a mandatory reason when needed, and request cancellation for published events.',
            ],
            'management' => [
                'Management accounts are strictly read-only.',
                'Browse published/ongoing events, registrations, live attendance, and summary reports without modifying records.',
            ],
            default => [
                'Browse published events you are eligible for and tap Register while the registration window is open.',
                'If an event is at full capacity, registering places you on the waiting list automatically.',
                'Present your single permanent QR code (My QR) at the venue for check-in; if lost, reissue it to revoke the old token.',
            ],
        };
    }

    /**
     * @return Collection<int, EventRegistration> Keyed by event_id
     */
    private function loadStudentRegistrations(?Student $student): Collection
    {
        if (!$student) {
            return collect();
        }

        return EventRegistration::query()
            ->where('student_id', $student->id)
            ->whereIn('status', ['registered', 'waiting_list', 'walk_in'])
            ->with([
                'event' => function ($query) {
                    $query->select(self::EVENT_COLUMNS);
                },
            ])
            ->get()
            ->keyBy('event_id');
    }

    private function loadFocusedEvent(
        User $user,
        string $roleSlug,
        ?Student $student,
        int $eventId,
        Carbon $now,
        string $tz,
        Collection $registrationsByEventId
    ): ?array {
        $event = Event::query()
            ->select(self::EVENT_COLUMNS)
            ->withCount(['activeRegistrations as registered_count'])
            ->find($eventId);

        if (!$event) {
            return null;
        }

        if (!$this->isEventVisibleToUser($event, $user, $roleSlug)) {
            return null;
        }

        return $this->serializeEvent($event, $roleSlug, $student, $now, $tz, $registrationsByEventId->get($event->id));
    }

    private function loadUpcomingEvents(
        User $user,
        string $roleSlug,
        ?Student $student,
        Carbon $now,
        string $tz,
        Collection $registrationsByEventId
    ): array {
        $query = Event::query()
            ->select(self::EVENT_COLUMNS)
            ->withCount(['activeRegistrations as registered_count'])
            ->orderBy('event_date', 'asc')
            ->orderBy('start_time', 'asc');

        if ($roleSlug === 'student') {
            $query->whereIn('status', ['published', 'ongoing']);
        } elseif ($roleSlug === 'organizer') {
            $query->where('status', '!=', 'cancelled')
                ->where(function ($q) use ($user) {
                    $q->whereIn('status', ['published', 'ongoing'])
                        ->orWhere('organizer_id', $user->id);
                });
        } else {
            $query->where('status', '!=', 'cancelled');
        }

        $events = $query->get()
            ->filter(function (Event $event) use ($roleSlug, $student, $now) {
                if ($event->hasEnded($now)) {
                    return false;
                }

                if ($roleSlug === 'student') {
                    return $event->isStudentEligible($student);
                }

                return true;
            })
            ->take(15)
            ->values();

        return $events->map(function (Event $event) use ($roleSlug, $student, $now, $tz, $registrationsByEventId) {
            return $this->serializeEvent($event, $roleSlug, $student, $now, $tz, $registrationsByEventId->get($event->id));
        })->all();
    }

    private function isEventVisibleToUser(Event $event, User $user, string $roleSlug): bool
    {
        if ($roleSlug === 'student') {
            return in_array($event->status, ['published', 'ongoing', 'completed'], true);
        }

        if ($roleSlug === 'organizer') {
            if (in_array($event->status, ['draft', 'pending_approval'], true)) {
                return (int) $event->organizer_id === (int) $user->id;
            }

            return true;
        }

        return true;
    }

    private function serializeEvent(
        Event $event,
        string $roleSlug,
        ?Student $student,
        Carbon $now,
        string $tz,
        ?EventRegistration $registration
    ): array {
        $hasEnded = $event->hasEnded($now);
        $effectiveStatus = (in_array($event->status, ['published', 'ongoing'], true) && $hasEnded)
            ? 'completed'
            : $event->status;

        $registeredCount = (int) ($event->registered_count ?? 0);
        $maxParticipants = $event->max_participants !== null ? (int) $event->max_participants : null;
        $isFull = $maxParticipants !== null && $registeredCount >= $maxParticipants;
        $remainingSlots = $maxParticipants !== null ? max(0, $maxParticipants - $registeredCount) : null;

        if ($hasEnded || $effectiveStatus !== 'published') {
            $windowState = 'closed';
        } elseif ($event->isBeforeRegistrationStart($now)) {
            $windowState = 'before_start';
        } elseif ($event->isAfterRegistrationEnd($now)) {
            $windowState = 'closed';
        } elseif ($isFull) {
            $windowState = 'full_waitlist';
        } else {
            $windowState = 'open';
        }

        $registrationOpen = in_array($windowState, ['open', 'full_waitlist'], true);

        $data = [
            'id' => $event->id,
            'title' => $event->title,
            'category' => $event->category,
            'venue' => $event->venue,
            'event_date' => $event->event_date?->format('Y-m-d'),
            'start_time' => $event->start_time,
            'end_time' => $event->end_time,
            'registration_start' => $event->registration_start?->copy()->timezone($tz)->toIso8601String(),
            'registration_end' => $event->registration_end?->copy()->timezone($tz)->toIso8601String(),
            'registration_open' => $registrationOpen,
            'registration_window_state' => $windowState,
            'max_participants' => $maxParticipants,
            'registered_count' => $registeredCount,
            'remaining_slots' => $remainingSlots,
            'is_full' => $isFull,
            'walk_in_allowed' => (bool) $event->walk_in_allowed,
            'late_grace_period_minutes' => (int) ($event->late_grace_period_minutes ?? 15),
            'status' => $event->status,
            'effective_status' => $effectiveStatus,
            'has_ended' => $hasEnded,
            'audience_restricted' => ($event->target_audience_type ?? 'all') !== 'all',
        ];

        if ($roleSlug === 'student') {
            $data['eligible'] = $event->isStudentEligible($student);
            $data['my_registration_status'] = $registration?->status;
            $data['my_waiting_list_position'] = $registration?->waiting_list_position;
        }

        return $data;
    }

    private function formatStudentRegistrations(Collection $registrationsByEventId, Carbon $now, string $tz): array
    {
        return $registrationsByEventId
            ->filter(fn (EventRegistration $reg) => $reg->event !== null)
            ->sortBy(fn (EventRegistration $reg) => ($reg->event->event_date?->format('Y-m-d') ?? '') . ' ' . ($reg->event->start_time ?? ''))
            ->values()
            ->map(function (EventRegistration $reg) use ($now) {
                $event = $reg->event;
                $hasEnded = $event->hasEnded($now);

                return [
                    'event_id' => $reg->event_id,
                    'title' => $event->title,
                    'event_date' => $event->event_date?->format('Y-m-d'),
                    'status' => $reg->status,
                    'waiting_list_position' => $reg->waiting_list_position,
                    'event_has_ended' => $hasEnded,
                ];
            })
            ->all();
    }
}
