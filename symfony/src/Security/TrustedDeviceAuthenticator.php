<?php

namespace App\Security;

use App\Service\TrustedDeviceService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

class TrustedDeviceAuthenticator extends AbstractAuthenticator
{
    public function __construct(
        private readonly TrustedDeviceService $trustedDevices,
        private readonly TokenStorageInterface $tokenStorage,
    ) {
    }

    public function supports(Request $request): ?bool
    {
        if ($this->tokenStorage->getToken()?->getUser() !== null) {
            return false;
        }

        if ($request->getPathInfo() === '/api/login') {
            return false;
        }

        return $request->cookies->has(TrustedDeviceService::COOKIE_NAME);
    }

    public function authenticate(Request $request): Passport
    {
        $rawToken = (string) $request->cookies->get(TrustedDeviceService::COOKIE_NAME, '');
        $device = $this->trustedDevices->authenticateToken($rawToken);
        if ($device === null) {
            throw new CustomUserMessageAuthenticationException('Invalid trusted device token.');
        }

        return new SelfValidatingPassport(new UserBadge($device['username']));
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        // Let the request continue anonymously so pages render the login form and APIs return 401.
        return null;
    }
}
