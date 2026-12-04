<?php

use App\Models\Event;
use App\Models\Notification;
use App\Services\EventNotificationService;
use Carbon\Carbon;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

// ── Dev utility ───────────────────────────────────────────────────────────────
Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

// ── 1–2. Event reminders & lifecycle notifications ───────────────────────────
//    Every event-specific notification below is delivered by
//    EventNotificationService, which targets ONLY students holding a
//    'registered' row in event_registrations for that exact event (no
//    waitlisted, cancelled, non-student, or other-event users), skips cancelled
//    events, de-duplicates per (user, type, event, scheduled instant), and
//    never back-fills reminders for students who register after the window.
Schedule::call(function () {
    EventNotificationService::send24HourReminders();
})->everyThirtyMinutes()->name('event-reminder-24h')->withoutOverlapping();

Schedule::call(function () {
    EventNotificationService::send1HourReminders();
})->everyFifteenMinutes()->name('event-reminder-1h')->withoutOverlapping();

Schedule::call(function () {
    EventNotificationService::sendStartNotifications();
})->everyFiveMinutes()->name('event-start-notification')->withoutOverlapping();

Schedule::call(function () {
    EventNotificationService::sendEndNotifications();
})->everyFiveMinutes()->name('event-end-notification')->withoutOverlapping();

// ── 3. Auto-close expired events & auto-checkout forgotten check-outs ─────────
//    Approved events remain in 'published' status until their scheduled end_time
//    so student registration windows stay independent of event start; QR scanning
//    enforces `hasStarted() && !hasEnded()` directly in Asia/Manila.
//    Runs every 5 minutes for the legacy auto-close-events hook and every minute
//    via `attendance:auto-checkout` so expired ('published'/'ongoing') events
//    are closed as 'completed' and checked-in attendees without a manual
//    check-out are automatically checked out at the event's scheduled end_time.
Schedule::call(function () {
    $closedCount = Event::syncExpiredEvents();
    if ($closedCount > 0) {
        Log::info("[Scheduler] auto-close-events: {$closedCount} expired event(s) auto-closed as completed.");
    }
})->everyFiveMinutes()->name('auto-close-events')->withoutOverlapping();

Schedule::command('attendance:auto-checkout')->everyMinute()->withoutOverlapping();

// ── 4. Purge old notifications (30-day retention) ────────────────────────────
//    Runs at midnight daily. Deletes notifications older than 30 days.
Schedule::call(function () {
    $deleted = Notification::where('created_at', '<', Carbon::now()->subDays(30))
        ->delete();

    Log::info("[Scheduler] Notification purge: {$deleted} notifications older than 30 days deleted.");
})->dailyAt('00:05')->name('purge-old-notifications')->withoutOverlapping();
