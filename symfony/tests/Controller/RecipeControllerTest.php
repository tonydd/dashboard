<?php

namespace App\Tests\Controller;

use App\Entity\DashboardUser;
use App\Entity\Recipe;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class RecipeControllerTest extends WebTestCase
{
    public function testViewerCanListRecipesAndUnknownRecipeReturnsNotFound(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistViewer());

        $client->request('GET', '/api/recipes');

        self::assertResponseIsSuccessful();
        self::assertIsArray(json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR));

        $client->request('GET', '/api/recipe/2147483647');

        self::assertResponseStatusCodeSame(404);
    }

    public function testApiMutationRequiresAnAdminRole(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistViewer());
        $client->request('GET', '/api/session');
        $csrfToken = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['csrfToken'];

        $client->request(
            'POST',
            '/api/recipes',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X-CSRF-TOKEN' => $csrfToken],
            content: '{"name":"Test recipe","recipeIngredients":[],"recipeSteps":[],"tags":[]}',
        );

        self::assertResponseStatusCodeSame(403);
    }

    public function testAdminCanCreateReadAndDeleteARecipe(): void
    {
        $client = static::createClient();
        $client->loginUser($this->persistAdmin());
        $client->request('GET', '/api/session');
        $csrfToken = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['csrfToken'];
        $name = 'PHPUnit recipe ' . bin2hex(random_bytes(6));

        $client->request(
            'POST',
            '/api/recipes',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $csrfToken],
            content: json_encode([
                'id' => null,
                'description' => 'Created by the API test.',
                'name' => $name,
                'recipeIngredients' => [],
                'recipeSteps' => [],
                'tags' => [],
            ], JSON_THROW_ON_ERROR),
        );

        self::assertResponseIsSuccessful();
        self::assertTrue(json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['success']);

        $entityManager = static::getContainer()->get('doctrine')->getManager();
        $recipeRepository = $entityManager->getRepository(Recipe::class);
        $recipe = $recipeRepository->findOneBy(['name' => $name]);
        self::assertNotNull($recipe);
        $recipeId = $recipe->getId();

        $client->request('GET', '/api/recipe/' . $recipeId);
        self::assertResponseIsSuccessful();
        self::assertSame($name, json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['name']);

        $client->request(
            'DELETE',
            '/api/recipe/' . $recipeId,
            server: ['HTTP_X_CSRF_TOKEN' => $csrfToken],
        );

        self::assertResponseIsSuccessful();
        $entityManager = static::getContainer()->get('doctrine')->getManager();
        self::assertNull($entityManager->getRepository(Recipe::class)->find($recipeId));
    }

    private function persistViewer(): DashboardUser
    {
        $entityManager = static::getContainer()->get('doctrine')->getManager();
        $repository = $entityManager->getRepository(DashboardUser::class);
        $user = $repository->findOneBy(['username' => 'recipe-api-viewer']) ?? new DashboardUser('recipe-api-viewer');

        $entityManager->persist($user);
        $entityManager->flush();

        return $user;
    }

    private function persistAdmin(): DashboardUser
    {
        $entityManager = static::getContainer()->get('doctrine')->getManager();
        $repository = $entityManager->getRepository(DashboardUser::class);
        $user = $repository->findOneBy(['username' => 'recipe-api-admin']) ?? new DashboardUser('recipe-api-admin');
        $user->setRoles(['ROLE_ADMIN']);

        $entityManager->persist($user);
        $entityManager->flush();

        return $user;
    }
}
