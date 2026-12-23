<?php

namespace JustBetter\InstagramFeed;

use JustBetter\InstagramFeed\Exceptions\HttpException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class SimpleClient
{

    public static function get($url)
    {
        return static::send($url, fn () => Http::accept('application/json')->get($url));
    }

    public static function post($url, $options)
    {
        return static::send($url, fn () => Http::accept('application/json')->asForm()->post($url, $options));
    }

    /**
     * @param  callable(): Response  $request
     */
    protected static function send(string $url, callable $request)
    {
        try {
            $response = $request();
        } catch (ConnectionException $e) {
            // The original message holds the full URL, including tokens and secrets.
            throw HttpException::new($url, 0, $e->getMessage(), null);
        }

        if($response->failed()) {
            $message = $response->json('error_message') ?? $response->json('error.message') ?? 'unknown error';
            throw HttpException::new($url, $response->status(), $message, $response->json());
        }

        return $response->json();
    }
}
