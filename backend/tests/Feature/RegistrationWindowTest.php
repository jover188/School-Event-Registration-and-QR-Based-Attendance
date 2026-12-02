<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Role;
use App\Models\Student;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class RegistrationWindowTest extends TestCase
{
    use RefreshDatabase;

    private User $organizer;
    private User $studentUser;
    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.timezone' => 'Asia/Manila']);
        date_default_timezone_set('Asia/Manila');

        Role::create(['id' => 1, 'name' => 'Administrator', 'slug' => 'administrator']);
        Role::create(['id' => 2, 'name' => 'Organizer', 'slug' => 'organizer']);
        Role::create(['id' => 3, 'name' => 'Student', 'slug' => 'student']);
        Role::create(['id' => 4, 'name' => 'Management', 'slug' => 'management']);

        $this->organizer = User::factory()->create(['role_id' => 2, 'status' => 'active']);
        $this->studentUser = User::factory()->create(['role_id' => 3, 'status' => 'active']);
        $this->student = Student::create([
            'user_id' => $this->studentUser->id,
            'student_id_number' => '20260001',
            'first_name' => 'Juan',
            'last_name' => 'Dela Cruz',
            'contact_number' => '09123456789',
            'department' => 'College of Computer Studies',
            'course' => 'BS Information Technology',
            'year_level' => '3rd Year',
            'section' => 'A',
            'status' => 'active',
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

    private function makePublishedEvent(string $regStart, string $regEnd, string $eventDate = '2026-12-10'): Event
    {
        return Event::create([
            'organizer_id' => $this->organizer->id,
            'title' => 'Registration Boundary Event',
            'description' => 'Testing inclusive registration window boundaries',
            'venue' => 'Main Auditorium',
            'event_date' => $eventDate,
            'start_time' => '09:00:00',
            'end_time' => '17:00:00',
            'registration_start' => Carbon::parse($regStart, 'Asia/Manila'),
            'registration_end' => Carbon::parse($regEnd, 'Asia/Manila'),
            'max_participants' => 100,
            'status' => 'published',
        ]);
    }

    public function test_one_second_before_registration_opens_is_rejected(): void
    {
        $event = $this->makePublishedEvent('2026-12-02 15:00:00', '2026-12-02 17:00:00');
        Carbon::setTestNow(Carbon::create(2026, 12, 2, 14, 59, 59, 'Asia/Manila'));

        $token = $this->tokenFor($this->studentUser);
        $res = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v1/events/{$event->id}/register");

        $res->assertStatus(422)
            ->assertJson(['success' => false, 'error_code' => 'ERR_REGISTRATION_NOT_STARTED']);
    }

    public function test_exactly_at_registration_opening_time_is_allowed(): void
    {
        $event = $this->makePublishedEvent('2026-12-02 15:00:00', '2026-12-02 17:00:00');
        Carbon::setTestNow(Carbon::create(2026, 12, 2, 15, 0, 0, 'Asia/Manila'));

        $token = $this->tokenFor($this->studentUser);
        $res = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v1/events/{$event->id}/register");

        $res->assertStatus(201)
            ->assertJson(['success' => true, 'data' => ['status' => 'registered']]);
    }

    public function test_one_second_after_registration_opens_is_allowed(): void
    {
        $event = $this->makePublishedEvent('2026-12-02 15:00:00', '2026-12-02 17:00:00');
        Carbon::setTestNow(Carbon::create(2026, 12, 2, 15, 0, 1, 'Asia/Manila'));

        $token = $this->tokenFor($this->studentUser);
        $res = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v1/events/{$event->id}/register");

        $res->assertStatus(201)
            ->assertJson(['success' => true, 'data' => ['status' => 'registered']]);
    }

    public function test_exactly_at_registration_closing_time_is_allowed(): void
    {
        $event = $this->makePublishedEvent('2026-12-02 15:00:00', '2026-12-02 17:00:00');
        Carbon::setTestNow(Carbon::create(2026, 12, 2, 17, 0, 0, 'Asia/Manila'));

        $token = $this->tokenFor($this->studentUser);
        $res = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v1/events/{$event->id}/register");

        $res->assertStatus(201)
            ->assertJson(['success' => true, 'data' => ['status' => 'registered']]);
    }

    public function test_one_second_after_registration_closes_is_rejected(): void
    {
        $event = $this->makePublishedEvent('2026-12-02 15:00:00', '2026-12-02 17:00:00');
        Carbon::setTestNow(Carbon::create(2026, 12, 2, 17, 0, 1, 'Asia/Manila'));

        $token = $this->tokenFor($this->studentUser);
        $res = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v1/events/{$event->id}/register");

        $res->assertStatus(422)
            ->assertJson(['success' => false, 'error_code' => 'ERR_REGISTRATION_DEADLINE_PASSED']);
    }

    public function test_registration_dates_across_different_days(): void
    {
        $event = $this->makePublishedEvent('2026-12-02 23:59:59', '2026-12-05 00:00:00');

        // 1 second before opening on Dec 2
        Carbon::setTestNow(Carbon::create(2026, 12, 2, 23, 59, 58, 'Asia/Manila'));
        $token = $this->tokenFor($this->studentUser);
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v1/events/{$event->id}/register")
            ->assertStatus(422)
            ->assertJson(['error_code' => 'ERR_REGISTRATION_NOT_STARTED']);

        // Middle of window on Dec 4
        Carbon::setTestNow(Carbon::create(2026, 12, 4, 10, 0, 0, 'Asia/Manila'));
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v1/events/{$event->id}/register")
            ->assertStatus(201);
    }

    public function test_philippine_timezone_conversion_when_creating_and_registering(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 2, 14, 0, 0, 'Asia/Manila'));
        $orgToken = $this->tokenFor($this->organizer);

        // Organizer submits UTC-equivalent 07:00:00Z (= 15:00:00 Asia/Manila)
        $createRes = $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->postJson('/api/v1/events', [
                'title' => 'Timezone Sync Event',
                'description' => 'Verifies Asia/Manila vs UTC conversion',
                'venue' => 'Hall B',
                'event_date' => '2026-12-10',
                'start_time' => '09:00:00',
                'end_time' => '17:00:00',
                'registration_start' => '2026-12-02T07:00:00Z',
                'registration_end' => '2026-12-02T17:00:00+08:00',
                'save_as_draft' => true,
            ]);

        $createRes->assertStatus(201);
        $event = Event::findOrFail($createRes->json('data.id'));
        $event->update(['status' => 'published']);

        // At 15:00:00 Asia/Manila (= 07:00:00 UTC), registration must be open!
        Carbon::setTestNow(Carbon::create(2026, 12, 2, 15, 0, 0, 'Asia/Manila'));
        $studentToken = $this->tokenFor($this->studentUser);

        $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->postJson("/api/v1/events/{$event->id}/register")
            ->assertStatus(201)
            ->assertJson(['success' => true, 'data' => ['status' => 'registered']]);
    }
}
