<?php

namespace App\Models;

use App\Services\AttendanceTimeoutService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Event extends Model
{
    use HasFactory;

    protected $fillable = [
        'organizer_id',
        'title',
        'description',
        'category',
        'cover_image_path',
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
        'target_departments',
        'target_courses',
        'target_year_levels',
        'target_sections',
        'target_rules',
        'send_announcement',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'event_date' => 'date:Y-m-d',
            'registration_start' => 'datetime',
            'registration_end' => 'datetime',
            'walk_in_allowed' => 'boolean',
            'max_participants' => 'integer',
            'late_grace_period_minutes' => 'integer',
            'target_departments' => 'array',
            'target_courses' => 'array',
            'target_year_levels' => 'array',
            'target_sections' => 'array',
            'target_rules' => 'array',
            'send_announcement' => 'boolean',
        ];
    }

    public function organizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'organizer_id');
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(EventApproval::class);
    }

    public function registrations(): HasMany
    {
        return $this->hasMany(EventRegistration::class);
    }

    public function attendances(): HasMany
    {
        return $this->hasMany(Attendance::class);
    }

    public function activeRegistrations(): HasMany
    {
        return $this->hasMany(EventRegistration::class)->where('status', 'registered');
    }

    public function waitingList(): HasMany
    {
        return $this->hasMany(EventRegistration::class)
            ->where('status', 'waiting_list')
            ->orderBy('waiting_list_position', 'asc');
    }

    public function isRegistrationOpen(?Carbon $now = null): bool
    {
        $now ??= Carbon::now(config('app.timezone'));
        return $this->status === 'published' &&
               !$this->isBeforeRegistrationStart($now) &&
               !$this->isAfterRegistrationEnd($now);
    }

    public function isCapacityFull(): bool
    {
        if (is_null($this->max_participants)) {
            return false;
        }

        return $this->activeRegistrations()->count() >= $this->max_participants;
    }

    public function remainingSlots(): ?int
    {
        if (is_null($this->max_participants)) {
            return null;
        }

        $remaining = $this->max_participants - $this->activeRegistrations()->count();
        return max(0, $remaining);
    }

    public function isStudentEligible(?Student $student): bool
    {
        if (!$student) {
            return false;
        }

        $type = $this->target_audience_type ?? 'all';

        if ($type === 'all' || empty($type)) {
            return true;
        }

        if ($type === 'department') {
            return in_array($student->department, $this->target_departments ?? [], true);
        }

        if ($type === 'course') {
            return in_array($student->course, $this->target_courses ?? [], true);
        }

        if ($type === 'year_level') {
            return in_array($student->year_level, $this->target_year_levels ?? [], true);
        }

        if ($type === 'custom') {
            if (!empty($this->target_rules)) {
                foreach ($this->target_rules as $rule) {
                    if (!is_array($rule)) {
                        continue;
                    }
                    $matchesDept = empty($rule['department']) || $rule['department'] === $student->department;
                    $matchesCourse = empty($rule['course']) || $rule['course'] === $student->course;
                    $matchesYear = empty($rule['year_level']) || $rule['year_level'] === $student->year_level;
                    $matchesSection = empty($rule['section']) || $rule['section'] === $student->section;

                    if ($matchesDept && $matchesCourse && $matchesYear && $matchesSection) {
                        return true;
                    }
                }
                return false;
            }

            if (!empty($this->target_departments) || !empty($this->target_courses) || !empty($this->target_year_levels) || !empty($this->target_sections)) {
                $matchesDept = empty($this->target_departments) || in_array($student->department, (array) $this->target_departments, true);
                $matchesCourse = empty($this->target_courses) || in_array($student->course, $this->target_courses, true);
                $matchesYear = empty($this->target_year_levels) || in_array($student->year_level, $this->target_year_levels, true);
                $matchesSection = empty($this->target_sections) || in_array($student->section, $this->target_sections, true);

                return $matchesDept && $matchesCourse && $matchesYear && $matchesSection;
            }

            return false;
        }

        return false;
    }

    public function eligibleStudentUserIds(): \Illuminate\Support\Collection
    {
        return User::where('role_id', 3)
            ->where('status', 'active')
            ->whereHas('student')
            ->with('student')
            ->get()
            ->filter(function (User $user) {
                return $this->isStudentEligible($user->student);
            })
            ->pluck('id')
            ->values();
    }

    /**
     * Start datetime as Carbon instance in application timezone.
     */
    public function startDateTime(): ?Carbon
    {
        if (!$this->event_date || !$this->start_time) {
            return null;
        }
        $tz = config('app.timezone', 'Asia/Manila');
        $dateStr = $this->event_date instanceof Carbon
            ? $this->event_date->format('Y-m-d')
            : substr((string) $this->event_date, 0, 10);
        return Carbon::parse("{$dateStr} {$this->start_time}", $tz);
    }

    /**
     * End datetime as Carbon instance in application timezone.
     */
    public function endDateTime(): ?Carbon
    {
        if (!$this->event_date || !$this->end_time) {
            return null;
        }
        $tz = config('app.timezone', 'Asia/Manila');
        $dateStr = $this->event_date instanceof Carbon
            ? $this->event_date->format('Y-m-d')
            : substr((string) $this->event_date, 0, 10);
        return Carbon::parse("{$dateStr} {$this->end_time}", $tz);
    }

    /**
     * Check if this event has started based on scheduled start date and time.
     */
    public function hasStarted(?Carbon $now = null): bool
    {
        $start = $this->startDateTime();
        if (!$start) {
            return false;
        }
        $tz = config('app.timezone', 'Asia/Manila');
        $current = $now ? $now->copy()->timezone($tz) : Carbon::now($tz);
        return $current->greaterThanOrEqualTo($start);
    }

    /**
     * Check if this event has ended based on status or scheduled end date and time.
     */
    public function hasEnded(?Carbon $now = null): bool
    {
        if ($this->status === 'completed') {
            return true;
        }
        $end = $this->endDateTime();
        if (!$end) {
            return false;
        }
        $tz = config('app.timezone', 'Asia/Manila');
        $current = $now ? $now->copy()->timezone($tz) : Carbon::now($tz);
        return $current->greaterThanOrEqualTo($end);
    }

    /**
     * Check if this event is currently ongoing.
     */
    public function isCurrentlyOngoing(?Carbon $now = null): bool
    {
        if ($this->status === 'completed' || $this->status === 'cancelled' || $this->status === 'draft') {
            return false;
        }
        $start = $this->startDateTime();
        $end = $this->endDateTime();
        if (!$start || !$end) {
            return false;
        }
        $tz = config('app.timezone', 'Asia/Manila');
        $current = $now ? $now->copy()->timezone($tz) : Carbon::now($tz);
        return $current->greaterThanOrEqualTo($start) && $current->lessThan($end);
    }

    /**
     * Check if registration has not opened yet (strictly before registration_start).
     */
    public function isBeforeRegistrationStart(?Carbon $now = null): bool
    {
        if (!$this->registration_start) {
            return false;
        }
        $now ??= Carbon::now(config('app.timezone'));
        $start = $this->registration_start->copy()->timezone(config('app.timezone'));
        return $now->lt($start);
    }

    /**
     * Check if registration has already closed (strictly after registration_end).
     */
    public function isAfterRegistrationEnd(?Carbon $now = null): bool
    {
        if (!$this->registration_end) {
            return false;
        }
        $now ??= Carbon::now(config('app.timezone'));
        $end = $this->registration_end->copy()->timezone(config('app.timezone'));
        return $now->gt($end);
    }

    /**
     * Check and transition this instance's status to 'completed' if past end time,
     * and trigger idempotent automatic check-out for unchecked-out attendees.
     */
    public function checkAndTransitionStatus(?Carbon $now = null): string
    {
        $tz = config('app.timezone', 'Asia/Manila');
        $current = $now ? $now->copy()->timezone($tz) : Carbon::now($tz);

        return DB::transaction(function () use ($current) {
            $lockedEvent = self::where('id', $this->id)->lockForUpdate()->first();
            if (!$lockedEvent) {
                return $this->status;
            }

            if (in_array($lockedEvent->status, ['published', 'ongoing'], true) && $lockedEvent->hasEnded($current)) {
                $lockedEvent->update(['status' => 'completed']);
                $lockedEvent->status = 'completed';
            }

            $scheduledEnd = $lockedEvent->endDateTime();
            if (
                in_array($lockedEvent->status, ['published', 'ongoing', 'completed'], true)
                && $scheduledEnd
                && $current->gte($scheduledEnd)
            ) {
                AttendanceTimeoutService::processEventAutoCheckout($lockedEvent, $current);
            }

            $this->status = $lockedEvent->status;

            return $this->status;
        });
    }

    /**
     * Synchronize expired events in the database to 'completed' and run
     * automatic check-out for any overdue events.
     * Can be called from scheduler, API controllers, or on-demand.
     */
    public static function syncExpiredEvents(?Carbon $now = null): int
    {
        return AttendanceTimeoutService::processExpiredEvents($now);
    }
}
