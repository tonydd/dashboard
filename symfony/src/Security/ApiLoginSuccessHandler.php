<?php

namespace App\Security;

use App\Service\TrustedDeviceService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationSuccessHandlerInterface;

class ApiLoginSuccessHandler implements AuthenticationSuccessHandlerInterface
{
    public function __construct(
        private readonly TrustedDeviceService $trustedDevices,
    ) {
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token): ?Response
    {
        $payload = json_decode($request->getContent(), true);
        $trustDevice = is_array($payload) && ($payload['trustDevice'] ?? false) === true;

        $response = new JsonResponse([
            'authenticated' => true,
            'trustedDevice' => $trustDevice,
        ]);

        if ($trustDevice) {
            $deviceName = is_string($payload['deviceName'] ?? null) ? $payload['deviceName'] : null;
            $registered = $this->trustedDevices->register(
                $token->getUserIdentifier(),
                $deviceName,
                $request->headers->get('User-Agent'),
            );
            $response->headers->setCookie($this->trustedDevices->createCookie($registered['token']));
        }

        return $response;
    }
}
