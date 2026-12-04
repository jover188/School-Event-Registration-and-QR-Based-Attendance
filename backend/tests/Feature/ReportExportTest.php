<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Event;
use App\Models\EventRegistration;
use App\Models\Student;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class ReportExportTest extends TestCase
{
    use RefreshDatabase;

    private string $adminToken;
    private Event $event;
    private Student $presentStudent;
    private Student $absentStudent;
    private Student $walkInStudent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();

        $adminLogin = $this->postJson('/api/v1/auth/login', [
            'login' => 'admin@school.edu',
            'password' => 'Admin@12345',
        ]);
        $this->adminToken = $adminLogin->json('data.token');

        $organizer = User::where('role_id', 2)->first();
        $this->event = Event::create([
            'organizer_id' => $organizer->id,
            'title' => 'Tech Summit 2026',
            'description' => 'Annual technology summit',
            'venue' => 'Grand Auditorium',
            'event_date' => '2026-10-20',
            'start_time' => '08:00:00',
            'end_time' => '17:00:00',
            'registration_start' => '2026-10-01 08:00:00',
            'registration_end' => '2026-10-19 17:00:00',
            'max_participants' => 100,
            'walk_in_allowed' => true,
            'status' => 'completed',
        ]);

        // 1. Seeded student -> registered & present
        $this->presentStudent = Student::where('student_id_number', '20260001')->first();
        $regPresent = EventRegistration::create([
            'event_id' => $this->event->id,
            'student_id' => $this->presentStudent->id,
            'status' => 'registered',
            'registered_at' => now(),
        ]);
        Attendance::create([
            'event_id' => $this->event->id,
            'student_id' => $this->presentStudent->id,
            'event_registration_id' => $regPresent->id,
            'check_in_time' => '2026-10-20 08:05:00',
            'check_out_time' => '2026-10-20 17:00:00',
            'status' => 'present',
            'scanner_id' => $organizer->id,
        ]);

        // 2. Absent student -> registered, NO attendance row
        $uAbsent = User::create([
            'role_id' => 3,
            'email' => 'absent@school.edu',
            'password' => bcrypt('Pass@12345'),
            'status' => 'active',
        ]);
        $this->absentStudent = Student::create([
            'user_id' => $uAbsent->id,
            'student_id_number' => '20260050',
            'first_name' => 'Ana',
            'last_name' => 'Reyes',
            'course' => 'BS Accountancy',
            'year_level' => '4th Year',
            'section' => 'BSA-4A',
            'department' => 'College of Business',
            'contact_number' => '09175550050',
        ]);
        EventRegistration::create([
            'event_id' => $this->event->id,
            'student_id' => $this->absentStudent->id,
            'status' => 'registered',
            'registered_at' => now(),
        ]);

        // 3. Walk-in student -> walk_in registration + walk_in attendance
        $uWalk = User::create([
            'role_id' => 3,
            'email' => 'walkin@school.edu',
            'password' => bcrypt('Pass@12345'),
            'status' => 'active',
        ]);
        $this->walkInStudent = Student::create([
            'user_id' => $uWalk->id,
            'student_id_number' => '20260051',
            'first_name' => 'Carlo',
            'last_name' => 'Gomez',
            'course' => 'BS Information Technology',
            'year_level' => '1st Year',
            'section' => 'BSIT-1A',
            'department' => 'College of Computer Studies',
            'contact_number' => '09175550051',
        ]);
        $regWalk = EventRegistration::create([
            'event_id' => $this->event->id,
            'student_id' => $this->walkInStudent->id,
            'status' => 'walk_in',
            'registered_at' => now(),
        ]);
        Attendance::create([
            'event_id' => $this->event->id,
            'student_id' => $this->walkInStudent->id,
            'event_registration_id' => $regWalk->id,
            'check_in_time' => '2026-10-20 09:00:00',
            'status' => 'walk_in',
            'scanner_id' => $organizer->id,
        ]);
    }

    private function requestAs(string $token, string $method, string $uri, array $data = [])
    {
        app('auth')->forgetGuards();
        return $this->withHeader('Authorization', "Bearer {$token}")
            ->json($method, $uri, $data);
    }

    public function test_event_attendance_report_includes_absent_rows_and_supports_filters(): void
    {
        $resp = $this->requestAs(
            $this->adminToken,
            'GET',
            "/api/v1/reports/event-attendance/{$this->event->id}"
        );

        $resp->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('present_count', 1)
            ->assertJsonPath('walk_in_count', 1)
            ->assertJsonPath('absent_count', 1);

        $data = $resp->json('data');
        $this->assertCount(3, $data);

        // Filter by status=absent
        $absentOnly = $this->requestAs(
            $this->adminToken,
            'GET',
            "/api/v1/reports/event-attendance/{$this->event->id}?status=absent"
        );
        $absentOnly->assertStatus(200);
        $this->assertCount(1, $absentOnly->json('data'));
        $this->assertEquals('absent', $absentOnly->json('data.0.status'));

        // Filter by department=College of Business
        $deptFiltered = $this->requestAs(
            $this->adminToken,
            'GET',
            "/api/v1/reports/event-attendance/{$this->event->id}?department=College+of+Business"
        );
        $deptFiltered->assertStatus(200);
        $this->assertCount(1, $deptFiltered->json('data'));
        $this->assertEquals('20260050', $deptFiltered->json('data.0.student.student_id_number'));
    }

    public function test_all_other_six_json_report_endpoints_and_filters(): void
    {
        // 2. Student History Report
        $r2 = $this->requestAs(
            $this->adminToken,
            'GET',
            "/api/v1/reports/student-history/{$this->presentStudent->id}?status=present&date_from=2026-10-01&date_to=2026-10-31"
        );
        $r2->assertStatus(200)->assertJsonPath('total_events_attended', 1);

        // 3. Registration Summary Report
        $r3 = $this->requestAs(
            $this->adminToken,
            'GET',
            "/api/v1/reports/registration-summary/{$this->event->id}?department=College+of+Business"
        );
        $r3->assertStatus(200)
            ->assertJsonPath('summary.registered', 1)
            ->assertJsonPath('summary.walk_in', 0);

        // 4. Participation Summary Report
        $r4 = $this->requestAs(
            $this->adminToken,
            'GET',
            '/api/v1/reports/participation-summary?date_from=2026-10-01&date_to=2026-10-31'
        );
        $r4->assertStatus(200)
            ->assertJsonStructure([
                'success',
                'data' => ['total_events', 'total_registrations', 'total_attendances', 'turnout_percentage'],
                'events',
            ]);

        // 5. Absentee Report
        $r5 = $this->requestAs(
            $this->adminToken,
            'GET',
            "/api/v1/reports/absentee/{$this->event->id}?year_level=4th+Year"
        );
        $r5->assertStatus(200)->assertJsonPath('absentee_count', 1);

        // 6. Walk-In Report
        $r6 = $this->requestAs(
            $this->adminToken,
            'GET',
            "/api/v1/reports/walk-in/{$this->event->id}?year_level=1st+Year"
        );
        $r6->assertStatus(200)->assertJsonPath('walk_in_count', 1);

        // 7. Organizer Summary Report
        $r7 = $this->requestAs(
            $this->adminToken,
            'GET',
            '/api/v1/reports/organizer-summary?date_from=2026-10-01&date_to=2026-10-31'
        );
        $r7->assertStatus(200)->assertJsonPath('success', true);
    }

    public function test_export_supports_all_seven_report_types_in_csv_pdf_and_xlsx(): void
    {
        $cases = [
            ['report_type' => 'event_attendance', 'event_id' => $this->event->id],
            ['report_type' => 'student_history', 'student_id' => $this->presentStudent->id],
            ['report_type' => 'registration_summary', 'event_id' => $this->event->id],
            ['report_type' => 'participation_summary'],
            ['report_type' => 'absentee', 'event_id' => $this->event->id],
            ['report_type' => 'walk_in', 'event_id' => $this->event->id],
            ['report_type' => 'organizer_summary'],
        ];

        foreach ($cases as $params) {
            foreach (['csv', 'pdf', 'xlsx'] as $format) {
                $query = http_build_query(array_merge($params, ['format' => $format]));
                $resp = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
                    ->get("/api/v1/reports/export?{$query}");

                $resp->assertStatus(
                    200,
                    "Failed exporting {$params['report_type']} in {$format} format: " . $resp->getContent()
                );
            }
        }
    }

    public function test_organizer_summary_export_scopes_to_own_organizer_data_for_organizer_role(): void
    {
        // Create a second organizer
        $otherOrganizer = User::create([
            'role_id' => 2,
            'email' => 'other.organizer@school.edu',
            'password' => bcrypt('Organizer@12345'),
            'status' => 'active',
        ]);

        $myOrganizer = User::where('role_id', 2)->where('email', '!=', 'other.organizer@school.edu')->first();

        // Login as myOrganizer
        $loginResp = $this->postJson('/api/v1/auth/login', [
            'login' => $myOrganizer->email,
            'password' => 'Organizer@12345',
        ]);
        $orgToken = $loginResp->json('data.token');

        // Export organizer_summary as CSV
        $resp = $this->withHeader('Authorization', "Bearer {$orgToken}")
            ->get('/api/v1/reports/export?report_type=organizer_summary&format=csv');

        $resp->assertStatus(200);
        $content = $resp->streamedContent();

        // Assert myOrganizer email is present in CSV
        $this->assertStringContainsString($myOrganizer->email, $content);

        // Assert otherOrganizer email is NOT present in CSV
        $this->assertStringNotContainsString('other.organizer@school.edu', $content);

        // Also verify the Excel export class directly with organizerId
        $export = new \App\Exports\OrganizerSummaryExport('tester', null, null, $myOrganizer->id);
        $collection = $export->collection();
        $this->assertCount(1, $collection);
        $this->assertEquals($myOrganizer->id, $collection->first()->id);
    }

    public function test_reports_lazily_finalize_expired_events_and_auto_checkout_attendees_while_preserving_manual_checkouts(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 4, 18, 0, 0, 'Asia/Manila'));

        try {
            $organizer = User::where('role_id', 2)->firstOrFail();

            $expiredEvent = Event::create([
                'organizer_id' => $organizer->id,
                'title' => 'Expired Lazy Sync Event',
                'description' => 'Event ended earlier today without cron running',
                'venue' => 'Hall B',
                'event_date' => '2026-12-04',
                'start_time' => '13:00:00',
                'end_time' => '17:00:00',
                'registration_start' => '2026-12-01 08:00:00',
                'registration_end' => '2026-12-04 12:30:00',
                'max_participants' => 100,
                'walk_in_allowed' => true,
                'status' => 'published',
            ]);

            $regPresent = EventRegistration::create([
                'event_id' => $expiredEvent->id,
                'student_id' => $this->presentStudent->id,
                'status' => 'registered',
                'registered_at' => '2026-12-02 10:00:00',
            ]);
            Attendance::create([
                'event_id' => $expiredEvent->id,
                'student_id' => $this->presentStudent->id,
                'event_registration_id' => $regPresent->id,
                'check_in_time' => '2026-12-04 13:05:00',
                'check_out_time' => '2026-12-04 16:15:00',
                'auto_checked_out' => false,
                'status' => 'present',
                'scanner_id' => $organizer->id,
            ]);

            $regWalkIn = EventRegistration::create([
                'event_id' => $expiredEvent->id,
                'student_id' => $this->walkInStudent->id,
                'status' => 'walk_in',
                'registered_at' => '2026-12-04 13:30:00',
            ]);
            Attendance::create([
                'event_id' => $expiredEvent->id,
                'student_id' => $this->walkInStudent->id,
                'event_registration_id' => $regWalkIn->id,
                'check_in_time' => '2026-12-04 13:30:00',
                'check_out_time' => null,
                'auto_checked_out' => false,
                'status' => 'walk_in',
                'scanner_id' => $organizer->id,
            ]);

            // Absent registered student (never checked in)
            EventRegistration::create([
                'event_id' => $expiredEvent->id,
                'student_id' => $this->absentStudent->id,
                'status' => 'registered',
                'registered_at' => '2026-12-02 11:00:00',
            ]);

            // 1. Event Attendance Report triggers lazy convergence
            $resp = $this->requestAs(
                $this->adminToken,
                'GET',
                "/api/v1/reports/event-attendance/{$expiredEvent->id}"
            );

            $resp->assertStatus(200)
                ->assertJsonPath('total_attendees', 2)
                ->assertJsonPath('absent_count', 1)
                ->assertJsonPath('checked_out_count', 2)
                ->assertJsonPath('manual_checked_out_count', 1)
                ->assertJsonPath('auto_checked_out_count', 1)
                ->assertJsonPath('not_checked_out_count', 0);

            $this->assertEquals('completed', $expiredEvent->fresh()->status);

            $rows = collect($resp->json('data'))->keyBy('student_id');
            // Actual manual check-out preserved
            $this->assertFalse($rows[$this->presentStudent->id]['auto_checked_out']);
            $this->assertEquals('manual', $rows[$this->presentStudent->id]['checkout_source']);
            $this->assertEquals(
                '2026-12-04 16:15:00',
                Carbon::parse($rows[$this->presentStudent->id]['check_out_time'])->timezone('Asia/Manila')->format('Y-m-d H:i:s')
            );

            // Walk-in auto-checked-out at scheduled end_time (17:00:00)
            $this->assertTrue($rows[$this->walkInStudent->id]['auto_checked_out']);
            $this->assertEquals('automatic', $rows[$this->walkInStudent->id]['checkout_source']);
            $this->assertEquals(
                '2026-12-04 17:00:00',
                Carbon::parse($rows[$this->walkInStudent->id]['check_out_time'])->timezone('Asia/Manila')->format('Y-m-d H:i:s')
            );

            // Absent student excluded from check-out counts
            $this->assertFalse($rows[$this->absentStudent->id]['auto_checked_out']);
            $this->assertNull($rows[$this->absentStudent->id]['checkout_source']);
            $this->assertNull($rows[$this->absentStudent->id]['check_out_time']);

            // 2. Walk-In Report exposes checkout_source & auto_checked_out + triggers lazy sync
            $expiredEvent2 = Event::create([
                'organizer_id' => $organizer->id,
                'title' => 'Expired Walk-In Sync Event',
                'description' => 'Testing walk-in lazy sync',
                'venue' => 'Hall C',
                'event_date' => '2026-12-04',
                'start_time' => '10:00:00',
                'end_time' => '12:00:00',
                'registration_start' => '2026-12-01 08:00:00',
                'registration_end' => '2026-12-04 09:30:00',
                'max_participants' => 50,
                'walk_in_allowed' => true,
                'status' => 'published',
            ]);
            $regWalk2 = EventRegistration::create([
                'event_id' => $expiredEvent2->id,
                'student_id' => $this->walkInStudent->id,
                'status' => 'walk_in',
                'registered_at' => '2026-12-04 10:30:00',
            ]);
            Attendance::create([
                'event_id' => $expiredEvent2->id,
                'student_id' => $this->walkInStudent->id,
                'event_registration_id' => $regWalk2->id,
                'check_in_time' => '2026-12-04 10:30:00',
                'check_out_time' => null,
                'auto_checked_out' => false,
                'status' => 'walk_in',
                'scanner_id' => $organizer->id,
            ]);

            $walkInResp = $this->requestAs(
                $this->adminToken,
                'GET',
                "/api/v1/reports/walk-in/{$expiredEvent2->id}"
            );
            $walkInResp->assertStatus(200)
                ->assertJsonPath('walk_in_count', 1)
                ->assertJsonPath('checked_out_count', 1)
                ->assertJsonPath('auto_checked_out_count', 1)
                ->assertJsonPath('manual_checked_out_count', 0)
                ->assertJsonPath('data.0.auto_checked_out', true)
                ->assertJsonPath('data.0.checkout_source', 'automatic');

            $this->assertEquals('completed', $expiredEvent2->fresh()->status);

            // 3. Student History Report excludes absent rows from total_events_attended & exposes checkout_source
            $regAbsentHist = EventRegistration::create([
                'event_id' => $expiredEvent2->id,
                'student_id' => $this->absentStudent->id,
                'status' => 'registered',
                'registered_at' => '2026-12-02 10:00:00',
            ]);
            Attendance::create([
                'event_id' => $expiredEvent2->id,
                'student_id' => $this->absentStudent->id,
                'event_registration_id' => $regAbsentHist->id,
                'check_in_time' => null,
                'check_out_time' => null,
                'auto_checked_out' => false,
                'status' => 'absent',
                'scanner_id' => $organizer->id,
            ]);

            $absentHistResp = $this->requestAs(
                $this->adminToken,
                'GET',
                "/api/v1/reports/student-history/{$this->absentStudent->id}"
            );
            $absentHistResp->assertStatus(200)
                ->assertJsonPath('total_events_attended', 0)
                ->assertJsonPath('checked_out_count', 0)
                ->assertJsonPath('data.0.auto_checked_out', false)
                ->assertJsonPath('data.0.checkout_source', null);

            $walkInHistResp = $this->requestAs(
                $this->adminToken,
                'GET',
                "/api/v1/reports/student-history/{$this->walkInStudent->id}"
            );
            $walkInHistResp->assertStatus(200)
                ->assertJsonPath('total_events_attended', 3)
                ->assertJsonPath('checked_out_count', 3)
                ->assertJsonPath('auto_checked_out_count', 3)
                ->assertJsonPath('manual_checked_out_count', 0);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_exports_distinguish_manual_automatic_and_not_checked_out_across_csv_xlsx_and_pdf(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 4, 15, 0, 0, 'Asia/Manila'));

        try {
            $organizer = User::where('role_id', 2)->firstOrFail();

            // Completed event with Manual + Automatic (Event Ended) check-outs
            $completedEvent = Event::create([
                'organizer_id' => $organizer->id,
                'title' => 'Completed Checkout Types Event',
                'description' => 'Manual vs Automatic check-out export test',
                'venue' => 'Main Hall',
                'event_date' => '2026-12-03',
                'start_time' => '09:00:00',
                'end_time' => '17:00:00',
                'registration_start' => '2026-12-01 08:00:00',
                'registration_end' => '2026-12-02 18:00:00',
                'max_participants' => 100,
                'walk_in_allowed' => true,
                'status' => 'completed',
            ]);

            $reg1 = EventRegistration::create([
                'event_id' => $completedEvent->id,
                'student_id' => $this->presentStudent->id,
                'status' => 'registered',
                'registered_at' => '2026-12-01 10:00:00',
            ]);
            Attendance::create([
                'event_id' => $completedEvent->id,
                'student_id' => $this->presentStudent->id,
                'event_registration_id' => $reg1->id,
                'check_in_time' => '2026-12-03 09:05:00',
                'check_out_time' => '2026-12-03 16:40:00',
                'auto_checked_out' => false,
                'status' => 'present',
                'scanner_id' => $organizer->id,
            ]);

            $reg2 = EventRegistration::create([
                'event_id' => $completedEvent->id,
                'student_id' => $this->walkInStudent->id,
                'status' => 'walk_in',
                'registered_at' => '2026-12-03 10:00:00',
            ]);
            Attendance::create([
                'event_id' => $completedEvent->id,
                'student_id' => $this->walkInStudent->id,
                'event_registration_id' => $reg2->id,
                'check_in_time' => '2026-12-03 10:00:00',
                'check_out_time' => '2026-12-03 17:00:00',
                'auto_checked_out' => true,
                'status' => 'walk_in',
                'scanner_id' => $organizer->id,
            ]);

            // Ongoing event with a student who has NOT checked out yet
            $ongoingEvent = Event::create([
                'organizer_id' => $organizer->id,
                'title' => 'Ongoing Event Open Checkout',
                'description' => 'Testing Not Checked Out label',
                'venue' => 'Room 201',
                'event_date' => '2026-12-04',
                'start_time' => '13:00:00',
                'end_time' => '18:00:00',
                'registration_start' => '2026-12-01 08:00:00',
                'registration_end' => '2026-12-04 12:00:00',
                'max_participants' => 100,
                'walk_in_allowed' => true,
                'status' => 'published',
            ]);

            $reg3 = EventRegistration::create([
                'event_id' => $ongoingEvent->id,
                'student_id' => $this->walkInStudent->id,
                'status' => 'walk_in',
                'registered_at' => '2026-12-04 13:30:00',
            ]);
            Attendance::create([
                'event_id' => $ongoingEvent->id,
                'student_id' => $this->walkInStudent->id,
                'event_registration_id' => $reg3->id,
                'check_in_time' => '2026-12-04 13:30:00',
                'check_out_time' => null,
                'auto_checked_out' => false,
                'status' => 'walk_in',
                'scanner_id' => $organizer->id,
            ]);

            // CSV: event_attendance (completed)
            $csvEvent = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
                ->get("/api/v1/reports/export?report_type=event_attendance&format=csv&event_id={$completedEvent->id}");
            $csvEvent->assertStatus(200);
            $csvEventContent = $csvEvent->streamedContent();
            $this->assertStringContainsString('Check-Out Time', $csvEventContent);
            $this->assertStringContainsString('Check-Out Type', $csvEventContent);
            $this->assertStringContainsString('Manual', $csvEventContent);
            $this->assertStringContainsString('Automatic (Event Ended)', $csvEventContent);

            // CSV: walk_in (completed -> Automatic, ongoing -> Not Checked Out)
            $csvWalkInCompleted = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
                ->get("/api/v1/reports/export?report_type=walk_in&format=csv&event_id={$completedEvent->id}");
            $csvWalkInCompleted->assertStatus(200);
            $csvWalkInCompletedText = $csvWalkInCompleted->streamedContent();
            $this->assertStringContainsString('Check-Out Time', $csvWalkInCompletedText);
            $this->assertStringContainsString('Check-Out Type', $csvWalkInCompletedText);
            $this->assertStringContainsString('Automatic (Event Ended)', $csvWalkInCompletedText);

            $csvWalkInOngoing = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
                ->get("/api/v1/reports/export?report_type=walk_in&format=csv&event_id={$ongoingEvent->id}");
            $csvWalkInOngoing->assertStatus(200);
            $this->assertStringContainsString('Not Checked Out', $csvWalkInOngoing->streamedContent());

            // CSV: student_history
            $csvHistory = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
                ->get("/api/v1/reports/export?report_type=student_history&format=csv&student_id={$this->walkInStudent->id}");
            $csvHistory->assertStatus(200);
            $csvHistoryText = $csvHistory->streamedContent();
            $this->assertStringContainsString('Check-Out Type', $csvHistoryText);
            $this->assertStringContainsString('Automatic (Event Ended)', $csvHistoryText);
            $this->assertStringContainsString('Not Checked Out', $csvHistoryText);

            // XLSX: event_attendance, walk_in, student_history
            $xlsxEvent = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
                ->get("/api/v1/reports/export?report_type=event_attendance&format=xlsx&event_id={$completedEvent->id}");
            $xlsxEvent->assertStatus(200);
            $spreadsheetEvent = IOFactory::load($xlsxEvent->getFile()->getPathname());
            $eventRows = $spreadsheetEvent->getActiveSheet()->toArray();
            $this->assertContains('Check-Out Type', $eventRows[0]);
            $flatEvent = json_encode($eventRows);
            $this->assertStringContainsString('Manual', $flatEvent);
            $this->assertStringContainsString('Automatic (Event Ended)', $flatEvent);

            $xlsxWalkIn = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
                ->get("/api/v1/reports/export?report_type=walk_in&format=xlsx&event_id={$ongoingEvent->id}");
            $xlsxWalkIn->assertStatus(200);
            $spreadsheetWalk = IOFactory::load($xlsxWalkIn->getFile()->getPathname());
            $walkRows = $spreadsheetWalk->getActiveSheet()->toArray();
            $this->assertContains('Check-Out Type', $walkRows[0]);
            $this->assertStringContainsString('Not Checked Out', json_encode($walkRows));

            $xlsxHist = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
                ->get("/api/v1/reports/export?report_type=student_history&format=xlsx&student_id={$this->walkInStudent->id}");
            $xlsxHist->assertStatus(200);
            $spreadsheetHist = IOFactory::load($xlsxHist->getFile()->getPathname());
            $histRows = $spreadsheetHist->getActiveSheet()->toArray();
            $this->assertContains('Check-Out Type', $histRows[0]);
            $flatHist = json_encode($histRows);
            $this->assertStringContainsString('Automatic (Event Ended)', $flatHist);
            $this->assertStringContainsString('Not Checked Out', $flatHist);

            // PDF endpoints return 200 and Blade views render Check-Out Time & Check-Out Type
            $pdfEvent = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
                ->get("/api/v1/reports/export?report_type=event_attendance&format=pdf&event_id={$completedEvent->id}");
            $pdfEvent->assertStatus(200);

            $pdfWalkIn = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
                ->get("/api/v1/reports/export?report_type=walk_in&format=pdf&event_id={$completedEvent->id}");
            $pdfWalkIn->assertStatus(200);

            $pdfHistory = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
                ->get("/api/v1/reports/export?report_type=student_history&format=pdf&student_id={$this->walkInStudent->id}");
            $pdfHistory->assertStatus(200);

            $walkInsCompleted = Attendance::with('student')
                ->where('event_id', $completedEvent->id)
                ->where('status', 'walk_in')
                ->get();
            $walkInHtml = view('reports.walk_in', [
                'event' => $completedEvent,
                'walkIns' => $walkInsCompleted,
                'generatedBy' => 'admin@school.edu',
            ])->render();
            $this->assertStringContainsString('Check-Out Time', $walkInHtml);
            $this->assertStringContainsString('Check-Out Type', $walkInHtml);
            $this->assertStringContainsString('Automatic (Event Ended)', $walkInHtml);

            $eventAttendances = Attendance::with('student')
                ->where('event_id', $completedEvent->id)
                ->orderBy('check_in_time', 'asc')
                ->get();
            $eventHtml = view('reports.event_attendance', [
                'event' => $completedEvent,
                'attendances' => $eventAttendances,
                'totalAttendees' => 2,
                'presentCount' => 1,
                'lateCount' => 0,
                'walkInCount' => 1,
                'absentCount' => 0,
                'checkedOutCount' => 2,
                'autoCheckedOutCount' => 1,
                'manualCheckedOutCount' => 1,
                'generatedBy' => 'admin@school.edu',
            ])->render();
            $this->assertStringContainsString('Check-Out Type', $eventHtml);
            $this->assertStringContainsString('Manual', $eventHtml);
            $this->assertStringContainsString('Automatic (Event Ended)', $eventHtml);

            $studentHistoryItems = Attendance::with('event')
                ->where('student_id', $this->walkInStudent->id)
                ->orderBy('check_in_time', 'desc')
                ->get();
            $historyHtml = view('reports.student_history', [
                'student' => $this->walkInStudent,
                'history' => $studentHistoryItems,
                'generatedBy' => 'admin@school.edu',
            ])->render();
            $this->assertStringContainsString('Check-Out Type', $historyHtml);
            $this->assertStringContainsString('Automatic (Event Ended)', $historyHtml);
            $this->assertStringContainsString('Not Checked Out', $historyHtml);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_xlsx_participation_and_organizer_summary_exclude_null_check_in_rows_like_json_csv_pdf(): void
    {
        $organizer = User::where('role_id', 2)->firstOrFail();

        // Add an excused attendance row with check_in_time = null (never physically checked in)
        $regNullCheckIn = EventRegistration::where('event_id', $this->event->id)
            ->where('student_id', $this->absentStudent->id)
            ->firstOrFail();

        Attendance::create([
            'event_id' => $this->event->id,
            'student_id' => $this->absentStudent->id,
            'event_registration_id' => $regNullCheckIn->id,
            'check_in_time' => null,
            'check_out_time' => null,
            'auto_checked_out' => false,
            'status' => 'excused',
            'scanner_id' => $organizer->id,
        ]);

        // JSON baseline: only 2 attended (present + walk_in)
        $jsonPart = $this->requestAs($this->adminToken, 'GET', '/api/v1/reports/participation-summary');
        $jsonPart->assertStatus(200)
            ->assertJsonPath('data.total_attendances', 2);

        // XLSX ParticipationSummaryExport must also count 2 attended (not 3)
        $xlsxPart = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->get('/api/v1/reports/export?report_type=participation_summary&format=xlsx');
        $xlsxPart->assertStatus(200);
        $partRows = IOFactory::load($xlsxPart->getFile()->getPathname())->getActiveSheet()->toArray();
        $techRow = collect($partRows)->first(fn ($row) => ($row[1] ?? null) === 'Tech Summit 2026');
        $this->assertNotNull($techRow);
        $this->assertSame(2, (int) $techRow[6]);

        // JSON OrganizerSummary baseline: 2 attendances
        $jsonOrg = $this->requestAs($this->adminToken, 'GET', '/api/v1/reports/organizer-summary');
        $jsonOrg->assertStatus(200);
        $orgJsonRow = collect($jsonOrg->json('data'))->firstWhere('id', $organizer->id);
        $this->assertSame(2, (int) $orgJsonRow['total_attendances']);

        // XLSX OrganizerSummaryExport must also count 2 attendances (not 3)
        $xlsxOrg = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->get('/api/v1/reports/export?report_type=organizer_summary&format=xlsx');
        $xlsxOrg->assertStatus(200);
        $orgRows = IOFactory::load($xlsxOrg->getFile()->getPathname())->getActiveSheet()->toArray();
        $orgXlsxRow = collect($orgRows)->first(fn ($row) => ($row[1] ?? null) === $organizer->email);
        $this->assertNotNull($orgXlsxRow);
        $this->assertSame(2, (int) $orgXlsxRow[5]);
    }

    public function test_exports_apply_date_from_and_date_to_consistently_across_csv_xlsx_and_pdf(): void
    {
        $organizer = User::where('role_id', 2)->firstOrFail();

        $novEvent = Event::create([
            'organizer_id' => $organizer->id,
            'title' => 'November Summit 2026',
            'description' => 'Follow-up event in November',
            'venue' => 'Annex Hall',
            'event_date' => '2026-11-15',
            'start_time' => '09:00:00',
            'end_time' => '17:00:00',
            'registration_start' => '2026-11-01 08:00:00',
            'registration_end' => '2026-11-14 17:00:00',
            'max_participants' => 100,
            'walk_in_allowed' => true,
            'status' => 'completed',
        ]);
        $novReg = EventRegistration::create([
            'event_id' => $novEvent->id,
            'student_id' => $this->presentStudent->id,
            'status' => 'registered',
            'registered_at' => '2026-11-02 09:00:00',
        ]);
        Attendance::create([
            'event_id' => $novEvent->id,
            'student_id' => $this->presentStudent->id,
            'event_registration_id' => $novReg->id,
            'check_in_time' => '2026-11-15 09:05:00',
            'check_out_time' => '2026-11-15 17:00:00',
            'status' => 'present',
            'scanner_id' => $organizer->id,
        ]);

        // 1. participation_summary filtered to October only
        $csvPart = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->get('/api/v1/reports/export?report_type=participation_summary&format=csv&date_from=2026-10-01&date_to=2026-10-31');
        $csvPart->assertStatus(200);
        $csvPartText = $csvPart->streamedContent();
        $this->assertStringContainsString('Tech Summit 2026', $csvPartText);
        $this->assertStringNotContainsString('November Summit 2026', $csvPartText);

        $pdfPartData = null;
        view()->composer('reports.participation_summary', function ($view) use (&$pdfPartData) {
            $pdfPartData = $view->getData();
        });
        $pdfPart = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->get('/api/v1/reports/export?report_type=participation_summary&format=pdf&date_from=2026-10-01&date_to=2026-10-31');
        $pdfPart->assertStatus(200);
        $this->assertCount(1, $pdfPartData['events']);
        $this->assertSame('Tech Summit 2026', $pdfPartData['events']->first()->title);

        // 2. organizer_summary filtered to November only (1 event, 1 reg, 1 att)
        $csvOrg = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->get('/api/v1/reports/export?report_type=organizer_summary&format=csv&date_from=2026-11-01&date_to=2026-11-30');
        $csvOrg->assertStatus(200);
        $this->assertStringContainsString("{$organizer->email},ACTIVE,1,1,1", str_replace("\r", '', $csvOrg->streamedContent()));

        $pdfOrgData = null;
        view()->composer('reports.organizer_summary', function ($view) use (&$pdfOrgData) {
            $pdfOrgData = $view->getData();
        });
        $pdfOrg = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->get('/api/v1/reports/export?report_type=organizer_summary&format=pdf&date_from=2026-11-01&date_to=2026-11-30');
        $pdfOrg->assertStatus(200);
        $orgPdfRow = $pdfOrgData['organizers']->firstWhere('id', $organizer->id);
        $this->assertSame(1, (int) $orgPdfRow->events_count);
        $this->assertSame(1, (int) $orgPdfRow->total_registrations);
        $this->assertSame(1, (int) $orgPdfRow->total_attendances);

        // 3. student_history filtered to November only
        $csvHist = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->get("/api/v1/reports/export?report_type=student_history&format=csv&student_id={$this->presentStudent->id}&date_from=2026-11-01&date_to=2026-11-30");
        $csvHist->assertStatus(200);
        $csvHistText = $csvHist->streamedContent();
        $this->assertStringContainsString('November Summit 2026', $csvHistText);
        $this->assertStringNotContainsString('Tech Summit 2026', $csvHistText);

        $xlsxHist = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->get("/api/v1/reports/export?report_type=student_history&format=xlsx&student_id={$this->presentStudent->id}&date_from=2026-11-01&date_to=2026-11-30");
        $xlsxHist->assertStatus(200);
        $histRows = json_encode(IOFactory::load($xlsxHist->getFile()->getPathname())->getActiveSheet()->toArray());
        $this->assertStringContainsString('November Summit 2026', $histRows);
        $this->assertStringNotContainsString('Tech Summit 2026', $histRows);

        $pdfHistData = null;
        view()->composer('reports.student_history', function ($view) use (&$pdfHistData) {
            $pdfHistData = $view->getData();
        });
        $pdfHist = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->get("/api/v1/reports/export?report_type=student_history&format=pdf&student_id={$this->presentStudent->id}&date_from=2026-11-01&date_to=2026-11-30");
        $pdfHist->assertStatus(200);
        $this->assertCount(1, $pdfHistData['history']);
        $this->assertSame('November Summit 2026', $pdfHistData['history']->first()->event->title);
    }

    public function test_exports_apply_department_year_level_and_status_consistently_across_csv_xlsx_and_pdf(): void
    {
        // 1. event_attendance filtered by department=College of Business -> only 20260050 (absentStudent)
        $csvEvent = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->get("/api/v1/reports/export?report_type=event_attendance&format=csv&event_id={$this->event->id}&department=" . urlencode('College of Business'));
        $csvEvent->assertStatus(200);
        $csvEventText = $csvEvent->streamedContent();
        $this->assertStringContainsString('20260050', $csvEventText);
        $this->assertStringNotContainsString('20260051', $csvEventText);
        $this->assertStringNotContainsString('20260001', $csvEventText);

        $xlsxEvent = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->get("/api/v1/reports/export?report_type=event_attendance&format=xlsx&event_id={$this->event->id}&year_level=" . urlencode('1st Year') . '&status=walk_in');
        $xlsxEvent->assertStatus(200);
        $eventXlsxText = json_encode(IOFactory::load($xlsxEvent->getFile()->getPathname())->getActiveSheet()->toArray());
        $this->assertStringContainsString('20260051', $eventXlsxText);
        $this->assertStringNotContainsString('20260050', $eventXlsxText);
        $this->assertStringNotContainsString('20260001', $eventXlsxText);

        $pdfEventData = null;
        view()->composer('reports.event_attendance', function ($view) use (&$pdfEventData) {
            $pdfEventData = $view->getData();
        });
        $pdfEvent = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->get("/api/v1/reports/export?report_type=event_attendance&format=pdf&event_id={$this->event->id}&department=" . urlencode('College of Computer Studies') . '&status=walk_in');
        $pdfEvent->assertStatus(200);
        $this->assertCount(1, $pdfEventData['attendances']);
        $this->assertSame('20260051', $pdfEventData['attendances']->first()->student->student_id_number);

        // 2. absentee filtered by department=College of Computer Studies -> 0 absentees
        $csvAbs = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->get("/api/v1/reports/export?report_type=absentee&format=csv&event_id={$this->event->id}&department=" . urlencode('College of Computer Studies'));
        $csvAbs->assertStatus(200);
        $this->assertStringNotContainsString('20260050', $csvAbs->streamedContent());

        $xlsxAbs = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->get("/api/v1/reports/export?report_type=absentee&format=xlsx&event_id={$this->event->id}&year_level=" . urlencode('1st Year'));
        $xlsxAbs->assertStatus(200);
        $this->assertStringNotContainsString('20260050', json_encode(IOFactory::load($xlsxAbs->getFile()->getPathname())->getActiveSheet()->toArray()));

        $pdfAbsData = null;
        view()->composer('reports.absentee', function ($view) use (&$pdfAbsData) {
            $pdfAbsData = $view->getData();
        });
        $pdfAbs = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->get("/api/v1/reports/export?report_type=absentee&format=pdf&event_id={$this->event->id}&department=" . urlencode('College of Computer Studies'));
        $pdfAbs->assertStatus(200);
        $this->assertCount(0, $pdfAbsData['absentees']);

        // 3. walk_in filtered by department=College of Business -> 0 walk-ins
        $csvWalk = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->get("/api/v1/reports/export?report_type=walk_in&format=csv&event_id={$this->event->id}&department=" . urlencode('College of Business'));
        $csvWalk->assertStatus(200);
        $this->assertStringNotContainsString('20260051', $csvWalk->streamedContent());

        $xlsxWalk = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->get("/api/v1/reports/export?report_type=walk_in&format=xlsx&event_id={$this->event->id}&department=" . urlencode('College of Business'));
        $xlsxWalk->assertStatus(200);
        $this->assertStringNotContainsString('20260051', json_encode(IOFactory::load($xlsxWalk->getFile()->getPathname())->getActiveSheet()->toArray()));

        $pdfWalkData = null;
        view()->composer('reports.walk_in', function ($view) use (&$pdfWalkData) {
            $pdfWalkData = $view->getData();
        });
        $pdfWalk = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->get("/api/v1/reports/export?report_type=walk_in&format=pdf&event_id={$this->event->id}&year_level=" . urlencode('4th Year'));
        $pdfWalk->assertStatus(200);
        $this->assertCount(0, $pdfWalkData['walkIns']);

        // 4. registration_summary filtered by department=College of Business -> only 20260050
        $csvReg = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->get("/api/v1/reports/export?report_type=registration_summary&format=csv&event_id={$this->event->id}&department=" . urlencode('College of Business'));
        $csvReg->assertStatus(200);
        $csvRegText = $csvReg->streamedContent();
        $this->assertStringContainsString('20260050', $csvRegText);
        $this->assertStringNotContainsString('20260051', $csvRegText);

        $xlsxReg = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->get("/api/v1/reports/export?report_type=registration_summary&format=xlsx&event_id={$this->event->id}&department=" . urlencode('College of Business'));
        $xlsxReg->assertStatus(200);
        $regXlsxText = json_encode(IOFactory::load($xlsxReg->getFile()->getPathname())->getActiveSheet()->toArray());
        $this->assertStringContainsString('20260050', $regXlsxText);
        $this->assertStringNotContainsString('20260051', $regXlsxText);

        $pdfRegData = null;
        view()->composer('reports.registration_summary', function ($view) use (&$pdfRegData) {
            $pdfRegData = $view->getData();
        });
        $pdfReg = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->get("/api/v1/reports/export?report_type=registration_summary&format=pdf&event_id={$this->event->id}&department=" . urlencode('College of Business'));
        $pdfReg->assertStatus(200);
        $this->assertSame(1, $pdfRegData['summary']['registered']);
        $this->assertSame(0, $pdfRegData['summary']['walk_in']);
        $this->assertCount(1, $pdfRegData['registrations']);

        // 5. participation_summary filtered by department=College of Business -> 1 reg, 0 att
        $csvPart = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->get('/api/v1/reports/export?report_type=participation_summary&format=csv&department=' . urlencode('College of Business'));
        $csvPart->assertStatus(200);
        $this->assertStringContainsString('COMPLETED,1,0,0%', $csvPart->streamedContent());

        $xlsxPart = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->get('/api/v1/reports/export?report_type=participation_summary&format=xlsx&department=' . urlencode('College of Business'));
        $xlsxPart->assertStatus(200);
        $partRows = IOFactory::load($xlsxPart->getFile()->getPathname())->getActiveSheet()->toArray();
        $techRow = collect($partRows)->first(fn ($row) => ($row[1] ?? null) === 'Tech Summit 2026');
        $this->assertSame(1, (int) $techRow[5]);
        $this->assertSame(0, (int) $techRow[6]);

        // 6. student_history filtered by status=absent (presentStudent only has present) -> empty
        $csvHist = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->get("/api/v1/reports/export?report_type=student_history&format=csv&student_id={$this->presentStudent->id}&status=absent");
        $csvHist->assertStatus(200);
        $this->assertStringNotContainsString('Tech Summit 2026', $csvHist->streamedContent());
    }

    public function test_event_attendance_json_and_pdf_report_consistent_attended_and_checkout_counts_with_excused_records(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 10, 25, 11, 0, 0, 'Asia/Manila'));

        try {
            $organizer = User::where('role_id', 2)->firstOrFail();

            $event = Event::create([
                'organizer_id' => $organizer->id,
                'title' => 'Excused Parity Event',
                'description' => 'Testing excused records consistency between JSON and PDF',
                'venue' => 'Room 101',
                'event_date' => '2026-10-25',
                'start_time' => '09:00:00',
                'end_time' => '17:00:00',
                'registration_start' => '2026-10-01 08:00:00',
                'registration_end' => '2026-10-24 17:00:00',
                'max_participants' => 50,
                'walk_in_allowed' => true,
                'status' => 'published',
            ]);

            // Student 1: present, checked in & manually checked out
            $reg1 = EventRegistration::create([
                'event_id' => $event->id,
                'student_id' => $this->presentStudent->id,
                'status' => 'registered',
                'registered_at' => '2026-10-10 08:00:00',
            ]);
            Attendance::create([
                'event_id' => $event->id,
                'student_id' => $this->presentStudent->id,
                'event_registration_id' => $reg1->id,
                'check_in_time' => '2026-10-25 09:05:00',
                'check_out_time' => '2026-10-25 10:30:00',
                'auto_checked_out' => false,
                'status' => 'present',
                'scanner_id' => $organizer->id,
            ]);

            // Student 2: checked in then corrected to excused (has check_in_time, no check_out_time)
            $reg2 = EventRegistration::create([
                'event_id' => $event->id,
                'student_id' => $this->walkInStudent->id,
                'status' => 'registered',
                'registered_at' => '2026-10-10 08:00:00',
            ]);
            Attendance::create([
                'event_id' => $event->id,
                'student_id' => $this->walkInStudent->id,
                'event_registration_id' => $reg2->id,
                'check_in_time' => '2026-10-25 09:10:00',
                'check_out_time' => null,
                'auto_checked_out' => false,
                'status' => 'excused',
                'scanner_id' => $organizer->id,
            ]);

            // Student 3: excused WITHOUT check_in_time (never checked in)
            $reg3 = EventRegistration::create([
                'event_id' => $event->id,
                'student_id' => $this->absentStudent->id,
                'status' => 'registered',
                'registered_at' => '2026-10-10 08:00:00',
            ]);
            Attendance::create([
                'event_id' => $event->id,
                'student_id' => $this->absentStudent->id,
                'event_registration_id' => $reg3->id,
                'check_in_time' => null,
                'check_out_time' => null,
                'auto_checked_out' => false,
                'status' => 'excused',
                'scanner_id' => $organizer->id,
            ]);

            $jsonResp = $this->requestAs(
                $this->adminToken,
                'GET',
                "/api/v1/reports/event-attendance/{$event->id}"
            );
            $jsonResp->assertStatus(200)
                ->assertJsonPath('excused_count', 2)
                ->assertJsonPath('checked_out_count', 1)
                ->assertJsonPath('manual_checked_out_count', 1)
                ->assertJsonPath('auto_checked_out_count', 0)
                ->assertJsonPath('not_checked_out_count', 1);

            $pdfData = null;
            view()->composer('reports.event_attendance', function ($view) use (&$pdfData) {
                $pdfData = $view->getData();
            });
            $pdfResp = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
                ->get("/api/v1/reports/export?report_type=event_attendance&format=pdf&event_id={$event->id}");
            $pdfResp->assertStatus(200);

            // JSON total_attendees must match PDF totalAttendees AND checked_out + not_checked_out
            $this->assertSame($pdfData['totalAttendees'], $jsonResp->json('total_attendees'));
            $this->assertSame(
                $jsonResp->json('checked_out_count') + $jsonResp->json('not_checked_out_count'),
                $jsonResp->json('total_attendees')
            );
            $this->assertSame(1, $pdfData['checkedOutCount']);
            $this->assertSame(1, $pdfData['manualCheckedOutCount']);
            $this->assertSame(0, $pdfData['autoCheckedOutCount']);
        } finally {
            Carbon::setTestNow();
        }
    }
}
