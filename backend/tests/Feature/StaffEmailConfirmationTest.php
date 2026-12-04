<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class StaffEmailConfirmationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RoleSeeder::class);
    }

    private function loginAsAdmin(): string
    {
        User::create([
            'role_id' => 1,
            'email' => 'admin.tester@school.edu',
            'password' => Hash::make('AdminPass@123'),
            'status' => 'active',
            'email_verified_at' => now(),
        ]);

        $login = $this->postJson('/api/v1/auth/login', [
            'login' => 'admin.tester@school.edu',
            'password' => 'AdminPass@123',
        ]);
        $login->assertStatus(200);

        return (string) $login->json('data.token');
    }

    public function test_admin_creating_organizer_with_com_email_sends_resend_1click_confirmation_and_blocks_login_until_confirmed(): void
    {
        config([
            'mail.default' => 'resend',
            'services.resend.key' => 're_test_key_123',
            'mail.from.address' => 'onboarding@resend.dev',
            'mail.from.name' => 'Attendify',
        ]);

        Http::fake([
            'https://api.resend.com/emails' => Http::response(['id' => 'email_123'], 200),
        ]);

        $adminToken = $this->loginAsAdmin();

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$adminToken}",
        ])->postJson('/api/v1/admin/users', [
            'role_id' => 2,
            'email' => 'organizer.staff@gmail.com',
            'password' => 'Organizer@1234',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'pending');

        $staffUser = User::where('email', 'organizer.staff@gmail.com')->firstOrFail();
        $this->assertEquals('pending', $staffUser->status);
        $this->assertNull($staffUser->email_verified_at);

        // Extract confirmation URL from Resend HTTP payload.
        $capturedUrl = null;
        Http::assertSent(function ($request) use (&$capturedUrl) {
            if ($request->url() !== 'https://api.resend.com/emails') {
                return false;
            }
            $data = $request->data();
            $this->assertSame(['organizer.staff@gmail.com'], $data['to']);
            $this->assertStringContainsString('Organizer@1234', $data['html']);
            $this->assertStringNotContainsString('Verification Code', $data['html']);
            if (preg_match('#https?://[^\s"\'<>]+/verify-email\?token=[a-f0-9]{64}#i', $data['html'], $matches)) {
                $capturedUrl = $matches[0];
            }
            return $request->hasHeader('Authorization', 'Bearer re_test_key_123');
        });

        $this->assertNotNull($capturedUrl, 'Confirmation email must include a 1-click /verify-email?token= URL.');

        // Login must be blocked while pending confirmation.
        $this->postJson('/api/v1/auth/login', [
            'login' => 'organizer.staff@gmail.com',
            'password' => 'Organizer@1234',
        ])->assertStatus(403)
            ->assertJsonPath('error_code', 'ERR_EMAIL_UNVERIFIED');

        // Clicking 1-click link activates account cleanly.
        $path = parse_url($capturedUrl, PHP_URL_PATH) . '?' . parse_url($capturedUrl, PHP_URL_QUERY);
        $this->get($path)
            ->assertStatus(200)
            ->assertSee('Account Confirmed')
            ->assertSee('organizer.staff@gmail.com');

        $staffUser->refresh();
        $this->assertEquals('active', $staffUser->status);
        $this->assertNotNull($staffUser->email_verified_at);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $staffUser->id,
            'action' => 'email_verified',
            'module' => 'auth',
        ]);

        // Token is single-use.
        $this->get($path)
            ->assertStatus(400)
            ->assertSee('Confirmation Link Expired');

        // Staff member can now log in cleanly.
        $this->postJson('/api/v1/auth/login', [
            'login' => 'organizer.staff@gmail.com',
            'password' => 'Organizer@1234',
        ])->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.role', 'organizer');
    }

    public function test_admin_creating_management_with_edu_email_sends_brevo_1click_confirmation_and_activates_on_click(): void
    {
        config([
            'mail.default' => 'brevo',
            'services.brevo.key' => 'xkeysib-test-key',
            'mail.from.address' => 'noreply@school.edu',
            'mail.from.name' => 'Attendify',
        ]);

        Http::fake([
            'https://api.brevo.com/v3/smtp/email' => Http::response(['messageId' => '<msg_1@brevo>'], 201),
        ]);

        $adminToken = $this->loginAsAdmin();

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$adminToken}",
        ])->postJson('/api/v1/admin/users', [
            'role_id' => 4,
            'email' => 'dean.audit@school.edu',
            'password' => 'Management@1234',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'pending');

        $capturedUrl = null;
        Http::assertSent(function ($request) use (&$capturedUrl) {
            if ($request->url() !== 'https://api.brevo.com/v3/smtp/email') {
                return false;
            }
            $data = $request->data();
            $this->assertSame([['email' => 'dean.audit@school.edu']], $data['to']);
            $this->assertStringContainsString('Management@1234', $data['htmlContent']);
            if (preg_match('#https?://[^\s"\'<>]+/verify-email\?token=[a-f0-9]{64}#i', $data['htmlContent'], $matches)) {
                $capturedUrl = $matches[0];
            }
            return $request->hasHeader('api-key', 'xkeysib-test-key');
        });

        $this->assertNotNull($capturedUrl);

        $this->postJson('/api/v1/auth/login', [
            'login' => 'dean.audit@school.edu',
            'password' => 'Management@1234',
        ])->assertStatus(403)
            ->assertJsonPath('error_code', 'ERR_EMAIL_UNVERIFIED');

        $path = parse_url($capturedUrl, PHP_URL_PATH) . '?' . parse_url($capturedUrl, PHP_URL_QUERY);
        $this->get($path)
            ->assertStatus(200)
            ->assertSee('Account Confirmed')
            ->assertSee('School Management');

        $this->postJson('/api/v1/auth/login', [
            'login' => 'dean.audit@school.edu',
            'password' => 'Management@1234',
        ])->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.role', 'management');
    }

    public function test_resend_verification_sends_fresh_1click_link_for_pending_staff_and_rejects_invalid_tokens(): void
    {
        config([
            'mail.default' => 'resend',
            'services.resend.key' => 're_test_key_resend',
        ]);

        Http::fake([
            'https://api.resend.com/emails' => Http::response(['id' => 'email_456'], 200),
        ]);

        $pendingStaff = User::create([
            'role_id' => 2,
            'email' => 'pending.org@company.com',
            'password' => Hash::make('Organizer@1234'),
            'status' => 'pending',
            'email_verified_at' => null,
        ]);

        $this->get('/verify-email?token=not-hex-token')
            ->assertStatus(400)
            ->assertSee('Invalid Confirmation Link');

        $this->postJson('/api/v1/auth/resend-verification', [
            'email' => 'pending.org@company.com',
        ])->assertStatus(200)
            ->assertJsonPath('success', true);

        $capturedUrl = null;
        Http::assertSent(function ($request) use (&$capturedUrl) {
            if ($request->url() !== 'https://api.resend.com/emails') {
                return false;
            }
            $data = $request->data();
            if (preg_match('#https?://[^\s"\'<>]+/verify-email\?token=[a-f0-9]{64}#i', $data['html'], $matches)) {
                $capturedUrl = $matches[0];
            }
            return true;
        });

        $this->assertNotNull($capturedUrl);
        $path = parse_url($capturedUrl, PHP_URL_PATH) . '?' . parse_url($capturedUrl, PHP_URL_QUERY);
        $this->get($path)->assertStatus(200);

        $pendingStaff->refresh();
        $this->assertEquals('active', $pendingStaff->status);
    }

    public function test_admin_created_administrator_remains_immediately_active(): void
    {
        $adminToken = $this->loginAsAdmin();

        $this->withHeaders([
            'Authorization' => "Bearer {$adminToken}",
        ])->postJson('/api/v1/admin/users', [
            'role_id' => 1,
            'email' => 'second.admin@school.edu',
            'password' => 'AdminPass@5678',
        ])->assertStatus(201)
            ->assertJsonPath('data.status', 'active');
    }

    public function test_admin_creating_staff_sends_via_google_apps_script_and_handles_unauthorized_json(): void
    {
        config([
            'mail.default' => 'google_script',
            'services.google_script.url' => 'https://script.google.com/macros/s/test-script/exec',
            'services.google_script.secret' => 'test-shared-secret',
            'mail.from.name' => 'Attendify',
        ]);

        Http::fake([
            'https://script.google.com/macros/s/test-script/exec' => Http::sequence()
                ->push(['ok' => true], 200)
                ->push(['ok' => false, 'error' => 'Unauthorized'], 200),
        ]);

        $adminToken = $this->loginAsAdmin();

        $first = $this->withHeaders([
            'Authorization' => "Bearer {$adminToken}",
        ])->postJson('/api/v1/admin/users', [
            'role_id' => 2,
            'email' => 'any.organizer@school.edu',
            'password' => 'Organizer@1234',
        ]);

        $first->assertStatus(201)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('message', 'Staff account created. A 1-click confirmation email was sent to any.organizer@school.edu.');

        Http::assertSent(function ($request) {
            $data = $request->data();
            return $request->url() === 'https://script.google.com/macros/s/test-script/exec'
                && ($data['secret'] ?? null) === 'test-shared-secret'
                && ($data['to'] ?? null) === 'any.organizer@school.edu'
                && str_contains($data['html'] ?? '', 'Organizer@1234')
                && str_contains($data['html'] ?? '', '/verify-email?token=');
        });

        // Second call returns {"ok": false, "error": "Unauthorized"} so message notes failure cleanly.
        $second = $this->withHeaders([
            'Authorization' => "Bearer {$adminToken}",
        ])->postJson('/api/v1/admin/users', [
            'role_id' => 4,
            'email' => 'any.management@gmail.com',
            'password' => 'Management@1234',
        ]);

        $second->assertStatus(201)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('message', 'Staff account created as pending confirmation, but email delivery failed. Check mail configuration and resend confirmation.');
    }
}
