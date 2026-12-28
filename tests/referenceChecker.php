<?php

/**
 * Tests for classes/ReferenceChecker.php. They need PHP 7.3 or later, but not OJS:
 *   php tests/referenceChecker.php
 */

use APP\plugins\generic\bulkGalleyAssets\classes\ReferenceChecker;

require __DIR__ . '/../classes/ReferenceChecker.php';

$failures = 0;

function expect(string $title, array $actual, array $missing, array $problems = []): void
{
    global $failures;
    ksort($actual['problems']);
    ksort($problems);
    $expected = ['missing' => $missing, 'problems' => $problems];
    if ($actual === $expected) {
        echo "ok    {$title}\n";
        return;
    }
    $failures++;
    echo "FAIL  {$title}\n  expected " . json_encode($expected) . "\n  actual   " . json_encode($actual) . "\n";
}

function html(string $contents, array $attached = [], array $stylesheets = []): array
{
    return (new ReferenceChecker($contents, true))->check($attached, $stylesheets);
}

function xml(string $contents, array $attached = []): array
{
    return (new ReferenceChecker($contents, false))->check($attached);
}

$fixtures = __DIR__ . '/../docker/seed/fixtures';
$all = ['article.css', 'banner.png', 'figure-1.png', 'figure-2.png', 'single-quoted.png'];
if (is_dir($fixtures)) {
    $sample = file_get_contents("{$fixtures}/sample-article.html");
    expect('sample HTML, nothing attached', html($sample), array_merge(array_slice($all, 0, 4), ['missing-figure.png', 'single-quoted.png']), ['quotes' => ['single-quoted.png']]);
    expect(
        'sample HTML, all attached',
        html($sample, $all, ['article.css' => file_get_contents("{$fixtures}/assets/article.css")]),
        ['missing-figure.png'],
        ['quotes' => ['single-quoted.png'], 'insideCss' => ['extra.css (article.css)', 'texture.png (article.css)']]
    );
    expect('sample XML', xml(file_get_contents("{$fixtures}/sample-article.xml"), ['figure-1.png']), ['figure-2.png', 'missing-figure.png']);
}

expect('web addresses, anchors and embedded data', html('<img src="https://x.org/a.png"><img src="//x.org/a.png"><img src="/a.png"><img src="data:image/png;base64,AAAA"><a href="#a.png">x</a><a href="mailto:a@x.org">x</a><img src="ojs://public/a.png"><img src="">'), []);
expect('links to pages are ignored, links to files are not', html('<a href="next.html">x</a><a href="data/table.csv">x</a><base href="x/"><link rel="canonical" href="a"><link rel="icon" href="i.png">'), ['i.png', 'table.csv']);
expect('comments and scripts', html('<!-- <img src="a.png"> --><script>x = \'<img src="b.png">\';</script><script src="c.js"></script>'), ['c.js']);
expect('a ">" in an attribute, upper case, line breaks', html("<IMG ALT=\"a > b\"\n SRC = \"a.png\"/>"), ['a.png']);
expect('no quotes', html('<img src=a.png>', ['a.png']), [], ['quotes' => ['a.png']]);
expect('srcset and poster', html('<img src="a.png" srcset="a.png 1x, b.png 2x"><video poster="p.png"></video>', ['a.png']), ['b.png', 'p.png'], ['place' => ['a.png', 'b.png', 'p.png']]);
expect('lazy loading', html('<img data-src="a.png">'), ['a.png']);
expect('object', html('<object data="a.svg"></object><p data="b.png">'), ['a.svg']);
expect('CSS in the galley', html('<style>@import url(i.css); @import "j.css"; a{b:url(a.png)} a{b:url("b.png")} a{b:url(img/c.png)} /* url(d.png) */</style><p style="background:url(&quot;e.png&quot;)">'), ['a.png', 'b.png', 'c.png', 'e.png', 'i.css', 'j.css'], ['cssUrl' => ['b.png', 'c.png', 'e.png'], 'place' => ['j.css']]);
expect('spaces and accents', html('<img src="figura 1.png"><img src="figura%202.png"><img src="año.png">', ['figura 1.png', 'figura 2.png', 'año.png']), [], ['characters' => ['año.png', 'figura 1.png']]);
expect('query', html('<link rel="stylesheet" href="a.css?v=2">', ['a.css']), [], ['characters' => ['a.css']]);
expect('capital letters', html('<img src="figure-1.png">', ['Figure-1.PNG']), ['figure-1.png'], ['case' => ['Figure-1.PNG → figure-1.png']]);
expect('similar name', html('<img src="figure-1.png"><style>a{b:url(figure-1.png)}</style>', ['e-1.png', 'figure-1.png']), [], ['similarName' => ['e-1.png → figure-1.png']]);
expect('Word export', html('<img src="file:///C:/x/a.png"><img src="C:\\x\\b.png">'), ['a.png', 'b.png']);
expect('Windows-1252 text', html("<img src=\"a\xF1o.png\">"), ['año.png'], ['characters' => ['año.png']]);
expect('large embedded image', html('<img src="data:image/png;base64,' . str_repeat('A', 8000000) . '"><img src="a.png">'), ['a.png']);
expect('JATS links to web pages', xml('<ext-link xlink:href="www.x.org/a.pdf"/><self-uri xlink:href="article.pdf"/><media xlink:href="m.mp4"/><inline-graphic xlink:href="i"/><![CDATA[<graphic xlink:href="c.png"/>]]>'), ['i', 'm.mp4']);

// OJS 3.3.0-10 doesn't replace url(name) at all. References in attributes are not affected.
$styled = '<style>a { background: url(a.png) } b { background: url("b.png") }</style><img src="c.png">';
expect(
    'url() in OJS 3.3.0-10',
    (new ReferenceChecker($styled, true, false))->check(['a.png', 'b.png', 'c.png']),
    [],
    ['cssUrlVersion' => ['a.png', 'b.png']]
);
expect(
    'url() in newer releases',
    (new ReferenceChecker($styled, true, true))->check(['a.png', 'b.png', 'c.png']),
    [],
    ['cssUrl' => ['b.png']]
);

echo $failures ? "\n{$failures} failed\n" : "\nAll passed\n";
exit($failures ? 1 : 0);
