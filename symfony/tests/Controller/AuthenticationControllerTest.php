<?php

namespace App\Tests\Controller;

use App\Entity\DashboardUser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class AuthenticationControllerTest extends WebTestCase
{
    public function testSessionEndpointIsPublicAndProvidesCsrfToken(): void
    {
        $client = static::createClient();
        $client->request('GET', '/api/session');

        self::assertResponseIsSuccessful();
        $response = json_decode($client->getResponse()->getContent(), true);
        self::assertFalse($response['authenticated']);
        self::assertNotEmpty($response['csrfToken']);
    }

    public function testApiEndpointsRequireAnAuthenticatedSession(): void
    {
        $client = static::createClient();
        $client->request('GET', '/api/thermor');

        self::assertResponseStatusCodeSame(401);

        $client->request('POST', '/api/recipes', server: ['CONTENT_TYPE' => 'application/json'], content: '{}');

        self::assertResponseStatusCodeSame(401);
    }

    public function testValidCredentialsEstablishAnAuthenticatedSession(): void
    {
        $client = static::createClient();
        $this->persistUserWithPassword('phpunit-login-test', 'correct-password');

        $client->request(
            'POST',
            '/api/login',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['username' => 'phpunit-login-test', 'password' => 'correct-password'], JSON_THROW_ON_ERROR),
        );

        self::assertResponseIsSuccessful();
        self::assertTrue(json_decode($client->getResponse()->getContent(), true)['authenticated']);

        $client->request('GET', '/api/session');

        self::assertResponseIsSuccessful();
        self::assertTrue(json_decode($client->getResponse()->getContent(), true)['authenticated']);
    }

    private function persistUserWithPassword(string $username, string $password): void
    {
        $entityManager = static::getContainer()->get('doctrine')->getManager();
        $repository = $entityManager->getRepository(DashboardUser::class);
        $user = $repository->findOneBy(['username' => $username]) ?? new DashboardUser($username);
        $user->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, $password));

        $entityManager->persist($user);
        $entityManager->flush();
    }
}
