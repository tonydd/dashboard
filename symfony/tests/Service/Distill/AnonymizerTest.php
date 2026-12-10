<?php

namespace App\Tests\Service\Distill;

use App\Service\Distill\Anonymizer;
use App\Service\Distill\DistillSettings;
use PHPUnit\Framework\TestCase;

final class AnonymizerTest extends TestCase
{
    /** Configuration minimale partagée par les tests. */
    private function settings(array $config = []): DistillSettings
    {
        return new DistillSettings(array_merge([
            'sensitive_keywords' => ['salaire', 'facture', 'licenciement'],
            'allowed_roles' => ['system', 'user', 'assistant'],
        ], $config));
    }

    private function anonymizer(array $config = []): Anonymizer
    {
        return new Anonymizer($this->settings($config));
    }

    public function testEmailIsRedactedWithStableNumber(): void
    {
        $out = $this->anonymizer()->anonymize([['role' => 'user', 'content' => 'Écris à jean.dupont@exemple.fr pour le lien.']]);

        self::assertSame('Écris à [EMAIL_1] pour le lien.', $out->messages[0]['content']);
        self::assertSame(['EMAIL'], $out->redactionTypes);
        self::assertSame(1, $out->redactionCount);
        self::assertTrue($out->scanPassed);
        self::assertNull($out->failureReason);
    }

    public function testPhoneIsRedactedWithSpaceSeparators(): void
    {
        $out = $this->anonymizer()->anonymize([['role' => 'user', 'content' => 'Appelez le 06 12 34 56 78.']]);

        self::assertSame('Appelez le [PHONE_1].', $out->messages[0]['content']);
        self::assertSame(['PHONE'], $out->redactionTypes);
    }

    public function testPhoneWithDotsAndDashesIsRedacted(): void
    {
        $out = $this->anonymizer()->anonymize([['role' => 'user', 'content' => 'Fixe : 01.23-45-67-89 merci.']]);

        self::assertSame('Fixe : [PHONE_1] merci.', $out->messages[0]['content']);
    }

    public function testInternationalPhoneIsRedacted(): void
    {
        $out = $this->anonymizer()->anonymize([['role' => 'user', 'content' => 'Portable : +33 6 12 34 56 78.']]);

        self::assertSame('Portable : [PHONE_1].', $out->messages[0]['content']);
    }

    public function testIpv4AndMacAreRedacted(): void
    {
        $out = $this->anonymizer()->anonymize([['role' => 'user', 'content' => 'Serveur 192.168.1.42, carte aa:bb:cc:dd:ee:ff.']]);

        self::assertSame('Serveur [IP_1], carte [MAC_1].', $out->messages[0]['content']);
    }

    public function testIpv6IsRedacted(): void
    {
        $out = $this->anonymizer()->anonymize([['role' => 'user', 'content' => 'IPv6 : 2001:0db8:85a3:0000:0000:8a2e:0370:7334.']]);

        self::assertSame('IPv6 : [IP_1].', $out->messages[0]['content']);
    }

    public function testIbanWithSpacesIsRedacted(): void
    {
        $out = $this->anonymizer()->anonymize([['role' => 'user', 'content' => 'Virement vers FR76 3000 4008 2800 0123 4567 890.']]);

        self::assertSame('Virement vers [IBAN_1].', $out->messages[0]['content']);
        self::assertContains('IBAN', $out->redactionTypes);
        self::assertFalse($out->scanPassed);
        self::assertSame('high_risk_pii', $out->failureReason);
        self::assertSame(0.0, $out->confidence);
    }

    public function testValidCardIsRedactedAndInvalidCardIsKept(): void
    {
        // 4242 4242 4242 4242 : valide par Luhn. 4242 4242 4242 4241 : invalide.
        $out = $this->anonymizer()->anonymize([['role' => 'user', 'content' => 'Carte 4242 4242 4242 4242 et 4242 4242 4242 4241.']]);

        self::assertSame('Carte [CARD_1] et 4242 4242 4242 4241.', $out->messages[0]['content']);
        self::assertSame(['CARD'], $out->redactionTypes);
        self::assertSame(1, $out->redactionCount);
    }

    public function testPemPrivateKeyIsRedacted(): void
    {
        $content = "-----BEGIN RSA PRIVATE KEY-----\nMIICXgIBAAKBgQD0abcdefghijklmnop\n-----END RSA PRIVATE KEY-----";
        $out = $this->anonymizer()->anonymize([['role' => 'user', 'content' => $content]]);

        self::assertSame('[SECRET_1]', $out->messages[0]['content']);
        self::assertFalse($out->scanPassed);
        self::assertSame('secret_detected', $out->failureReason);
        self::assertSame(0.0, $out->confidence);
    }

