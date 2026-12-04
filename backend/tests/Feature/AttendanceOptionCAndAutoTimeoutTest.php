<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Attendance;
use App\Models\Event;
use App\Models\EventRegistration;
use App\Models\Role;
use App\Models\Student;
use App\Models\StudentQR;
use App\Models\User;
use App\Services\AttendanceTimeoutService;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class AttendanceOptionCAndAutoTimeoutTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $organizer;
    private User $otherOrganizer;
    private User $management;
    private User $studentUser1;
    private User $studentUser2;
    private User $studentUser3;
    private Student $student1;
    private Student $student2;
    private Student $student3;
    private StudentQR $qr1;
    private StudentQR $qr2;
    private StudentQR $qr3;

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

        $this->studentUser1 = User::factory()->create(['role_id' => 3, 'status' => 'active']);
        $this->studentUser2 = User::factory()->create(['role_id' => 3, 'status' => 'active']);
        $this->studentUser3 = User::factory()->create(['role_id' => 3, 'status' => 'active']);

        $this->student1 = Student::create([
            'user_id' => $this->studentUser1->id,
            'student_id_number' => '20260001',
            'first_name' => 'Juan',
            'last_name' => 'Dela Cruz',
            'contact_number' => '09170000001',
            'department' => 'College of Computer Studies',
            'course' => 'BS Computer Science',
            'year_level' => '3rd Year',
            'section' => 'CS-3A',
        ]);

        $this->student2 = Student::create([
            'user_id' => $this->studentUser2->id,
            'student_id_number' => '20260002',
            'first_name' => 'Maria',
            'last_name' => 'Santos',
            'contact_number' => '09170000002',
            'department' => 'College of Computer Studies',
            'course' => 'BS Information Technology',
            'year_level' => '2nd Year',
            'section' => 'IT-2A',
        ]);

        $this->student3 = Student::create([
            'user_id' => $this->studentUser3->id,
            'student_id_number' => '20260003',
            'first_name' => 'Pedro',
            'last_name' => 'Reyes',
            'contact_number' => '09170000003',
            'department' => 'College of Business',
            'course' => 'BS Accountancy',
            'year_level' => '1st Year',
            'section' => 'ACC-1A',
        ]);

        $this->qr1 = StudentQR::create([
            'student_id' => $this->student1->id,
            'qr_token' => str_repeat('a', 64),
            'status' => 'active',
            'issued_at' => now(),
        ]);

        $this->qr2 = StudentQR::create([
            'student_id' => $this->student2->id,
            'qr_token' => str_repeat('b', 64),
            'status' => 'active',
            'issued_at' => now(),
        ]);

        $this->qr3 = StudentQR::create([
            'student_id' => $this->student3->id,
            'qr_token' => str_repeat('c', 64),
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

    private function createEvent(array $overrides = []): Event
    {
        return Event::create(array_merge([
            'organizer_id' => $this->organizer->id,
            'title' => 'Option C & Timeout Event',
            'description' => 'Testing QR check-in, check-out, and auto timeout',
            'venue' => 'Main Auditorium',
            'event_date' => '2026-12-04',
            'start_time' => '14:00:00',
            'end_time' => '17:00:00',
            'registration_start' => Carbon::create(2026, 12, 1, 8, 0, 0, 'Asia/Manila'),
            'registration_end' => Carbon::create(2026, 12, 4, 13, 30, 0, 'Asia/Manila'),
            'max_participants' => 100,
            'late_grace_period_minutes' => 15,
            'walk_in_allowed' => false,
            'target_audience_type' => 'all',
            'status' => 'published',
        ], $overrides));
    }

    private function registerStudent(Event $event, Student $student, string $status = 'registered', ?int $waitPos = null): EventRegistration
    {
        return EventRegistration::create([
            'event_id' => $event->id,
            'student_id' => $student->id,
            'status' => $status,
            'waiting_list_position' => $waitPos,
            'registered_at' => Carbon::create(2026, 12, 3, 10, 0, 0, 'Asia/Manila'),
        ]);
    }

    public function test_01_auto_mode_first_scan_checks_in_registered_student_on_time(): void
    {
        $event = $this->createEvent();
        $this->registerStudent($event, $this->student1);

        Carbon::setTestNow(Carbon::create(2026, 12, 4, 14, 10, 0, 'Asia/Manila'));
        $orgToken = $this->tokenFor($this->organizer);

        $res = $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/events/{$event->id}/attendance/scan", [
                'qr_token' => $this->qr1->qr_token,
                'mode' => 'auto',
            ]);

        $res->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.mode', 'check_in')
            ->assertJsonPath('data.action', 'checked_in')
            ->assertJsonPath('data.status', 'present')
            ->assertJsonPath('data.auto_checked_out', false)
            ->assertJsonPath('data.check_out_time', null);

        $this->assertTrue(Schema::hasColumn('attendances', 'auto_checked_out'));
        $this->assertDatabaseHas('attendances', [
            'event_id' => $event->id,
            'student_id' => $this->student1->id,
            'status' => 'present',
            'auto_checked_out' => false,
        ]);
    }

    public function test_02_auto_mode_first_scan_after_grace_period_marks_late(): void
    {
        $event = $this->createEvent(['late_grace_period_minutes' => 15]);
        $this->registerStudent($event, $this->student1);

        // 14:15:01 is past 14:00 + 15 mins
        Carbon::setTestNow(Carbon::create(2026, 12, 4, 14, 15, 1, 'Asia/Manila'));
        $orgToken = $this->tokenFor($this->organizer);

        $res = $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/events/{$event->id}/attendance/scan", [
                'qr_token' => $this->qr1->qr_token,
                'mode' => 'auto',
            ]);

        $res->assertStatus(200)
            ->assertJsonPath('data.mode', 'check_in')
            ->assertJsonPath('data.action', 'checked_in')
            ->assertJsonPath('data.status', 'late')
            ->assertJsonPath('data.auto_checked_out', false);
    }

    public function test_03_auto_mode_first_scan_for_eligible_unregistered_walk_in_allowed(): void
    {
        $event = $this->createEvent(['walk_in_allowed' => true, 'max_participants' => 1]);
        $this->registerStudent($event, $this->student1, 'registered');
        $this->registerStudent($event, $this->student2, 'waiting_list', 1);
        $this->registerStudent($event, $this->student3, 'waiting_list', 2);

        Carbon::setTestNow(Carbon::create(2026, 12, 4, 14, 20, 0, 'Asia/Manila'));
        $orgToken = $this->tokenFor($this->organizer);

        $res = $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/events/{$event->id}/attendance/scan", [
                'qr_token' => $this->qr2->qr_token,
                'mode' => 'auto',
            ]);

        $res->assertStatus(200)
            ->assertJsonPath('data.mode', 'check_in')
            ->assertJsonPath('data.action', 'checked_in')
            ->assertJsonPath('data.status', 'walk_in')
            ->assertJsonPath('data.auto_checked_out', false);

        $this->assertDatabaseHas('event_registrations', [
            'event_id' => $event->id,
            'student_id' => $this->student2->id,
            'status' => 'walk_in',
            'waiting_list_position' => null,
        ]);

        // Waiting list #2 shifts up to #1
        $this->assertDatabaseHas('event_registrations', [
            'event_id' => $event->id,
            'student_id' => $this->student3->id,
            'status' => 'waiting_list',
            'waiting_list_position' => 1,
        ]);
    }

    public function test_04_auto_mode_unregistered_student_rejected_when_walk_in_disallowed(): void
    {
        $event = $this->createEvent(['walk_in_allowed' => false]);

        Carbon::setTestNow(Carbon::create(2026, 12, 4, 14, 10, 0, 'Asia/Manila'));
        $orgToken = $this->tokenFor($this->organizer);

        $res = $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/events/{$event->id}/attendance/scan", [
                'qr_token' => $this->qr1->qr_token,
                'mode' => 'auto',
            ]);

        $res->assertStatus(403)
            ->assertJsonPath('error_code', 'ERR_WALK_IN_NOT_ALLOWED');

        $this->assertSame(0, Attendance::where('event_id', $event->id)->count());
    }

    public function test_05_auto_mode_second_scan_checks_out_and_preserves_check_in_status(): void
    {
        $event = $this->createEvent(['late_grace_period_minutes' => 15]);
        $this->registerStudent($event, $this->student1);
        $orgToken = $this->tokenFor($this->organizer);

        // 1st scan at 14:25 (late)
        $checkInTime = Carbon::create(2026, 12, 4, 14, 25, 0, 'Asia/Manila');
        Carbon::setTestNow($checkInTime);
        $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/events/{$event->id}/attendance/scan", [
                'qr_token' => $this->qr1->qr_token,
                'mode' => 'auto',
            ])->assertStatus(200);

        // 2nd scan at 16:30 -> checks out
        $checkOutTime = Carbon::create(2026, 12, 4, 16, 30, 0, 'Asia/Manila');
        Carbon::setTestNow($checkOutTime);
        $res = $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/events/{$event->id}/attendance/scan", [
                'qr_token' => $this->qr1->qr_token,
                'mode' => 'auto',
            ]);

        $res->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.mode', 'check_out')
            ->assertJsonPath('data.action', 'checked_out')
            ->assertJsonPath('data.status', 'late')
            ->assertJsonPath('data.auto_checked_out', false);

        $attendance = Attendance::where('event_id', $event->id)->where('student_id', $this->student1->id)->firstOrFail();
        $this->assertEquals($checkInTime->timestamp, $attendance->check_in_time->timestamp);
        $this->assertEquals($checkOutTime->timestamp, $attendance->check_out_time->timestamp);
        $this->assertFalse($attendance->auto_checked_out);
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'attendance_check_out',
            'module' => 'attendance',
            'record_id' => $attendance->id,
        ]);
    }

    public function test_06_auto_mode_third_scan_after_checkout_returns_409_err_already_checked_out(): void
    {
        $event = $this->createEvent();
        $this->registerStudent($event, $this->student1);
        $orgToken = $this->tokenFor($this->organizer);

        Carbon::setTestNow(Carbon::create(2026, 12, 4, 14, 5, 0, 'Asia/Manila'));
        $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/events/{$event->id}/attendance/scan", [
                'qr_token' => $this->qr1->qr_token,
                'mode' => 'auto',
            ])->assertStatus(200);

        $firstOut = Carbon::create(2026, 12, 4, 16, 0, 0, 'Asia/Manila');
        Carbon::setTestNow($firstOut);
        $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/events/{$event->id}/attendance/scan", [
                'qr_token' => $this->qr1->qr_token,
                'mode' => 'auto',
            ])->assertStatus(200);

        Carbon::setTestNow(Carbon::create(2026, 12, 4, 16, 15, 0, 'Asia/Manila'));
        $third = $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/events/{$event->id}/attendance/scan", [
                'qr_token' => $this->qr1->qr_token,
                'mode' => 'auto',
            ]);

        $third->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error_code', 'ERR_ALREADY_CHECKED_OUT')
            ->assertJsonPath('data.auto_checked_out', false);

        $this->assertNotNull($third->json('data.check_out_time'));
        $attendance = Attendance::where('event_id', $event->id)->where('student_id', $this->student1->id)->firstOrFail();
        $this->assertEquals($firstOut->timestamp, $attendance->check_out_time->timestamp);
    }

    public function test_07_omitted_mode_defaults_to_auto_check_in_then_check_out(): void
    {
        $event = $this->createEvent();
        $this->registerStudent($event, $this->student1);
        $orgToken = $this->tokenFor($this->organizer);

        Carbon::setTestNow(Carbon::create(2026, 12, 4, 14, 5, 0, 'Asia/Manila'));
        $first = $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/events/{$event->id}/attendance/scan", [
                'qr_token' => $this->qr1->qr_token,
            ]);
        $first->assertStatus(200)
            ->assertJsonPath('data.mode', 'check_in')
            ->assertJsonPath('data.action', 'checked_in');

        Carbon::setTestNow(Carbon::create(2026, 12, 4, 15, 30, 0, 'Asia/Manila'));
        $second = $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/events/{$event->id}/attendance/scan", [
                'qr_token' => $this->qr1->qr_token,
            ]);
        $second->assertStatus(200)
            ->assertJsonPath('data.mode', 'check_out')
            ->assertJsonPath('data.action', 'checked_out')
            ->assertJsonPath('data.auto_checked_out', false);
    }

    public function test_08_explicit_check_in_mode_preserves_duplicate_check_in_409(): void
    {
        $event = $this->createEvent();
        $this->registerStudent($event, $this->student1);
        $orgToken = $this->tokenFor($this->organizer);

        Carbon::setTestNow(Carbon::create(2026, 12, 4, 14, 5, 0, 'Asia/Manila'));
        $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/events/{$event->id}/attendance/scan", [
                'qr_token' => $this->qr1->qr_token,
                'mode' => 'check_in',
            ])->assertStatus(200);

        Carbon::setTestNow(Carbon::create(2026, 12, 4, 15, 0, 0, 'Asia/Manila'));
        $dup = $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/events/{$event->id}/attendance/scan", [
                'qr_token' => $this->qr1->qr_token,
                'mode' => 'check_in',
            ]);

        $dup->assertStatus(409)
            ->assertJsonPath('error_code', 'ERR_DUPLICATE_CHECK_IN')
            ->assertJsonPath('data.status', 'present');
        $this->assertNotNull($dup->json('data.check_in_time'));
        $this->assertNull(Attendance::where('event_id', $event->id)->firstOrFail()->check_out_time);
    }

    public function test_09_explicit_check_out_mode_without_check_in_fails_and_with_check_in_succeeds(): void
    {
        $event = $this->createEvent();
        $this->registerStudent($event, $this->student1);
        $orgToken = $this->tokenFor($this->organizer);

        Carbon::setTestNow(Carbon::create(2026, 12, 4, 14, 10, 0, 'Asia/Manila'));
        $noRecord = $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/events/{$event->id}/attendance/scan", [
                'qr_token' => $this->qr1->qr_token,
                'mode' => 'check_out',
            ]);
        $noRecord->assertStatus(422)
            ->assertJsonPath('error_code', 'ERR_NO_CHECK_IN_RECORD');

        // Now check in, then explicit check out
        $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/events/{$event->id}/attendance/scan", [
                'qr_token' => $this->qr1->qr_token,
                'mode' => 'check_in',
            ])->assertStatus(200);

        Carbon::setTestNow(Carbon::create(2026, 12, 4, 16, 45, 0, 'Asia/Manila'));
        $out = $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/events/{$event->id}/attendance/scan", [
                'qr_token' => $this->qr1->qr_token,
                'mode' => 'check_out',
            ]);
        $out->assertStatus(200)
            ->assertJsonPath('data.mode', 'check_out')
            ->assertJsonPath('data.action', 'checked_out')
            ->assertJsonPath('data.auto_checked_out', false);
    }

    public function test_10_manual_absent_record_cannot_be_checked_out_in_auto_or_check_out_mode(): void
    {
        $event = $this->createEvent();
        $reg = $this->registerStudent($event, $this->student1);
        Attendance::create([
            'event_id' => $event->id,
            'student_id' => $this->student1->id,
            'event_registration_id' => $reg->id,
            'check_in_time' => null,
            'check_out_time' => null,
            'status' => 'absent',
            'scanner_id' => $this->organizer->id,
        ]);

        Carbon::setTestNow(Carbon::create(2026, 12, 4, 15, 0, 0, 'Asia/Manila'));
        $orgToken = $this->tokenFor($this->organizer);

        $explicitOut = $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/events/{$event->id}/attendance/scan", [
                'qr_token' => $this->qr1->qr_token,
                'mode' => 'check_out',
            ]);
        $explicitOut->assertStatus(422)
            ->assertJsonPath('error_code', 'ERR_NO_CHECK_IN_RECORD');

        $autoRes = $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/events/{$event->id}/attendance/scan", [
                'qr_token' => $this->qr1->qr_token,
                'mode' => 'auto',
            ]);
        $autoRes->assertStatus(409)
            ->assertJsonPath('error_code', 'ERR_DUPLICATE_CHECK_IN');

        $attendance = Attendance::where('event_id', $event->id)->where('student_id', $this->student1->id)->firstOrFail();
        $this->assertNull($attendance->check_in_time);
        $this->assertNull($attendance->check_out_time);
        $this->assertSame('absent', $attendance->status);
    }

    public function test_11_auto_mode_enforces_start_and_end_schedule_and_closes_expired_event(): void
    {
        $event = $this->createEvent();
        $reg1 = $this->registerStudent($event, $this->student1);
        $this->registerStudent($event, $this->student2);
        $orgToken = $this->tokenFor($this->organizer);

        // Before start
        Carbon::setTestNow(Carbon::create(2026, 12, 4, 13, 59, 59, 'Asia/Manila'));
        $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/events/{$event->id}/attendance/scan", [
                'qr_token' => $this->qr1->qr_token,
                'mode' => 'auto',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'ERR_EVENT_NOT_STARTED');

        // Student 1 checks in during event
        Carbon::setTestNow(Carbon::create(2026, 12, 4, 14, 5, 0, 'Asia/Manila'));
        $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/events/{$event->id}/attendance/scan", [
                'qr_token' => $this->qr1->qr_token,
                'mode' => 'auto',
            ])->assertStatus(200);

        // At exact end_time 17:00:00 -> scan rejected AND transitions + auto-checks out student 1
        Carbon::setTestNow(Carbon::create(2026, 12, 4, 17, 0, 0, 'Asia/Manila'));
        $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/events/{$event->id}/attendance/scan", [
                'qr_token' => $this->qr1->qr_token,
                'mode' => 'auto',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'ERR_EVENT_NOT_ACTIVE')
            ->assertJsonPath('message', 'This event has ended. Attendance scanning is closed.');

        $this->assertSame('completed', $event->fresh()->status);
        $att1 = Attendance::where('event_id', $event->id)->where('student_id', $this->student1->id)->firstOrFail();
        $this->assertTrue($att1->auto_checked_out);
        $this->assertEquals(Carbon::create(2026, 12, 4, 17, 0, 0, 'Asia/Manila')->timestamp, $att1->check_out_time->timestamp);
        $this->assertSame(0, Attendance::where('event_id', $event->id)->where('student_id', $this->student2->id)->count());
    }

    public function test_12_invalid_revoked_qr_and_cross_event_and_audience_eligibility_checks(): void
    {
        $eventA = $this->createEvent(['title' => 'Event A', 'walk_in_allowed' => false]);
        $eventB = $this->createEvent([
            'title' => 'Event B',
            'walk_in_allowed' => true,
            'target_audience_type' => 'course',
            'target_courses' => ['BS Computer Science'],
        ]);
        $this->registerStudent($eventB, $this->student1); // registered on B, NOT A

        $this->qr2->update(['status' => 'revoked', 'revoked_at' => now()]);

        Carbon::setTestNow(Carbon::create(2026, 12, 4, 14, 10, 0, 'Asia/Manila'));
        $orgToken = $this->tokenFor($this->organizer);

        // Revoked QR
        $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/events/{$eventA->id}/attendance/scan", [
                'qr_token' => $this->qr2->qr_token,
                'mode' => 'auto',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'ERR_QR_INVALID_OR_REVOKED');

        // Student1 registered on B cannot scan on A (walk_in_allowed = false)
        $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/events/{$eventA->id}/attendance/scan", [
                'qr_token' => $this->qr1->qr_token,
                'mode' => 'auto',
            ])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'ERR_WALK_IN_NOT_ALLOWED');

        // Student3 (BS Accountancy) ineligible for Event B walk-in
        $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/events/{$eventB->id}/attendance/scan", [
                'qr_token' => $this->qr3->qr_token,
                'mode' => 'auto',
            ])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'ERR_AUDIENCE_INELIGIBLE');
    }

    public function test_13_authorization_is_checked_first_and_admin_can_scan_any_event(): void
    {
        $event = $this->createEvent();
        $this->registerStudent($event, $this->student1);

        Carbon::setTestNow(Carbon::create(2026, 12, 4, 14, 10, 0, 'Asia/Manila'));

        foreach ([$this->studentUser1, $this->management, $this->otherOrganizer] as $actor) {
            $token = $this->tokenFor($actor);
            $this->withHeader('Authorization', "Bearer {$token}")
                ->postJson("/api/v1/events/{$event->id}/attendance/scan", [
                    'qr_token' => $this->qr1->qr_token,
                    'mode' => 'auto',
                ])
                ->assertStatus(403)
                ->assertJsonPath('error_code', 'ERR_FORBIDDEN');
        }

        // Admin can scan in and out
        $adminToken = $this->tokenFor($this->admin);
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("/api/v1/events/{$event->id}/attendance/scan", [
                'qr_token' => $this->qr1->qr_token,
                'mode' => 'auto',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.action', 'checked_in');
    }

    public function test_14_auto_timeout_updates_only_unchecked_out_and_preserves_manual_and_absent(): void
    {
        $event = $this->createEvent();
        $reg1 = $this->registerStudent($event, $this->student1);
        $reg2 = $this->registerStudent($event, $this->student2);
        $reg3 = $this->registerStudent($event, $this->student3);

        // Student 4 registered, never scanned at all (no Attendance row)
        $u4 = User::factory()->create(['role_id' => 3, 'status' => 'active']);
        $s4 = Student::create([
            'user_id' => $u4->id,
            'student_id_number' => '20260004',
            'first_name' => 'Ana',
            'last_name' => 'Cruz',
            'contact_number' => '09170000004',
            'department' => 'College of Computer Studies',
            'course' => 'BS Computer Science',
            'year_level' => '4th Year',
            'section' => 'CS-4A',
        ]);
        $this->registerStudent($event, $s4);

        $manualCheckOut = Carbon::create(2026, 12, 4, 15, 45, 0, 'Asia/Manila');

        // Student 1: checked in, NO check-out -> MUST be auto-checked out at 17:00:00
        $att1 = Attendance::create([
            'event_id' => $event->id,
            'student_id' => $this->student1->id,
            'event_registration_id' => $reg1->id,
            'check_in_time' => Carbon::create(2026, 12, 4, 14, 5, 0, 'Asia/Manila'),
            'check_out_time' => null,
            'auto_checked_out' => false,
            'status' => 'present',
        ]);

        // Student 2: checked in AND manually checked out at 15:45 -> MUST be untouched
        $att2 = Attendance::create([
            'event_id' => $event->id,
            'student_id' => $this->student2->id,
            'event_registration_id' => $reg2->id,
            'check_in_time' => Carbon::create(2026, 12, 4, 14, 10, 0, 'Asia/Manila'),
            'check_out_time' => $manualCheckOut,
            'auto_checked_out' => false,
            'status' => 'present',
        ]);

        // Student 3: manually marked absent (check_in_time = null) -> MUST stay null
        $att3 = Attendance::create([
            'event_id' => $event->id,
            'student_id' => $this->student3->id,
            'event_registration_id' => $reg3->id,
            'check_in_time' => null,
            'check_out_time' => null,
            'auto_checked_out' => false,
            'status' => 'absent',
        ]);

        $afterEnd = Carbon::create(2026, 12, 4, 17, 5, 0, 'Asia/Manila');
        Carbon::setTestNow($afterEnd);

        $updated = AttendanceTimeoutService::processEventAutoCheckout($event, $afterEnd);
        $this->assertSame(1, $updated);

        $att1->refresh();
        $att2->refresh();
        $att3->refresh();

        $expectedEnd = Carbon::create(2026, 12, 4, 17, 0, 0, 'Asia/Manila');
        $this->assertTrue($att1->auto_checked_out);
        $this->assertEquals($expectedEnd->timestamp, $att1->check_out_time->timestamp);

        $this->assertFalse($att2->auto_checked_out);
        $this->assertEquals($manualCheckOut->timestamp, $att2->check_out_time->timestamp);

        $this->assertFalse($att3->auto_checked_out);
        $this->assertNull($att3->check_out_time);

        // Student 4 never got an attendance row
        $this->assertSame(0, Attendance::where('event_id', $event->id)->where('student_id', $s4->id)->count());

        $log = ActivityLog::where('action', 'attendance_auto_checked_out')
            ->where('module', 'attendance')
            ->where('record_id', $event->id)
            ->first();
        $this->assertNotNull($log);
        $this->assertSame(1, $log->metadata['affected_count']);
        $this->assertSame($expectedEnd->toIso8601String(), $log->metadata['scheduled_end_time']);
    }

    public function test_15_auto_timeout_and_process_expired_events_are_idempotent(): void
    {
        $event = $this->createEvent(['status' => 'ongoing']);
        $reg1 = $this->registerStudent($event, $this->student1);

        Attendance::create([
            'event_id' => $event->id,
            'student_id' => $this->student1->id,
            'event_registration_id' => $reg1->id,
            'check_in_time' => Carbon::create(2026, 12, 4, 14, 5, 0, 'Asia/Manila'),
            'check_out_time' => null,
            'auto_checked_out' => false,
            'status' => 'present',
        ]);

        $afterEnd = Carbon::create(2026, 12, 4, 17, 1, 0, 'Asia/Manila');

        $firstRun = AttendanceTimeoutService::processExpiredEvents($afterEnd);
        $this->assertSame(1, $firstRun);

        $secondRun = AttendanceTimeoutService::processExpiredEvents($afterEnd);
        $this->assertSame(0, $secondRun);

        $thirdDirect = AttendanceTimeoutService::processEventAutoCheckout($event->fresh(), $afterEnd);
        $this->assertSame(0, $thirdDirect);

        $this->assertSame(1, ActivityLog::where('action', 'attendance_auto_checked_out')->where('record_id', $event->id)->count());
    }

    public function test_16_active_cancelled_and_draft_events_are_not_auto_checked_out(): void
    {
        $activeEvent = $this->createEvent(['status' => 'published']);
        $regActive = $this->registerStudent($activeEvent, $this->student1);
        Attendance::create([
            'event_id' => $activeEvent->id,
            'student_id' => $this->student1->id,
            'event_registration_id' => $regActive->id,
            'check_in_time' => Carbon::create(2026, 12, 4, 14, 5, 0, 'Asia/Manila'),
            'status' => 'present',
        ]);

        $cancelledEvent = $this->createEvent([
            'title' => 'Cancelled Event',
            'event_date' => '2026-12-03',
            'status' => 'cancelled',
        ]);
        $regCancelled = $this->registerStudent($cancelledEvent, $this->student2);
        Attendance::create([
            'event_id' => $cancelledEvent->id,
            'student_id' => $this->student2->id,
            'event_registration_id' => $regCancelled->id,
            'check_in_time' => Carbon::create(2026, 12, 3, 14, 5, 0, 'Asia/Manila'),
            'status' => 'present',
        ]);

        $beforeEnd = Carbon::create(2026, 12, 4, 16, 59, 59, 'Asia/Manila');
        $processed = AttendanceTimeoutService::processExpiredEvents($beforeEnd);
        $this->assertSame(0, $processed);

        $this->assertSame('published', $activeEvent->fresh()->status);
        $this->assertNull(Attendance::where('event_id', $activeEvent->id)->firstOrFail()->check_out_time);
        $this->assertNull(Attendance::where('event_id', $cancelledEvent->id)->firstOrFail()->check_out_time);
    }

    public function test_17_artisan_command_and_scheduler_process_expired_events_and_auto_checkout(): void
    {
        $event = $this->createEvent(['status' => 'published']);
        $reg1 = $this->registerStudent($event, $this->student1);
        Attendance::create([
            'event_id' => $event->id,
            'student_id' => $this->student1->id,
            'event_registration_id' => $reg1->id,
            'check_in_time' => Carbon::create(2026, 12, 4, 14, 10, 0, 'Asia/Manila'),
            'status' => 'present',
        ]);

        // Exact end time 17:00:00 Manila
        Carbon::setTestNow(Carbon::create(2026, 12, 4, 17, 0, 0, 'Asia/Manila'));

        $exitCode = Artisan::call('attendance:auto-checkout');
        $this->assertSame(0, $exitCode);

        $this->assertSame('completed', $event->fresh()->status);
        $att = Attendance::where('event_id', $event->id)->firstOrFail();
        $this->assertTrue($att->auto_checked_out);
        $this->assertEquals(Carbon::create(2026, 12, 4, 17, 0, 0, 'Asia/Manila')->timestamp, $att->check_out_time->timestamp);

        // Verify schedule registration in routes/console.php
        $schedule = app(Schedule::class);
        $events = collect($schedule->events());
        $hasCommand = $events->contains(fn ($ev) => str_contains((string) $ev->command, 'attendance:auto-checkout') && $ev->expression === '* * * * *');
        $this->assertTrue($hasCommand, 'attendance:auto-checkout should be scheduled everyMinute in routes/console.php');
    }

    public function test_18_missed_scheduler_converges_when_student_views_attendance_history(): void
    {
        // Case A: event was already marked completed without running auto-checkout
        $completedMissed = $this->createEvent([
            'event_date' => '2026-12-03',
            'start_time' => '09:00:00',
            'end_time' => '12:00:00',
            'status' => 'completed',
        ]);
        $reg1 = $this->registerStudent($completedMissed, $this->student1);
        Attendance::create([
            'event_id' => $completedMissed->id,
            'student_id' => $this->student1->id,
            'event_registration_id' => $reg1->id,
            'check_in_time' => Carbon::create(2026, 12, 3, 9, 5, 0, 'Asia/Manila'),
            'check_out_time' => null,
            'auto_checked_out' => false,
            'status' => 'present',
        ]);

        // Case B: event still published past end_time (scheduler never ran)
        $publishedMissed = $this->createEvent([
            'title' => 'Missed Published Event',
            'event_date' => '2026-12-04',
            'start_time' => '08:00:00',
            'end_time' => '11:00:00',
            'status' => 'published',
        ]);
        $reg2 = $this->registerStudent($publishedMissed, $this->student1);
        Attendance::create([
            'event_id' => $publishedMissed->id,
            'student_id' => $this->student1->id,
            'event_registration_id' => $reg2->id,
            'check_in_time' => Carbon::create(2026, 12, 4, 8, 20, 0, 'Asia/Manila'),
            'check_out_time' => null,
            'auto_checked_out' => false,
            'status' => 'late',
        ]);

        Carbon::setTestNow(Carbon::create(2026, 12, 4, 15, 0, 0, 'Asia/Manila'));
        $studentToken = $this->tokenFor($this->studentUser1);

        $res = $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->getJson('/api/v1/student/attendance-history');

        $res->assertStatus(200)
            ->assertJsonPath('success', true);

        $this->assertSame('completed', $publishedMissed->fresh()->status);

        $items = collect($res->json('data'))->keyBy('event_id');
        $this->assertTrue($items[$completedMissed->id]['auto_checked_out']);
        $this->assertSame(
            Carbon::create(2026, 12, 3, 12, 0, 0, 'Asia/Manila')->toIso8601String(),
            Carbon::parse($items[$completedMissed->id]['check_out_time'])->timezone('Asia/Manila')->toIso8601String()
        );

        $this->assertTrue($items[$publishedMissed->id]['auto_checked_out']);
        $this->assertSame(
            Carbon::create(2026, 12, 4, 11, 0, 0, 'Asia/Manila')->toIso8601String(),
            Carbon::parse($items[$publishedMissed->id]['check_out_time'])->timezone('Asia/Manila')->toIso8601String()
        );
    }

    public function test_19_attendance_index_converges_timeout_and_returns_summary_and_never_checked_in(): void
    {
        $event = $this->createEvent(['status' => 'ongoing']);
        $reg1 = $this->registerStudent($event, $this->student1); // checked in, auto-checked-out
        $reg2 = $this->registerStudent($event, $this->student2); // checked in, manually checked out
        $reg3 = $this->registerStudent($event, $this->student3); // never checked in

        Attendance::create([
            'event_id' => $event->id,
            'student_id' => $this->student1->id,
            'event_registration_id' => $reg1->id,
            'check_in_time' => Carbon::create(2026, 12, 4, 14, 5, 0, 'Asia/Manila'),
            'check_out_time' => null,
            'auto_checked_out' => false,
            'status' => 'present',
        ]);

        Attendance::create([
            'event_id' => $event->id,
            'student_id' => $this->student2->id,
            'event_registration_id' => $reg2->id,
            'check_in_time' => Carbon::create(2026, 12, 4, 14, 20, 0, 'Asia/Manila'),
            'check_out_time' => Carbon::create(2026, 12, 4, 16, 10, 0, 'Asia/Manila'),
            'auto_checked_out' => false,
            'status' => 'late',
        ]);

        // Past end time -> calling index() must transition event & auto-checkout student1
        Carbon::setTestNow(Carbon::create(2026, 12, 4, 17, 30, 0, 'Asia/Manila'));
        $orgToken = $this->tokenFor($this->organizer);

        $res = $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->getJson("/api/v1/events/{$event->id}/attendance");

        $res->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'success',
                'data',
                'summary' => [
                    'total_checked_in',
                    'present',
                    'late',
                    'walk_in',
                    'excused',
                    'checked_out',
                    'auto_checked_out',
                    'never_checked_in_count',
                ],
                'never_checked_in',
                'meta' => ['current_page', 'last_page', 'total'],
            ])
            ->assertJsonPath('summary.total_checked_in', 2)
            ->assertJsonPath('summary.present', 1)
            ->assertJsonPath('summary.late', 1)
            ->assertJsonPath('summary.checked_out', 2)
            ->assertJsonPath('summary.auto_checked_out', 1)
            ->assertJsonPath('summary.never_checked_in_count', 1)
            ->assertJsonCount(1, 'never_checked_in')
            ->assertJsonPath('never_checked_in.0.student_id', $this->student3->id)
            ->assertJsonPath('never_checked_in.0.student.student_id_number', '20260003');

        $this->assertSame('completed', $event->fresh()->status);
    }

    public function test_20_race_condition_double_checkout_and_manual_vs_auto_checkout_safety(): void
    {
        $event = $this->createEvent();
        $reg1 = $this->registerStudent($event, $this->student1);
        $orgToken = $this->tokenFor($this->organizer);

        // Simulate Student 1 checked in and manually checked out just before end time
        $manualOut = Carbon::create(2026, 12, 4, 16, 59, 59, 'Asia/Manila');
        Carbon::setTestNow($manualOut);
        Attendance::create([
            'event_id' => $event->id,
            'student_id' => $this->student1->id,
            'event_registration_id' => $reg1->id,
            'check_in_time' => Carbon::create(2026, 12, 4, 14, 5, 0, 'Asia/Manila'),
            'check_out_time' => $manualOut,
            'auto_checked_out' => false,
            'status' => 'present',
        ]);

        // Another scanner attempts auto-scan immediately after -> must get 409 without mutating
        $res = $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/events/{$event->id}/attendance/scan", [
                'qr_token' => $this->qr1->qr_token,
                'mode' => 'auto',
            ]);
        $res->assertStatus(409)
            ->assertJsonPath('error_code', 'ERR_ALREADY_CHECKED_OUT');

        // At 17:00:00, auto-timeout runs -> must NOT overwrite manual check-out
        $endInstant = Carbon::create(2026, 12, 4, 17, 0, 0, 'Asia/Manila');
        Carbon::setTestNow($endInstant);
        AttendanceTimeoutService::processExpiredEvents($endInstant);

        $att = Attendance::where('event_id', $event->id)->where('student_id', $this->student1->id)->firstOrFail();
        $this->assertFalse($att->auto_checked_out);
        $this->assertEquals($manualOut->timestamp, $att->check_out_time->timestamp);
        $this->assertSame('completed', $event->fresh()->status);
    }

    public function test_21_student_registrations_triggers_lazy_expiration_sync_and_auto_checkout(): void
    {
        $expiredEvent = $this->createEvent([
            'title' => 'Overdue Morning Assembly',
            'event_date' => '2026-12-04',
            'start_time' => '08:00:00',
            'end_time' => '11:00:00',
            'status' => 'published',
        ]);
        $reg = $this->registerStudent($expiredEvent, $this->student1);
        Attendance::create([
            'event_id' => $expiredEvent->id,
            'student_id' => $this->student1->id,
            'event_registration_id' => $reg->id,
            'check_in_time' => Carbon::create(2026, 12, 4, 8, 5, 0, 'Asia/Manila'),
            'check_out_time' => null,
            'auto_checked_out' => false,
            'status' => 'present',
        ]);

        Carbon::setTestNow(Carbon::create(2026, 12, 4, 15, 0, 0, 'Asia/Manila'));
        $studentToken = $this->tokenFor($this->studentUser1);

        $res = $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->getJson('/api/v1/student/registrations');

        $res->assertStatus(200)
            ->assertJsonPath('success', true);

        $this->assertSame('completed', $expiredEvent->fresh()->status);

        $items = collect($res->json('data'))->keyBy('event_id');
        $this->assertSame('completed', $items[$expiredEvent->id]['event']['status']);
        $this->assertTrue((bool) $items[$expiredEvent->id]['attendance']['auto_checked_out']);
        $this->assertSame(
            Carbon::create(2026, 12, 4, 11, 0, 0, 'Asia/Manila')->toIso8601String(),
            Carbon::parse($items[$expiredEvent->id]['attendance']['check_out_time'])->timezone('Asia/Manila')->toIso8601String()
        );
    }

    public function test_22_manual_mark_absent_clears_stale_check_in_and_check_out_timestamps(): void
    {
        $event = $this->createEvent(['status' => 'ongoing']);
        $reg = $this->registerStudent($event, $this->student1);

        Attendance::create([
            'event_id' => $event->id,
            'student_id' => $this->student1->id,
            'event_registration_id' => $reg->id,
            'check_in_time' => Carbon::create(2026, 12, 4, 14, 5, 0, 'Asia/Manila'),
            'check_out_time' => Carbon::create(2026, 12, 4, 16, 0, 0, 'Asia/Manila'),
            'auto_checked_out' => true,
            'status' => 'present',
            'scanner_id' => $this->organizer->id,
        ]);

        Carbon::setTestNow(Carbon::create(2026, 12, 4, 16, 30, 0, 'Asia/Manila'));
        $orgToken = $this->tokenFor($this->organizer);

        $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/events/{$event->id}/attendance/mark", [
                'student_id' => $this->student1->id,
                'status' => 'absent',
                'reason' => 'Student was not actually present at the venue.',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'absent')
            ->assertJsonPath('data.check_in_time', null);

        $att = Attendance::where('event_id', $event->id)->where('student_id', $this->student1->id)->firstOrFail();
        $this->assertSame('absent', $att->status);
        $this->assertNull($att->check_in_time);
        $this->assertNull($att->check_out_time);
        $this->assertFalse((bool) $att->auto_checked_out);
    }

    public function test_23_manual_mark_excused_for_unscanned_student_keeps_null_timestamps_and_skips_auto_checkout(): void
    {
        $event = $this->createEvent(['status' => 'ongoing']);
        $this->registerStudent($event, $this->student1);

        Carbon::setTestNow(Carbon::create(2026, 12, 4, 14, 20, 0, 'Asia/Manila'));
        $orgToken = $this->tokenFor($this->organizer);

        $res = $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/events/{$event->id}/attendance/mark", [
                'student_id' => $this->student1->id,
                'status' => 'excused',
                'reason' => 'Approved medical excuse submitted before event.',
            ]);

        $res->assertStatus(200)
            ->assertJsonPath('data.status', 'excused')
            ->assertJsonPath('data.check_in_time', null);

        $att = Attendance::where('event_id', $event->id)->where('student_id', $this->student1->id)->firstOrFail();
        $this->assertNull($att->check_in_time);
        $this->assertNull($att->check_out_time);
        $this->assertFalse((bool) $att->auto_checked_out);

        // After event end, auto-timeout and attendance summary must not treat un-scanned excused as checked in/out
        Carbon::setTestNow(Carbon::create(2026, 12, 4, 17, 15, 0, 'Asia/Manila'));
        $indexRes = $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->getJson("/api/v1/events/{$event->id}/attendance");

        $indexRes->assertStatus(200)
            ->assertJsonPath('summary.total_checked_in', 0)
            ->assertJsonPath('summary.excused', 1)
            ->assertJsonPath('summary.checked_out', 0)
            ->assertJsonPath('summary.auto_checked_out', 0);

        $att->refresh();
        $this->assertNull($att->check_in_time);
        $this->assertNull($att->check_out_time);
        $this->assertFalse((bool) $att->auto_checked_out);
    }

    public function test_24_manual_mark_present_after_event_end_transitions_event_and_avoids_inverted_checkout(): void
    {
        $event = $this->createEvent(['status' => 'published']);
        $this->registerStudent($event, $this->student1);

        // 90 minutes after scheduled 17:00:00 end_time
        Carbon::setTestNow(Carbon::create(2026, 12, 4, 18, 30, 0, 'Asia/Manila'));
        $orgToken = $this->tokenFor($this->organizer);

        $res = $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson("/api/v1/events/{$event->id}/attendance/mark", [
                'student_id' => $this->student1->id,
                'status' => 'present',
                'reason' => 'Verified attendance sheet after event ended.',
            ]);

        $res->assertStatus(200)
            ->assertJsonPath('data.status', 'present');

        $this->assertSame('completed', $event->fresh()->status);

        $scheduledEnd = Carbon::create(2026, 12, 4, 17, 0, 0, 'Asia/Manila');
        $att = Attendance::where('event_id', $event->id)->where('student_id', $this->student1->id)->firstOrFail();
        $this->assertNotNull($att->check_in_time);
        $this->assertNotNull($att->check_out_time);
        $this->assertTrue((bool) $att->auto_checked_out);
        $this->assertEquals($scheduledEnd->timestamp, $att->check_out_time->timestamp);
        $this->assertLessThanOrEqual($att->check_out_time->timestamp, $att->check_in_time->timestamp);
    }

    public function test_25_early_completed_event_before_scheduled_end_is_not_auto_checked_out(): void
    {
        $event = $this->createEvent([
            'event_date' => '2026-12-04',
            'start_time' => '14:00:00',
            'end_time' => '17:00:00',
            'status' => 'completed',
        ]);
        $reg = $this->registerStudent($event, $this->student1);
        $att = Attendance::create([
            'event_id' => $event->id,
            'student_id' => $this->student1->id,
            'event_registration_id' => $reg->id,
            'check_in_time' => Carbon::create(2026, 12, 4, 14, 5, 0, 'Asia/Manila'),
            'check_out_time' => null,
            'auto_checked_out' => false,
            'status' => 'present',
        ]);

        // 15:30 is BEFORE scheduled end_time 17:00:00
        $beforeEnd = Carbon::create(2026, 12, 4, 15, 30, 0, 'Asia/Manila');
        Carbon::setTestNow($beforeEnd);

        $this->assertSame(0, AttendanceTimeoutService::processEventAutoCheckout($event, $beforeEnd));
        $event->checkAndTransitionStatus($beforeEnd);
        $this->assertSame(0, AttendanceTimeoutService::processExpiredEvents($beforeEnd));

        $att->refresh();
        $this->assertNull($att->check_out_time);
        $this->assertFalse((bool) $att->auto_checked_out);
    }

    public function test_26_scan_uses_post_lock_timestamp_and_rejects_if_event_ends_while_waiting_on_lock(): void
    {
        $event = $this->createEvent(['status' => 'published']);
        $reg1 = $this->registerStudent($event, $this->student1);
        $this->registerStudent($event, $this->student2);

        // Student 1 checked in earlier
        Attendance::create([
            'event_id' => $event->id,
            'student_id' => $this->student1->id,
            'event_registration_id' => $reg1->id,
            'check_in_time' => Carbon::create(2026, 12, 4, 14, 5, 0, 'Asia/Manila'),
            'check_out_time' => null,
            'auto_checked_out' => false,
            'status' => 'present',
        ]);

        // Request enters at 16:59:59 (before 17:00:00 end)
        Carbon::setTestNow(Carbon::create(2026, 12, 4, 16, 59, 59, 'Asia/Manila'));
        $orgToken = $this->tokenFor($this->organizer);

        // Simulate time crossing 17:00:00 when lockForUpdate() loads the Event inside scan()'s transaction
        $qrLoaded = false;
        \App\Models\StudentQR::retrieved(function () use (&$qrLoaded) {
            $qrLoaded = true;
        });
        Event::retrieved(function (Event $retrieved) use (&$qrLoaded, $event) {
            if ($qrLoaded && $retrieved->id === $event->id) {
                $qrLoaded = false;
                Carbon::setTestNow(Carbon::create(2026, 12, 4, 17, 0, 0, 'Asia/Manila'));
            }
        });

        try {
            $res = $this->withHeader('Authorization', "Bearer {$orgToken}")
                ->postJson("/api/v1/events/{$event->id}/attendance/scan", [
                    'qr_token' => $this->qr2->qr_token,
                    'mode' => 'auto',
                ]);
        } finally {
            \App\Models\StudentQR::flushEventListeners();
            Event::flushEventListeners();
        }

        $res->assertStatus(422)
            ->assertJsonPath('error_code', 'ERR_EVENT_NOT_ACTIVE')
            ->assertJsonPath('message', 'This event has ended. Attendance scanning is closed.');

        $this->assertSame('completed', $event->fresh()->status);
        $this->assertSame(0, Attendance::where('event_id', $event->id)->where('student_id', $this->student2->id)->count());

        $att1 = Attendance::where('event_id', $event->id)->where('student_id', $this->student1->id)->firstOrFail();
        $this->assertTrue((bool) $att1->auto_checked_out);
        $this->assertEquals(Carbon::create(2026, 12, 4, 17, 0, 0, 'Asia/Manila')->timestamp, $att1->check_out_time->timestamp);
    }

    public function test_27_process_expired_events_uses_sargable_date_range_predicates(): void
    {
        $pastEvent = $this->createEvent([
            'title' => 'Yesterday Event',
            'event_date' => '2026-12-03',
            'start_time' => '20:00:00',
            'end_time' => '23:59:00',
            'status' => 'published',
        ]);
        $todayEnded = $this->createEvent([
            'title' => 'Today Morning Event',
            'event_date' => '2026-12-04',
            'start_time' => '08:00:00',
            'end_time' => '11:00:00',
            'status' => 'ongoing',
        ]);
        $todayActive = $this->createEvent([
            'title' => 'Today Afternoon Event',
            'event_date' => '2026-12-04',
            'start_time' => '13:00:00',
            'end_time' => '17:00:00',
            'status' => 'published',
        ]);
        $tomorrowEvent = $this->createEvent([
            'title' => 'Tomorrow Event',
            'event_date' => '2026-12-05',
            'start_time' => '08:00:00',
            'end_time' => '10:00:00',
            'status' => 'published',
        ]);

        foreach ([$pastEvent, $todayEnded, $todayActive, $tomorrowEvent] as $ev) {
            $reg = $this->registerStudent($ev, $this->student1);
            Attendance::create([
                'event_id' => $ev->id,
                'student_id' => $this->student1->id,
                'event_registration_id' => $reg->id,
                'check_in_time' => Carbon::create(2026, 12, 3, 20, 5, 0, 'Asia/Manila'),
                'status' => 'present',
            ]);
        }

        $now = Carbon::create(2026, 12, 4, 14, 0, 0, 'Asia/Manila');
        DB::enableQueryLog();
        DB::flushQueryLog();
        $processed = AttendanceTimeoutService::processExpiredEvents($now);
        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $this->assertSame(2, $processed);
        $this->assertSame('completed', $pastEvent->fresh()->status);
        $this->assertSame('completed', $todayEnded->fresh()->status);
        $this->assertSame('published', $todayActive->fresh()->status);
        $this->assertSame('published', $tomorrowEvent->fresh()->status);

        $eventQuery = $queries->first(fn (string $sql) => str_contains($sql, 'from "events"') || str_contains($sql, 'from `events`'));
        $this->assertNotNull($eventQuery);
        $this->assertStringNotContainsString('strftime(', $eventQuery);
        $this->assertStringNotContainsStringIgnoringCase('date(', $eventQuery);
        $this->assertMatchesRegularExpression('/event_date.*>=.*event_date.*</i', $eventQuery);
    }
}
