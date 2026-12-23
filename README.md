# JustBetter - Laravel Instagram Feed

## Installation

```bash
composer require justbetter/laravel-instagram-feed
```

## Fork of Dymantic module

This repository is a fork of the original Dymantic Laravel Instagram Feed module, created to ensure continued functionality according to the new standards. 

For more information, please refer to the original repository: [Dymantic - Laravel Instagram Feed](https://github.com/dymantic/laravel-instagram-feed)

## Choosing a login

Meta offers two ways to connect an Instagram business or creator account. Look in the App Dashboard under **Use cases > Customize** to see which one your app has, and set `login` in `config/instagram-feed.php`:

| `login` | Setup in the App Dashboard | `client_id` and `client_secret` |
|---|---|---|
| `instagram` (default) | API setup with Instagram login | Instagram app ID and secret |
| `unified` | API setup with Unified login | Meta app ID and secret |

### Unified login

1. Make sure the app is owned by a business portfolio.
2. Create a configuration under **API setup with Unified login** with the `instagram_basic` permission and, if you can choose, a token that does not expire. Tokens of this login cannot be refreshed, so an expiring token means connecting the account again. The package logs a warning with the expiry date when that is the case.
3. Set `{APP_URL}/instagram/auth/callback` as the redirect URL of the configuration.
4. Set `login` to `unified` and `config_id` to the ID of the configuration.

The username of the profile must be the username of the Instagram account: it selects the account when several are shared during the login.

### Switching an existing installation

Connect every account again after changing `login`: tokens of one login do not work with the other. A token that Meta rejects as invalid is deleted, which leaves the feed empty until the account is connected again.

## Upgrading to 2.1

The access token column is now a `text` column, because tokens of the unified login can be longer than 255 characters. Existing installations that switch to the unified login need the new migration:

```bash
php artisan vendor:publish --provider="JustBetter\InstagramFeed\InstagramFeedServiceProvider" --tag=migrations
php artisan migrate
```
