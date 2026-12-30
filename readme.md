# KNEU Laravel Socialite

[![Tests](https://github.com/berejant/kneu-laravel-socialite-provider/actions/workflows/tests.yml/badge.svg)](https://github.com/berejant/kneu-laravel-socialite-provider/actions/workflows/tests.yml)

Login through [auth.kneu.edu.ua](https://auth.kneu.edu.ua) for Laravel: a KNEU provider for
[Laravel Socialite](https://laravel.com/docs/socialite), built on [Socialite Providers](https://socialiteproviders.com/).

## Requirements

* PHP 8.3 or newer
* Laravel 12 or 13 (on PHP 8.6 only Laravel 13)

## Installation

### 1. Register the application

Ask the administrators of auth.kneu.edu.ua to register your application. You get a `client_id` and a `client_secret`.
Tell them every domain of the application: the server returns users only to the registered ones, both after login
and after logout.

### 2. Install the package

    composer require kneu/laravel-socialite-provider

The service provider of `socialiteproviders/manager` is discovered by Laravel automatically.

### 3. Add the event listener

In the `boot()` method of `app/Providers/AppServiceProvider.php`:

```php
use Illuminate\Support\Facades\Event;
use SocialiteProviders\Kneu\KneuExtendSocialite;
use SocialiteProviders\Manager\SocialiteWasCalled;

public function boot(): void
{
    Event::listen(SocialiteWasCalled::class, [KneuExtendSocialite::class, 'handle']);
}
```

### 4. Add the configuration to `config/services.php`

```php
'kneu' => [
    'client_id' => env('KNEU_KEY'),
    'client_secret' => env('KNEU_SECRET'),
    'redirect' => env('KNEU_REDIRECT_URI'),
],
```

### 5. Set the environment variables in `.env`

```
KNEU_KEY=your_application_id
KNEU_SECRET=your_secret
KNEU_REDIRECT_URI=https://example.com/login/complete
```

## Usage

You need three routes: one sends the user to KNEU, one receives the user back, and one logs out.

```php
use App\Http\Controllers\Auth\LoginController;

Route::get('/login', [LoginController::class, 'login'])->middleware('guest')->name('login');
Route::get('/login/complete', [LoginController::class, 'loginComplete'])->middleware('guest');
Route::post('/logout', [LoginController::class, 'logout'])->middleware('auth');
```

This example keeps the KNEU user id in a unique `kneu_id` column of the `users` table:

```php
<?php

namespace App\Http\Controllers\Auth;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;

class LoginController
{
    public function login(): RedirectResponse
    {
        return Socialite::driver('kneu')->redirect();
    }

    public function loginComplete(Request $request): RedirectResponse
    {
        try {
            $kneuUser = Socialite::driver('kneu')->user();
        } catch (InvalidStateException) {
            // the session has expired, or the page was opened again: start over
            return redirect()->route('login');
        }

        $user = User::query()->firstOrNew(['kneu_id' => $kneuUser->getId()]);
        $user->forceFill([
            'name' => $kneuUser->getName(),
            'email' => $kneuUser->getEmail(),
        ])->save();

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->intended('/');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // log out of auth.kneu.edu.ua too, then come back to the main page
        return Socialite::driver('kneu')->logoutRedirect('/');
    }
}
```

`logoutRedirect()` takes a path or a full URL.

### User details

| Attribute | Value |
|---|---|
| `id` | id of the account in auth.kneu.edu.ua |
| `email` | login of the account |
| `name` | last, first and middle name |
| `last_name`, `first_name`, `middle_name` | parts of the name; `middle_name` may be empty |
| `type` | `student`, `teacher` or `simple` |
| `student_id`, `group_id` | only for a student, otherwise `null` |
| `gender` | `male` or `female`, only for a student, otherwise `null` |
| `sex` | the same as `gender`, kept for compatibility |
| `teacher_id`, `department_id` | only for a teacher, otherwise `null` |
| `token`, `expiresIn` | access token for the API of auth.kneu.edu.ua, and its lifetime in seconds |

`refreshToken` is always `null`: the server does not give refresh tokens to these applications.
The `student_id` and `teacher_id` may be `null` for a student or a teacher whose record is missing.

### Errors

* `Laravel\Socialite\Two\InvalidStateException`: the `state` does not match the session.
* `GuzzleHttp\Exception\ClientException`: the server rejected the code, the credentials or the token. The body of the
  response has `error` and `error_description`.

### PKCE and stateless mode

PKCE (`S256`) is on by default. The verifier is kept in the session, so `stateless()` turns PKCE off together with
the `state` check. Use `stateless()` only where there is no session.

## Upgrading from 2.x to 3.0

* PHP 8.3 and Laravel 12 are the minimum.
* `gender` is new. `sex` now has the same value: it was always `null`, because the server names the field `gender`.
* PKCE is on by default.
* `getAccessToken()` is removed; use `getAccessTokenResponse()`.
* The classes moved to `src/`. Their names are the same.

## Development

    composer install
    composer test

The tests send no requests to auth.kneu.edu.ua. Their responses copy the contract of the `kneu-auth` project
(`CurrentUserProfile`, `TokenController`), so when it changes there, update `tests/ProviderTest.php` here.

GitHub Actions runs the tests for each push to `master` and each pull request, on every supported pair of PHP and
Laravel versions, and with the lowest allowed versions of the packages.
