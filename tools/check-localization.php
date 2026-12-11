<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

if ($argc !== 2 || !is_dir($argv[1])) {
    fwrite(STDERR, "Usage: php tools/check-localization.php <extracted JoomShopping directory>\n");
    exit(2);
}

function readLanguage(string $path, bool $isTranslation): array
{
    if (!is_readable($path)) {
        throw new RuntimeException("Cannot read $path");
    }

    $contents = file_get_contents($path);
    if ($contents === false || preg_match('//u', $contents) !== 1) {
        throw new RuntimeException("Invalid UTF-8 in $path");
    }

    if (str_starts_with($contents, "\xEF\xBB\xBF")) {
        if ($isTranslation) {
            throw new RuntimeException("Unexpected UTF-8 BOM in $path");
        }
        $contents = substr($contents, 3);
    }

    $keys = [];
    foreach (preg_split('/\R/u', $contents) as $offset => $line) {
        if (preg_match('/^\h*(?:$|;)/', $line)) {
            continue;
        }

        $lineNumber = $offset + 1;
        if (!preg_match('/^\h*([A-Za-z0-9_.-]+)\h*=/', $line, $match)) {
            throw new RuntimeException("Invalid key in $path:$lineNumber");
        }

        $key = $match[1];
        if ($isTranslation && $key !== strtoupper($key)) {
            throw new RuntimeException("Expected uppercase key $key in $path:$lineNumber");
        }
        if (isset($keys[$key])) {
            throw new RuntimeException("Duplicate key $key in $path:$lineNumber");
        }
        $keys[$key] = true;
    }

    $strings = parse_ini_string($contents, false, INI_SCANNER_RAW);
    if ($strings === false || array_keys($strings) !== array_keys($keys)) {
        throw new RuntimeException("Cannot parse all language keys in $path");
    }

    return $strings;
}

function formatTokens(string $value): array
{
    // Also detect the strftime date tokens used in the help text.
    preg_match_all("/%%|%(?:[0-9]+\\$)?(?:[-+0]|'.)*(?:[0-9]+)?(?:\\.[0-9]+)?[bcdeEfFgGhHosuxXmyY]/", $value, $matches);

    return $matches[0];
}

$source = rtrim($argv[1], '/\\');
$root = dirname(__DIR__);

if (!function_exists('simplexml_load_file')) {
    fwrite(STDERR, "PHP SimpleXML is required.\n");
    exit(2);
}

$manifest = simplexml_load_file($source . '/jshopping.xml', 'SimpleXMLElement', LIBXML_NONET);
if ($manifest === false || !isset($manifest->version) || trim((string) $manifest->version) === '') {
    fwrite(STDERR, "Cannot read the JoomShopping version in $source/jshopping.xml.\n");
    exit(2);
}
printf("JoomShopping %s (en-GB -> uk-UA)\n", trim((string) $manifest->version));

$pairs = [
    'site/language/en-GB/en-GB.com_jshopping.ini' =>
        'components/com_jshopping/language/uk-UA/uk-UA.com_jshopping.ini',
    'admin/language/en-GB/en-GB.com_jshopping.ini' =>
        'administrator/components/com_jshopping/language/uk-UA/uk-UA.com_jshopping.ini',
    'admin/language/en-GB.com_jshopping.sys.ini' =>
        'administrator/language/uk-UA/uk-UA.com_jshopping.sys.ini',
    'admin/language/en-GB/en-GB.com_jshopping_help.ini' =>
        'administrator/components/com_jshopping/language/uk-UA/uk-UA.com_jshopping_help.ini',
];

$errors = 0;
foreach ($pairs as $sourceFile => $translationFile) {
    try {
        $reference = readLanguage($source . '/' . $sourceFile, false);
        $translation = readLanguage($root . '/' . $translationFile, true);
    } catch (RuntimeException $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        $errors++;
        continue;
    }

    foreach ($reference as $key => $original) {
        if (!isset($translation[$key]) || trim($translation[$key]) === '') {
            fwrite(STDERR, "$translationFile: missing or empty key $key\n");
            $errors++;
            continue;
        }

        $expected = formatTokens($original);
        $actual = formatTokens($translation[$key]);
        if ($expected === $actual) {
            continue;
        }

        // This legacy string has no direct caller in 5.11.1. Keep its existing argument contract.
        if ($key === 'JSHOP_USEND_MSG_ACTIVATE'
            && $sourceFile === 'site/language/en-GB/en-GB.com_jshopping.ini'
            && $expected === array_fill(0, 6, '%s')
            && $actual === array_fill(0, 5, '%s')
        ) {
            fwrite(STDERR, "$translationFile: warning: $key uses five arguments; the reference uses six.\n");
            continue;
        }

        fwrite(STDERR, "$translationFile: different format parameters for $key\n");
        $errors++;
    }

    printf("%d/%d reference keys in %s\n", count(array_intersect_key($reference, $translation)), count($reference), $translationFile);
}

exit($errors === 0 ? 0 : 1);
