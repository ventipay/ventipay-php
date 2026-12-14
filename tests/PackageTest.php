<?php

declare(strict_types=1);

namespace VentiPay\Tests;

use VentiPay\VentiPay;

/** What `composer require` downloads: the archive of a tag, with what .gitattributes leaves in it. */
final class PackageTest extends \PHPUnit\Framework\TestCase
{
    private const ROOT = __DIR__ . '/..';

    /** @return array<string, mixed> */
    private static function composer(): array
    {
        /** @var array<string, mixed> */
        return json_decode((string) file_get_contents(self::ROOT . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    public function testThePackageHoldsTheLibraryItsLicenseAndItsReadmeAndNothingElse(): void
    {
        preg_match_all('#^/(\S+) export-ignore$#m', (string) file_get_contents(self::ROOT . '/.gitattributes'), $ignored);
        // What git keeps, or would on the next commit: nothing else is in an archive of the repository.
        exec('git -C ' . escapeshellarg(self::ROOT) . ' ls-files --cached --others --exclude-standard 2>&1', $kept, $status);
        if ($status !== 0) {
            self::markTestSkipped('Only git says what an archive of the repository holds, and it did not: ' . implode(' ', $kept));
        }
        $inTheRepository = array_values(array_unique(array_map(static fn(string $path): string => explode('/', $path)[0], $kept)));

        $packaged = array_values(array_diff($inTheRepository, $ignored[1]));
        sort($packaged);

        self::assertSame(['LICENSE', 'README.md', 'composer.json', 'src'], $packaged);
        // And nothing is left out by a line that no longer names anything.
        self::assertSame([], array_values(array_diff($ignored[1], $inTheRepository)));
    }

    public function testThePackageSaysWhatItNeedsAndNeedsNothingButPhpAndCurl(): void
    {
        $composer = self::composer();

        self::assertSame('ventipay/ventipay-php', $composer['name']);
        self::assertSame('MIT', $composer['license']);
        self::assertSame(['php' => '>=8.1', 'ext-curl' => '*'], $composer['require']);
        self::assertSame(['psr-4' => ['VentiPay\\' => 'src/']], $composer['autoload']);
        // The version is the tag's: written here too, it would be one more place to keep in step.
        self::assertArrayNotHasKey('version', $composer);
    }

    public function testTheVersionIsOneAReleaseCanBeTaggedWith(): void
    {
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+(-[0-9A-Za-z.]+)?$/', VentiPay::VERSION);
        // The release reads it from the source, by this line.
        self::assertStringContainsString("    public const VERSION = '" . VentiPay::VERSION . "';\n", (string) file_get_contents(self::ROOT . '/src/VentiPay.php'));
    }

    /** @return list<string> The path of every PHP file of the library: what an editor leaves beside them is not one. */
    private static function sources(): array
    {
        $paths = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $paths[] = $file->getPathname();
            }
        }

        return $paths;
    }

    public function testEveryFileOfTheLibraryHoldsTheClassItsPathSays(): void
    {
        $count = 0;
        foreach (self::sources() as $path) {
            $relative = substr($path, strlen(self::ROOT . '/src/'), -strlen('.php'));
            $name = 'VentiPay\\' . str_replace('/', '\\', $relative);
            self::assertTrue(class_exists($name) || interface_exists($name) || trait_exists($name), $name);
            self::assertStringContainsString('declare(strict_types=1);', (string) file_get_contents($path), $name);
            $count++;
        }
        self::assertGreaterThan(150, $count);
    }

    public function testTheLibraryUsesNoExtensionItDoesNotAskFor(): void
    {
        // The functions of extensions a PHP may come without. curl is asked for; json, hash, pcre and random are always there.
        $optional = '/(?<![\w>:$])(mb_\w+|iconv\w*|ctype_\w+|intl\w+|grapheme_\w+|normalizer_\w+|bc\w+|gmp_\w+|simplexml_\w+|openssl_\w+|sodium_\w+)\(/';
        foreach (self::sources() as $path) {
            self::assertDoesNotMatchRegularExpression($optional, (string) file_get_contents($path), $path);
        }
    }
}
