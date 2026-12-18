<?php

declare(strict_types=1);

namespace TypeRocket\Utility;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/**
 * Store Data Grid values as private CSV files with optional saved revisions.
 *
 * CSV files keep the raw cell values. Column types live in JSON sidecars and
 * are applied on load when they still match the CSV layout. Locks coordinate
 * readers and writers using this store. Version checks also detect external
 * edits to the file between loading and saving a grid.
 *
 * @package TypeRocket\Utility
 */
class DataGridCsvStore
{
    private const FILE_PATTERN = '/\A[a-z0-9]+(?:-[a-z0-9]+)*-[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\.csv\z/';
    private const REVISION_PATTERN = '/\A\d{8}T\d{12}Z-[0-9a-f]{12}\z/';

    /** @var string Pattern for one CSV record starting at the parser's current offset. */
    private const RECORD_PATTERN = '/\G((?:"(?:[^"]++|"")*+"|[^",\r\n]*+)(?:,(?:"(?:[^"]++|"")*+"|[^",\r\n]*+))*+)(?:\r\n|\n|\r|\z)/';

    /** @var string Canonical absolute path to the private storage directory. */
    private string $root;

    /** @var array{bytes: int, rows: int, columns: int} Limits for CSV bytes and displayed dimensions. */
    private array $limits;

    /**
     * Resolve and prepare a private storage directory.
     *
     * @param string $root Absolute directory for the current files and their revisions.
     * @param list<string> $publicRoots Known web-served directories to exclude from storage.
     * @param int $revisionLimit Number of previous versions to keep per file. Zero disables revisions.
     * @param array{bytes?: int, rows?: int, columns?: int} $limits Per-file byte, total row, and widest row limits.
     * @throws RuntimeException When the storage location or limits are invalid, or the directory cannot be created.
     */
    public function __construct(string $root, array $publicRoots = [], private int $revisionLimit = 10, array $limits = [])
    {
        if($revisionLimit < 0) {
            throw new RuntimeException('CSV revision retention cannot be negative.');
        }
        $defaults = ['bytes' => 2097152, 'rows' => 2000, 'columns' => 200];
        $this->limits = array_intersect_key($limits, $defaults) + $defaults;
        foreach($this->limits as $limit) {
            if(!is_int($limit) || $limit < 1 || $limit === PHP_INT_MAX) {
                throw new RuntimeException('CSV storage limits must be positive integers.');
            }
        }

        $root = self::absoluteDirectory($root);
        $target = self::canonicalDirectory($root);
        if(is_link(rtrim($root, '/\\'))) {
            throw new RuntimeException('Data Grid CSV storage must use a private directory.');
        }
        foreach($publicRoots as $directory) {
            $directory = self::absoluteDirectory($directory);
            $public = self::canonicalDirectory($directory);
            // The configured path may be web-served through a symbolic link even when its target is outside.
            if(self::overlap($root, $directory) || self::overlap($root, $public) || self::overlap($target, $public)) {
                throw new RuntimeException('CSV storage must be separate from web-served directories.');
            }
        }

        $this->root = $this->ensureDirectory($target);
    }

    /**
     * Generate a CSV filename for a new grid.
     *
     * @param string $label Label to sanitize for the readable part of the filename.
     * @return string Basename with a generated version 4 UUID and a .csv extension.
     * @throws \Random\RandomException When secure random bytes are unavailable.
     */
    public function newFile(string $label): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $id = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
        $label = preg_replace('/\.csv\z/i', '', trim($label));
        $slug = preg_replace('/[^a-z0-9]+/', '-', strtolower($label));
        $slug = trim(substr($slug, 0, 64), '-') ?: 'grid';

