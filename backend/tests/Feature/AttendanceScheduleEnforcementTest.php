<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Event;
use App\Models\EventRegistration;
use App\Models\Role;
use App\Models\Student;
use App\Models\StudentQR;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AttendanceScheduleEnforcementTest extends TestCase
{
    use RefreshDatabase;

    private User $organizer;
    private User $otherOrganizer;
    private User $admin;
    private User $management;
    private User $studentUser;
    private Student $student;
    private StudentQR $studentQr;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.timezone' => 'Asia/Manila']);
        date_default_timezone_set('Asia/Manila');

        Role::create(['id' => 1, 'name' => 'Administrator', 'slug' => 'administrator']);
        Role::create(['id' => 2, 'name' => 'Organizer', 'slug' => 'organizer']);
        Role::create(['id' => 3, 'name' => 'Student', 'slug' => 'student']);
        Role::create(['id' => 4, 'name' => 'Management', 'slug' => 'management']);

        $this->admin = User::factory()->create(['role_id' => 1, 'status' => 'active']);
        $this->organizer = User::factory()->create(['role_id' => 2, 'status' => 'active']);
        $this->otherOrganizer = User::factory()->create(['role_id' => 2, 'status' => 'active']);
        $this->management = User::factory()->create(['role_id' => 4, 'status' => 'active']);
        $this->studentUser = User::factory()->create(['role_id' => 3, 'status' => 'active']);

        $this->student = Student::create([
            'user_id' => $this->studentUser->id,
            'student_id_number' => '20260001',
            'first_name' => 'Juan',
            'last_name' => 'Dela Cruz',
            'contact_number' => '09123456789',
            'department' => 'College of Computer Studies',
            'course' => 'BS Computer Science',
            'year_level' => '3rd Year',
            'section' => 'CS-3A',
            'status' => 'active',
        ]);

        $this->studentQr = StudentQR::create([
            'student_id' => $this->student->id,
            'qr_token' => str_repeat('a', 64),
            'status' => 'active',
            'issued_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function tokenFor(User $user): string
    {
        app('auth')->forgetGuards();
        $sessionId = Str::uuid()->toString();
        $user->update(['active_session_id' => $sessionId]);
        return $user->createToken("session-{$sessionId}")->plainTextToken;
    }

    private function createScheduledEvent(array $overrides = []): Event
    {
        return Event::create(array_merge([
            'organizer_id' => $this->organizer->id,
            'title' => 'Schedule Enforced Seminar',
            'description' => 'Testing strict event start/end scan enforcement',
            'venue' => 'Main Auditorium',
            'event_date' => '2026-12-04',
            'start_time' => '16:00:00',
            'end_time' => '18:00:00',
            'registration_start' => Carbon::create(2026, 12, 4, 15, 30, 0, 'Asia/Manila'),
            'registration_end' => Carbon::create(2026, 12, 4, 15, 50, 0, 'Asia/Manila'),
            'max_participants' => 100,
            'late_grace_period_minutes' => 15,
            'walk_in_allowed' => false,
            'status' => 'published',
        ], $overrides));
    }

    public function test_scan_before_event_start_is_rejected(): void
    {
        $event = $this->createScheduledEvent();
        EventRegistration::create([
            'event_id' => $event->id,
            'student_id' => $this->student->id,
            'status' => 'registered',
            'registered_at' => Carbon::create(2026, 12, 4, 15, 35, 0, 'Asia/Manila'),
        ]);

        // 1 second before 16:00:00 Manila
        Carbon::setTestNow(Carbon::create(2026, 12, 4, 15, 59, 59, 'Asia/Manila'));
        $orgToken = $this->tokenFor($this->organizer);

        $res = $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/events/{$event->id}/attendance/scan", [
                'qr_token' => $this->studentQr->qr_token,
                'mode' => 'check_in',
            ]);

        $res->assertStatus(422)
            ->assertJson([
                'success' => false,
                'error_code' => 'ERR_EVENT_NOT_STARTED',
                'message' => 'Attendance scanning will open when the event starts.',
            ]);

        $this->assertEquals(0, Attendance::where('event_id', $event->id)->count());
        $this->assertEquals('published', $event->fresh()->status);
    }

    public function test_scan_exactly_at_event_start_and_during_event_is_allowed_and_duplicates_rejected(): void
    {
        $event = $this->createScheduledEvent();
        EventRegistration::create([
            'event_id' => $event->id,
            'student_id' => $this->student->id,
            'status' => 'registered',
            'registered_at' => Carbon::create(2026, 12, 4, 15, 40, 0, 'Asia/Manila'),
        ]);

        // Exactly at 16:00:00 Manila (after registration already closed at 15:50:00)
        $startInstant = Carbon::create(2026, 12, 4, 16, 0, 0, 'Asia/Manila');
        Carbon::setTestNow($startInstant);
        $orgToken = $this->tokenFor($this->organizer);

        $scanRes = $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/events/{$event->id}/attendance/scan", [
                'qr_token' => $this->studentQr->qr_token,
                'mode' => 'check_in',
            ]);

        $scanRes->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'present');

        $attendance = Attendance::where('event_id', $event->id)->first();
        $this->assertNotNull($attendance);
        $this->assertEquals($startInstant->timestamp, $attendance->check_in_time->timestamp);

        // Duplicate scan during active event (16:30:00) must be rejected
        Carbon::setTestNow(Carbon::create(2026, 12, 4, 16, 30, 0, 'Asia/Manila'));
        $dupRes = $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/events/{$event->id}/attendance/scan", [
                'qr_token' => $this->studentQr->qr_token,
                'mode' => 'check_in',
            ]);
        $dupRes->assertStatus(409)
            ->assertJsonPath('error_code', 'ERR_DUPLICATE_CHECK_IN');
    }

    public function test_scan_at_and_after_event_end_is_rejected_and_preserves_existing_records(): void
    {
        $event = $this->createScheduledEvent(['status' => 'ongoing']);
        $reg = EventRegistration::create([
            'event_id' => $event->id,
            'student_id' => $this->student->id,
            'status' => 'registered',
            'registered_at' => Carbon::create(2026, 12, 4, 15, 35, 0, 'Asia/Manila'),
        ]);

        // Record a second student later; first student checked in during active event
        $u2 = User::factory()->create(['role_id' => 3, 'status' => 'active']);
        $s2 = Student::create([
            'user_id' => $u2->id,
            'student_id_number' => '20260002',
            'first_name' => 'Maria',
            'last_name' => 'Clara',
            'contact_number' => '09170000002',
            'department' => 'College of Computer Studies',
            'course' => 'BS Computer Science',
            'year_level' => '3rd Year',
            'section' => 'CS-3A',
            'status' => 'active',
        ]);
        $qr2 = StudentQR::create([
            'student_id' => $s2->id,
            'qr_token' => str_repeat('b', 64),
            'status' => 'active',
            'issued_at' => now(),
        ]);
        EventRegistration::create([
            'event_id' => $event->id,
            'student_id' => $s2->id,
            'status' => 'registered',
            'registered_at' => Carbon::create(2026, 12, 4, 15, 36, 0, 'Asia/Manila'),
        ]);

        // During event at 16:10:00 Manila -> Student 1 scans in
        Carbon::setTestNow(Carbon::create(2026, 12, 4, 16, 10, 0, 'Asia/Manila'));
        $orgToken = $this->tokenFor($this->organizer);
        $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/events/{$event->id}/attendance/scan", [
                'qr_token' => $this->studentQr->qr_token,
                'mode' => 'check_in',
            ])->assertStatus(200);

        // Exactly at 18:00:00 Manila (event end) -> Student 2 scan must be rejected
        Carbon::setTestNow(Carbon::create(2026, 12, 4, 18, 0, 0, 'Asia/Manila'));
        $atEndRes = $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/events/{$event->id}/attendance/scan", [
                'qr_token' => $qr2->qr_token,
                'mode' => 'check_in',
            ]);
        $atEndRes->assertStatus(422)
            ->assertJson([
                'success' => false,
                'error_code' => 'ERR_EVENT_NOT_ACTIVE',
                'message' => 'This event has ended. Attendance scanning is closed.',
            ]);

        // After event end at 18:05:00 Manila -> rejected with same message
        Carbon::setTestNow(Carbon::create(2026, 12, 4, 18, 5, 0, 'Asia/Manila'));
        $afterEndRes = $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/events/{$event->id}/attendance/scan", [
                'qr_token' => $qr2->qr_token,
                'mode' => 'check_in',
            ]);
        $afterEndRes->assertStatus(422)
            ->assertJson([
                'success' => false,
                'error_code' => 'ERR_EVENT_NOT_ACTIVE',
                'message' => 'This event has ended. Attendance scanning is closed.',
            ]);

        // Existing attendance record for Student 1 is preserved
        $this->assertDatabaseHas('attendances', [
            'event_id' => $event->id,
            'student_id' => $this->student->id,
            'event_registration_id' => $reg->id,
            'status' => 'present',
        ]);
        $this->assertEquals(1, Attendance::where('event_id', $event->id)->count());
    }

    public function test_unauthorized_users_cannot_scan_even_during_active_event(): void
    {
        $event = $this->createScheduledEvent(['status' => 'ongoing']);
        Carbon::setTestNow(Carbon::create(2026, 12, 4, 16, 10, 0, 'Asia/Manila'));

        foreach ([$this->studentUser, $this->management, $this->otherOrganizer] as $unauthorized) {
            $token = $this->tokenFor($unauthorized);
            $this->withHeader('Authorization', "Bearer {$token}")
                ->postJson("/api/v1/events/{$event->id}/attendance/scan", [
                    'qr_token' => $this->studentQr->qr_token,
                    'mode' => 'check_in',
                ])
                ->assertStatus(403);
        }
    }

    public function test_registration_closing_before_start_does_not_block_scanning_and_utc_timezone_matches(): void
    {
        $event = $this->createScheduledEvent();

        // Register while window open (15:40 Manila)
        Carbon::setTestNow(Carbon::create(2026, 12, 4, 15, 40, 0, 'Asia/Manila'));
        $studentToken = $this->tokenFor($this->studentUser);
        $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->postJson("/api/v1/events/{$event->id}/register")
            ->assertStatus(201);

        // Registration closes at 15:50:00; at 15:55:00 registration fails and pre-start scan is blocked
        Carbon::setTestNow(Carbon::create(2026, 12, 4, 15, 55, 0, 'Asia/Manila'));
        app('auth')->forgetGuards();
        $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->postJson("/api/v1/events/{$event->id}/register")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'ERR_REGISTRATION_DEADLINE_PASSED');

        $orgToken = $this->tokenFor($this->organizer);
        app('auth')->forgetGuards();
        $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/events/{$event->id}/attendance/scan", [
                'qr_token' => $this->studentQr->qr_token,
                'mode' => 'check_in',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'ERR_EVENT_NOT_STARTED');

        // At 08:00:00 UTC (== 16:00:00 Asia/Manila), event starts -> scan allowed!
        Carbon::setTestNow(Carbon::create(2026, 12, 4, 8, 0, 0, 'UTC'));
        app('auth')->forgetGuards();
        $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/events/{$event->id}/attendance/scan", [
                'qr_token' => $this->studentQr->qr_token,
                'mode' => 'check_in',
            ])
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'present');
    }
}
