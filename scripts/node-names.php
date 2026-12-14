<?php

declare(strict_types=1);

/**
 * Writes tests/fixtures/names.json: the name every operation of openapi/venti.json has in the
 * Node.js library. A test holds this library's methods to it, so a call reads the same in both.
 *
 *     composer names -- ../ventipay-node
 *
 * The names come from the Node.js library's own generator, given the document of this
 * repository: run it after refreshing openapi/venti.json, next to `composer generate`.
 */

namespace VentiPay\Generator;

const ROOT = __DIR__ . '/..';
const NAMES_PATH = ROOT . '/tests/fixtures/names.json';

// Prints `[[key, resource, method], ...]` for the document it is given. The document goes first:
// the generator writes its files when it finds itself as the first argument, as the script being run.
const NODE_SCRIPT = <<<'JS'
    import { readFileSync } from 'node:fs';
    import { pathToFileURL } from 'node:url';
    const [document, generator] = process.argv.slice(1);
    const { generate } = await import(pathToFileURL(generator));
    const { operations } = generate(JSON.parse(readFileSync(document, 'utf8')));
    // A method the Node.js library keeps from its 1.x that the document does not describe has no place here.
    const described = operations.filter((operation) => !operation.undocumented);
    console.log(JSON.stringify(described.map((operation) => [
      `${operation.method.toUpperCase()} ${operation.route}`, operation.resource, operation.name,
    ])));
    JS;

/** `delete` is a reserved word in JavaScript, where the method is `del`. It is not one for a method in PHP. */
function method_name(string $name): string
{
    return (string) preg_replace('/^del(?![a-z])/', 'delete', $name);
}

/** The Node.js library's generator names a resource as the API's path does; its property is in camelCase, as here. */
function property_name(string $resource): string
{
    return lcfirst(str_replace('_', '', ucwords($resource, '_')));
}

function fail(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

$arguments = array_slice($_SERVER['argv'] ?? [], 1);
if (count($arguments) !== 1) {
    fail('Usage: composer names -- <path to ventipay-node>');
}
$generator = realpath($arguments[0] . '/scripts/generate.mjs');
if ($generator === false) {
    fail("{$arguments[0]}/scripts/generate.mjs is not there: give the path to a checkout of ventipay-node");
}

$command = ['node', '--input-type=module', '--eval', NODE_SCRIPT, (string) realpath(ROOT . '/openapi/venti.json'), $generator];
$process = proc_open($command, [1 => ['pipe', 'w']], $pipes);
if ($process === false) {
    fail('node could not be run');
}
$printed = (string) stream_get_contents($pipes[1]);
if (proc_close($process) !== 0) {
    fail('The generator of the Node.js library failed');
}

$names = [];
/** @var list<array{string, string, string}> $operations */
$operations = json_decode($printed, true, 512, JSON_THROW_ON_ERROR);
foreach ($operations as [$key, $resource, $name]) {
    $names[$key] = property_name($resource) . '.' . method_name($name);
}
ksort($names);

file_put_contents(NAMES_PATH, json_encode($names, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
echo 'Wrote the names of ' . count($names) . " operations to tests/fixtures/names.json\n";
