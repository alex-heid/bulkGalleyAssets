<?php

/**
 * @file plugins/generic/bulkGalleyAssets/classes/GalleyStore.php
 *
 * @interface GalleyStore
 *
 * @brief Everything AssetsManager needs from OJS about one galley and its attached files.
 *
 * OJS 3.3 and 3.5 store files differently, so each has its own version: see ojs33/ and ojs35/.
 */

namespace APP\plugins\generic\bulkGalleyAssets\classes;

interface GalleyStore
{
    /**
     * Whether the galley is HTML. If not, it is XML.
     */
    public function isHtml(): bool;

    /**
     * The text of the galley file.
     */
    public function readGalley(): string;

    /**
     * What the user should know before changing files, or null.
     */
    public function getWarning(): ?string;

    /**
     * Whether this OJS release connects url(name) in the styles of an HTML galley.
     */
    public function connectsCssUrls(): bool;

    /**
     * The files attached to the galley.
     *
     * @return array[] Each with 'id', 'name' and 'mimeType'
     */
    public function getAttachedFiles(): array;

    /**
     * The text of an attached file.
     */
    public function readAttachedFile(int $id): string;

    /**
     * Whether the journal has an enabled component (genre) for this type of file.
     *
     * @param string $genreKey 'IMAGE' or 'STYLE'
     */
    public function hasGenre(string $genreKey): bool;

    /**
     * Keep an upload as a temporary file of the current user.
     *
     * @param string $field The name of the upload in the request
     *
     * @return ?int The ID of the temporary file, or null if it failed
     */
    public function keepUpload(string $field): ?int;

    /**
     * Create an empty file in OJS's folder for temporary files.
     *
     * @return ?string Its path, or null if it failed
     */
    public function createTemporaryPath(): ?string;

    /**
     * Register a file made with createTemporaryPath() as a temporary file of the current user.
     *
     * @return int The ID of the temporary file
     */
    public function keepTemporaryPath(string $path, string $name, string $mimeType): int;

    /**
     * @return ?array 'path' and 'name' of a temporary file, or null if the current user has no such file
     */
    public function getTemporaryFile(int $id): ?array;

    public function deleteTemporaryFile(int $id): void;

    /**
     * Attach a copy of a file to the galley.
     */
    public function attach(string $path, string $name, string $mimeType, string $genreKey): void;

    /**
     * Replace the content of an attached file with a copy of another file. Keeps the earlier revision.
     */
    public function replace(int $id, string $path, string $name, string $mimeType): void;
}
