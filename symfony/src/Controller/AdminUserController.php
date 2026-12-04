<?php

namespace App\Controller;

use App\Entity\DashboardUser;
use App\Repository\DashboardUserRepository;
use App\Service\TrustedDeviceService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class AdminUserController extends AbstractController
{
    private const MAX_USERNAME_LENGTH = 180;

    public function __construct(
        private readonly DashboardUserRepository $users,
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly TrustedDeviceService $trustedDevices,
    ) {
    }

    #[Route('/ornithorynque/users', name: 'admin_users', methods: ['GET'])]
    public function index(Request $request): Response
    {
        if (!$this->getUser()) {
            return $this->render('dashboard/login.html.twig');
        }

        $this->denyAccessUnlessGranted('ROLE_ADMIN');

        $currentUsername = $this->getUser()->getUserIdentifier();
        $users = [];
        foreach ($this->users->findAllOrderedByUsername() as $user) {
            $users[] = [
                'id' => $user->getId(),
                'username' => $user->getUserIdentifier(),
                'roles' => $user->getRoles(),
                'isSelf' => $user->getUserIdentifier() === $currentUsername,
            ];
        }

        return $this->render('dashboard/admin_users.html.twig', [
            'users' => $users,
            'message' => (string) $request->query->get('message', ''),
            'error' => (string) $request->query->get('error', ''),
        ]);
    }

    #[Route('/ornithorynque/users', name: 'admin_users_action', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    #[IsCsrfTokenValid('admin_users', tokenKey: '_csrf_token')]
    public function action(Request $request): Response
    {
        $action = (string) $request->request->get('action', '');

        return match ($action) {
            'create' => $this->create($request),
            'password' => $this->changePassword($request),
            'delete' => $this->delete($request),
            default => $this->redirectWith('error', 'Action inconnue.'),
        };
    }

    private function create(Request $request): Response
    {
        $username = trim((string) $request->request->get('username', ''));
        $password = (string) $request->request->get('password', '');
        $confirmation = (string) $request->request->get('confirmation', '');
        $isAdmin = $request->request->has('admin');

        if ($username === '' || mb_strlen($username) > self::MAX_USERNAME_LENGTH) {
            return $this->redirectWith('error', sprintf(
                'Nom d’utilisateur invalide (1 à %d caractères).',
                self::MAX_USERNAME_LENGTH,
            ));
        }

        if ($this->users->findOneBy(['username' => $username]) !== null) {
            return $this->redirectWith('error', sprintf('L’utilisateur « %s » existe déjà.', $username));
        }

        $passwordError = $this->validatePassword($password, $confirmation);
        if ($passwordError !== null) {
            return $this->redirectWith('error', $passwordError);
        }

        $user = new DashboardUser($username);
        // ROLE_VIEWER est toujours ajouté par DashboardUser::getRoles().
        $user->setRoles($isAdmin ? ['ROLE_ADMIN'] : []);
        $user->setPassword($this->passwordHasher->hashPassword($user, $password));
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $this->redirectWith('message', sprintf('Utilisateur « %s » créé.', $username));
    }

    private function changePassword(Request $request): Response
    {
        $user = $this->findUser($request);
        if ($user === null) {
            return $this->redirectWith('error', 'Utilisateur introuvable.');
        }

        $password = (string) $request->request->get('password', '');
        $confirmation = (string) $request->request->get('confirmation', '');
        $passwordError = $this->validatePassword($password, $confirmation);
        if ($passwordError !== null) {
            return $this->redirectWith('error', $passwordError);
        }

        $user->setPassword($this->passwordHasher->hashPassword($user, $password));
        $this->entityManager->flush();

        return $this->redirectWith('message', sprintf('Mot de passe de « %s » modifié.', $user->getUserIdentifier()));
    }

    private function delete(Request $request): Response
    {
        $user = $this->findUser($request);
        if ($user === null) {
            return $this->redirectWith('error', 'Utilisateur introuvable.');
        }

        $username = $user->getUserIdentifier();
        if ($username === $this->getUser()->getUserIdentifier()) {
            return $this->redirectWith('error', 'Vous ne pouvez pas supprimer votre propre compte.');
        }

        if (in_array('ROLE_ADMIN', $user->getRoles(), true) && $this->countAdmins() <= 1) {
            return $this->redirectWith('error', 'Impossible de supprimer le dernier administrateur.');
        }

        foreach ($this->trustedDevices->list() as $device) {
            if ($device['username'] === $username) {
                $this->trustedDevices->revoke($device['id']);
            }
        }

        $this->entityManager->remove($user);
        $this->entityManager->flush();

        return $this->redirectWith('message', sprintf(
            'Utilisateur « %s » supprimé (appareils de confiance révoqués, conversations de chat supprimées).',
            $username,
        ));
    }

    private function findUser(Request $request): ?DashboardUser
    {
        $id = (int) $request->request->get('id', 0);

        return $id > 0 ? $this->users->find($id) : null;
    }

    private function validatePassword(string $password, string $confirmation): ?string
    {
        if ($password === '') {
            return 'Le mot de passe ne peut pas être vide.';
        }

        if (!hash_equals($password, $confirmation)) {
            return 'Les mots de passe ne correspondent pas.';
        }

        return null;
    }

    private function countAdmins(): int
    {
        $count = 0;
        foreach ($this->users->findAllOrderedByUsername() as $user) {
            if (in_array('ROLE_ADMIN', $user->getRoles(), true)) {
                ++$count;
            }
        }

        return $count;
    }

    private function redirectWith(string $type, string $text): Response
    {
        return $this->redirectToRoute('admin_users', [$type => $text]);
    }
}