    public function testBearerTokenIsRedacted(): void
    {
        $out = $this->anonymizer()->anonymize([['role' => 'user', 'content' => 'En-tête : Authorization: Bearer abcdef1234567890 merci.']]);

        self::assertSame('En-tête : [SECRET_1] merci.', $out->messages[0]['content']);
        self::assertSame('secret_detected', $out->failureReason);
    }

    public function testSessionCookieIsRedacted(): void
    {
        $out = $this->anonymizer()->anonymize([['role' => 'user', 'content' => 'Set-Cookie: PHPSESSID=abc123def456; path=/']]);

        self::assertSame('[SECRET_1]; path=/', $out->messages[0]['content']);
    }

    public function testConnectionStringWithPasswordIsRedacted(): void
    {
        $out = $this->anonymizer()->anonymize([['role' => 'user', 'content' => 'DSN : postgres://admin:s3cret@db.local:5432/app']]);

        self::assertSame('DSN : [SECRET_1]', $out->messages[0]['content']);
    }

    public function testKnownPrefixTokensAreRedacted(): void
    {
        $out = $this->anonymizer()->anonymize([['role' => 'user', 'content' => 'Clé sk-test12345678 et ghp_abcdefghijklmnopqrstuvwxyz12.']]);

        self::assertSame('Clé [SECRET_1] et [SECRET_2].', $out->messages[0]['content']);
    }

    public function testJwtIsRedacted(): void
    {
        $jwt = 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.SflKxwRJSMeKKF2QT4fwpMeJf36POk6yJVadQssw5c';
        $out = $this->anonymizer()->anonymize([['role' => 'user', 'content' => 'Jeton : '.$jwt.'.']]);

        self::assertSame('Jeton : [SECRET_1].', $out->messages[0]['content']);
        self::assertSame('secret_detected', $out->failureReason);
    }

    public function testHexKeyOf32CharactersIsRedacted(): void
    {
        $out = $this->anonymizer()->anonymize([['role' => 'user', 'content' => 'Clé : 0123456789abcdef0123456789abcdef.']]);

        self::assertSame('Clé : [SECRET_1].', $out->messages[0]['content']);
    }

    public function testUrlKeepsHostAndRedactsQueryValues(): void
    {
        $out = $this->anonymizer()->anonymize([['role' => 'user', 'content' => 'Voir https://docs.exemple.fr/page?token=abc&user=jean.']]);

        self::assertSame('Voir https://docs.exemple.fr/page?token=[REDACTED]&user=[REDACTED].', $out->messages[0]['content']);
        self::assertSame(['URL'], $out->redactionTypes);
    }

    public function testUrlWithTokenInPathIsFullyRedacted(): void
    {
        $out = $this->anonymizer()->anonymize([['role' => 'user', 'content' => 'Lien : https://api.exemple.fr/v1/share/AbCdEf12345678901234567890/page.']]);

        self::assertSame('Lien : [URL_1].', $out->messages[0]['content']);
    }

    public function testUrlNumberingIsStableForIdenticalValues(): void
    {
        $out = $this->anonymizer()->anonymize([
            ['role' => 'user', 'content' => 'Voir https://a.fr/t/abcdefghijklmnopqrst puis https://a.fr/t/abcdefghijklmnopqrst.'],
        ]);

        self::assertSame('Voir [URL_1] puis [URL_1].', $out->messages[0]['content']);
    }

    public function testPostalAddressIsRedacted(): void
    {
        $out = $this->anonymizer()->anonymize([['role' => 'user', 'content' => 'J habite 12 rue de la Paix 75002 Paris.']]);

        self::assertSame('J habite [ADDRESS_1].', $out->messages[0]['content']);
    }

    public function testOrderReferenceAndPlateAreRedactedAsIds(): void
    {
        $out = $this->anonymizer()->anonymize([['role' => 'user', 'content' => 'Commande n° 12345678 livrée, plaque AB-123-CD.']]);

        // Le libellé et le « n° » sont conservés : seul le numéro est caviardé.
        self::assertSame('Commande n° [ID_1] livrée, plaque [ID_2].', $out->messages[0]['content']);
        self::assertSame(['ID'], $out->redactionTypes);
        self::assertSame(2, $out->redactionCount);
    }

    public function testHandleIsRedacted(): void
    {
        $out = $this->anonymizer()->anonymize([['role' => 'user', 'content' => 'Contacte @jean_du45 sur le forum.']]);

        self::assertSame('Contacte [HANDLE_1] sur le forum.', $out->messages[0]['content']);
    }

