<?php

declare(strict_types=1);

namespace VentiPay\Internal;

use VentiPay\File;
use VentiPay\VentiPayError;

/**
 * What a generated method does with its arguments before the request: the id
 * into the path, and each parameter to the query string, the body or the form.
 *
 * @internal
 */
final class Params
{
    /**
     * What the options of a request take. Given as a parameter of the API instead, an idempotency key would
     * travel in the body, where the API does not read it, and the request would not be the safe one asked for.
     */
    public const REQUEST_OPTIONS = ['idempotency_key', 'timeout', 'max_retries', 'headers'];

    /**
     * The path of an object. An empty id would turn `/checkouts/{id}` into
     * `/checkouts/`, the list, and `.` or `..` are resolved away by the URL, to
     * the list or to another resource: either way the answer would not be the
     * object asked for.
     */
    public static function path(string $template, string $id): string
    {
        if ($id === '') {
            throw new VentiPayError('An id is required, as a non-empty string');
        }
        if ($id === '.' || $id === '..') {
            throw new VentiPayError("\"{$id}\" is not an id");
        }

        return str_replace('{id}', Query::encode($id), $template);
    }

    /**
     * The parameters of a method, refused when one of them is an option of the request given in their place.
     *
     * @param array<array-key, mixed> $params
     *
     * @return array<array-key, mixed>
     */
    public static function check(array $params): array
    {
        foreach (self::REQUEST_OPTIONS as $name) {
            if (array_key_exists($name, $params)) {
                throw new VentiPayError(
                    "{$name} is an option of the request, not a parameter of the API: pass it in the array after the parameters, ['{$name}' => ...]",
                );
            }
        }

        return $params;
    }

    /**
     * A write takes its parameters together. The few the API reads from the query
     * string (`expand`, ...) are named by the generated method; everything else
     * is the body.
     *
     * @param array<array-key, mixed> $params
     * @param list<string> $queryNames
     *
     * @return array{array<array-key, mixed>, array<array-key, mixed>} The query and the body.
     */
    public static function split(array $params, array $queryNames): array
    {
        $query = array_intersect_key(self::check($params), array_flip($queryNames));

        return [$query, array_diff_key($params, $query)];
    }

    /**
     * An upload: the parameters that are files, named by the generated method, and the form's other fields.
     *
     * @param array<array-key, mixed> $params
     * @param list<string> $fileNames
     */
    public static function form(array $params, array $fileNames): ?Multipart
    {
        return self::multipart(self::check($params), $fileNames);
    }

    /**
     * The form of a request written by hand, where nothing names its files: a string is a field of text,
     * and anything else has to be a file or several.
     *
     * @param array<array-key, mixed> $form
     */
    public static function formOf(array $form): ?Multipart
    {
        $fileNames = array_keys(array_filter($form, static fn(mixed $value): bool => !is_string($value)));

        return self::multipart($form, array_map(strval(...), $fileNames));
    }

    /**
     * @param array<array-key, mixed> $form
     * @param list<string> $fileNames
     */
    private static function multipart(array $form, array $fileNames): ?Multipart
    {
        $fields = [];
        $files = [];
        foreach ($form as $name => $value) {
            $name = (string) $name;
            if (!in_array($name, $fileNames, true)) {
                if (!is_string($value)) {
                    throw new VentiPayError("\"{$name}\" must be a string to go in a form");
                }
                $fields[$name] = $value;

                continue;
            }
            foreach (is_array($value) ? $value : [$value] as $file) {
                if (!$file instanceof File) {
                    throw new VentiPayError("\"{$name}\" must be a VentiPay\\File, or a list of them: File::fromPath(...) or File::fromString(...)");
                }
                $files[] = [$name, $file];
            }
        }

        return $fields === [] && $files === [] ? null : new Multipart($fields, $files);
    }
}
