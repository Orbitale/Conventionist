<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Tests\Security\Matrix\Actor;
use App\Tests\Security\Matrix\DatabaseSnapshot;
use App\Tests\Security\Matrix\FieldPaths;
use App\Tests\Security\Matrix\MatrixFile;
use App\Tests\Security\Tooling\ApiTestCase;

/**
 * L'outillage de la matrice mord : case vide refusée, champ en trop détecté, écriture détectée.
 */
final class MatrixToolingTest extends ApiTestCase
{
    public function testAnEmptyCellIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/case vide pour .*SA_NO_TOTP/');

        MatrixFile::load($this->matrixFile("{ 200: ['@members', SA], 401: ['@unauthenticated'] }"));
    }

    public function testAnActorCannotHaveTwoResults(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/USER reçoit deux résultats/');

        MatrixFile::load($this->matrixFile("{ 200: ['@authenticated'], 403: [USER], 401: ['@unauthenticated'] }"));
    }

    public function testAnUndeclaredStateAndAMissingRequirementAreRejected(): void
    {
        try {
            MatrixFile::load($this->matrixFile("{ 200: ['@everyone'] }", state: 'archived'));
            self::fail('État non déclaré accepté.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('« archived »', $e->getMessage());
        }

        $this->expectExceptionMessageMatches('/cite l\'exigence/');
        MatrixFile::load($this->matrixFile("{ 200: ['@everyone'] }", fs: ''));
    }

    public function testACompleteFileIsLoadedAndGroupsExpand(): void
    {
        $file = MatrixFile::load($this->matrixFile("{ 200: [GL, SA], 404: ['@members', -GL, SA_NO_TOTP], 401: ['@unauthenticated'] }"));

        self::assertSame(200, $file->operations['getThing']['cells']['default'][Actor::GL]);
        self::assertSame(404, $file->operations['getThing']['cells']['default'][Actor::USER]);
        self::assertSame(401, $file->operations['getThing']['cells']['default'][Actor::REVOKED]);
        self::assertSame(['id', 'name'], $file->fieldsFor('getThing', Actor::GL));
        self::assertCount(\count(Actor::all()), array_unique(Actor::all()));
    }

    public function testFieldComparisonIsExactAndRecursive(): void
    {
        $body = ['@id' => '/x', 'id' => '1', 'owner' => ['name' => 'A', 'email' => 'a@b.c'], 'member' => [['id' => 1, 'secret' => 's']], 'data' => ['anything' => 1], 'empty' => []];

        self::assertSame(['data', 'data.anything', 'empty', 'id', 'member', 'member[].id', 'member[].secret', 'owner', 'owner.email', 'owner.name'], FieldPaths::of($body));
        self::assertSame(
            ['unexpected' => ['member[].secret', 'owner.email'], 'missing' => ['absent']],
            FieldPaths::diff($body, ['id', 'owner', 'owner.name', 'member', 'member[].id', 'data.*', 'empty', 'empty[].id', 'absent']),
        );
    }

    public function testTheDatabaseSnapshotSeesAnyWrite(): void
    {
        $connection = $this->api->em()->getConnection();
        $user = $this->api->createUser('snapshot@example.org');
        $before = DatabaseSnapshot::take($connection);
        self::assertSame([], DatabaseSnapshot::changedTables($before, DatabaseSnapshot::take($connection)));

        $connection->update('app_user', ['display_name' => 'Autre'], ['id' => $user->getId()->toRfc4122()]);
        $this->api->openSession($user);

        self::assertSame(['app_user', 'auth_session'], DatabaseSnapshot::changedTables($before, DatabaseSnapshot::take($connection)));
    }

    private function matrixFile(string $cells, string $state = 'default', string $fs = 'X-01'): string
    {
        $dir = sys_get_temp_dir().'/matrix-'.bin2hex(random_bytes(4));
        mkdir($dir);
        $path = $dir.'/thing.yaml';
        file_put_contents($path, "resource: thing\nstates: [default]\noperations:\n    getThing:\n        fs: '$fs'\n        cells: { $state: $cells }\n        fields: [id, name]\n");

        return $path;
    }
}
