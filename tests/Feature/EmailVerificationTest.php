<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\RecaptchaService;
use Illuminate\Auth\Events\Verified;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class EmailVerificationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 確認驗證信經過郵件整合流程後，內容及實際簽名連結仍可使用。
     */
    #[Test]
    public function it_should_deliver_a_working_verification_link_when_registration_succeeds(): void
    {
        config(['mail.default' => 'array']);
        $this->mock(RecaptchaService::class)->shouldReceive('verify')->andReturnTrue();
        $this->postJson('/register', [
            'name' => '會員', 'email' => 'member@example.test',
            'password' => 'password123', 'password_confirmation' => 'password123',
            'recaptcha_token' => 'test-token',
        ])->assertSuccessful()->assertJsonPath('data.email_verified_at', null);

        $message = Mail::mailer('array')->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $message);
        $this->assertSame('member@example.test', $message->getTo()[0]->getAddress());
        $this->assertSame('驗證您的電子郵件', $message->getSubject());
        $this->assertStringContainsString('請使用註冊的帳號登入', $message->getTextBody());
        $this->assertSame(1, preg_match('~href="([^" ]*/email/verify/[^" ]+)"~', $message->getHtmlBody(), $matches));
        $url = html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $this->assertSame('https', parse_url($url, PHP_URL_SCHEME));
        $this->get($url)->assertRedirect('/verify-email?verified=1');
        $this->assertTrue(User::firstOrFail()->hasVerifiedEmail());
    }

    /**
     * 確認重寄時的傳輸例外會回報失敗，且不會改變帳號驗證狀態。
     */
    #[Test]
    public function it_should_report_unavailable_when_verification_resend_transport_fails(): void
    {
        config(['mail.default' => 'array']);
        $transport = Mockery::mock(TransportInterface::class);
        $transport->shouldReceive('send')->once()->andThrow(new TransportException('Mail unavailable'));
        Mail::mailer('array')->setSymfonyTransport($transport);
        $user = User::factory()->unverified()->create();

        $this->actingAs($user)->postJson('/api/email/verification-notification')
            ->assertStatus(503)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', '目前無法寄信，請稍後重新寄送。')
            ->assertJsonPath('data', null);

        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    #[Test]
    public function it_should_send_verification_when_registration_succeeds(): void
    {
        Notification::fake();
        $this->mock(RecaptchaService::class)->shouldReceive('verify')->andReturn(true);
        $this->postJson('/register', [
            'name' => '會員', 'email' => 'member@example.test',
            'password' => 'password123', 'password_confirmation' => 'password123',
            'recaptcha_token' => 'test-token',
        ])->assertSuccessful()->assertJsonPath('data.email_verified_at', null);
        $user = User::firstOrFail();
        $this->assertAuthenticatedAs($user);
        Notification::assertSentTo($user, VerifyEmail::class);
        $this->postJson('/api/email/verification-notification')->assertTooManyRequests();
    }

    #[Test]
    public function it_should_block_management_but_allow_account_and_resend_when_unverified(): void
    {
        Notification::fake();
        $user = User::factory()->unverified()->create();
        $this->actingAs($user)->getJson('/api/user')->assertOk();
        $urls = ['/api/items', '/api/products', '/api/categories', '/api/media', '/api/items/statistics/overview'];
        foreach ($urls as $url) {
            $this->getJson($url)->assertForbidden()->assertJsonPath('code', 'email_verification_required');
        }
        $this->postJson('/api/items', [])->assertForbidden();
        $this->postJson('/api/email/verification-notification', ['email' => 'other@example.test'])->assertOk();
        Notification::assertSentTo($user, VerifyEmail::class);
        Notification::assertCount(1);
    }

    #[Test]
    public function it_should_verify_once_when_the_owner_opens_a_valid_link(): void
    {
        Event::fake([Verified::class]);
        $user = User::factory()->unverified()->create();
        $url = $this->link($user);
        $this->actingAs($user)->get($url)->assertRedirect('/verify-email?verified=1');
        $this->get($url)->assertRedirect('/verify-email?verified=1');
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        Event::assertDispatchedTimes(Verified::class, 1);
        $this->getJson('/api/categories')->assertOk();
    }

    #[Test]
    public function it_should_reject_expired_tampered_and_other_account_links(): void
    {
        $user = User::factory()->unverified()->create();
        $other = User::factory()->unverified()->create();
        $url = $this->link($user);
        $this->actingAs($other)->get($url)->assertRedirect('/verify-email?invalid=1');
        $this->actingAs($user)->get($url . 'x')->assertRedirect('/verify-email?invalid=1');
        $this->travel(61)->minutes();
        $this->get($url)->assertRedirect('/verify-email?invalid=1');
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
        $this->assertFalse($other->fresh()->hasVerifiedEmail());
    }

    #[Test]
    public function it_should_keep_verification_destination_when_a_guest_logs_in(): void
    {
        $this->mock(RecaptchaService::class)->shouldReceive('verify')->andReturn(true);
        $user = User::factory()->unverified()->create(['password' => 'password123']);
        $url = $this->link($user);
        $this->get($url)->assertRedirect('/login');
        $credentials = ['email' => $user->email, 'password' => 'password123', 'recaptcha_token' => 'test-token'];
        $response = $this->postJson('/login', $credentials);
        $response->assertOk()->assertJsonPath('data.email_verified', false);
        $redirect = $response->json('data.verification_redirect');
        $this->assertStringStartsWith('/email/verify/', $redirect);
        $this->get($redirect)->assertRedirect('/verify-email?verified=1');
    }

    #[Test]
    public function it_should_limit_resends_per_account_across_ips_and_allow_recovery(): void
    {
        Notification::fake();
        $user = User::factory()->unverified()->create();
        $this->actingAs($user)->postJson('/api/email/verification-notification')->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.55'])
            ->postJson('/api/email/verification-notification')->assertTooManyRequests()->assertHeader('Retry-After');
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->travel(61)->seconds();
            $this->postJson('/api/email/verification-notification')->assertOk();
        }
        $this->travel(61)->seconds();
        $this->postJson('/api/email/verification-notification')->assertTooManyRequests();
        Notification::assertCount(6);
        $this->travel(3601)->seconds();
        $this->postJson('/api/email/verification-notification')->assertOk();
    }

    #[Test]
    public function it_should_not_send_mail_when_verified_or_unauthenticated(): void
    {
        Notification::fake();
        $this->postJson('/api/email/verification-notification')->assertUnauthorized();
        $this->actingAs(User::factory()->create())->postJson('/api/email/verification-notification')->assertOk();
        Notification::assertNothingSent();
    }

    #[Test]
    public function it_should_preserve_the_registered_account_when_mail_delivery_fails(): void
    {
        $this->mock(RecaptchaService::class)->shouldReceive('verify')->andReturn(true);
        Notification::shouldReceive('send')->once()->andThrow(new \RuntimeException('Mail unavailable'));
        $this->postJson('/register', [
            'name' => '會員', 'email' => 'member@example.test',
            'password' => 'password123', 'password_confirmation' => 'password123',
            'recaptcha_token' => 'test-token',
        ])->assertSuccessful();
        $user = User::firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertFalse($user->hasVerifiedEmail());
        $this->getJson('/api/items')->assertForbidden();
    }

    #[Test]
    public function it_should_ignore_external_login_destinations(): void
    {
        $this->mock(RecaptchaService::class)->shouldReceive('verify')->andReturn(true);
        $user = User::factory()->create(['password' => 'password123']);
        $this->withSession(['url.intended' => 'https://example.invalid/email/verify/1/abc?signature=test'])
            ->postJson('/login', [
                'email' => $user->email, 'password' => 'password123', 'recaptcha_token' => 'test-token',
            ])
            ->assertOk()->assertJsonPath('data.verification_redirect', null);
    }

    #[Test]
    public function it_should_remove_access_when_an_unverified_account_logs_out(): void
    {
        $user = User::factory()->unverified()->create();
        $this->actingAs($user)->getJson('/api/user')->assertOk();
        $this->postJson('/logout')->assertOk();
        $this->assertGuest('web');
        // HTTP 測試共用容器；清除上一個 API 請求的 guard 快取以模擬下一個獨立請求。
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/user')->assertUnauthorized();
        $this->getJson('/api/items')->assertUnauthorized();
    }

    private function link(User $user): string
    {
        return URL::temporarySignedRoute('verification.verify', now()->addHour(), [
            'id' => $user->id, 'hash' => sha1($user->email),
        ]);
    }
}
