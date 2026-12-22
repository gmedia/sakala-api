<?php

declare(strict_types=1);

use App\Console\Commands\RenderTokenApiTablesCommand;
use App\Support\Scramble\TokenApiDocumentation;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;

/*
 * docs/TOKEN_API.md is the contract the Sakala CLI is written against
 * (api #130, PR C). Its type tables are generated from the committed
 * snapshot, and every JSON example names the response it shows
 * (`<!-- contract: GET /token 200 -->`) and must match that response's
 * schema in the snapshot. An example that is deliberately partial says so
 * (`<!-- contract: none — <reason> -->`). So the prose cannot drift from
 * the snapshot, and the snapshot test keeps the snapshot equal to the code.
 */

const TOKEN_API_CONTRACT_TAG = '/^<!-- contract: (?<target>.+?) -->$/';

/**
 * Every ```json block of the document with the line before it.
 *
 * @return list<array{line: int, tag: string, json: string}>
 */
function tokenApiDocumentExamples(): array
{
    $lines = explode("\n", (string) file_get_contents(base_path(RenderTokenApiTablesCommand::DOCUMENT_PATH)));
    $examples = [];

    foreach ($lines as $index => $line) {
        if (trim($line) !== '```json') {
            continue;
        }

        $body = [];

        for ($next = $index + 1; $next < count($lines) && trim($lines[$next]) !== '```'; $next++) {
            $body[] = $lines[$next];
        }

        $previous = $index - 1;

        while ($previous >= 0 && trim($lines[$previous]) === '') {
            $previous--;
        }

        $examples[] = [
            'line' => $index + 1,
            'tag' => $previous >= 0 ? trim($lines[$previous]) : '',
            'json' => implode("\n", $body),
        ];
    }

    return $examples;
}

/**
 * The JSON pointer, inside the snapshot, of the schema of one response
 * (`GET /projects/{project} 200`), following a reference to a shared
 * response.
 */
function tokenApiResponseSchemaPointer(stdClass $snapshot, string $target): string
{
    expect($target)->toMatch('/^(GET|POST|PATCH|DELETE) \/\S* \d{3}$/', "Unreadable contract tag: {$target}");

    [$method, $path, $status] = explode(' ', $target);
    $operation = $snapshot->paths->{$path}->{strtolower($method)} ?? null;
    expect($operation)->not->toBeNull("No operation {$method} {$path} in the snapshot.");

    $response = $operation->responses->{$status} ?? null;
    expect($response)->not->toBeNull("{$method} {$path} has no {$status} response in the snapshot.");

    $escape = static fn (string $segment): string => str_replace(['~', '/'], ['~0', '~1'], $segment);
    $base = isset($response->{'$ref'})
        ? (string) $response->{'$ref'}
        : '#/paths/'.$escape($path).'/'.strtolower($method).'/responses/'.$status;

    return $base.'/content/application~1json/schema';
}

test('the type tables of docs/TOKEN_API.md are the ones the snapshot generates; run composer docs:export:token after a change', function (): void {
    $this->artisan('docs:token-api-tables', ['--check' => true])->assertSuccessful();
});

test('every JSON example of docs/TOKEN_API.md names its response and matches its schema in the snapshot', function (): void {
    /** @var stdClass $snapshot */
    $snapshot = json_decode((string) file_get_contents(base_path(TokenApiDocumentation::SNAPSHOT_PATH)), false, flags: JSON_THROW_ON_ERROR);
    $examples = tokenApiDocumentExamples();
    $validated = 0;

    expect($examples)->not->toBeEmpty();

    foreach ($examples as $example) {
        $where = RenderTokenApiTablesCommand::DOCUMENT_PATH.':'.$example['line'];
        expect(preg_match(TOKEN_API_CONTRACT_TAG, $example['tag'], $match))->toBe(1, "{$where}: a JSON example needs a <!-- contract: ... --> line before it.");

        $data = json_decode($example['json'], false, flags: JSON_THROW_ON_ERROR);

        if (str_starts_with($match['target'], 'none — ')) {
            continue;
        }

        // The whole snapshot as the root, so the response schema's $refs to components resolve.
        $schema = clone $snapshot;
        $schema->{'$schema'} = 'https://json-schema.org/draft/2020-12/schema';
        $schema->{'$ref'} = tokenApiResponseSchemaPointer($snapshot, $match['target']);

        $result = (new Validator)->validate($data, $schema);
        $errors = $result->isValid() ? [] : (new ErrorFormatter)->format($result->error());

        expect($errors)->toBe([], "{$where} does not match {$match['target']}: ".json_encode($errors, JSON_UNESCAPED_SLASHES));
        $validated++;
    }

    expect($validated)->toBeGreaterThan(0);
});

test('the example check rejects what the snapshot does not allow', function (): void {
    /** @var stdClass $snapshot */
    $snapshot = json_decode((string) file_get_contents(base_path(TokenApiDocumentation::SNAPSHOT_PATH)), false, flags: JSON_THROW_ON_ERROR);
    $schema = clone $snapshot;
    $schema->{'$schema'} = 'https://json-schema.org/draft/2020-12/schema';
    $schema->{'$ref'} = tokenApiResponseSchemaPointer($snapshot, 'GET /token 401');

    $validator = new Validator;

    expect($validator->validate(json_decode('{"message": "x", "code": "TOKEN_INVALID"}'), $schema)->isValid())->toBeTrue()
        ->and($validator->validate(json_decode('{"message": "x", "code": "SOMETHING_ELSE"}'), $schema)->isValid())->toBeFalse()
        ->and($validator->validate(json_decode('{"code": "TOKEN_INVALID"}'), $schema)->isValid())->toBeFalse();
});
