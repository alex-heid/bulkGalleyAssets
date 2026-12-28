<?php

/**
 * @file plugins/generic/bulkGalleyAssets/classes/ReferenceChecker.php
 *
 * @class ReferenceChecker
 *
 * @brief Compare the files that a galley refers to with the files attached to it.
 *
 * Shared by OJS 3.3 and 3.5: it must run on PHP 7.3 and must not use OJS classes.
 *
 * OJS connects a reference to an attached file with text replacement when the galley
 * is viewed. See HtmlArticleGalleyPlugin::_getHTMLContents() and
 * LensGalleyPlugin::_getXMLContents(). The rules here follow that code.
 */

namespace APP\plugins\generic\bulkGalleyAssets\classes;

class ReferenceChecker
{
    // Reasons why a file may not show in the galley even if it is attached.
    public const PROBLEM_CASE = 'case';
    public const PROBLEM_CHARACTERS = 'characters';
    public const PROBLEM_QUOTES = 'quotes';
    public const PROBLEM_CSS_URL = 'cssUrl';
    public const PROBLEM_CSS_URL_VERSION = 'cssUrlVersion';
    public const PROBLEM_PLACE = 'place';
    public const PROBLEM_SIMILAR_NAME = 'similarName';
    public const PROBLEM_INSIDE_CSS = 'insideCss';

    /** Attributes in which OJS replaces references. OJS also finds them at the end of a longer name, such as data-src. */
    private const CONNECTED_ATTRIBUTE = '/(src|href|data)$/i';

    /** JATS elements that show or offer a file. Other links, such as ext-link, point to web pages. */
    private const XML_FILE_ELEMENTS = ['graphic', 'inline-graphic', 'media', 'supplementary-material', 'inline-supplementary-material'];

    /** A link in the text counts only if it leads to one of these, not to another page. */
    private const LINKED_FILE = '/\.(png|jpe?g|gif|webp|svg|tiff?|bmp|avif|css|js|pdf|csv|txt|zip|docx?|xlsx?|pptx?|mp[34]|m4[av]|webm|og[gv]|wav)$/i';

    /** @var bool */
    private $isHtml;

    /** @var bool */
    private $connectsCssUrls;

    /** @var array[] Each with 'raw', 'name', 'problem' (null if OJS can connect it) and 'isCss' */
    private $references = [];

    /**
     * @param string $contents The text of the galley file
     * @param bool $isHtml Whether it is an HTML galley. If not, it is XML.
     * @param bool $connectsCssUrls Whether this OJS release replaces url(name). 3.3.0-10 doesn't.
     */
    public function __construct(string $contents, bool $isHtml, bool $connectsCssUrls = true)
    {
        $this->isHtml = $isHtml;
        $this->connectsCssUrls = $connectsCssUrls;
        $this->readGalley(self::toUtf8($contents));
    }

    /**
     * @param string[] $attachedNames Names of the files attached to the galley
     * @param string[] $stylesheets Contents of the attached stylesheets, by file name
     *
     * @return array 'missing' is a list of file names. 'problems' has a list of texts to show for each problem found.
     */
    public function check(array $attachedNames, array $stylesheets = []): array
    {
        $missing = [];
        $problems = [];

        foreach ($this->references as $reference) {
            $name = $reference['name'];
            if (!in_array($name, $attachedNames, true)) {
                $missing[] = $name;
                foreach ($attachedNames as $attachedName) {
                    if (mb_strtolower($attachedName, 'UTF-8') === mb_strtolower($name, 'UTF-8')) {
                        $problems[self::PROBLEM_CASE][] = "{$attachedName} → {$name}";
                    }
                }
            }
            if ($reference['problem']) {
                $problems[$reference['problem']][] = $name;
                continue;
            }
            if ($reference['isCss']) {
                continue;
            }
            // In attributes, OJS compares only the end: e-1.png also matches figure-1.png.
            foreach ($attachedNames as $attachedName) {
                if ($attachedName !== $name && self::endsWith($reference['raw'], rawurlencode($attachedName))) {
                    $problems[self::PROBLEM_SIMILAR_NAME][] = "{$attachedName} → {$name}";
                }
            }
        }

        foreach ($stylesheets as $stylesheetName => $css) {
            foreach (self::findInCss(self::toUtf8($css)) as $found) {
                if (self::isLocal($found['value'])) {
                    $problems[self::PROBLEM_INSIDE_CSS][] = self::fileName($found['value']) . " ({$stylesheetName})";
                }
            }
        }

        return [
            'missing' => self::sortedUnique($missing),
            'problems' => array_map([self::class, 'sortedUnique'], $problems),
        ];
    }

