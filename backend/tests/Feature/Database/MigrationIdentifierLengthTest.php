<?php

use Illuminate\Database\Schema\Blueprint;

/**
 * Records every index and foreign key name the migrations generate.
 */
class IdentifierRecordingBlueprint extends Blueprint
{
    /** @var array<string, string> name => table */
    public static array $names = [];

    public function toSql()
    {
        $sql = parent::toSql();

        foreach ($this->commands as $command) {
            if (in_array($command->name, ['index', 'unique', 'primary', 'foreign', 'fullText', 'spatialIndex'], true) && is_string($command->index ?? null)) {
                self::$names[$command->index] = $this->getTable();
            }
        }

        return $sql;
    }
}

/**
 * Local development and tests use SQLite, which accepts any length; MySQL and MariaDB reject index and foreign key
 * names over 64 characters, so a long generated name only fails on the server, part-way through a deploy.
 */
test('no migration generates an index or foreign key name longer than MySQL allows', function () {
    config(['database.connections.identifier_scan' => [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
        'foreign_key_constraints' => true,
    ]]);

    IdentifierRecordingBlueprint::$names = [];
    app()->bind(Blueprint::class, fn ($app, $params) => new IdentifierRecordingBlueprint(
        $params['connection'], $params['table'], $params['callback'] ?? null
    ));

    $migrator = app('migrator');
    $migrator->usingConnection('identifier_scan', function () use ($migrator) {
        $migrator->getRepository()->createRepository();
        $migrator->run([database_path('migrations')]);
    });

    $tooLong = collect(IdentifierRecordingBlueprint::$names)
        ->filter(fn ($table, $name) => strlen($name) > 64)
        ->map(fn ($table, $name) => strlen($name)." chars: {$name} (table {$table})")
        ->values()
        ->all();

    expect(IdentifierRecordingBlueprint::$names)->not->toBeEmpty()
        ->and($tooLong)->toBe([]);
});