        return $slug . '-' . $id . '.csv';
    }

    /**
     * Save changed values or column types and archive the previous version when enabled.
     *
     * @param array{columns: non-empty-list<string|int>, rows: list<non-empty-list<string|int>>, column_types?: list<string>|null} $grid First row, subsequent rows, and optional column types.
     * @param string $label Filename label used when allocating a new file.
     * @param string|null $file Existing store locator or null to allocate a new one.
     * @param string|null $expected Raw CSV hash or schema-aware version from the last read. Null requires the file to be absent.
     * @return array{file: string, hash: string, version: string} Saved locator, SHA-256 CSV digest, and schema-aware version.
     * @throws RuntimeException When storage or grid validation fails. A stale save has code 409.
     * @throws \Random\RandomException When a filename or revision cannot be generated.
     */
    public function save(array $grid, string $label, ?string $file = null, ?string $expected = null): array
    {
        $file ??= $this->newFile($label);
        $target = $this->currentPath($file);
        $contents = $this->encode($grid);
        $hash = hash('sha256', $contents);
        $schema = self::schema($grid, $hash);
        $saved = ['file' => $file, 'hash' => $hash, 'version' => self::schemaVersion($schema)];
        $expectedHash = $expected === null ? null : explode(':', $expected, 2)[0];
        $lock = $this->lock($target, LOCK_EX);

        try {
            $previous = $this->read($target, $this->limits['bytes']);
            $previousHash = $previous === null ? null : hash('sha256', $previous);
            if($previousHash !== $expectedHash) {
                throw new RuntimeException('The CSV changed since this grid was loaded.', 409);
            }

            $previousSchema = null;
            if($previous !== null) {
                $previousGrid = $this->decodeWithSchema($target, $previous, $previousHash);
                $previousSchema = self::schema($previousGrid, $previousHash);
                if($expected !== $expectedHash && $expected !== self::schemaVersion($previousSchema)) {
                    throw new RuntimeException('The CSV changed since this grid was loaded.', 409);
                }
                if($previousHash === $hash && $previousSchema['column_types'] === $schema['column_types']) {
                    return $saved;
                }
            }

            $revision = null;
            try {
                if($previous !== null && $this->revisionLimit > 0) {
                    $revision = $this->archive($file, $previous, $previousSchema);
                }

                // Stage the schema first. The previous schema remains addressable by its CSV digest
                // if the final rename fails or a reader already opened the previous file.
                $this->write($target . '.json', self::encodeSchema($schema, $previousSchema));
                if($hash !== $previousHash) {
                    if($this->hash($file) !== $expectedHash) {
                        throw new RuntimeException('The CSV changed since this grid was loaded.', 409);
                    }
                    $this->write($target, $contents);
                }
            } catch(\Throwable $error) {
                if($revision !== null) {
                    $this->removeRevision($revision);
                }
                throw $error;
            }

            if($revision !== null) {
                $this->prune($file);
            }

            return $saved;
        } finally {
            fclose($lock);
        }
    }

    /**
     * Read the digest of the current CSV bytes without decoding the grid.
     *
     * @param string $file Store locator.
     * @return string|null SHA-256 digest, or null when the current file is absent.
     * @throws RuntimeException When the locator is invalid or the CSV cannot be read within the byte limit.
     */
    public function hash(string $file): ?string
    {
        $contents = $this->read($this->currentPath($file), $this->limits['bytes']);
        return $contents === null ? null : hash('sha256', $contents);
    }

    /**
     * Read the current version used to check for concurrent grid edits.
     *
     * @param string $file Store locator.
     * @return string|null Token combining the CSV and column type digests, or null when there is no current file for the locator.
     * @throws RuntimeException When the current CSV or its schema cannot be read or validated.
     */
    public function version(string $file): ?string
    {
        try {
            return $this->load($file)['version'];
        } catch(RuntimeException $error) {
            if($error->getCode() === 404) {
                return null;
            }
            throw $error;
        }
    }

    /**
     * Load the current grid or a saved revision under a shared lock.
     *
     * @param string $file Store locator.
     * @param string|null $revision Saved revision ID, or null for the current CSV.
     * @return array{grid: array{columns: list<string>, rows: list<list<string>>, column_types?: list<string>}, hash: string, version: string} Decoded grid, raw digest, and schema-aware version.
     * @throws RuntimeException When the file or revision is missing, invalid, or unreadable.
     */
    public function load(string $file, ?string $revision = null): array
    {
        $target = $this->path($file, $revision);
        $lock = $this->lock($this->currentPath($file), LOCK_SH);

        try {
            $contents = $this->read($target, $this->limits['bytes']);
            if($contents === null) {
                throw new RuntimeException('The Data Grid CSV file was not found.', 404);
            }
            $hash = hash('sha256', $contents);
            $grid = $this->decodeWithSchema($target, $contents, $hash);

            return ['grid' => $grid, 'hash' => $hash, 'version' => self::schemaVersion(self::schema($grid, $hash))];
        } finally {
            fclose($lock);
        }
    }

    /**
     * Resolve a locator to a verified file path for a raw download.
     *
     * @param string $file Store locator.
     * @param string|null $revision Saved revision ID, or null for the current CSV.
     * @return string Absolute path to the regular file in private storage.
     * @throws RuntimeException When the locator or revision is invalid, unavailable, or points to an unsafe file.
     */
    public function path(string $file, ?string $revision = null): string
    {
        $path = $this->currentPath($file);
        if($revision !== null) {
            if($this->revisionLimit === 0 || !preg_match(self::REVISION_PATTERN, $revision)) {
                throw new RuntimeException('Invalid Data Grid CSV revision.', 404);
            }
            $path = $this->revisionDirectory($file) . DIRECTORY_SEPARATOR . $revision . '.csv';
        }

        if(!$this->fileExists($path)) {
            throw new RuntimeException('The Data Grid CSV file was not found.', 404);
        }

        return $path;
    }

    /**
     * List a grid's saved revisions in newest-first order.
     *
     * @param string $file Store locator.
     * @return list<array{id: string, created_at: string}> Revision IDs and ISO 8601 timestamps in UTC.
     * @throws RuntimeException When the locator or revision storage path is invalid.
     */
    public function revisions(string $file): array
    {
        $directory = $this->revisionDirectory($file);
        if($this->revisionLimit === 0 || !is_dir($directory)) {
            return [];
        }
        $this->assertDirectory($directory);

        $revisions = [];
        foreach(scandir($directory, SCANDIR_SORT_DESCENDING) ?: [] as $name) {
            $id = substr($name, 0, -4);
            if(!str_ends_with($name, '.csv') || !preg_match(self::REVISION_PATTERN, $id) ||
                !$this->fileExists($directory . DIRECTORY_SEPARATOR . $name)) {
                continue;
            }

            $created = DateTimeImmutable::createFromFormat('!Ymd\THisu\Z', substr($id, 0, -13), new DateTimeZone('UTC'));
            if($created) {
                $revisions[] = ['id' => $id, 'created_at' => $created->format(DATE_ATOM)];
            }
        }

        return $revisions;
    }

    /**
     * Encode UTF-8 cell values as comma-delimited CSV within the configured limits.
     *
     * @param array{columns: non-empty-list<string|int>, rows: list<non-empty-list<string|int>>, column_types?: list<string>|null} $grid First row and remaining rows.
     * @return string Raw CSV bytes, including record terminators.
     * @throws RuntimeException When the rows or cells are invalid, exceed a limit, or cannot be encoded.
     */
    private function encode(array $grid): string
    {
        if(!is_array($grid['columns'] ?? null) || !$grid['columns'] || !is_array($grid['rows'] ?? null) ||
            !array_is_list($grid['rows'])) {
            throw new RuntimeException('A CSV grid requires a first row and a list of rows.');
        }

        $stream = fopen('php://temp', 'w+b');
        if($stream === false) {
            throw new RuntimeException('Unable to prepare the Data Grid CSV.');
        }

        try {
            $width = 0;
            foreach([$grid['columns'], ...$grid['rows']] as $row) {
                if(!is_array($row) || !array_is_list($row) || !$row) {
                    throw new RuntimeException('CSV rows must be non-empty lists of cells.');
                }
                foreach($row as $cell) {
                    if((!is_string($cell) && !is_int($cell)) || str_contains((string) $cell, "\0") ||
                        preg_match('//u', (string) $cell) !== 1) {
                        throw new RuntimeException('CSV cells must be UTF-8 text.');
                    }
                }
                $width = max($width, count($row));
                $this->assertDimensions(count($grid['rows']) + 1, $width);
                if(fputcsv($stream, $row, ',', '"', '') === false) {
                    throw new RuntimeException('Unable to prepare the Data Grid CSV.');
                }
                if(ftell($stream) > $this->limits['bytes']) {
                    throw new RuntimeException('The Data Grid CSV exceeds its byte limit.');
                }
            }

            rewind($stream);
            $contents = stream_get_contents($stream);
            if($contents === false) {
                throw new RuntimeException('Unable to prepare the Data Grid CSV.');
            }

            return $contents;
        } finally {
            fclose($stream);
        }
    }

    /**
     * Parse UTF-8 CSV records after validating their quoting and dimensions.
     *
     * @param string $contents Raw CSV bytes, optionally beginning with a UTF-8 BOM.
     * @return array{columns: list<string>, rows: list<list<string>>} First displayed row and all subsequent rows.
     * @throws RuntimeException When the file is empty, has malformed records, or exceeds its dimension limits.
     */
    private function decode(string $contents): array
    {
        if(str_starts_with($contents, "\xEF\xBB\xBF")) {
            $contents = substr($contents, 3);
        }
        if($contents === '' || str_contains($contents, "\0") || preg_match('//u', $contents) !== 1) {
            throw new RuntimeException('A Data Grid CSV must contain UTF-8 text and at least one row.');
        }

        // Validate quoting before letting PHP decode fields. str_getcsv() also accepts unclosed quotes.
        $rows = [];
        $width = 0;
        for($offset = 0, $length = strlen($contents); $offset < $length; $offset += strlen($record[0])) {
            if(preg_match(self::RECORD_PATTERN, $contents, $record, 0, $offset) !== 1 || $record[0] === '') {
                throw new RuntimeException('The Data Grid CSV contains an invalid record.');
            }
            $row = $record[1] === '' ? [''] : str_getcsv($record[1], ',', '"', '');
            $width = max($width, count($row));
            $this->assertDimensions(count($rows) + 1, $width);
            $rows[] = $row;
        }

        return ['columns' => array_shift($rows), 'rows' => $rows];
    }

    /**
     * Validate the grid dimensions against the editor limits.
     *
     * @param int $rows Number of displayed rows, including the first row.
     * @param int $columns Number of cells in the widest row.
     * @return void
     * @throws RuntimeException When either dimension exceeds its configured limit.
     */
    private function assertDimensions(int $rows, int $columns): void
    {
        if($rows > $this->limits['rows'] || $columns > $this->limits['columns']) {
            throw new RuntimeException('The Data Grid CSV exceeds its row or column limit.');
        }
    }

    /**
     * Build the sidecar schema for a set of CSV bytes.
     *
     * @param array{columns: list<string|int>, column_types?: list<string>|null} $grid First row and optional type selections.
     * @param string $hash SHA-256 digest of the CSV bytes.
     * @return array{hash: string, columns: list<string>, column_types: list<string>|null} Schema tied to the CSV digest and first row.
     * @throws RuntimeException When the supplied types are unsupported or do not match the number of columns.
     */
    private static function schema(array $grid, string $hash): array
    {
        $types = $grid['column_types'] ?? null;
        if($types !== null && (!is_array($types) || !array_is_list($types) || count($types) !== count($grid['columns']))) {
            throw new RuntimeException('A typed CSV grid needs a type for every column.');
        }
        foreach($types ?? [] as $type) {
            if(!is_string($type) || !preg_match('/\A(?:text|number|money:[A-Z]{3})\z/', $type)) {
                throw new RuntimeException('The CSV grid contains an unsupported column type.');
            }
        }

        return ['hash' => $hash, 'columns' => array_map('strval', $grid['columns']), 'column_types' => $types];
    }

    /**
     * Encode current and previous schemas for the JSON sidecar.
     *
     * The previous entry stays available while the new CSV replaces the old file.
     *
     * @param array{hash: string, columns: list<string>, column_types: list<string>|null} $current Schema for the current or staged CSV.
     * @param array{hash: string, columns: list<string>, column_types: list<string>|null}|null $previous Schema for the CSV being replaced.
     * @return string JSON sidecar contents.
     * @throws \JsonException When the schema cannot be encoded.
     */
    private static function encodeSchema(array $current, ?array $previous = null): string
    {
        return json_encode(['current' => $current, 'previous' => $previous], JSON_THROW_ON_ERROR);
    }

    /**
     * Derive a version token that changes when the bytes or column types change.
     *
     * @param array{hash: string, columns: list<string>, column_types: list<string>|null} $schema CSV digest, first row, and applied column types.
     * @return string Raw CSV digest followed by a colon and the column type digest.
     * @throws \JsonException When the column types cannot be encoded.
     */
    private static function schemaVersion(array $schema): string
    {
        return $schema['hash'] . ':' . hash('sha256', json_encode($schema['column_types'], JSON_THROW_ON_ERROR));
    }

    /**
     * Decode the CSV and apply stored column types when its layout still matches.
     *
     * External edits to the first row or row widths can invalidate the saved
     * types. A digest match can also recover the previous schema during a write.
     *
     * @param string $path Verified path to the current or archived CSV.
     * @param string $contents Raw CSV bytes.
     * @param string $hash SHA-256 digest of those bytes.
     * @return array{columns: list<string>, rows: list<list<string>>, column_types?: list<string>} Decoded grid with any applicable types.
     * @throws RuntimeException When the CSV or its sidecar cannot be read or validated.
     */
    private function decodeWithSchema(string $path, string $contents, string $hash): array
    {
        $grid = $this->decode($contents);
        $document = $this->read($path . '.json');
        if($document === null) {
            return $grid;
        }

        $metadata = json_decode($document, true);
        if(!is_array($metadata) || !is_array($metadata['current'] ?? null)) {
            throw new RuntimeException('The Data Grid CSV schema is invalid.');
        }

        $current = $metadata['current'];
        if($hash !== ($current['hash'] ?? null) && $hash === ($metadata['previous']['hash'] ?? null)) {
            $current = $metadata['previous'];
        }
        if(!isset($current['column_types']) || $grid['columns'] !== ($current['columns'] ?? null)) {
            return $grid;
        }
        foreach($grid['rows'] as $row) {
            if(count($row) !== count($grid['columns'])) {
                return $grid;
            }
        }
        $grid['column_types'] = $current['column_types'];
        self::schema($grid, $hash);

        return $grid;
    }

    /**
     * Build the current path for a validated CSV locator.
     *
     * @param string $file Store-generated filename.
     * @return string Absolute path for the locator, including when no file exists yet.
     * @throws RuntimeException When the filename is invalid.
     */
    private function currentPath(string $file): string
    {
        if(strlen($file) > 105 || !preg_match(self::FILE_PATTERN, $file)) {
            throw new RuntimeException('Invalid Data Grid CSV filename.', 404);
        }

        return $this->root . DIRECTORY_SEPARATOR . $file;
    }

    /**
     * Locate the revision directory for a CSV file.
     *
     * @param string $file Store locator for the current file.
     * @return string Absolute path to the grid's revision directory.
     * @throws RuntimeException When the locator is invalid.
     */
    private function revisionDirectory(string $file): string
    {
        $this->currentPath($file);
        return $this->root . DIRECTORY_SEPARATOR . '.revisions' . DIRECTORY_SEPARATOR . substr($file, 0, -4);
    }

    /**
     * Save the preceding CSV bytes and schema under a timestamped revision ID.
     *
     * @param string $file Store locator for the current file.
     * @param string $contents Raw bytes of the version being archived.
     * @param array{hash: string, columns: list<string>, column_types: list<string>|null} $schema Schema for the archived bytes.
     * @return string Absolute path to the saved revision CSV.
     * @throws RuntimeException When the revision directory or files cannot be prepared or written.
     * @throws \JsonException When the revision schema cannot be encoded.
     * @throws \Random\RandomException When a revision ID cannot be generated.
     */
    private function archive(string $file, string $contents, array $schema): string
    {
        $directory = $this->revisionDirectory($file);
        $this->ensureDirectory(dirname($directory));
        $this->ensureDirectory($directory);
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $path = $directory . DIRECTORY_SEPARATOR . $now->format('Ymd\THisu\Z') . '-' . bin2hex(random_bytes(6)) . '.csv';
        $this->write($path . '.json', self::encodeSchema($schema));
        try {
            $this->write($path, $contents);
        } catch(\Throwable $error) {
            $this->removeRevision($path);
            throw $error;
        }

        return $path;
    }

    /**
     * Remove revisions older than the configured retention count.
     *
     * @param string $file Store locator for the current file.
     * @return void
     * @throws RuntimeException When the locator or revision storage path is invalid.
     */
    private function prune(string $file): void
    {
        $directory = $this->revisionDirectory($file);
        foreach(array_slice($this->revisions($file), $this->revisionLimit) as $revision) {
            $this->removeRevision($directory . DIRECTORY_SEPARATOR . $revision['id'] . '.csv');
        }
    }

    /**
     * Delete a revision and its schema when the CSV can be removed.
     *
     * @param string $path Absolute path to the revision CSV.
     * @return void
     */
    private function removeRevision(string $path): void
    {
        if(@unlink($path) || !file_exists($path)) {
            @unlink($path . '.json');
        }
    }

    /**
     * Read raw bytes from a regular file, up to an optional byte limit.
     *
     * @param string $path Absolute path in private storage.
     * @param int|null $limit Maximum permitted byte count, or null to read the complete file.
     * @return string|null File bytes, or null if the file is missing.
     * @throws RuntimeException When the file is unsafe, unreadable, or exceeds the supplied limit.
     */
    private function read(string $path, ?int $limit = null): ?string
    {
        if(!$this->fileExists($path)) {
            return null;
        }
        $contents = @file_get_contents($path, false, null, 0, $limit === null ? null : $limit + 1);
        if($contents === false) {
            throw new RuntimeException('Unable to read the Data Grid CSV storage.');
        }
        if($limit !== null && strlen($contents) > $limit) {
            throw new RuntimeException('The Data Grid CSV exceeds its byte limit.');
        }

        return $contents;
    }

    /**
     * Write complete contents to a temporary file in the destination directory and rename it into place.
     *
     * @param string $path Absolute path to the destination in private storage.
     * @param string $contents Raw CSV or sidecar bytes.
     * @return void
     * @throws RuntimeException When the destination is unsafe or the file cannot be staged or replaced.
     */
    private function write(string $path, string $contents): void
    {
        $directory = dirname($path);
        $this->assertDirectory($directory);
        $this->fileExists($path);
        $temporary = @tempnam($directory, '.csv-');
        if($temporary === false) {
            throw new RuntimeException('Unable to stage the Data Grid CSV.');
        }

        try {
            if(dirname($temporary) !== $directory || @file_put_contents($temporary, $contents) !== strlen($contents) ||
                !@rename($temporary, $path)) {
                throw new RuntimeException('Unable to write the Data Grid CSV.');
            }
        } finally {
            if(file_exists($temporary)) {
                @unlink($temporary);
            }
        }
    }

    /**
     * Acquire an advisory lock shared by the current CSV and its revisions.
     *
     * @param string $path Absolute path to the current CSV.
     * @param int $operation Lock mode, such as LOCK_SH for a read or LOCK_EX for a write.
     * @return resource Open lock handle. Closing it releases the lock.
     * @throws RuntimeException When the lock file is unsafe or the lock cannot be acquired.
     */
    private function lock(string $path, int $operation)
    {
        $lockPath = dirname($path) . DIRECTORY_SEPARATOR . '.' . basename($path) . '.lock';
        $this->fileExists($lockPath);
        $lock = @fopen($lockPath, 'c+b');
        if($lock === false) {
            throw new RuntimeException('Unable to open the Data Grid CSV lock.');
        }
        if(!flock($lock, $operation)) {
            fclose($lock);
            throw new RuntimeException('Unable to lock the Data Grid CSV.');
        }

        return $lock;
    }

    /**
     * Check whether a path points to a regular file within its canonical directory.
     *
     * @param string $path Absolute path in private storage.
     * @return bool Whether the file exists.
     * @throws RuntimeException When the file or its directory is unsafe.
     */
    private function fileExists(string $path): bool
    {
        clearstatcache(true, $path);
        $directory = dirname($path);
        if(!file_exists($directory) && !is_link($directory)) {
            return false;
        }
        $this->assertDirectory($directory);
        if(is_link($path) || (file_exists($path) && (!is_file($path) || realpath($path) !== $path))) {
            throw new RuntimeException('Data Grid CSV storage must use regular, private files.');
        }

        return is_file($path);
    }

    /**
     * Create a private directory when needed, then verify its resolved path.
     *
     * @param string $path Canonical absolute directory path, including any missing components.
     * @return string Verified directory path.
     * @throws RuntimeException When the directory cannot be created or verified.
     */
    private function ensureDirectory(string $path): string
    {
        if(!is_dir($path) && (!@mkdir($path, 0700, true) && !is_dir($path))) {
            throw new RuntimeException('Unable to create the Data Grid CSV directory.');
        }
        $this->assertDirectory($path);

        return $path;
    }

    /**
     * Verify that a directory exists at the exact canonical path supplied.
     *
     * @param string $path Expected canonical directory path.
     * @return void
     * @throws RuntimeException When the directory is missing, linked, or resolves elsewhere.
     */
    private function assertDirectory(string $path): void
    {
        clearstatcache(true, $path);
        if(!is_dir($path) || is_link($path) || realpath($path) !== $path) {
            throw new RuntimeException('Data Grid CSV storage must use a private directory.');
        }
    }

    /**
     * Validate an absolute directory path and normalize its separators.
     *
     * @param string $path Configured directory path.
     * @return string Absolute path using the platform's directory separator.
     * @throws RuntimeException When the path is relative or contains dot segments or a null byte.
     */
    private static function absoluteDirectory(string $path): string
    {
        if(DIRECTORY_SEPARATOR === '\\') {
            $path = str_replace('/', '\\', $path);
        }
        if((!str_starts_with($path, '/') && (DIRECTORY_SEPARATOR !== '\\' || !preg_match('/\A[A-Za-z]:\\\\/', $path))) ||
            preg_match('~(?:^|[/\\\\])\.{1,2}(?:[/\\\\]|$)|\x00~', $path)) {
            throw new RuntimeException('Data Grid CSV storage requires an absolute directory.');
        }

        $separator = preg_quote(DIRECTORY_SEPARATOR, '~');
        return preg_replace('~' . $separator . '+~', DIRECTORY_SEPARATOR, $path);
    }

    /**
     * Resolve a directory path through its closest existing ancestor.
     *
     * @param string $path Normalized absolute directory path, which may include missing components.
     * @return string Canonical parent followed by any missing components.
     * @throws RuntimeException When the ancestor cannot be resolved to a directory.
     */
    private static function canonicalDirectory(string $path): string
    {
        $parent = $path;
        $missing = [];
        while(!file_exists($parent) && !is_link($parent)) {
            $missing[] = basename($parent);
            $parent = dirname($parent);
        }
        $canonical = realpath($parent);
        if($canonical === false || !is_dir($canonical)) {
            throw new RuntimeException('Unable to resolve the Data Grid CSV directory.');
        }

        return $missing ? rtrim($canonical, '/\\') . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, array_reverse($missing)) : $canonical;
    }

    /**
     * Determine whether two directory paths are equal or nested.
     *
     * @param string $path Normalized absolute path to check.
     * @param string $directory Normalized absolute comparison path.
     * @return bool Whether either path is within the other.
     */
    private static function overlap(string $path, string $directory): bool
    {
        return self::within($path, $directory) || self::within($directory, $path);
    }

    /**
     * Check directory containment using full path components.
     *
     * @param string $path Normalized absolute path to check.
     * @param string $directory Normalized absolute directory path to compare against.
     * @return bool Whether the path equals the directory or is below it.
     */
    private static function within(string $path, string $directory): bool
    {
        if(DIRECTORY_SEPARATOR === '\\') {
            $path = strtolower($path);
            $directory = strtolower($directory);
        }

        return $path === $directory || str_starts_with($path, rtrim($directory, '/\\') . DIRECTORY_SEPARATOR);
    }
}
