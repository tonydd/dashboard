import com.anthony.minichat.core.NativeBridge;
import com.sun.net.httpserver.HttpExchange;
import com.sun.net.httpserver.HttpServer;

import java.io.OutputStream;
import java.io.InputStream;
import java.net.InetSocketAddress;
import java.nio.charset.StandardCharsets;
import java.util.concurrent.Executors;
import java.util.concurrent.atomic.AtomicInteger;
import java.util.concurrent.atomic.AtomicReference;

/**
 * Harnais JVM (sans Gradle) de la passerelle native : charge libminichat_core.so via
 * NativeBridge, l'exerce contre un faux serveur HTTP local et vérifie les conversions de chaînes.
 *
 * Sortie : une ligne « OK … » par cas ; code de sortie 1 à la première erreur.
 */
public final class MinichatJniHarness {

    private static int failures = 0;

    private static void check(String name, boolean condition, String detail) {
        if (condition) {
            System.out.println("OK " + name);
        } else {
            failures++;
            System.out.println("ÉCHEC " + name + " : " + detail);
        }
    }

    private static boolean has(String json, String needle) {
        return json != null && json.contains(needle);
    }

    private static byte[] bytes(HttpExchange exchange) {
        try (InputStream in = exchange.getRequestBody()) {
            return in.readAllBytes();
        } catch (java.io.IOException e) {
            throw new RuntimeException(e);
        }
    }

    private static void respond(HttpExchange exchange, int status, String body) {
        byte[] payload = body.getBytes(StandardCharsets.UTF_8);
        try {
            exchange.getResponseHeaders().set("Content-Type", "application/json");
            exchange.sendResponseHeaders(status, payload.length == 0 ? -1 : payload.length);
            try (OutputStream out = exchange.getResponseBody()) {
                if (payload.length > 0) {
                    out.write(payload);
                }
            }
        } catch (java.io.IOException e) {
            throw new RuntimeException(e);
        }
    }

