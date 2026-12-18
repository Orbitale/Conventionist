<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\Http\InternalPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * CPT-02 : retour à la page d'origine, chemin interne uniquement.
 */
final class InternalPathTest extends TestCase
{
    #[DataProvider('safePaths')]
    public function testInternalPathsAreAccepted(string $path): void
    {
        self::assertTrue(InternalPath::isSafe($path), $path);
        self::assertSame($path, InternalPath::orDefault($path));
    }

    /**
     * @return iterable<int, array{string}>
     */
    public static function safePaths(): iterable
    {
        yield ['/'];
        yield ['/fr/mon-espace'];
        yield ['/fr/evenements/festival-2027?jour=2#seance-3'];
        yield ['/en/organisation/events/0198a7a2-1111-7000-8000-000000000001/schedule'];
        yield ['/fr/recherche?q=jeu%20de%20r%C3%B4le'];
    }

    #[DataProvider('unsafePaths')]
    public function testExternalOrAmbiguousTargetsAreRefused(string $path): void
    {
        self::assertFalse(InternalPath::isSafe($path), $path);
        self::assertSame('/', InternalPath::orDefault($path));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsafePaths(): iterable
    {
        yield 'vide' => [''];
        yield 'relatif au schéma' => ['//evil.example'];
        yield 'relatif au schéma avec chemin' => ['//evil.example/fr'];
        yield 'antislash' => ['/\\evil.example'];
        yield 'antislash double' => ['\\\\evil.example'];
        yield 'schéma http' => ['http://evil.example'];
        yield 'schéma https' => ['https://evil.example/fr'];
        yield 'schéma javascript' => ['javascript:alert(1)'];
        yield 'schéma data' => ['data:text/html,x'];
        yield 'sans barre initiale' => ['fr/mon-espace'];
        yield 'barres encodées' => ['/%2F%2Fevil.example'];
        yield 'barre encodée' => ['/%2Fevil.example'];
        yield 'antislash encodé' => ['/%5Cevil.example'];
        yield 'double encodage' => ['/%252F%252Fevil.example'];
        yield 'triple encodage' => ['/%25252F%25252Fevil.example'];
        yield 'tabulation' => ["/\t/evil.example"];
        yield 'retour à la ligne' => ["/fr\r\nLocation: https://evil.example"];
        yield 'retour à la ligne encodé' => ['/fr%0d%0aSet-Cookie:x=1'];
        yield 'octet nul' => ["/fr\0"];
        yield 'espace' => ['/ /evil.example'];
        yield 'point puis double barre' => ['/.//evil.example'];
        yield 'remontée' => ['/fr/../../evil'];
        yield 'double barre interne' => ['/fr//evil.example'];
        yield 'arobase' => ['/@evil.example//x'];
        yield 'trop long' => ['/'.str_repeat('a', 2000)];
    }

    public function testNullFallsBack(): void
    {
        self::assertSame('/fr', InternalPath::orDefault(null, '/fr'));
    }
}
