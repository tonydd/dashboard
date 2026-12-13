<?php

namespace App\Tests\Service\Chat;

use PHPUnit\Framework\TestCase;

/**
 * Garde-fou du cache de prompt llama.cpp (voir docs/PROMPT_CACHE.md).
 *
 * Le préfixe d'un prompt n'est réemployé que s'il est identique octet pour
 * octet : un placeholder alimenté par une valeur qui change d'une requête à
 * l'autre (tour de recherche, longueur de réponse calculée par conversation,
 * mémoire de l'utilisateur…) annule tout le cache dès sa position.
 *
 * Ce test échoue quand une constante de prompt contient un placeholder non
 * déclaré ci-dessous. En ajouter un est donc un choix explicite : vérifier
 * qu'il est constant pour un mode donné, ou le déplacer dans le message
 * utilisateur (fin du dernier message user).
 */
final class PromptCacheStabilityTest extends TestCase
{
    /**
     * Placeholders tolérés dans les prompts système, par fichier de service.
     * Un placeholder absent de cette liste fait échouer testNoUndeclaredPlaceholder().
     *
     * @var array<string, array<int, string>>
     */
    private const ALLOWED_PLACEHOLDERS = [
        // System prompts sans aucun placeholder.
        'ChatContextBuilder.php' => [],
        'ChatMemoryService.php' => [],
        // Consolidation nocturne du profil : profil courant, journée et
        // extraits demandés sont dans le message user, jamais dans le system.
        'ChatDailyProfileService.php' => [],
        'ChatOfficeCompletionsService.php' => [],
        // Constants d'un mode : la langue et le contexte français sont figés,
        // les sources prioritaires ne changent qu'avec la configuration admin.
        // Mode local (fusion Recherche/Réflexion/Investigation) : le numéro de
        // tour et la longueur de réponse restent dans le message user.
        // {meta_tools} et {meta_slots} ne dépendent que de la configuration
        // admin et du niveau : constants d'un tour à l'autre.
        'ChatLocalPipelineService.php' => ['{language}', '{french_context}', '{preferred_sources}', '{max_next_queries}', '{meta_tools}', '{meta_slots}'],
        // Mode Recherche/Réflexion : {length_rule} a rejoint le message user,
        // comme dans le mode local et Assistant. {meta_tools} et {meta_slots} ne
        // dépendent que des moteurs activés (admin) et du niveau : constants
        // d'un tour à l'autre.
        'ChatResearchService.php' => ['{language}', '{french_context}', '{preferred_sources}', '{meta_tools}', '{meta_slots}'],
        // Liste d'outils figée par la configuration admin.
        'ChatToolLoopService.php' => ['{tools}'],
    ];

    public function testEveryPromptConstantFileIsDeclared(): void
    {
        $undeclared = array_values(array_diff($this->serviceFilesWithPrompts(), array_keys(self::ALLOWED_PLACEHOLDERS)));

        self::assertSame([], $undeclared, 'Fichier(s) avec prompt système à déclarer dans ALLOWED_PLACEHOLDERS : '.implode(', ', $undeclared));
    }

    public function testNoUndeclaredPlaceholder(): void
    {
        foreach (self::ALLOWED_PLACEHOLDERS as $file => $allowed) {
            $found = [];
            foreach ($this->promptConstants($this->serviceDir().'/'.$file) as $name => $content) {
                preg_match_all('/\{[a-z_]+\}/', $content, $matches);
                $found[$name] = array_values(array_unique($matches[0]));
            }

            self::assertNotSame([], $found, $file.' : aucune constante de prompt trouvée (le test serait vide).');
            foreach ($found as $name => $placeholders) {
                $unexpected = array_values(array_diff($placeholders, $allowed));
                self::assertSame([], $unexpected, sprintf(
                    '%s::%s contient %s, non déclaré(s) : un placeholder dynamique dans le system annule le cache de prompt (voir docs/PROMPT_CACHE.md).',
                    $file,
                    $name,
                    implode(', ', $unexpected),
                ));
            }
        }
    }

    /**
     * Prompts système figés : ces constantes ne doivent contenir aucune des
     * valeurs qui varient d'un tour ou d'une relance à l'autre.
     */
    public function testTurnAndLengthPlaceholdersAreGoneFromPrompts(): void
    {
        $forbidden = ['{turn}', '{min_turns}', '{length_rule}'];

        foreach ($this->serviceFilesWithPrompts() as $file) {
            foreach ($this->promptConstants($this->serviceDir().'/'.$file) as $name => $content) {
                foreach ($forbidden as $placeholder) {
                    self::assertStringNotContainsString($placeholder, $content, $file.'::'.$name.' ne doit pas contenir '.$placeholder.'.');
                }
            }
        }
    }

    /**
     * @return array<int, string> noms de fichiers de src/Service/Chat contenant une constante de prompt
     */
    private function serviceFilesWithPrompts(): array
    {
        $files = [];
        foreach (glob($this->serviceDir().'/*.php') ?: [] as $path) {
            if ($this->promptConstants($path) !== []) {
                $files[] = basename($path);
            }
        }
        sort($files);

        return $files;
    }

    private function serviceDir(): string
    {
        return dirname(__DIR__, 3).'/src/Service/Chat';
    }

    /**
     * Constantes dont le nom contient PROMPT et leur contenu littéral.
     *
     * @return array<string, string>
     */
    private function promptConstants(string $path): array
    {
        $tokens = token_get_all((string) file_get_contents($path));
        $constants = [];
        $count = count($tokens);

        for ($i = 0; $i < $count; ++$i) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_CONST) {
                continue;
            }
            $nameIndex = $this->nextMeaningful($tokens, $i + 1);
            if ($nameIndex === null || !is_array($tokens[$nameIndex]) || $tokens[$nameIndex][0] !== T_STRING) {
                continue;
            }
            $name = $tokens[$nameIndex][1];
            if (!str_contains($name, 'PROMPT')) {
                continue;
            }
            $equalIndex = $this->nextMeaningful($tokens, $nameIndex + 1);
            $valueIndex = $equalIndex === null ? null : $this->nextMeaningful($tokens, $equalIndex + 1);
            if ($valueIndex === null) {
                continue;
            }

            if (is_array($tokens[$valueIndex]) && $tokens[$valueIndex][0] === T_START_HEREDOC) {
                $body = '';
                for ($h = $valueIndex + 1; $h < $count; ++$h) {
                    if (is_array($tokens[$h]) && $tokens[$h][0] === T_END_HEREDOC) {
                        break;
                    }
                    $body .= is_array($tokens[$h]) ? $tokens[$h][1] : $tokens[$h];
                }
                $constants[$name] = $body;
                continue;
            }
            if (is_array($tokens[$valueIndex]) && $tokens[$valueIndex][0] === T_CONSTANT_ENCAPSED_STRING) {
                $constants[$name] = $tokens[$valueIndex][1];
            }
        }

        return $constants;
    }

    /**
     * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
     */
    private function nextMeaningful(array $tokens, int $start): ?int
    {
        for ($i = $start, $count = count($tokens); $i < $count; ++$i) {
            if (is_array($tokens[$i]) && in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $i;
        }

        return null;
    }
}