    /**
     * Find all references in the galley.
     */
    private function readGalley(string $contents): void
    {
        // Text in comments and scripts can look like a reference.
        $contents = self::replace('/<!--.*?-->/s', '', $contents);
        if ($this->isHtml) {
            $contents = self::replace('/(<script\b[^>]*+>).*?<\/script\s*>/is', '$1', $contents);
            foreach (self::matchAll('/<style\b[^>]*+>(.*?)<\/style\s*>/is', $contents) as $style) {
                $this->addCss($style[1]);
            }
            $contents = self::replace('/(<style\b[^>]*+>).*?<\/style\s*>/is', '$1', $contents);
        } else {
            $contents = self::replace('/<!\[CDATA\[.*?\]\]>/s', '', $contents);
        }

        // The possessive quantifiers keep large embedded images (data: addresses) from exhausting PCRE.
        $tags = self::matchAll('/<([a-z][\w:.-]*+)((?:[^<>"\']++|"[^"]*+"|\'[^\']*+\')*+)>/i', $contents);
        foreach ($tags as $tag) {
            $element = strtolower($tag[1]);
            $attributes = self::matchAll(
                '/([^\s=\/"\'<>]++)\s*+=\s*+(?:(")([^"]*+)"|(\')([^\']*+)\'|([^\s"\'<>]++))/',
                $tag[2]
            );
            $values = [];
            foreach ($attributes as $attribute) {
                $values[strtolower($attribute[1])] = [
                    'raw' => $attribute[6] ?? $attribute[5] ?? $attribute[3],
                    'isDoubleQuoted' => $attribute[2] === '"',
                ];
            }
            if ($this->isHtml) {
                $this->addHtmlElement($element, $values);
            } elseif (in_array($element, self::XML_FILE_ELEMENTS)) {
                foreach ($values as $attributeName => $value) {
                    if (preg_match('/(^|:)href$/', $attributeName)) {
                        $this->addAttribute($attributeName, $value);
                    }
                }
            }
        }
    }

    private function addHtmlElement(string $element, array $values): void
    {
        foreach ($values as $attributeName => $value) {
            switch ($attributeName) {
                case 'src':
                case 'data-src':
                case 'poster':
                    $this->addAttribute($attributeName, $value);
                    break;
                case 'data':
                    if ($element === 'object') {
                        $this->addAttribute($attributeName, $value);
                    }
                    break;
                case 'href':
                case 'xlink:href':
                    $isLink = in_array($element, ['a', 'area'])
                        && !preg_match(self::LINKED_FILE, self::fileName(self::decode($value['raw'])));
                    // Of the <link> elements, only these load a file. Others name related pages.
                    $isOtherLink = $element === 'link'
                        && !preg_match('/\b(stylesheet|icon|preload)\b/i', $values['rel']['raw'] ?? '');
                    if (!$isLink && !$isOtherLink && $element !== 'base') {
                        $this->addAttribute($attributeName, $value);
                    }
                    break;
                case 'srcset':
                case 'data-srcset':
                    // A list such as "small.png 1x, large.png 2x"
                    foreach (self::matchAll('/([^\s,]\S*[^\s,])(?:\s+[\d.]+[wxh])*\s*(?:,|$)/', $value['raw']) as $candidate) {
                        $this->add($candidate[1], self::decode($candidate[1]), self::PROBLEM_PLACE);
                    }
                    break;
                case 'style':
                    $this->addCss(self::decode($value['raw']));
                    break;
            }
        }
    }

    private function addAttribute(string $attributeName, array $value): void
    {
        $problem = null;
        if (!preg_match(self::CONNECTED_ATTRIBUTE, $attributeName)) {
            $problem = self::PROBLEM_PLACE;
        } elseif (!$value['isDoubleQuoted']) {
            $problem = self::PROBLEM_QUOTES;
        }
        $this->add($value['raw'], self::decode($value['raw']), $problem);
    }

