<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Attendance;
use App\Models\Event;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Handles event expiration synchronization and automatic check-out
 * for checked-in attendees who did not scan out before event end_time.
 */
class AttendanceTimeoutService
{
    /**
     * Atomically auto-check-out all checked-in attendees who have not checked out
     * for an event that has reached or passed its scheduled end time.
     */
    public static function processEventAutoCheckout(Event $event, ?Carbon $now = null): int
    {
        if (!in_array($event->status, ['published', 'ongoing', 'completed'], true)) {
            return 0;
        }

        $tz = config('app.timezone', 'Asia/Manila');
        $current = $now ? $now->copy()->timezone($tz) : Carbon::now($tz);
        $scheduledEnd = $event->endDateTime();

        // Only auto-check-out once the scheduled end_time has actually been reached,
        // even if an event was manually marked 'completed' ahead of schedule.
        if (!$scheduledEnd || $current->lt($scheduledEnd)) {
            return 0;
        }

        return DB::transaction(function () use ($event, $scheduledEnd, $current) {
            $updated = Attendance::where('event_id', $event->id)
                ->whereNotNull('check_in_time')
                ->whereNull('check_out_time')
                ->where('status', '!=', 'absent')
                ->update([
                    'check_out_time' => $scheduledEnd,
                    'auto_checked_out' => true,
                    'updated_at' => $current,
                ]);

            if ($updated > 0) {
                ActivityLog::log('attendance_auto_checked_out', 'attendance', $event->id, [
                    'affected_count' => $updated,
                    'scheduled_end_time' => $scheduledEnd->toIso8601String(),
                ]);
            }

            return $updated;
        });
    }

    /**
     * Transition expired published/ongoing events to 'completed' and run
     * automatic check-out for any overdue event (including already-completed
     * events that still have unchecked-in? no, unchecked-out attendances).
     */
    public static function processExpiredEvents(?Carbon $now = null): int
    {
        $tz = config('app.timezone', 'Asia/Manila');
        $current = $now ? $now->copy()->timezone($tz) : Carbon::now($tz);
        $today = $current->toDateString();
        $tomorrow = $current->copy()->addDay()->toDateString();
        $currentTime = $current->toTimeString();

        $expiredEvents = Event::query()
            ->whereIn('status', ['published', 'ongoing', 'completed'])
            ->where(function ($q) use ($today, $tomorrow, $currentTime) {
                $q->where('event_date', '<', $today)
                  ->orWhere(function ($sub) use ($today, $tomorrow, $currentTime) {
                      $sub->where('event_date', '>=', $today)
                          ->where('event_date', '<', $tomorrow)
                          ->where('end_time', '<=', $currentTime);
                  });
            })
            ->where(function ($q) {
                $q->whereIn('status', ['published', 'ongoing'])
                  ->orWhereHas('attendances', function ($att) {
                      $att->whereNotNull('check_in_time')
                          ->whereNull('check_out_time')
                          ->where('status', '!=', 'absent');
                  });
            })
            ->get();

        $processedCount = 0;

        foreach ($expiredEvents as $event) {
            $didProcess = DB::transaction(function () use ($event, $current) {
                $lockedEvent = Event::where('id', $event->id)->lockForUpdate()->first();
                if (!$lockedEvent || !in_array($lockedEvent->status, ['published', 'ongoing', 'completed'], true)) {
                    return false;
                }

                $wasTransitioned = false;
                if (in_array($lockedEvent->status, ['published', 'ongoing'], true) && $lockedEvent->hasEnded($current)) {
                    $lockedEvent->update(['status' => 'completed']);
                    $lockedEvent->status = 'completed';
                    $wasTransitioned = true;
                }

                $autoCheckedOutCount = self::processEventAutoCheckout($lockedEvent, $current);

                return $wasTransitioned || $autoCheckedOutCount > 0;
            });

            if ($didProcess) {
                $processedCount++;
            }
        }

        return $processedCount;
    }
}