    public static void main(String[] args) throws Exception {
        HttpServer server = HttpServer.create(new InetSocketAddress("127.0.0.1", 0), 0);
        AtomicInteger logins = new AtomicInteger();
        AtomicInteger streamCalls = new AtomicInteger();
        AtomicReference<String> streamMethod = new AtomicReference<>(null);
        AtomicReference<String> streamPushHeader = new AtomicReference<>(null);
        AtomicReference<String> putEnginesBody = new AtomicReference<>(null);
        AtomicReference<String> similarBody = new AtomicReference<>(null);
        AtomicReference<String> attachMethod = new AtomicReference<>(null);
        AtomicReference<String> attachPushHeader = new AtomicReference<>(null);

        server.createContext("/api/login", exchange -> {
            String body = new String(bytes(exchange), StandardCharsets.UTF_8);
            boolean good = body.contains("\"username\":\"anthony\"")
                    && body.contains("\"password\":\"mot-de-passe\"");
            exchange.getResponseHeaders().add(
                    "Set-Cookie", "PHPSESSID=abc123; Path=/; HttpOnly; SameSite=Lax");
            logins.incrementAndGet();
            if (good) {
                respond(exchange, 200, "{\"authenticated\":true,\"trustedDevice\":true}");
            } else {
                respond(exchange, 400, "{\"error\":\"corps de login invalide\"}");
            }
        });

        server.createContext("/api/session", exchange -> {
            String cookie = exchange.getRequestHeaders().getFirst("Cookie");
            if (cookie != null && cookie.contains("PHPSESSID=abc123")) {
                respond(exchange, 200,
                        "{\"authenticated\":true,\"csrfToken\":\"jeton-csrf\"}");
            } else {
                respond(exchange, 401, "{\"error\":\"session absente\"}");
            }
        });

        server.createContext("/api/chat/conversations", exchange -> {
            String path = exchange.getRequestURI().getPath();
            if (path.equals("/api/chat/conversations")) {
                respond(exchange, 200, "{\"conversations\":[{\"id\":7,\"title\":\"Courses\","
                        + "\"archived\":false,\"createdAt\":\"2026-12-08T14:32:07+01:00\","
                        + "\"updatedAt\":\"2026-12-08T14:35:11+01:00\","
                        + "\"lastMessagePreview\":\"Un aperçu.\"}]}");
            } else {
                respond(exchange, 404, "{\"error\":\"route inconnue\"}");
            }
        });

        server.createContext("/api/chat/conversations/7/messages/stream", exchange -> {
            streamCalls.incrementAndGet();
            streamMethod.set(exchange.getRequestMethod());
            streamPushHeader.set(exchange.getRequestHeaders().getFirst("X-Push-Installation"));
            byte[] payload = (": keep-alive\r\n\r\n"
                    + "event: created\r\ndata: {\"messageId\":42}\r\n\r\n"
                    + "event: token\r\ndata: {\"text\":\"Le \",\"progress\":10,"
                    + "\"tokens_estimated\":120,\"eta_seconds\":8}\r\n\r\n"
                    + "event: token\r\ndata: {\"text\":\"chat\",\"progress\":20,"
                    + "\"tokens_estimated\":120,\"eta_seconds\":4}\r\n\r\n"
                    + "event: done\r\ndata: {\"messageId\":42,\"status\":\"done\","
                    + "\"content\":\"Le chat\",\"sources\":[]}\r\n\r\n")
                    .getBytes(StandardCharsets.UTF_8);
            exchange.getResponseHeaders().set("Content-Type", "text/event-stream");
            exchange.sendResponseHeaders(200, payload.length);
            try (OutputStream out = exchange.getResponseBody()) {
                out.write(payload);
                out.flush();
            }
        });

        server.createContext("/api/chat/conversations/7/messages/42/stop", exchange ->
                respond(exchange, 204, ""));

        server.createContext("/api/chat/priority-engines", exchange -> {
            String method = exchange.getRequestMethod();
            if (method.equals("GET")) {
                respond(exchange, 200, "{\"engines\":[\"brave\",\"wikipedia\"]}");
            } else if (method.equals("PUT")) {
                putEnginesBody.set(new String(bytes(exchange), StandardCharsets.UTF_8));
                respond(exchange, 200, "{\"engines\":[\"brave\",\"wikipedia\"]}");
            } else {
                respond(exchange, 405, "{\"error\":\"méthode interdite\"}");
            }
        });

        server.createContext("/api/chat/preferences", exchange ->
                respond(exchange, 200, "{\"defaultMode\":\"local:deep\",\"configured\":true,"
                        + "\"modes\":[\"local:standard\",\"local:deep\"],"
                        + "\"labels\":{\"local:deep\":\"Réflexion\"}}"));

        server.createContext("/api/chat/similar-conversations", exchange -> {
            similarBody.set(new String(bytes(exchange), StandardCharsets.UTF_8));
            respond(exchange, 200, "{\"conversations\":[{\"id\":3,\"title\":\"Devis toiture\","
                    + "\"updatedAt\":\"2026-12-08T14:35:11+01:00\",\"score\":12}]}");
        });

        server.createContext("/api/chat/conversations/9/messages/55/stream", exchange -> {
            attachMethod.set(exchange.getRequestMethod());
            attachPushHeader.set(exchange.getRequestHeaders().getFirst("X-Push-Installation"));
            byte[] payload = (": keep-alive\r\n\r\n"
                    + "event: created\r\ndata: {\"messageId\":55}\r\n\r\n"
                    + "event: stage\r\ndata: {\"stage\":\"thinking\",\"message\":\"Réflexion…\","
                    + "\"progress\":5,\"eta_seconds\":9}\r\n\r\n"
                    + "event: token\r\ndata: {\"text\":\"Le \",\"progress\":10,"
                    + "\"tokens_estimated\":120,\"eta_seconds\":8}\r\n\r\n"
                    + "event: token\r\ndata: {\"text\":\"chat\",\"progress\":20,"
                    + "\"tokens_estimated\":120,\"eta_seconds\":4}\r\n\r\n"
                    + "event: done\r\ndata: {\"messageId\":55,\"status\":\"done\","
                    + "\"content\":\"Le chat\",\"sources\":[]}\r\n\r\n")
                    .getBytes(StandardCharsets.UTF_8);
            exchange.getResponseHeaders().set("Content-Type", "text/event-stream");
            exchange.sendResponseHeaders(200, payload.length);
            try (OutputStream out = exchange.getResponseBody()) {
                out.write(payload);
                out.flush();
            }
        });

        server.setExecutor(Executors.newFixedThreadPool(4, runnable -> {
            Thread thread = new Thread(runnable);
            thread.setDaemon(true);
            return thread;
        }));
        server.start();
        String baseUrl = "http://127.0.0.1:" + server.getAddress().getPort();

        try {
            // --- client nul : enveloppe d'erreur au lieu de planter --------------------------
            String reply = NativeBridge.session(0);
            check("clientNul", has(reply, "\"ok\":false") && has(reply, "\"kind\":\"invalid\""),
                    "reçu : " + reply);
            String frame = NativeBridge.streamNext(0);
            check("streamNul", has(frame, "\"ok\":false"), "reçu : " + frame);

            // --- cycle de vie + login --------------------------------------------------------
            long client = NativeBridge.newClient(baseUrl);
            check("newClient", client != 0, "pointeur nul");

            String login = NativeBridge.login(client, "anthony", "mot-de-passe", true, "Téléphone");
            check("login", has(login, "\"ok\":true") && has(login, "\"authenticated\":true"),
                    "reçu : " + login);
            check("loginCorpsServeur", logins.get() == 1, "le serveur a vu " + logins.get() + " login(s)");

            // --- session (cookies rejoués par la bibliothèque) --------------------------------
            String session = NativeBridge.session(client);
            check("session", has(session, "\"ok\":true") && has(session, "jeton-csrf"),
                    "reçu : " + session);

            // --- conversations ----------------------------------------------------------------
            String conversations = NativeBridge.conversations(client, false);
            check("conversations", has(conversations, "\"ok\":true")
                    && has(conversations, "\"title\":\"Courses\""), "reçu : " + conversations);

            // --- flux SSE jusqu'à data:null ----------------------------------------------------
            long handle = NativeBridge.sendStream(client, 7, "Résume le devis", "pro", "deep");
            check("sendStream", handle != 0, "poignée nulle");

            StringBuilder tokens = new StringBuilder();
            boolean sawDone = false;
            boolean ended = false;
            int guard = 0;
            while (guard++ < 50) {
                String next = NativeBridge.streamNext(handle);
                if (next == null || !next.contains("\"ok\":true")) {
                    break;
                }
                if (next.contains("\"data\":null")) {
                    ended = true;
                    break;
                }
                if (next.contains("\"kind\":\"done\"")) {
                    sawDone = true;
                }
                if (next.contains("\"kind\":\"token\"")) {
                    tokens.append(extract(next, "\"text\":\"", "\""));
                }
            }
            check("streamOrdre", sawDone, "trame done absente");
            check("streamFin", ended, "data:null jamais reçu");
            check("streamTexte", "Le chat".contentEquals(tokens), "reçu : « " + tokens + " »");
            check("streamAppelServeur", streamCalls.get() == 1,
                    "le serveur a vu " + streamCalls.get() + " flux");

            NativeBridge.streamFree(handle);
            System.out.println("OK streamFree");

            // --- cookies exposés ----------------------------------------------------------------
            String cookies = NativeBridge.cookies(client);
            check("cookies", has(cookies, "\"PHPSESSID\":\"abc123\""), "reçu : " + cookies);

            // --- stopMessage ---------------------------------------------------------------------
            String stop = NativeBridge.stopMessage(client, 7, 42);
            check("stopMessage", has(stop, "\"ok\":true"), "reçu : " + stop);

            // --- moteurs prioritaires ------------------------------------------------------------
            String engines = NativeBridge.priorityEngines(client);
            check("priorityEngines", has(engines, "\"ok\":true")
                    && has(engines, "brave") && has(engines, "wikipedia"),
                    "reçu : " + engines);

            String setEngines = NativeBridge.setPriorityEngines(
                    client, "[\"Brave\",\"BRAVE\",\" brave \",\"wikipedia\"]");
            check("setPriorityEngines", has(setEngines, "\"ok\":true")
                    && has(setEngines, "brave") && has(setEngines, "wikipedia"),
                    "reçu : " + setEngines);
            check("setPriorityEnginesCorps",
                    has(putEnginesBody.get(), "\"engines\":[\"brave\",\"wikipedia\"]"),
                    "corps reçu : " + putEnginesBody.get());

            // --- mode par défaut du profil (GET /api/chat/preferences) ---------------------------
            String prefs = NativeBridge.chatPreferences(client);
            check("chatPreferences", has(prefs, "\"ok\":true")
                    && has(prefs, "\"defaultMode\":\"local:deep\"")
                    && has(prefs, "\"configured\":true"), "reçu : " + prefs);

            String badEngines = NativeBridge.setPriorityEngines(client, "{\"engines\":42}");
            check("setPriorityEnginesInvalide", has(badEngines, "\"ok\":false")
                    && has(badEngines, "\"kind\":\"invalid\""), "reçu : " + badEngines);

            // --- identité d'installation push -----------------------------------------------------
            String pushId = "0f1e2d3c4b5a69788796a5b4c3d2e1f00f1e2d3c4b5a69788796a5b4c3d2e1f0";
            String setPush = NativeBridge.setPushInstallation(client, pushId);
            check("setPushInstallation", has(setPush, "\"ok\":true") && has(setPush, pushId),
                    "reçu : " + setPush);
            String badPush = NativeBridge.setPushInstallation(client, "pas-valide");
            check("setPushInstallationInvalide", has(badPush, "\"ok\":false")
                    && has(badPush, "\"kind\":\"invalid\""), "reçu : " + badPush);

            // --- conversations similaires ----------------------------------------------------------
            String similar = NativeBridge.similarConversations(client, "Devis toiture", 7);
            check("similarConversations", has(similar, "\"ok\":true")
                    && has(similar, "\"title\":\"Devis toiture\"") && has(similar, "\"score\":12"),
                    "reçu : " + similar);
            check("similarConversationsCorps",
                    has(similarBody.get(), "\"content\":\"Devis toiture\"")
                            && has(similarBody.get(), "\"excludeConversationId\":7"),
                    "corps reçu : " + similarBody.get());

            // --- ré-attachement : GET, sans en-tête push, trames jusqu'à data:null -----------------
            long attach = NativeBridge.attachStream(client, 9, 55);
            check("attachStream", attach != 0, "poignée nulle");
            boolean attachDone = false;
            boolean attachEnded = false;
            int attachGuard = 0;
            while (attachGuard++ < 50) {
                String next = NativeBridge.streamNext(attach);
                if (next == null || !next.contains("\"ok\":true")) {
                    break;
                }
                if (next.contains("\"data\":null")) {
                    attachEnded = true;
                    break;
                }
                if (next.contains("\"kind\":\"done\"")) {
                    attachDone = true;
                }
            }
            check("attachOrdre", attachDone, "trame done absente du ré-attachement");
            check("attachFin", attachEnded, "data:null jamais reçu après attachStream");
            check("attachMethode", "GET".equals(attachMethod.get()),
                    "méthode : " + attachMethod.get());
            check("attachSansPush", attachPushHeader.get() == null,
                    "en-tête : " + attachPushHeader.get());
            NativeBridge.streamFree(attach);
            System.out.println("OK attachStreamFree");

            // --- l'en-tête push part sur les envois ------------------------------------------------
            long handle2 = NativeBridge.sendStream(client, 7, "Résume le devis", "pro", "deep");
            check("sendStreamPush", handle2 != 0, "poignée nulle");
            int sendGuard = 0;
            while (sendGuard++ < 50) {
                String next = NativeBridge.streamNext(handle2);
                if (next == null || !next.contains("\"ok\":true")
                        || next.contains("\"data\":null")) {
                    break;
                }
            }
            NativeBridge.streamFree(handle2);
            check("streamEnvoiMethode", "POST".equals(streamMethod.get()),
                    "méthode : " + streamMethod.get());
            check("streamAvecPush", pushId.equals(streamPushHeader.get()),
                    "en-tête : " + streamPushHeader.get());
            check("streamAppelServeurTotal", streamCalls.get() == 2,
                    "le serveur a vu " + streamCalls.get() + " flux");

            NativeBridge.freeClient(client);
            System.out.println("OK freeClient");
        } finally {
            server.stop(0);
        }

        if (failures > 0) {
            System.out.println(failures + " cas en échec");
            System.exit(1);
        }
        System.out.println("Harnais JNI : tous les cas passent");
        System.exit(0);
    }

    /// Extrait la valeur littérale qui suit `key` jusqu'au `quote` suivant.
    private static String extract(String json, String key, String quote) {
        int start = json.indexOf(key);
        if (start < 0) {
            return "";
        }
        start += key.length();
        int end = json.indexOf(quote, start);
        return end < 0 ? "" : json.substring(start, end);
    }
}
