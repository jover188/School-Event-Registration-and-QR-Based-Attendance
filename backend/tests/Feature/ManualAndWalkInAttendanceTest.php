<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\AttendanceCorrection;
use App\Models\Event;
use App\Models\EventRegistration;
use App\Models\Role;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ManualAndWalkInAttendanceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $organizerA;
    private User $organizerB;
    private User $management;
    private User $studentUser;
    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();

        Role::create(['id' => 1, 'name' => 'Administrator', 'slug' => 'administrator']);
        Role::create(['id' => 2, 'name' => 'Organizer', 'slug' => 'organizer']);
        Role::create(['id' => 3, 'name' => 'Student', 'slug' => 'student']);
        Role::create(['id' => 4, 'name' => 'Management', 'slug' => 'management']);

        $this->admin = User::factory()->create(['role_id' => 1, 'status' => 'active']);
        $this->organizerA = User::factory()->create(['role_id' => 2, 'status' => 'active']);
        $this->organizerB = User::factory()->create(['role_id' => 2, 'status' => 'active']);
        $this->management = User::factory()->create(['role_id' => 4, 'status' => 'active']);
        $this->studentUser = User::factory()->create(['role_id' => 3, 'status' => 'active']);

        // Give the student an internal PK different from user_id and student_id_number
        $this->student = Student::create([
            'user_id' => $this->studentUser->id,
            'student_id_number' => '20260042',
            'first_name' => 'Elena',
            'last_name' => 'Reyes',
            'contact_number' => '09171234567',
            'department' => 'College of Computer Studies',
            'course' => 'BS Information Technology',
            'year_level' => '3rd Year',
            'section' => 'A',
            'status' => 'active',
        ]);
    }

    private function tokenFor(User $user): string
    {
        app('auth')->forgetGuards();
        $sessionId = Str::uuid()->toString();
        $user->update(['active_session_id' => $sessionId]);
        return $user->createToken("session-{$sessionId}")->plainTextToken;
    }

    private function createEvent(User $organizer, array $overrides = []): Event
    {
        return Event::create(array_merge([
            'organizer_id' => $organizer->id,
            'title' => 'Campus Tech Assembly',
            'description' => 'Testing manual and walk-in attendance',
            'venue' => 'Main Hall',
            'event_date' => now()->toDateString(),
            'start_time' => '08:00:00',
            'end_time' => '17:00:00',
            'registration_start' => now()->subDay(),
            'registration_end' => now()->addDay(),
            'max_participants' => 100,
            'walk_in_allowed' => false,
            'status' => 'published',
        ], $overrides));
    }

    public function test_registered_student_can_be_marked_present_late_and_walk_in_without_duplicate_registration(): void
    {
        $event = $this->createEvent($this->organizerA);
        $reg = EventRegistration::create([
            'event_id' => $event->id,
            'student_id' => $this->student->id,
            'status' => 'registered',
            'registered_at' => now(),
        ]);

        $token = $this->tokenFor($this->organizerA);

        // 1. Mark Present using internal student_id
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v1/events/{$event->id}/attendance/mark", [
                'student_id' => $this->student->id,
                'status' => 'present',
                'reason' => 'Checked in manually at registration desk.',
            ])
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'present');

        // 2. Mark Late using student_id_number string (legacy/manual entry fallback)
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v1/events/{$event->id}/attendance/mark", [
                'student_id_number' => '20260042',
                'status' => 'late',
                'reason' => 'Arrived past grace period.',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'late');

        // 3. Mark Walk-in while passing numeric student_id_number in student_id
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v1/events/{$event->id}/attendance/mark", [
                'student_id' => 20260042,
                'status' => 'walk_in',
                'reason' => 'Recorded manually via walk-in lane.',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'walk_in');

        // Must NOT create duplicate registrations or duplicate attendance rows
        $this->assertEquals(1, EventRegistration::where('event_id', $event->id)->where('student_id', $this->student->id)->count());
        $this->assertEquals($reg->id, Attendance::where('event_id', $event->id)->where('student_id', $this->student->id)->value('event_registration_id'));
        $this->assertEquals(1, Attendance::where('event_id', $event->id)->where('student_id', $this->student->id)->count());
        $this->assertEquals(3, AttendanceCorrection::count());
    }

    public function test_student_registered_for_another_event_cannot_be_associated_with_current_event(): void
    {
        $eventA = $this->createEvent($this->organizerA, ['title' => 'Event A']);
        $eventB = $this->createEvent($this->organizerA, ['title' => 'Event B', 'walk_in_allowed' => false]);
        $eventC = $this->createEvent($this->organizerA, ['title' => 'Event C', 'walk_in_allowed' => true]);

        EventRegistration::create([
            'event_id' => $eventA->id,
            'student_id' => $this->student->id,
            'status' => 'registered',
            'registered_at' => now(),
        ]);

        $token = $this->tokenFor($this->organizerA);

        // Event B (walk_in_allowed = false): reject marking registered-only-on-A student
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v1/events/{$eventB->id}/attendance/mark", [
                'student_id' => $this->student->id,
                'status' => 'walk_in',
                'reason' => 'Attempting to mark on Event B.',
            ])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'ERR_WALK_IN_NOT_ALLOWED');

        $this->assertEquals(0, Attendance::where('event_id', $eventB->id)->count());
        $this->assertEquals(0, EventRegistration::where('event_id', $eventB->id)->count());

        // Event C (walk_in_allowed = true): reject marking non-registrant as 'present' (must use 'walk_in')
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v1/events/{$eventC->id}/attendance/mark", [
                'student_id' => $this->student->id,
                'status' => 'present',
                'reason' => 'Trying present for unregistered student.',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'ERR_NOT_REGISTERED');

        $this->assertEquals(0, Attendance::where('event_id', $eventC->id)->count());
    }

    public function test_unregistered_eligible_student_can_be_marked_walk_in_when_walk_in_allowed(): void
    {
        $event = $this->createEvent($this->organizerA, ['walk_in_allowed' => true]);
        $token = $this->tokenFor($this->organizerA);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v1/events/{$event->id}/attendance/mark", [
                'student_id_number' => '20260042',
                'status' => 'walk_in',
                'reason' => 'Eligible student admitted as walk-in.',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'walk_in');

        $this->assertDatabaseHas('event_registrations', [
            'event_id' => $event->id,
            'student_id' => $this->student->id,
            'status' => 'walk_in',
        ]);
        $this->assertDatabaseHas('attendances', [
            'event_id' => $event->id,
            'student_id' => $this->student->id,
            'status' => 'walk_in',
        ]);
    }

    public function test_invalid_student_id_is_rejected(): void
    {
        $event = $this->createEvent($this->organizerA, ['walk_in_allowed' => true]);
        $token = $this->tokenFor($this->organizerA);

        $res = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v1/events/{$event->id}/attendance/mark", [
                'student_id' => 999999,
                'status' => 'present',
                'reason' => 'Testing nonexistent student identifier.',
            ]);

        $res->assertStatus(422)
            ->assertJsonPath('error_code', 'ERR_VALIDATION_FAILED')
            ->assertJsonPath('errors.student_id.0', 'The selected student id is invalid.');
        $this->assertEquals(0, Attendance::count());
    }

    public function test_ineligible_audience_student_is_rejected(): void
    {
        $event = $this->createEvent($this->organizerA, [
            'walk_in_allowed' => true,
            'target_audience_type' => 'course',
            'target_courses' => ['BS Accountancy'],
        ]);
        $token = $this->tokenFor($this->organizerA);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v1/events/{$event->id}/attendance/mark", [
                'student_id' => $this->student->id,
                'status' => 'walk_in',
                'reason' => 'Attempting to mark ineligible student.',
            ])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'ERR_AUDIENCE_INELIGIBLE');
    }

    public function test_unauthorized_roles_and_other_organizers_cannot_mark_attendance(): void
    {
        $event = $this->createEvent($this->organizerA);
        EventRegistration::create([
            'event_id' => $event->id,
            'student_id' => $this->student->id,
            'status' => 'registered',
            'registered_at' => now(),
        ]);

        foreach ([$this->studentUser, $this->management, $this->organizerB] as $actor) {
            $token = $this->tokenFor($actor);
            $this->withHeader('Authorization', "Bearer {$token}")
                ->postJson("/api/v1/events/{$event->id}/attendance/mark", [
                    'student_id' => $this->student->id,
                    'status' => 'present',
                    'reason' => 'Unauthorized manual mark attempt.',
                ])
                ->assertStatus(403);
        }

        // Administrator CAN mark attendance for any event
        $adminToken = $this->tokenFor($this->admin);
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("/api/v1/events/{$event->id}/attendance/mark", [
                'student_id' => $this->student->id,
                'status' => 'present',
                'reason' => 'Administrator verified attendance manually.',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'present');
    }
}
