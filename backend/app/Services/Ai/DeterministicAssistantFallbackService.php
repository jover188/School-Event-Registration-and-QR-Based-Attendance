<?php

namespace App\Services\Ai;

use Carbon\Carbon;

class DeterministicAssistantFallbackService
{
    /**
     * Generate a grounded, deterministic answer strictly from verified context.
     */
    public function answer(string $question, array $context): array
    {
        $q = strtolower(trim($question));
        $role = $context['role'] ?? 'student';
        $focused = $context['focused_event'] ?? null;
        $upcoming = $context['upcoming_events'] ?? [];
        $registrations = $context['my_registrations'] ?? [];
        $guide = $context['guide'] ?? [];

        if (is_array($focused)) {
            $answer = $this->answerForFocusedEvent($q, $role, $focused);
        } elseif ($this->matchesAny($q, ['my registration', 'registered', 'my event', 'waitlist'])) {
            $answer = $this->answerRegistrations($role, $registrations, $upcoming);
        } elseif ($this->matchesAny($q, ['how to', 'how do', 'qr', 'use attendify', 'check in', 'check-in', 'attendance', 'approve', 'reissue', 'help'])) {
            $answer = $this->answerGuide($role, $guide);
        } elseif ($this->matchesAny($q, ['which event', 'what event', 'upcoming', 'this week', 'join', 'available', 'open', 'pending'])) {
            $answer = $this->answerUpcomingEvents($q, $role, $upcoming, $context);
        } else {
            $answer = $this->answerDefault($role, $upcoming, $registrations, $guide);
        }

        return [
            'answer' => $answer,
            'source' => 'fallback',
            'model' => 'deterministic-fallback',
        ];
    }

    private function answerForFocusedEvent(string $q, string $role, array $event): string
    {
        $title = $event['title'];
        $date = $event['event_date'] ?? 'TBA';
        $venue = $event['venue'] ?? 'TBA';
        $windowState = $event['registration_window_state'] ?? 'closed';
        $hasEnded = (bool) ($event['has_ended'] ?? false);
        $tz = config('app.timezone', 'Asia/Manila');

        if ($role === 'student' && ($event['eligible'] ?? true) === false) {
            if ($this->matchesAny($q, ['eligib', 'join', 'qualify', 'can i', 'register', 'open'])) {
                return "You are not eligible for '{$title}' based on the event's target audience criteria.";
            }
        }

        if ($hasEnded) {
            return "'{$title}' (scheduled on {$date} at {$venue}) has already ended and registration is closed.";
        }

        if ($role === 'student' && !empty($event['my_registration_status']) && $this->matchesAny($q, ['register', 'status', 'waitlist', 'confirm', 'am i'])) {
            if ($event['my_registration_status'] === 'waiting_list') {
                $pos = $event['my_waiting_list_position'] ?? '?';
                return "You are on the waiting list for '{$title}' at position #{$pos}.";
            }

            return "Your registration status for '{$title}' is '{$event['my_registration_status']}'.";
        }

        if ($this->matchesAny($q, ['open', 'register', 'registration', 'deadline', 'slot', 'full', 'wait', 'close', 'closed', 'when'])) {
            return match ($windowState) {
                'before_start' => "Registration for '{$title}' has not opened yet. It opens on " . $this->formatDateTime($event['registration_start'] ?? null, $tz) . '.',
                'closed' => "Registration for '{$title}' is currently closed.",
                'full_waitlist' => "'{$title}' has reached full capacity ({$event['registered_count']}/{$event['max_participants']}), so new registrations are placed on the waiting list.",
                default => $this->formatOpenMessage($event, $tz),
            };
        }

        $eligibilityNote = '';
        if ($role === 'student') {
            $eligibilityNote = ($event['eligible'] ?? false)
                ? ' You are eligible to join.'
                : ' You are not eligible based on audience criteria.';
        }

        $windowLabel = match ($windowState) {
            'before_start' => 'registration has not opened yet',
            'full_waitlist' => 'at capacity (waiting list open)',
            'open' => 'registration is open',
            default => 'registration is closed',
        };

        return "'{$title}' is scheduled on {$date} ({$event['start_time']} - {$event['end_time']}) at {$venue}. Status: {$event['effective_status']}, {$windowLabel}.{$eligibilityNote}";
    }

