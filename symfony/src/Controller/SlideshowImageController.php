<?php

namespace App\Controller;

use App\Service\SlideshowImageService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/slideshow/image', name: 'api_slideshow_image', methods: ['GET'])]
class SlideshowImageController extends AbstractController
{
    public function __invoke(SlideshowImageService $images): Response
    {
        $image = $images->get();
        if ($image === null) {
            throw $this->createNotFoundException('No slideshow image is available.');
        }

        return new Response($image['data'], Response::HTTP_OK, [
            'Content-Type' => $image['mimeType'],
            // The page URL carries a daily query parameter, so this max-age
            // lets the browser reuse the image for the whole day.
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }
}
