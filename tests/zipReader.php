<?php

/**
 * Tests for classes/ZipReader.php. They need PHP 7.3 or later with the extension zip, but not OJS:
 *   php tests/zipReader.php
 */

use APP\plugins\generic\bulkGalleyAssets\classes\ZipReader;

require __DIR__ . '/../classes/ZipReader.php';

const MAX_FILES = 5;

$failures = 0;
$path = tempnam(sys_get_temp_dir(), 'test');
$target = tempnam(sys_get_temp_dir(), 'test');

function expect(string $title, $actual, $expected): void
{
    global $failures;
    if ($actual === $expected) {
        echo "ok    {$title}\n";
        return;
    }
    $failures++;
    echo "FAIL  {$title}: expected " . json_encode($expected) . ', got ' . json_encode($actual) . "\n";
}

/** Write a ZIP. A path that ends with a slash is a folder. */
function writeZip(array $files, ?callable $change = null): void
{
    global $path;
    @unlink($path);
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE);
    foreach ($files as $name => $contents) {
        substr($name, -1) === '/' ? $zip->addEmptyDir($name) : $zip->addFromString($name, $contents);
    }
    if ($change) {
        $change($zip);
    }
    $zip->close();
}

function problem(): ?string
{
    global $path;
    clearstatcache();
    return (new ZipReader())->open($path, MAX_FILES);
}

/** Change bytes in the ZIP, as a damaged or a forged file would have. */
function patch(string $search, string $replacement): void
{
    global $path;
    $contents = file_get_contents($path);
    if (strpos($contents, $search) === false) {
        throw new Exception('Nothing to change');
    }
    file_put_contents($path, str_replace($search, $replacement, $contents));
}

// What is in the ZIP
writeZip([
    'images/' => '',
    'images/a.png' => 'one',
    'a/b/logo.png' => 'two',
    'logo.png' => 'three',
    'windows\\b.css' => 'four',
    '../../1' => 'five',
    '__MACOSX/images/._a.png' => 'x',
    'images/._a.png' => 'x',
    'images/.DS_Store' => 'x',
    'images/Thumbs.db' => 'x',
]);
$reader = new ZipReader();
expect('opens', $reader->open($path, MAX_FILES), null);
expect('files without folders and system files', $reader->files(), [
    ['name' => 'a.png', 'paths' => ['images/a.png']],
    ['name' => 'logo.png', 'paths' => ['a/b/logo.png', 'logo.png']],
    ['name' => 'b.css', 'paths' => ['windows\\b.css']],
    ['name' => '1', 'paths' => ['../../1']],
]);
expect('size', $reader->size('a.png'), 3);
expect('unpacks', $reader->extract('a.png', $target), true);
expect('unpacked contents', file_get_contents($target), 'one');
expect('unpacks a name with a backslash', $reader->extract('b.css', $target), true);
expect('unpacks a name that is a number', $reader->extract('1', $target), true);
expect('contents of a name with ../', file_get_contents($target), 'five');
$reader->close();

// Names and sizes
writeZip(['año.png' => str_repeat('x', 100000), 'empty.css' => '']);
$reader = new ZipReader();
$reader->open($path, MAX_FILES);
expect('name with ñ', $reader->files()[0]['name'], 'año.png');
expect('unpacks a compressed file', $reader->extract('año.png', $target), true);
expect('compressed contents', filesize($target), 100000);
expect('unpacks an empty file', $reader->extract('empty.css', $target), true);
expect('empty contents', filesize($target), 0);
$reader->close();

// Whole ZIPs that are refused
file_put_contents($path, '<?php echo 1;');
expect('not a ZIP', problem(), 'content');
file_put_contents($path, '');
expect('empty file', problem(), 'content');
writeZip(['a.png' => str_repeat('x', 1000)]);
file_put_contents($path, substr(file_get_contents($path), 0, -30));
expect('incomplete ZIP', problem(), 'content');
writeZip(['images/' => '', '.DS_Store' => 'x']);
expect('nothing useful inside', problem(), 'empty');
writeZip(array_fill_keys(['1.png', '2.png', '3.png', '4.png', '5.png', '__MACOSX/6.png', 'a/'], 'x'));
expect('as many files as allowed', problem(), null);
writeZip(array_fill_keys(['1.png', '2.png', '3.png', '4.png', '5.png', '6.png'], 'x'));
expect('too many files', problem(), 'count');
writeZip(['a.png' => 'x'], function (ZipArchive $zip): void {
    $zip->setEncryptionName('a.png', ZipArchive::EM_AES_256, 'secret');
});
expect('password', problem(), 'encrypted');

// Files that are damaged or lie about their size
$contents = str_repeat('x', 100000);
$store = function (ZipArchive $zip): void {
    $zip->setCompressionName('a.css', ZipArchive::CM_STORE);
};
writeZip(['a.css' => 'abcdefgh'], $store);
patch('abcdefgh', 'abcdefgX');
$reader = new ZipReader();
$reader->open($path, MAX_FILES);
expect('changed contents', $reader->extract('a.css', $target), false);
$reader->close();
writeZip(['a.css' => $contents]);
patch(pack('V', 100000), pack('V', 10));
$reader = new ZipReader();
if ($reader->open($path, MAX_FILES) === null) {
    expect('larger than stated', $reader->extract('a.css', $target), false);
    expect('writes no more than stated', filesize($target) <= 10, true);
}
$reader->close();

$sample = __DIR__ . '/../docker/seed/fixtures/sample-files.zip';
if (is_file($sample)) {
    $reader = new ZipReader();
    expect('sample ZIP', $reader->open($sample, 100), null);
    expect('files in the sample ZIP', count($reader->files()), 7);
    foreach ($reader->files() as $file) {
        expect("sample {$file['name']}", $reader->extract($file['name'], $target), true);
    }
    $reader->close();
}

unlink($path);
unlink($target);
echo $failures ? "\n{$failures} failed\n" : "\nAll passed\n";
exit($failures ? 1 : 0);
