<?php

namespace App\Service\Chat;

use Symfony\Component\Cache\Adapter\RedisAdapter;

/**
 * Fabrique du bus d'événements chat pour l'environnement de test. La suite
 * PHPUnit tourne sans Valkey (bus en mémoire, aucun process partagé), mais
 * la pile E2E fait tourner un vrai worker Messenger à côté du serveur web :
 * les événements doivent alors transiter par le Valkey partagé de la machine
 * de dev, avec un préfixe de clés distinct pour ne pas mélanger les ids de
 * messages E2E avec ceux de la base locale. Le choix se fait au runtime : un
 * alias de conteneur ne peut pas dépendre d'une variable d'environnement.
 *
 * TEST_CHAT_EVENT_BUS=valkey (avec VALKEY_URL et CHAT_STREAM_KEY_PREFIX)
 * active le bus Valkey ; sans cela, le bus reste en mémoire.
 */
final class TestChatEventBusFactory
{
    public static function create(): ChatEventBus
    {
        if (getenv('TEST_CHAT_EVENT_BUS') === 'valkey') {
            $redis = RedisAdapter::createConnection(getenv('VALKEY_URL') ?: 'redis://127.0.0.1:6379');
            $prefix = getenv('CHAT_STREAM_KEY_PREFIX') ?: ValkeyChatEventBus::KEY_PREFIX;

            return new ValkeyChatEventBus($redis, $prefix);
        }

        return new InMemoryChatEventBus();
    }
}
