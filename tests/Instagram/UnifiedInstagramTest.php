<?php

namespace JustBetter\InstagramFeed\Tests\Instagram;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use JustBetter\InstagramFeed\AccessToken;
use JustBetter\InstagramFeed\Exceptions\HttpException;
use JustBetter\InstagramFeed\Instagram;
use JustBetter\InstagramFeed\Profile;
use JustBetter\InstagramFeed\SimpleClient;
use JustBetter\InstagramFeed\Tests\FakesInstagramCalls;
use JustBetter\InstagramFeed\Tests\TestCase;
use JustBetter\InstagramFeed\UnifiedInstagram;
use PHPUnit\Framework\Attributes\Test;

class UnifiedInstagramTest extends TestCase
{
    use FakesInstagramCalls;

    public function setUp(): void
    {
        parent::setUp();

        config([
            'instagram-feed.login' => 'unified',
            'instagram-feed.config_id' => 'TEST_CONFIG_ID',
            'instagram-feed.success_redirect_to' => 'success',
            'instagram-feed.failure_redirect_to' => 'failure',
        ]);
    }

    #[Test]
    public function the_login_config_decides_which_client_is_used()
    {
        $this->assertInstanceOf(UnifiedInstagram::class, app(Instagram::class));

        config(['instagram-feed.login' => 'instagram']);
        $this->assertSame(Instagram::class, get_class(app(Instagram::class)));

        config(['instagram-feed' => ['client_id' => 'a', 'client_secret' => 'b', 'auth_callback_route' => 'c']]);
        $this->assertSame(Instagram::class, get_class(app(Instagram::class)));
    }

    #[Test]
    public function an_unknown_login_is_rejected()
    {
        config(['instagram-feed.login' => 'facebook']);

        $this->expectException(InvalidArgumentException::class);

        app(Instagram::class);
    }

    #[Test]
    public function the_auth_url_opens_the_login_configuration()
    {
        $profile = Profile::create(['username' => 'example']);

        [$url, $query] = explode('?', $profile->getInstagramAuthUrl());
        parse_str($query, $parameters);

        $this->assertSame('https://www.facebook.com/v27.0/dialog/oauth', $url);
        $this->assertSame([
            'client_id' => 'TEST_CLIENT_ID',
            'config_id' => 'TEST_CONFIG_ID',
            'redirect_uri' => 'http://test.test/instagram',
            'response_type' => 'code',
            'prompt' => 'login',
            'state' => $profile->fresh()->identity_token,
        ], $parameters);
    }

    #[Test]
    public function the_auth_url_requires_a_config_id()
    {
        config(['instagram-feed.config_id' => null]);

        $this->expectException(InvalidArgumentException::class);

        Profile::create(['username' => 'example'])->getInstagramAuthUrl();
    }