    /**
     * Add the references in a <style> element or a style attribute.
     */
    private function addCss(string $css): void
    {
        foreach (self::findInCss($css) as $found) {
            $problem = null;
            if ($found['isImport']) {
                $problem = self::PROBLEM_PLACE;
            } elseif (!$this->connectsCssUrls) {
                $problem = self::PROBLEM_CSS_URL_VERSION;
            } elseif (!preg_match('/^url\([^\s"\'\/\\\\]+\)$/i', $found['text'])) {
                // OJS only replaces url(name): without quotes, spaces or a folder.
                $problem = self::PROBLEM_CSS_URL;
            }
            $this->add($found['value'], $found['value'], $problem, true);
        }
    }

    private function add(string $raw, string $value, ?string $problem, bool $isCss = false): void
    {
        if (!self::isLocal($value)) {
            return;
        }
        $name = self::fileName($value);
        if ($name === '') {
            return;
        }
        if (!$problem && !self::endsWith($raw, rawurlencode($name))) {
            $problem = self::PROBLEM_CHARACTERS;
        }
        $this->references[] = ['raw' => $raw, 'name' => $name, 'problem' => $problem, 'isCss' => $isCss];
    }

    /**
     * Find url(...) and @import "..." in CSS.
     *
     * @return array[] Each with 'text' (as written), 'value' (the address) and 'isImport' (whether it is an @import without url())
     */
    private static function findInCss(string $css): array
    {
        $css = self::replace('/\/\*.*?\*\//s', '', $css);
        $found = [];
        $pattern = '/(@import\s*+(?=["\'])|url\(\s*+)(?:"([^"]*+)"|\'([^\']*+)\'|([^\s"\'()]++))\s*+(\)?)/i';
        foreach (self::matchAll($pattern, $css) as $match) {
            $found[] = [
                'text' => $match[0],
                'value' => $match[4] !== '' ? $match[4] : ($match[3] !== '' ? $match[3] : $match[2]),
                'isImport' => $match[1][0] === '@',
            ];
        }
        return $found;
    }

    /**
     * Whether an address points to a file next to the galley. Addresses with a
     * scheme (https:, data:, ojs:) or a leading slash point to the web or the server.
     */
    private static function isLocal(string $value): bool
    {
        $value = trim($value);
        // Files exported by Word can refer to file:///C:/... or C:\...
        if (preg_match('/^(file:|[a-z]:[\\\\\/])/i', $value)) {
            return true;
        }
        // OJS fills in variables such as {$currentUrl}.
        return $value !== '' && !preg_match('/^([a-z][a-z0-9+.-]*:|[\/\\\\#?]|\{\$)/i', $value);
    }

    /**
     * The file name in an address, without folders, query and anchor.
     */
    private static function fileName(string $value): string
    {
        $path = self::replace('/[?#].*$/s', '', trim($value));
        $parts = preg_split('/[\/\\\\]/', $path);
        return self::toUtf8(rawurldecode(end($parts)));
    }

    private static function decode(string $value): string
    {
        return html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private static function toUtf8(string $text): string
    {
        return mb_check_encoding($text, 'UTF-8') ? $text : mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
    }

    private static function endsWith(string $text, string $end): bool
    {
        return $end !== '' && substr($text, -strlen($end)) === $end;
    }

    private static function sortedUnique(array $texts): array
    {
        $texts = array_unique($texts);
        natcasesort($texts);
        return array_values($texts);
    }

    /**
     * Without this check, an error in PCRE would look like a galley without missing files.
     */
    private static function matchAll(string $pattern, string $text): array
    {
        if (preg_match_all($pattern, $text, $matches, PREG_SET_ORDER) === false) {
            throw new \RuntimeException('Could not read the galley: PCRE error ' . preg_last_error());
        }
        return $matches;
    }

    private static function replace(string $pattern, string $replacement, string $text): string
    {
        $result = preg_replace($pattern, $replacement, $text);
        if ($result === null) {
            throw new \RuntimeException('Could not read the galley: PCRE error ' . preg_last_error());
        }
        return $result;
    }
}
