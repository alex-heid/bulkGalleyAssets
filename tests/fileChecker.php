<?php

/**
 * Tests for classes/FileChecker.php. They need PHP 7.3 or later, but not OJS:
 *   php tests/fileChecker.php
 */

use APP\plugins\generic\bulkGalleyAssets\classes\FileChecker;

require __DIR__ . '/../classes/FileChecker.php';

$failures = 0;

function expect(string $title, string $name, string $contents, ?string $expected): void
{
    global $failures;
    $path = tempnam(sys_get_temp_dir(), 'test');
    file_put_contents($path, $contents);
    $actual = FileChecker::check($path, $name);
    unlink($path);
    if ($actual === $expected) {
        echo "ok    {$title}\n";
        return;
    }
    $failures++;
    echo "FAIL  {$title}: expected " . json_encode($expected) . ', got ' . json_encode($actual) . "\n";
}

function svg(string $content, string $attributes = ''): string
{
    return "<svg xmlns=\"http://www.w3.org/2000/svg\" xmlns:xlink=\"http://www.w3.org/1999/xlink\" {$attributes}>{$content}</svg>";
}

$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
$gif = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
$webp = base64_decode('UklGRhoAAABXRUJQVlA4TA0AAAAvAAAAEAcQERGIiP4HAA==');
$jpeg = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00\xFF\xC0\x00\x0B\x08\x00\x01\x00\x01\x01\x01\x11\x00\xFF\xD9";

expect('PNG', 'a.png', $png, null);
expect('GIF', 'a.gif', $gif, null);
expect('WebP', 'a.webp', $webp, null);
expect('JPEG', 'a.jpg', $jpeg, null);
expect('upper case, long extension', 'A b.JPEG', $jpeg, null);
expect('PNG named .jpg', 'a.jpg', $png, 'content');
expect('PHP named .png', 'a.png', '<?php echo 1;', 'content');
expect('PHP', 'shell.php', '<?php echo 1;', 'type');
expect('image named .php', 'a.png.php', $png, 'type');
expect('no extension', 'png', $png, 'type');
expect('ZIP', 'a.zip', "PK\x03\x04", 'type');
expect('empty', 'a.css', '', 'empty');
expect('folder in the name', '../a.png', $png, 'name');
expect('name that is not UTF-8', "a\xF1o.png", $png, 'name');
expect('longest name', str_repeat('ñ', 123) . '.png', $png, null);
expect('name that is too long', str_repeat('ñ', 124) . '.png', $png, 'name');

expect('CSS', 'a.css', "@charset \"utf-8\";\n.a > .b { color: red }", null);
expect('CSS in a comment', 'a.css', "\xEF\xBB\xBF<!-- a { color: red } -->", null);
expect('HTML named .css', 'a.css', "\n<!DOCTYPE html><p>x</p>", 'content');
expect('PNG named .css', 'a.css', $png, 'content');

$doctype = '<!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd"';
expect('SVG', 'a.svg', svg('<style>.a{fill:red}</style><a href="https://x.org/"><path class="a" d="M0 0"/></a>'), null);
expect('SVG from Inkscape', 'a.svg', '<?xml version="1.0" encoding="UTF-8" standalone="no"?>' . $doctype . '>' . svg('<metadata/><foreignObject><p xmlns="http://www.w3.org/1999/xhtml">x</p></foreignObject>'), null);
expect('SVG from Illustrator', 'a.svg', '<?xml version="1.0" encoding="iso-8859-1"?>' . $doctype . ' [<!ENTITY ns_svg "http://www.w3.org/2000/svg">]><svg xmlns="&ns_svg;"><g/></svg>', null);
expect('SVG with an embedded image', 'a.svg', svg('<image xlink:href="data:image/png;base64,AAAA"/>'), null);
expect('text about scripts', 'a.svg', svg('<text>onload &lt;script&gt; javascript: x</text>'), null);
expect('broken SVG', 'a.svg', '<svg xmlns="http://www.w3.org/2000/svg"><g>', 'content');
expect('HTML named .svg', 'a.svg', '<html><body/></html>', 'content');
expect('SVG without namespace', 'a.svg', '<svg><g/></svg>', 'content');
expect('SVG in UTF-7', 'a.svg', '<?xml version="1.0" encoding="UTF-7"?>' . svg(''), 'content');
expect('SVG in UTF-16', 'a.svg', "\xFF\xFE" . mb_convert_encoding(svg('<script/>'), 'UTF-16LE', 'UTF-8'), 'content');
expect('script', 'a.svg', svg('<g><script>alert(1)</script></g>'), 'script');
expect('script with a prefix', 'a.svg', '<s:svg xmlns:s="http://www.w3.org/2000/svg"><s:script href="x.js"/></s:svg>', 'script');
expect('HTML script', 'a.svg', svg('<foreignObject><h:SCRIPT xmlns:h="http://www.w3.org/1999/xhtml"/></foreignObject>'), 'script');
expect('iframe', 'a.svg', svg('<foreignObject><iframe xmlns="http://www.w3.org/1999/xhtml" srcdoc="x"/></foreignObject>'), 'script');
expect('event attribute', 'a.svg', svg('', 'onload="alert(1)"'), 'script');
expect('event attribute in capitals', 'a.svg', svg('<g ONclick="alert(1)"/>'), 'script');
expect('javascript link', 'a.svg', svg('<a xlink:href=" java&#10;script&#58;alert(1)"/>'), 'script');
expect('animated link', 'a.svg', svg('<a><animate attributeName="href" values="x;javascript:alert(1)"/></a>'), 'script');
expect('HTML in a link', 'a.svg', svg('<a href="data:text/html,x"/>'), 'script');
expect('use of embedded data', 'a.svg', svg('<use xlink:href="data:image/svg+xml;base64,AAAA#x"/>'), 'script');
expect('XSLT', 'a.svg', '<?xml-stylesheet type="text/xsl" href="x.xsl"?>' . svg(''), 'script');
expect('script in an entity', 'a.svg', '<!DOCTYPE svg [<!ENTITY x "<script xmlns=\'http://www.w3.org/2000/svg\'>alert(1)</script>">]>' . svg('&x;'), 'script');
expect('link in an entity', 'a.svg', '<!DOCTYPE svg [<!ENTITY x "javascript:alert(1)">]>' . svg('<a href="&x;"/>'), 'script');
expect('entity that reads a file', 'a.svg', '<!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/hostname">]>' . svg('<text>&x;</text>'), 'script');
$bomb = '<!ENTITY a "' . str_repeat('x', 1000) . '">';
foreach (range('b', 'h') as $i => $letter) {
    $bomb .= "<!ENTITY {$letter} \"" . str_repeat('&' . chr(ord('a') + $i) . ';', 20) . '">';
}
expect('entities that grow without limit', 'a.svg', "<!DOCTYPE svg [{$bomb}]>" . svg('<text>&h;</text>'), 'content');
expect('default attribute', 'a.svg', '<!DOCTYPE svg [<!ATTLIST svg onload CDATA "alert(1)">]>' . svg(''), 'script');
expect('parameter entity', 'a.svg', '<!DOCTYPE svg [<!ENTITY % x "<!ATT"> %x;]>' . svg(''), 'script');

$assets = __DIR__ . '/../docker/seed/fixtures/assets';
if (is_dir($assets)) {
    foreach (glob("{$assets}/*") as $path) {
        expect('sample ' . basename($path), basename($path), file_get_contents($path), null);
    }
}

echo $failures ? "\n{$failures} failed\n" : "\nAll passed\n";
exit($failures ? 1 : 0);
