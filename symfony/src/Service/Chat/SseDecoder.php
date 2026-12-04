<?php

namespace App\Service\Chat;

/**
 * Découpe un flux SSE (text/event-stream) en frames « data ».
 * Utilisé pour lire les réponses streamées (stream:true) du middleware LLM
 * local et de l'API Mistral, toutes deux au format OpenAI.
 */
final class SseDecoder
{
    private string $buffer = '';

    /**
     * Ajoute un morceau de flux et retourne les contenus « data » des frames
     * complètes reçues (« [DONE] » inclus tel quel).
     *
     * @return array<int, string>
     */
    public function feed(string $chunk): array
    {
        $this->buffer .= str_replace("\r\n", "\n", $chunk);
        $frames = [];
        while (($pos = strpos($this->buffer, "\n\n")) !== false) {
            $frame = substr($this->buffer, 0, $pos);
            $this->buffer = substr($this->buffer, $pos + 2);
            $data = $this->extractData($frame);
            if ($data !== null) {
                $frames[] = $data;
            }
        }

        return $frames;
    }

    /** Vide le buffer restant (fin de flux) et retourne l'éventuelle dernière frame. @return array<int, string> */
    public function flush(): array
    {
        $rest = trim($this->buffer);
        $this->buffer = '';
        if ($rest === '') {
            return [];
        }
        $data = $this->extractData($rest);

        return $data === null ? [] : [$data];
    }

    /** Concatène les lignes « data: » d'une frame (multi-lignes selon la spec SSE). */
    private function extractData(string $frame): ?string
    {
        $lines = [];
        foreach (explode("\n", $frame) as $line) {
            if (str_starts_with($line, 'data:')) {
                $lines[] = ltrim(substr($line, 5), " \t");
            }
        }

        return $lines === [] ? null : implode("\n", $lines);
    }
}
