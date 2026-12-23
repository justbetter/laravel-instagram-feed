<?php

namespace JustBetter\InstagramFeed;

use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use JustBetter\InstagramFeed\Exceptions\AccessTokenRequestException;
use JustBetter\InstagramFeed\Exceptions\AccountNotSharedException;

class UnifiedInstagram extends Instagram
{
    const API_VERSION = 'v27.0';
    const AUTHORIZE_URL = 'https://www.facebook.com/'.self::API_VERSION.'/dialog/oauth';
    const REQUEST_ACCESS_TOKEN_URL = 'https://graph.facebook.com/'.self::API_VERSION.'/oauth/access_token';
    const ASSIGNED_ACCOUNTS_URL = 'https://graph.facebook.com/'.self::API_VERSION.'/me/assigned_instagram_accounts';
    const GRAPH_USER_INFO_FORMAT = 'https://graph.facebook.com/'.self::API_VERSION.'/%s?fields=id,media_count,username&access_token=%s';
    const MEDIA_URL_FORMAT = 'https://graph.facebook.com/'.self::API_VERSION.'/%s/media?fields=%s&limit=%s&access_token=%s';
    const INVALID_TOKEN_CODE = 190;

    protected $config_id;

    public function __construct($config)
    {
        parent::__construct($config);

        $this->config_id = $config['config_id'] ?? null;
    }

    public function authUrlForProfile($profile)
    {
        if (!$this->config_id) {
            throw new InvalidArgumentException('Set instagram-feed.config_id to use the unified login.');
        }

        return static::AUTHORIZE_URL.'?'.http_build_query([
            'client_id' => $this->client_id,
            'config_id' => $this->config_id,
            'redirect_uri' => $this->redirectUriForProfile($profile->id),
            'response_type' => 'code',
            // Without this a visitor who is logged in to Facebook never gets to choose the Instagram login.
            'prompt' => 'login',
            'state' => $profile->identity_token,
        ]);
    }

    public function requestTokenForProfile($profile, $auth_request)
    {
        $token = SimpleClient::get(static::REQUEST_ACCESS_TOKEN_URL.'?'.http_build_query([
            'client_id' => $this->client_id,
            'client_secret' => $this->client_secret,
            'redirect_uri' => $this->redirectUriForProfile($profile->id),
            'code' => $auth_request->get('code'),
        ]));

        if (empty($token['access_token'])) {
            throw new AccessTokenRequestException('The response of Meta does not contain an access token');
        }

        if (!empty($token['expires_in'])) {
            Log::warning(sprintf(
                'The Instagram token of "%s" expires on %s and cannot be refreshed. Connect the account again before that date, or choose a token that does not expire in the login configuration.',
                $profile->username, now()->addSeconds((int) $token['expires_in'])->toDateString()
            ));
        }

        return array_merge($token, ['username' => $profile->username]);
    }

    /**
     * The token belongs to a system user that can access every shared account,
     * so a new token is matched to an account by the username of the profile.
     */
    public function fetchUserDetails($access_token)
    {
        if ($access_token instanceof AccessToken) {
            return SimpleClient::get(sprintf(static::GRAPH_USER_INFO_FORMAT, $access_token->user_id, urlencode($access_token->access_code)));
        }

        $response = SimpleClient::get(static::ASSIGNED_ACCOUNTS_URL.'?'.http_build_query([
            'fields' => 'id,username',
            'limit' => 100,
            'access_token' => $access_token['access_token'],
        ]));

        $accounts = collect($response['data'] ?? []);
        $username = $this->normalizeUsername($access_token['username']);
        $account = $accounts->first(fn ($account) => $this->normalizeUsername($account['username'] ?? '') === $username);

        if (!$account) {
            throw AccountNotSharedException::new($username, $accounts->pluck('username')->filter()->all());
        }

        return ['id' => $account['id'], 'username' => $account['username']];
    }

    public function exchangeToken($short_token)
    {
        return $short_token;
    }

    /**
     * These tokens cannot be refreshed: they do not expire, unless the login configuration says so.
     */
    public function refreshToken($token)
    {
        return ['access_token' => $token];
    }

    protected function isBadTokenResponse($response): bool
    {
        return ($response['error']['code'] ?? null) === static::INVALID_TOKEN_CODE;
    }

    protected function normalizeUsername(string $username): string
    {
        return strtolower(ltrim(trim($username), '@'));
    }
}