    #[Test]
    public function the_callback_stores_the_token_of_the_account_that_matches_the_profile()
    {
        $long_token = str_repeat('x', 400);
        Http::fake([
            'graph.facebook.com/v27.0/oauth/access_token*' => Http::response(['access_token' => $long_token]),
            'graph.facebook.com/v27.0/me/assigned_instagram_accounts*' => Http::response(['data' => [
                ['id' => '1', 'username' => 'other'],
                ['id' => '2', 'username' => 'example'],
            ]]),
        ]);

        $profile = $this->profileInLogin('@Example');

        $this->get('instagram?code=TEST_CODE&state=STATE')->assertRedirect('success');

        $token = $profile->fresh()->latestToken();
        $this->assertSame($long_token, $token->access_code);
        $this->assertSame('2', $token->user_id);
        $this->assertSame('example', $token->username);

        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && str_contains($request->url(), '/oauth/access_token')
            && $request->data() === [
                'client_id' => 'TEST_CLIENT_ID',
                'client_secret' => 'TEST_CLIENT_SECRET',
                'redirect_uri' => 'http://test.test/instagram',
                'code' => 'TEST_CODE',
            ]);
        Http::assertSentCount(2);
    }

    #[Test]
    public function the_callback_fails_when_the_account_of_the_profile_was_not_shared()
    {
        Http::fake([
            '*/oauth/access_token*' => Http::response(['access_token' => 'TOKEN']),
            '*/me/assigned_instagram_accounts*' => Http::response(['data' => [['id' => '1', 'username' => 'other']]]),
        ]);

        $profile = $this->profileInLogin('example');

        $this->get('instagram?code=TEST_CODE&state=STATE')->assertRedirect('failure');

        $this->assertFalse($profile->fresh()->hasInstagramAccess());
    }

    #[Test]
    public function the_callback_fails_when_the_response_has_no_access_token()
    {
        Http::fake(['*' => Http::response('<html>')]);

        $profile = $this->profileInLogin('example');

        $this->get('instagram?code=TEST_CODE&state=STATE')->assertRedirect('failure');

        $this->assertFalse($profile->fresh()->hasInstagramAccess());
        Http::assertSentCount(1);
    }

    #[Test]
    public function a_cancelled_login_does_not_request_a_token()
    {
        Http::fake();
        $this->profileInLogin('example');

        $this->get('instagram?error=access_denied&state=STATE')->assertRedirect('failure');

        Http::assertNothingSent();
    }

    #[Test]
    public function a_warning_is_logged_only_when_the_token_expires()
    {
        $this->travelTo('2026-01-01');
        Log::spy();
        Http::fake([
            '*/oauth/access_token*' => Http::sequence()
                ->push(['access_token' => 'TOKEN'])
                ->push(['access_token' => 'TOKEN', 'expires_in' => 86400]),
            '*/me/assigned_instagram_accounts*' => Http::response(['data' => [['id' => '1', 'username' => 'example']]]),
        ]);

        $profile = $this->profileInLogin('example');
        $this->get('instagram?code=TEST_CODE&state=STATE')->assertRedirect('success');
        Log::shouldNotHaveReceived('warning');

        $profile->fresh()->update(['identity_token' => 'STATE']);
        $this->get('instagram?code=TEST_CODE&state=STATE')->assertRedirect('success');
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message) => str_contains($message, '2026-01-02'));
    }

    #[Test]
    public function the_feed_is_fetched_from_the_facebook_graph_api()
    {
        $profile = $this->connectedProfile();
        Http::fake([
            '*/FAKE_USER_ID/media*' => Http::response($this->exampleMediaResponse()),
            '*/FAKE_USER_ID?*' => Http::response(['id' => 'FAKE_USER_ID', 'media_count' => 4, 'username' => 'example']),
        ]);

        $this->assertCount(4, $profile->refreshFeed());

        $this->assertEquals(4, $profile->fresh()->media_count);
        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://graph.facebook.com/v27.0/FAKE_USER_ID/media?')
            && $request->data()['fields'] === Instagram::MEDIA_FIELDS
            && $request->data()['access_token'] === 'VALID_LONG_LIVED_TOKEN');
    }

    #[Test]
    public function an_invalid_token_is_deleted_and_other_errors_keep_it()
    {
        $profile = $this->connectedProfile();
        Http::fakeSequence()
            ->push(['error' => ['message' => 'Rate limit', 'type' => 'OAuthException', 'code' => 4]], 400)
            ->push(['error' => ['message' => 'Invalid token', 'type' => 'OAuthException', 'code' => 190]], 400);

        Artisan::call('instagram-feed:refresh');
        $this->assertTrue($profile->fresh()->hasInstagramAccess());

        Artisan::call('instagram-feed:refresh');
        $this->assertFalse($profile->fresh()->hasInstagramAccess());
    }

    #[Test]
    public function refreshing_tokens_keeps_the_token_without_a_request()
    {
        Http::fake();
        $profile = $this->connectedProfile();

        Artisan::call('instagram-feed:refresh-tokens');

        $this->assertSame('VALID_LONG_LIVED_TOKEN', $profile->fresh()->accessToken());
        Http::assertNothingSent();
    }

    #[Test]
    public function errors_show_the_graph_message_without_secrets()
    {
        Http::fake(['*' => Http::response(['error' => ['message' => 'Bad request']], 400)]);

        try {
            SimpleClient::get('https://test.test/?client_id=ID&client_secret=SECRET&code=CODE&access_token=TOKEN');
            $this->fail('Expected an HttpException');
        } catch (HttpException $e) {
            $this->assertSame('Http request to https://test.test/?client_id=ID&client_secret=[redacted]&code=[redacted]&access_token=[redacted] failed with a status of 400 and error message: Bad request', $e->getMessage());
        }
    }

    #[Test]
    public function connection_errors_do_not_expose_secrets()
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 28 for https://test.test/?access_token=TOKEN'));

        try {
            SimpleClient::get('https://test.test/?access_token=TOKEN');
            $this->fail('Expected an HttpException');
        } catch (HttpException $e) {
            $this->assertStringNotContainsString('=TOKEN', $e->getMessage());
            $this->assertStringContainsString('cURL error 28', $e->getMessage());
        }
    }

    #[Test]
    public function existing_installations_can_change_the_access_code_to_text()
    {
        Schema::table('justbetter_instagram_feed_tokens', fn ($table) => $table->string('access_code')->change());
        $this->assertSame('varchar', Schema::getColumnType('justbetter_instagram_feed_tokens', 'access_code'));

        (include __DIR__.'/../../database/migrations/change_instagram_feed_access_code_to_text.php.stub')->up();

        $this->assertSame('text', Schema::getColumnType('justbetter_instagram_feed_tokens', 'access_code'));
    }

    protected function profileInLogin(string $username): Profile
    {
        return Profile::create(['username' => $username, 'identity_token' => 'STATE']);
    }

    protected function connectedProfile(): Profile
    {
        $profile = Profile::create(['username' => 'example']);
        AccessToken::createFromResponseArray($profile, $this->validUserWithToken());

        return $profile;
    }
}