    private function formatOpenMessage(array $event, string $tz): string
    {
        $title = $event['title'];
        $slots = $event['remaining_slots'] !== null
            ? "{$event['remaining_slots']} of {$event['max_participants']} slots remaining"
            : 'unlimited slots';
        $deadline = $this->formatDateTime($event['registration_end'] ?? null, $tz);

        return "Registration for '{$title}' is open ({$slots}) until {$deadline}.";
    }

    private function answerRegistrations(string $role, array $registrations, array $upcoming): string
    {
        if ($role !== 'student') {
            $count = count($upcoming);
            return "Student personal registrations only apply to student accounts. There are currently {$count} visible upcoming events.";
        }

        if (empty($registrations)) {
            return 'You do not have any active event registrations or waiting list entries right now.';
        }

        $lines = array_map(function (array $reg) {
            $pos = $reg['status'] === 'waiting_list' && $reg['waiting_list_position']
                ? " (waitlist #{$reg['waiting_list_position']})"
                : '';
            return "- {$reg['title']} on {$reg['event_date']} [{$reg['status']}{$pos}]";
        }, array_slice($registrations, 0, 8));

        return "Your current event registrations:\n" . implode("\n", $lines);
    }

    private function answerUpcomingEvents(string $q, string $role, array $upcoming, array $context): string
    {
        $filtered = $upcoming;

        if ($this->matchesAny($q, ['pending']) && in_array($role, ['administrator', 'organizer'], true)) {
            $filtered = array_values(array_filter(
                $upcoming,
                fn (array $e) => ($e['effective_status'] ?? '') === 'pending_approval'
            ));
        } elseif ($this->matchesAny($q, ['this week'])) {
            $weekEnd = Carbon::parse($context['week_end_manila']);
            $filtered = array_values(array_filter(
                $upcoming,
                function (array $e) use ($weekEnd) {
                    if (empty($e['event_date'])) {
                        return false;
                    }
                    return Carbon::parse($e['event_date'])->lessThanOrEqualTo($weekEnd);
                }
            ));
        }

        if (empty($filtered)) {
            return 'There are no matching upcoming events available right now.';
        }

        $lines = array_map(function (array $event) {
            $state = match ($event['registration_window_state'] ?? 'closed') {
                'open' => 'registration open',
                'full_waitlist' => 'full (waitlist)',
                'before_start' => 'opens soon',
                default => 'registration closed',
            };
            return "- {$event['title']} ({$event['event_date']}, {$event['venue']}, {$state})";
        }, array_slice($filtered, 0, 5));

        return "Here are the upcoming events:\n" . implode("\n", $lines);
    }

    private function answerGuide(string $role, array $guide): string
    {
        if (empty($guide)) {
            return 'Use Attendify to browse events, manage registrations, and track QR attendance.';
        }

        return "Attendify guide ({$role}):\n- " . implode("\n- ", $guide);
    }

    private function answerDefault(string $role, array $upcoming, array $registrations, array $guide): string
    {
        $count = count($upcoming);
        $summary = "There are {$count} upcoming events visible for your {$role} account.";

        if ($role === 'student') {
            $regCount = count($registrations);
            $summary .= " You currently have {$regCount} active registration(s).";
        }

        if (!empty($guide)) {
            $summary .= ' ' . $guide[0];
        }

        return $summary;
    }

    private function formatDateTime(?string $iso, string $tz): string
    {
        if (!$iso) {
            return 'the scheduled time';
        }

        return Carbon::parse($iso)->timezone($tz)->format('M d, Y g:i A');
    }

    private function matchesAny(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }
}
