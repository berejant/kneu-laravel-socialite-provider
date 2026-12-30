<?php

namespace SocialiteProviders\Kneu;

use GuzzleHttp\RequestOptions;
use Illuminate\Http\RedirectResponse;
use SocialiteProviders\Manager\OAuth2\AbstractProvider;
use SocialiteProviders\Manager\OAuth2\User;

/**
 * OAuth 2.0 provider of auth.kneu.edu.ua.
 */
class Provider extends AbstractProvider
{
    /**
     * Unique Provider Identifier.
     */
    public const IDENTIFIER = 'KNEU';

    private const BASE_URL = 'https://auth.kneu.edu.ua';

    /**
     * auth.kneu.edu.ua supports PKCE with the S256 method.
     *
     * @var bool
     */
    protected $usesPKCE = true;

    /**
     * {@inheritdoc}
     */
    protected function getAuthUrl($state)
    {
        return $this->buildAuthUrlFromBase(self::BASE_URL.'/oauth', $state);
    }

    /**
     * {@inheritdoc}
     */
    protected function getTokenUrl()
    {
        return self::BASE_URL.'/oauth/token';
    }

    /**
     * The code verifier is kept in the session, which a stateless request does not have.
     *
     * {@inheritdoc}
     */
    protected function usesPKCE()
    {
        return parent::usesPKCE() && ! $this->isStateless();
    }

    /**
     * {@inheritdoc}
     */
    protected function getUserByToken($token)
    {
        $response = $this->getHttpClient()->get(self::BASE_URL.'/api/user/me', [
            RequestOptions::HEADERS => [
                'Accept' => 'application/json',
                'Authorization' => 'Bearer '.$token,
            ],
        ]);

        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * {@inheritdoc}
     */
    protected function mapUserToObject(array $user)
    {
        // The server sends these fields only for a student or a teacher.
        $gender = $user['gender'] ?? null;

        return (new User)->setRaw($user)->map([
            'id' => $user['id'],
            'email' => $user['email'],
            'name' => $user['name'],
            'last_name' => $user['last_name'],
            'first_name' => $user['first_name'],
            'middle_name' => $user['middle_name'],
            'type' => $user['type'],
            'student_id' => $user['student_id'] ?? null,
            'group_id' => $user['group_id'] ?? null,
            'gender' => $gender,
            'sex' => $gender, // the name of this attribute before 3.0
            'teacher_id' => $user['teacher_id'] ?? null,
            'department_id' => $user['department_id'] ?? null,
        ]);
    }

    /**
     * Redirect the user to auth.kneu.edu.ua to log out there and come back to the given URL or path.
     *
     * The server returns the user only to a domain registered for the application.
     */
    public function logoutRedirect(string $redirectUri = '/'): RedirectResponse
    {
        return new RedirectResponse(self::BASE_URL.'/oauth/logout?'.http_build_query([
            'client_id' => $this->clientId,
            'redirect_uri' => url($redirectUri),
        ], '', '&', $this->encodingType));
    }
}