    public function testNumbersAreStableAcrossMessagesAndTypes(): void
    {
        $out = $this->anonymizer()->anonymize([
            ['role' => 'user', 'content' => 'Mail a@b.fr et tel 06 11 22 33 44.'],
            ['role' => 'assistant', 'content' => 'Retour de a@b.fr ?'],
            ['role' => 'user', 'content' => 'Autre mail c@d.fr, même tel 06 11 22 33 44.'],
        ]);

        self::assertSame('Mail [EMAIL_1] et tel [PHONE_1].', $out->messages[0]['content']);
        self::assertSame('Retour de [EMAIL_1] ?', $out->messages[1]['content']);
        self::assertSame('Autre mail [EMAIL_2], même tel [PHONE_1].', $out->messages[2]['content']);
        // redactionCount compte les VALEURS DISTINCTES caviardées (a@b.fr,
        // 06 11 22 33 44, c@d.fr) : les répétitions réutilisent leur numéro.
        self::assertSame(3, $out->redactionCount);
        // L'ordre des types reflète l'ordre des passes (téléphone avant courriel).
        self::assertSame(['PHONE', 'EMAIL'], $out->redactionTypes);
    }

    public function testAnonymizationIsIdempotent(): void
    {
        $anonymizer = $this->anonymizer();
        $first = $anonymizer->anonymize([['role' => 'user', 'content' => 'Mail a@b.fr, tel 06 11 22 33 44, IBAN FR76 3000 4008 2800 0123 4567 890.']]);
        $second = $anonymizer->anonymize($first->messages);

        self::assertSame($first->messages, $second->messages);
        self::assertSame(0, $second->redactionCount);
    }

    public function testFalsePositivesAreLeftUntouched(): void
    {
        $content = 'Le 12/03/2024 à 08:30, version 8.4.1 déployée : 1 200,50 € soit 45 %, conversation 42,'
            .' date 2026-12-09. Écris du PHP : $x = $y + 1; et des mots français ordinaires.';
        $out = $this->anonymizer()->anonymize([['role' => 'user', 'content' => $content]]);

        self::assertSame($content, $out->messages[0]['content']);
        self::assertSame([], $out->redactionTypes);
        self::assertSame(0, $out->redactionCount);
        self::assertSame(1.0, $out->confidence);
    }

    public function testSensitiveKeywordAloneIsNotEnough(): void
    {
        $out = $this->anonymizer()->anonymize([['role' => 'user', 'content' => 'Ma facture de fournitures est arrivée.']]);

        self::assertTrue($out->scanPassed);
        self::assertNull($out->failureReason);
    }

    public function testSensitiveTopicIsExcluded(): void
    {
        $out = $this->anonymizer()->anonymize([['role' => 'user', 'content' => 'Mon médecin m a remis une ordonnance.']]);

        self::assertFalse($out->scanPassed);
        self::assertSame('sensitive_topic', $out->failureReason);
        self::assertSame(0.0, $out->confidence);
    }

    public function testSensitiveKeywordWithContextIsExcluded(): void
    {
        $out = $this->anonymizer()->anonymize([['role' => 'user', 'content' => 'Le montant de ma facture après le virement bancaire semble faux.']]);

        self::assertFalse($out->scanPassed);
        self::assertSame('sensitive_topic', $out->failureReason);
    }

    public function testSensitiveDetectionIsAccentAndCaseInsensitive(): void
    {
        $out = $this->anonymizer()->anonymize([['role' => 'user', 'content' => 'MON MÉDECIN a posé un DIAGNOSTIC.']]);

        self::assertFalse($out->scanPassed);
        self::assertSame('sensitive_topic', $out->failureReason);
    }

    public function testDisallowedRolesAreFilteredOut(): void
    {
        $out = $this->anonymizer()->anonymize([
            ['role' => 'tool', 'content' => 'Mail tool@x.fr'],
            ['role' => 'user', 'content' => 'Bonjour'],
        ]);

        self::assertCount(1, $out->messages);
        self::assertSame('user', $out->messages[0]['role']);
        self::assertSame('Bonjour', $out->messages[0]['content']);
    }

    public function testMessagesStayRedactedWhenScanFails(): void
    {
        $out = $this->anonymizer()->anonymize([['role' => 'user', 'content' => 'En-tête : Authorization: Bearer abcdef1234567890, merci.']]);

        self::assertFalse($out->scanPassed);
        self::assertSame('secret_detected', $out->failureReason);
        self::assertStringContainsString('[SECRET_1]', $out->messages[0]['content']);
        self::assertStringNotContainsString('abcdef1234567890', $out->messages[0]['content']);
    }

    public function testConfidenceDecreasesWithHighRiskTypes(): void
    {
        $out = $this->anonymizer()->anonymize([['role' => 'user', 'content' => 'Tel 06 11 22 33 44, rien d autre.']]);

        self::assertTrue($out->scanPassed);
        self::assertSame(1.0, $out->confidence); // téléphone : pas un type à haut risque.
    }
}
