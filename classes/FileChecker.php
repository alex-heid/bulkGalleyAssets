<?php

/**
 * @file plugins/generic/bulkGalleyAssets/classes/FileChecker.php
 *
 * @class FileChecker
 *
 * @brief Decide whether an uploaded file may be attached to a galley.
 *
 * Shared by OJS 3.3 and 3.5: it must run on PHP 7.3 and must not use OJS classes.
 */

namespace APP\plugins\generic\bulkGalleyAssets\classes;

class FileChecker
{
    // Reasons why a file can't be used.
    public const PROBLEM_NAME = 'name';
    public const PROBLEM_TYPE = 'type';
    public const PROBLEM_EMPTY = 'empty';
    public const PROBLEM_CONTENT = 'content';
    public const PROBLEM_SCRIPT = 'script';

    private const MIME_TYPES = [
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'svg' => 'image/svg+xml',
        'css' => 'text/css',
    ];

    /** OJS shortens longer names, and then the galley's reference no longer matches. */
    private const MAX_NAME_LENGTH = 127;

    private const SVG_NAMESPACE = 'http://www.w3.org/2000/svg';

    /** Elements that run scripts or load other documents, in SVG or in HTML inside an SVG */
    private const ACTIVE_ELEMENTS = [
        'script', 'handler', 'listener', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet',
        'base', 'meta', 'link', 'form',
    ];

    /**
     * @return string[] The allowed extensions
     */
    public static function extensions(): array
    {
        return array_keys(self::MIME_TYPES);
    }

    /**
     * The extension of a file name in lower case.
     */
    public static function extension(string $name): string
    {
        return strtolower(pathinfo($name, PATHINFO_EXTENSION));
    }

    /**
     * The MIME type that belongs to an allowed file name.
     */
    public static function mimeType(string $name): string
    {
        return self::MIME_TYPES[self::extension($name)];
    }

    /**
     * Check only the name, for example before a file is unpacked.
     *
     * @return ?string One of the PROBLEM_ constants, or null if the name can be used
     */
    public static function checkName(string $name): ?string
    {
        if (
            !mb_check_encoding($name, 'UTF-8')
            || mb_strlen($name, 'UTF-8') > self::MAX_NAME_LENGTH
            || preg_match('/[\x00-\x1F\x7F\/\\\\]/', $name)
        ) {
            return self::PROBLEM_NAME;
        }
        return isset(self::MIME_TYPES[self::extension($name)]) ? null : self::PROBLEM_TYPE;
    }

    /**
     * @param string $path Where the file is
     * @param string $name The name the user gave it
     *
     * @return ?string One of the PROBLEM_ constants, or null if the file can be used
     */
    public static function check(string $path, string $name): ?string
    {
        $problem = self::checkName($name);
        if ($problem) {
            return $problem;
        }
        $extension = self::extension($name);
        if (!filesize($path)) {
            return self::PROBLEM_EMPTY;
        }
        switch ($extension) {
            case 'svg':
                return self::checkSvg(file_get_contents($path));
            case 'css':
                return self::isCss(file_get_contents($path)) ? null : self::PROBLEM_CONTENT;
            default:
                $image = @getimagesize($path);
                return $image && $image['mime'] === self::MIME_TYPES[$extension] ? null : self::PROBLEM_CONTENT;
        }
    }

    /**
     * CSS has no signature, so this only finds files that are clearly something else.
     */
    private static function isCss(string $contents): bool
    {
        // Binary files have null bytes. A page or XML file starts with a tag.
        // Old stylesheets can start with "<!--", which CSS allows.
        return strpos($contents, "\0") === false
            && !preg_match('/^(\xEF\xBB\xBF)?\s*<(?!!--)/', $contents);
    }

    private static function checkSvg(string $contents): ?string
    {
        // In other encodings, a browser could read the file differently from this check.
        if (
            strpos($contents, "\0") !== false
            || (preg_match('/^(?:\xEF\xBB\xBF)?<\?xml[^>]*?\sencoding\s*=\s*["\']([^"\']*)/', $contents, $match)
                && !in_array(strtolower($match[1]), ['utf-8', 'us-ascii', 'iso-8859-1']))
        ) {
            return self::PROBLEM_CONTENT;
        }

        // <!ATTLIST can add attributes that PHP doesn't show but a browser applies.
        // Entities may only be plain text: LIBXML_NOENT below would read the files that others name.
        if (preg_match('/<!ATTLIST|<!ENTITY\s+(%|\S+\s+(SYSTEM|PUBLIC)\b)/', $contents)) {
            return self::PROBLEM_SCRIPT;
        }

        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        // Entities are filled in, so that the check sees what a browser sees.
        $isLoaded = $document->loadXML($contents, LIBXML_NONET | LIBXML_NOENT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (
            !$isLoaded
            || $document->documentElement->localName !== 'svg'
            || $document->documentElement->namespaceURI !== self::SVG_NAMESPACE
        ) {
            return self::PROBLEM_CONTENT;
        }
        return self::hasActiveContent($document) ? self::PROBLEM_SCRIPT : null;
    }

    private static function hasActiveContent(\DOMDocument $document): bool
    {
        $xpath = new \DOMXPath($document);

        // An XSLT stylesheet can create scripts.
        if ($xpath->query('//processing-instruction("xml-stylesheet")')->length) {
            return true;
        }

        foreach ($xpath->query('//*') as $element) {
            $name = strtolower($element->localName);
            if (in_array($name, self::ACTIVE_ELEMENTS)) {
                return true;
            }
            foreach ($element->attributes as $attribute) {
                if (!$attribute->namespaceURI && stripos($attribute->localName, 'on') === 0) {
                    return true;
                }
                // Browsers ignore spaces and control characters in "java script:".
                $value = preg_replace('/[\x00-\x20]+/', '', $attribute->value);
                if (preg_match('/(java|vb|live)script:|data:(text\/|application\/)[a-z+]*(html|xml)/i', $value)) {
                    return true;
                }
                // <use> would add the elements of the other image to this one.
                if ($name === 'use' && $attribute->localName === 'href' && stripos($value, 'data:') === 0) {
                    return true;
                }
            }
        }
        return false;
    }
}
