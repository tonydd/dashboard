<?php

/**
 * Stub du middleware LLM pour la pile E2E (servi par le conteneur php-e2e sur
 * 127.0.0.1:8090). Implémente les quatre points d'API utilisés par le
 * pipeline de recherche : planification (/v1/chat/completions), recherche
 * (/search), extraction (/extract) et synthèse streamée
 * (/v1/chat/completions stream:true). Seuls les tokens de synthèse sont espacés
 * dans le temps, pour rendre l'affichage progressif observable par Playwright ;
 * les appels internes (planification, évaluation) répondent immédiatement.
 */

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ($path === '/search') {
    header('Content-Type: application/json');
    echo json_encode(['results' => [
        ['title' => 'Source E2E', 'url' => 'https://e2e.example/source', 'content' => 'Extrait e2e.', 'engine' => 'wikipedia'],
        ['title' => 'Source E2E 2', 'url' => 'https://e2e.example/autre', 'content' => 'Autre extrait.', 'engine' => 'wikipedia'],
    ]]);
    return;
}

if ($path === '/extract') {
    header('Content-Type: application/json');
    echo json_encode(['extracts' => [
        ['url' => 'https://e2e.example/source', 'ok' => true, 'text' => 'Texte principal de la source e2e.'],
    ]]);
    return;
}

if ($path === '/v1/chat/completions') {
    $body = json_decode((string) file_get_contents('php://input'), true) ?: [];
    if (($body['stream'] ?? false) !== true) {
        // Planification des requêtes (profil interne « fast ») : JSON attendu.
        header('Content-Type: application/json');
        echo json_encode(['choices' => [['message' => ['content' => '{"queries":["requete e2e"]}']]]]);
        return;
    }

    header('Content-Type: text/event-stream');
    header('Cache-Control: no-cache');

    // Appels internes du pipeline (planification des requêtes, évaluation d'un
    // tour) : le worker les consomme en flux depuis que le bouton Stop sonde la
    // génération (ChatMiddlewareClient::chat()), mais ils attendent un JSON
    // court, comme les profils « fast » du vrai middleware. Réponse immédiate,
    // donc : seule la synthèse est étalée dans le temps, pour rendre
    // l'affichage progressif observable par Playwright.
    $prompt = '';
    foreach ($body['messages'] ?? [] as $message) {
        $prompt .= (string) ($message['content'] ?? '');
    }
    $internal = match (true) {
        str_contains($prompt, '{"queries"') => '{"queries":["requete e2e"],"shopping":[]}',
        str_contains($prompt, '"research_more"') => '{"decision":"answer","next_queries":[],"missing":[]}',
        default => null,
    };
    if ($internal !== null) {
        echo 'data: '.json_encode(['choices' => [['delta' => ['content' => $internal]]]])."\n\n";
        echo "data: [DONE]\n\n";
        if (ob_get_level() > 0) {
            @ob_flush();
        }
        flush();

        return;
    }

    // Synthèse streamée : petits morceaux espacés, format OpenAI.
    $text = "Réponse e2e complète et détaillée, citant sa source [1] pour la démonstration du flux.\n\n| Élément | Valeur |\n|---|---|\n| flux | streamé |";
    foreach (mb_str_split($text, 6) as $chunk) {
        echo 'data: '.json_encode(['choices' => [['delta' => ['content' => $chunk]]]])."\n\n";
        if (ob_get_level() > 0) {
            @ob_flush();
        }
        flush();
        usleep(400000);
    }
    echo "data: [DONE]\n\n";
    if (ob_get_level() > 0) {
        @ob_flush();
    }
    return;
}

http_response_code(404);
echo json_encode(['error' => 'unknown path']);
