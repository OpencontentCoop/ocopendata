<?php
/**
 * Test della cartella temporanea per richiesta (AttributeConverter\File / Relations).
 *
 * Va eseguito con il kernel eZ e PHP 7.4, per esempio dall'immagine cms/app:
 *   docker run --rm --entrypoint php -w /var/www/html \
 *     -v "$PWD/lib:/var/www/html/extension/ocopendata/lib:ro" \
 *     -v "$PWD/tests:/tests:ro" <immagine cms/app> /tests/per_request_temp_dir.php
 *
 * Con l'argomento "clean" fa solo File::clean() (simula un'altra richiesta che termina).
 */

use Opencontent\Opendata\Api\AttributeConverter\File;
use Opencontent\Opendata\Api\AttributeConverter\Relations;

chdir('/var/www/html');
require 'autoload.php';

$failures = 0;
function check($label, $condition)
{
    global $failures;
    echo ($condition ? 'OK   ' : 'FAIL ') . $label . PHP_EOL;
    if (!$condition) {
        $failures++;
    }
}

function root()
{
    return eZDir::path([eZSys::cacheDirectory(), 'tmp'], true);
}

if (($argv[1] ?? '') === 'clean') {
    File::clean();
    exit(0);
}

eZDir::recursiveDelete(root());
$file = new File('article', 'attachment');

// 1. il file temporaneo sta in cache/tmp/<id>/<nome> e il contenuto è quello decodificato
$method = new ReflectionMethod($file, 'getTemporaryFilePath');
$method->setAccessible(true);
$path = $method->invoke($file, 'prova (1).pdf', null, base64_encode('contenuto di prova'));
check('il percorso termina con il nome del file', basename($path) === 'prova (1).pdf');
check('il file è in una sottocartella per richiesta', preg_match('#/tmp/[0-9a-f]{16}/prova \(1\)\.pdf$#', $path) === 1);
check('il contenuto è corretto', file_get_contents($path) === 'contenuto di prova');
check('il percorso non contiene i separatori | e ##', strpbrk($path, '|#') === false);

// 2. File e Relations usano la stessa cartella per richiesta
$relations = new Relations('article', 'relation');
$relTemp = new ReflectionMethod($relations, 'tempDir');
$relTemp->setAccessible(true);
check('Relations usa la stessa cartella di File', $relTemp->invoke(null) === File::requestTempDir());

// 3. un'altra richiesta (processo separato) che termina non cancella i miei file
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' clean 2>&1', $out, $code);
check('l\'altra richiesta termina senza errori', $code === 0);
check('il mio file temporaneo sopravvive alla clean() di un\'altra richiesta', is_file($path));

// 4. clean() cancella la cartella della richiesta e la prossima ne usa una nuova
$dir = dirname($path);
File::clean();
check('clean() rimuove la cartella della richiesta', !file_exists($dir));
$newDir = File::requestTempDir();
check('dopo clean() la cartella è nuova', rtrim($newDir, '/') !== $dir && is_dir($newDir));
File::clean();

// 5. residui: le voci vecchie di oltre un'ora si rimuovono, quelle recenti restano
$root = root();
eZDir::mkdir($root . 'vecchia', false, true);
file_put_contents($root . 'vecchia/x.pdf', 'x');
file_put_contents($root . 'sciolto-vecchio.pdf', 'x');
eZDir::mkdir($root . 'recente', false, true);
file_put_contents($root . 'recente/y.pdf', 'y');
touch($root . 'vecchia', time() - 7200);
touch($root . 'sciolto-vecchio.pdf', time() - 7200);
File::clean();
check('una cartella vecchia viene rimossa', !file_exists($root . 'vecchia'));
check('un file sciolto vecchio viene rimosso', !file_exists($root . 'sciolto-vecchio.pdf'));
check('una cartella recente (altra richiesta in corso) resta', is_file($root . 'recente/y.pdf'));

eZDir::recursiveDelete(root());
echo $failures === 0 ? "TUTTO OK\n" : "$failures FALLIMENTI\n";
exit($failures === 0 ? 0 : 1);
