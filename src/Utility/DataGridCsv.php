<?php
namespace TypeRocket\Utility;

use ReflectionReference;
use RuntimeException;
use TypeRocket\Core\Config;
use TypeRocket\Exceptions\ModelException;

/**
 * Connects Data Grid CSV storage to application-defined records and access rules.
 *
 * Applications register a context, bind it to a field, and call this utility from
 * their save hook. The model stores the file locator in the original field
 * position while the grid's values and revisions live in private storage.
 */
class DataGridCsv
{
    /** Request prefix for the CSV submission tree. */
    public const PREFIX = '_tr_data_grid_csv';

    /** Submission key for the signed save claim. */
    public const CLAIM = '_tr_data_grid_claim';

    /** Submission key for the JSON cell matrix. */
    public const PAYLOAD = '_tr_data_grid_payload';

    /** Stored key for the private CSV filename. */
    public const LOCATOR = '_tr_data_grid_file';

    /** Versioned signature namespace for CSV claims and grants. */
    private const GRANT_NAMESPACE = 'typerocket-data-grid-csv:v2:';

    /** @var array<string, callable(string, string): (array{label: string, read: callable(string): mixed}|null)> */
    private static array $contexts = [];

    /**
     * Register the application resolver on each request, including CSV download requests.
     *
     * The resolver receives a string record key and a `read` or `write` operation.
     * It returns a label for newly allocated filenames and a reader that receives
     * a top-level field key and returns its persisted value. Return null to deny access.
     *
     * @param string $name Application context name used by the field and save hook.
     * @param callable(string, 'read'|'write'): (array{label: string, read: callable(string): mixed}|null) $resolver
     *
     * @return void
     * @throws \InvalidArgumentException If the context name is invalid.
     */
    public static function registerContext(string $name, callable $resolver): void
    {
        if(!preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]*\z/', $name)) {
            throw new \InvalidArgumentException('A Data Grid CSV context needs a nonempty name.');
        }

        self::$contexts[$name] = $resolver;
    }

    /**
     * Resolve the site defaults and optional field overrides for CSV dimensions.
     *
     * @param int|null $rows Maximum displayed rows. Null uses the site default.
     * @param int|null $columns Maximum columns. Null uses the site default.
     *
     * @return array{bytes: int, rows: int, columns: int}
     *         The editor needs the first displayed row and at least one body row.
     *         Columns are measured at the widest row.
     */
    public static function limits(?int $rows = null, ?int $columns = null): array
    {
        return [
            'bytes' => max(1, min(20971520, (int) Config::get('fields.data_grid.csv.max_bytes', 2097152))),
            'rows' => max(2, min(20000, $rows ?? (int) Config::get('fields.data_grid.csv.max_rows', 50))),
            'columns' => max(1, min(1000, $columns ?? (int) Config::get('fields.data_grid.csv.max_columns', 20))),
        ];
    }

    /**
     * Open the private storage directory for the current WordPress site.
     *
     * @param int|null $revisions Number of previous versions to retain. Null uses the site default.
     * @param int|null $rows Maximum displayed rows. Null uses the site default.
     * @param int|null $columns Maximum columns. Null uses the site default.
     *
     * @return DataGridCsvStore
     * @throws ModelException If the private storage path is unconfigured.
     * @throws RuntimeException If the directory or retention limit is invalid.
     */
    public static function store(?int $revisions = null, ?int $rows = null, ?int $columns = null): DataGridCsvStore
    {
        /**
         * Choose the site's private CSV storage root from a plugin or theme.
         * A null root falls back to the application's storage directory.
         *
         * @param string|null $root Configured absolute directory before the site subdirectory is appended.
         */
        $root = apply_filters('typerocket_data_grid_csv_path', Config::get('fields.data_grid.csv.path'));
        if($root === null) {
            $storage = Config::get('paths.storage');
            if(!is_string($storage) || $storage === '') {
                throw new ModelException(__('Configure a private Data Grid CSV directory before using file storage.', 'typerocket-domain'));
            }

            $root = rtrim($storage, '/\\') . '/data-grids';
        }

        if(!is_string($root) || $root === '') {
            throw new ModelException(__('Configure a private Data Grid CSV directory before using file storage.', 'typerocket-domain'));
        }

        $publicRoots = [ABSPATH, WP_CONTENT_DIR];
        if(!empty($_SERVER['DOCUMENT_ROOT'])) {
            $publicRoots[] = $_SERVER['DOCUMENT_ROOT'];
        }

        return new DataGridCsvStore(
            rtrim($root, '/\\') . '/site-' . get_current_blog_id(),
            $publicRoots,
            $revisions ?? (int) Config::get('fields.data_grid.csv.revisions', 10),
            self::limits($rows, $columns)
        );
    }

    /**
     * Read the saved value at a grid's full field path.
     *
     * @param string $context Registered application context.
     * @param string|int $record Stable record key within the context.
     * @param string $path Dot-delimited field path, including group and Repeater keys.
     *
     * @return mixed The CSV locator or previous field value. Null for an absent value or dormant template.
     * @throws ModelException If access is denied or the context, record key, or path is invalid.
     */
    public static function reference(string $context, string|int $record, string $path): mixed
    {
        $binding = self::resolve(self::scope($context, $record), 'read');
        $segments = self::segments($path);
        if(!self::validPath($segments)) {
            // A copied Repeater template has not been assigned a record-specific path yet.
            return null;
        }

        return self::savedValue($binding['read'], $segments);
    }

    /**
     * Sign a form claim for its record, field placement, file version, and validation rules.
     *
     * Editable fields require write access. Read-only fields can issue claims with read access.
     * Repeater templates can be used to create distinct file locators for new entries.
     *
     * @param string $context Registered application context.
     * @param string|int $record Stable record key within the context.
     * @param string $path Full dot-delimited field path or Repeater template path.
     * @param array|null $reference Saved field value. An existing file uses the LOCATOR key.
     * @param string|null $version Storage version read when opening the grid. Null for a new file.
     * @param string|null $filename Label override for newly allocated CSV filenames.
     * @param int|null $revisions Number of previous versions to retain. Null uses the site default.
     * @param array{
     *     headerRow?: bool, headings?: list<string|int>|null, rowHeadings?: list<string|int>|null,
     *     rowLimit?: int|null, columnLimit?: int|null, rowMinimum?: int|null, columnMinimum?: int|null,
     *     structureLocked?: bool, editable?: bool, initialHeadings?: list<string|int>|null,
     *     csvRows?: int|null, csvColumns?: int|null
     * } $constraints Trusted rules from the field as rendered. The rowLimit and rowMinimum bounds count
     *                body rows. The CSV row limit includes the first displayed row.
     *
     * @return string Signed, user-bound claim for the form.
     * @throws ModelException If access is denied or the path or claim is invalid.
     */
    public static function issue(
        string $context,
        string|int $record,
        string $path,
        ?array $reference,
        ?string $version,
        ?string $filename,
        ?int $revisions,
        array $constraints
    ): string
    {
        $scope = self::scope($context, $record);
        self::resolve($scope, ($constraints['editable'] ?? true) === false ? 'read' : 'write');
        $source = self::segments($path);
        $pattern = self::pattern($source);
        $file = self::file($reference);

        return self::sign('save', compact('scope', 'source', 'pattern', 'file', 'version', 'filename', 'revisions', 'constraints'));
    }

    /**
     * Sign a download and revision-preview grant for the current saved file.
     *
     * @param string $context Registered application context.
     * @param string|int $record Stable record key within the context.
     * @param string $path Concrete dot-delimited field path.
     * @param string $file Private filename from the persisted locator.
     * @param int|null $revisions Revision retention override for the field.
     * @param int|null $rows Field row limit used when parsing revision previews.
     * @param int|null $columns Field column limit used when parsing revision previews.
     *
     * @return string Signed, user-bound read grant for the authenticated endpoint.
     * @throws ModelException If the path, access rules, or saved locator no longer match the request.
     */
    public static function issueRead(
        string $context,
        string|int $record,
        string $path,
        string $file,
        ?int $revisions = null,
        ?int $rows = null,
        ?int $columns = null
    ): string
    {
        $scope = self::scope($context, $record);
        if(!self::validPath(self::segments($path)) || self::file(self::reference($context, $record, $path)) !== $file) {
            throw self::invalidContext();
        }

        return self::sign('read', compact('scope', 'path', 'file', 'revisions', 'rows', 'columns'));
    }

    /**
     * Resolve a read grant against the current permissions and persisted locator.
     *
     * @param string $grant Signed grant issued by issueRead().
     *
     * @return array{file: string, revisions: int|null, rows?: int, columns?: int} Private filename and field overrides.
     * @throws ModelException If the grant is invalid or expired, access is denied, or the locator has changed.
     */
    public static function openRead(string $grant): array
    {
        $claim = self::verify('read', $grant);
        $binding = self::resolve($claim['scope'], 'read');
        $path = self::segments($claim['path']);
        $file = $claim['file'];
        if(!self::validPath($path) || self::file(self::savedValue($binding['read'], $path)) !== $file) {
            throw self::invalidContext();
        }

        $dimensions = array_filter(array_intersect_key($claim, ['rows' => true, 'columns' => true]), 'is_int');

        return ['file' => $file, 'revisions' => $claim['revisions']] + $dimensions;
    }

    /**
     * Validate the separate CSV submission and stage file writes.
     *
     * Replace submitted grids with locators in the normal fields. Preserve
     * previously saved locators for omitted grids in surviving Repeater rows.
     *
     * @param mixed $fields Ordinary fields from the application's save handler.
     * @param array $csv Request tree under PREFIX, with CLAIM and PAYLOAD keys at each grid.
     * @param string $context Registered application context.
     * @param string|int $record Stable record key within the context.
     *
     * @return array{0: mixed, 1: array<string, array{store: DataGridCsvStore, grid: array, label: string, version: string|null}>}
     *         Fields ready for application persistence and staged writes keyed by CSV filename.
     * @throws ModelException If the request, permissions, grid, or storage checks fail, or the file version has changed.
     */
    public static function prepare(mixed $fields, array $csv, string $context, string|int $record): array
    {
        if(!$csv && (!is_array($fields) || !$fields)) {
            return [$fields, []];
        }

        $fields ??= [];
        if(!is_array($fields)) {
            throw self::invalidContext();
        }

        $scope = self::scope($context, $record);
        $binding = self::resolve($scope, 'write');
        $writes = [];
        $fields = self::prepareFields($fields, $csv, $scope, $binding, [], $writes);
        foreach($fields as $key => $value) {
            if(is_array($value) && ReflectionReference::fromArrayElement($fields, $key) === null &&
                !self::isReference($value)) {
                $saved = ($binding['read'])((string) $key);
                if(is_array($saved) && !self::isReference($saved)) {
                    $fields[$key] = self::preserveOmittedReferences($value, $saved);
                }
            }
        }

        return [$fields, $writes];
    }

    /**
     * Validate and publish CSV writes before returning fields for the caller to persist.
     *
     * @param mixed $fields Ordinary fields from the application's save handler.
     * @param array $csv Request tree under PREFIX, with CLAIM and PAYLOAD keys at each grid.
     * @param string $context Registered application context.
     * @param string|int $record Stable record key within the context.
     *
     * @return mixed Ordinary fields with CSV locators in the submitted grid positions.
     * @throws ModelException If authorization, validation, version checks, or filesystem writes fail.
     */
    public static function save(mixed $fields, array $csv, string $context, string|int $record): mixed
    {
        [$fields, $writes] = self::prepare($fields, $csv, $context, $record);
        self::publish($writes);

        return $fields;
    }

    /**
     * Publish the staged CSV writes after checking the expected versions for the batch.
     *
     * Each file store rechecks its version under lock. The application persists
     * record fields separately.
     *
     * @param array<string, array{store: DataGridCsvStore, grid: array, label: string, version: string|null}> $writes
     *        Staged writes from prepare(), keyed by private CSV filename.
     *
     * @return void
     * @throws ModelException If a file changed since the form was opened or a filesystem write fails.
     */
    public static function publish(array $writes): void
    {
        try {
            // Check the whole batch before making any writes. The store rechecks each version under its lock.
            foreach($writes as $file => $write) {
                if($write['store']->version($file) !== $write['version']) {
                    throw self::conflict();
                }
            }

            foreach($writes as $file => $write) {
                $write['store']->save($write['grid'], $write['label'], $file, $write['version']);
            }
        } catch(RuntimeException $error) {
            throw $error->getCode() === 409 ? self::conflict($error) : self::storageError($error);
        }
    }

    /**
     * Overlay validated CSV locators on the ordinary fields at this level of the form tree.
     *
     * @param array $fields Ordinary values at this path.
     * @param array $csv CSV submission values at this path.
     * @param array{site: int, context: string, record: string} $scope Current write scope.
     * @param array{label: string, read: callable(string): mixed} $binding Authorized context resolver result.
     * @param list<string> $path Parent path segments.
     * @param array<string, array{store: DataGridCsvStore, grid: array, label: string, version: string|null}> $writes
     *        Shared accumulator for staged writes.
     *
     * @return array Merged fields with grid locators.
     * @throws ModelException If the submission tree or a grid is invalid.
     */
    private static function prepareFields(array $fields, array $csv, array $scope, array $binding, array $path, array &$writes): array
    {
        $ordinaryKeys = array_fill_keys(array_keys($fields), true);
        foreach($csv as $key => $value) {
            if(!is_array($value) || !$value || ReflectionReference::fromArrayElement($csv, $key) !== null ||
                (array_key_exists($key, $fields) && ReflectionReference::fromArrayElement($fields, $key) !== null)) {
                throw self::invalidContext();
            }

            $segments = [...$path, (string) $key];
            if(array_key_exists(self::CLAIM, $value) || array_key_exists(self::PAYLOAD, $value) || array_key_exists(self::LOCATOR, $value)) {
                if(array_diff_key($value, [self::CLAIM => true, self::PAYLOAD => true])) {
                    throw self::invalidContext();
                }
                $fields[$key] = self::prepareGrid($value, $scope, $binding, $segments, $writes);
            } else {
                $regular = isset($fields[$key]) && is_array($fields[$key]) ? $fields[$key] : [];
                $fields[$key] = self::prepareFields($regular, $value, $scope, $binding, $segments, $writes);
            }
        }

        return self::mergeRowOrder($fields, $ordinaryKeys, $csv);
    }

    /**
     * Keep the row order from the ordinary form and use shared rows to place CSV-only rows.
     *
     * @param array $fields Merged fields containing the CSV locators.
     * @param array<array-key, true> $ordinaryKeys Original form keys in submission order.
     * @param array $csv Separate CSV submission in its own row order.
     *
     * @return array Fields in Repeater order where the keys identify rows.
     */
    private static function mergeRowOrder(array $fields, array $ordinaryKeys, array $csv): array
    {
        if(!$ordinaryKeys || !array_diff_key($csv, $ordinaryKeys)) {
            return $fields;
        }

        // File-only Repeater rows can have no ordinary input. Place them before their next shared row.
        $before = $pending = [];
        foreach(array_keys($csv) as $key) {
            if(!preg_match('/\A[0-9]+\z/', (string) $key)) {
                return $fields;
            }
            if(isset($ordinaryKeys[$key])) {
                $before[$key] = $pending;
                $pending = [];
            } else {
                $pending[$key] = $fields[$key];
            }
        }

        $ordered = [];
        foreach(array_keys($ordinaryKeys) as $key) {
            if(!preg_match('/\A[0-9]+\z/', (string) $key)) {
                return $fields;
            }
            $ordered += $before[$key] ?? [];
            $ordered[$key] = $fields[$key];
        }

        return $ordered + $pending;
    }

    /**
     * Validate one grid's claim and stage its content under the current or newly allocated locator.
     *
     * Read-only grids and autosaves preserve the current value. A new blank grid
     * can keep an empty locator until the first edit that needs a file.
     *
     * @param array{_tr_data_grid_claim?: string, _tr_data_grid_payload?: string} $value Submitted grid transport.
     * @param array{site: int, context: string, record: string} $scope Current write scope.
     * @param array{label: string, read: callable(string): mixed} $binding Authorized context resolver result.
     * @param list<string> $segments Concrete field path segments.
     * @param array<string, array{store: DataGridCsvStore, grid: array, label: string, version: string|null}> $writes
     *        Shared accumulator for staged writes.
     *
     * @return mixed CSV locator or preserved saved field value.
     * @throws ModelException If the claim or grid is invalid, or the locator or version conflicts with the saved state.
     */
    private static function prepareGrid(array $value, array $scope, array $binding, array $segments, array &$writes): mixed
    {
        $claim = self::verify('save', $value[self::CLAIM] ?? null);
        if($scope !== $claim['scope'] || !self::matches($claim['pattern'], $segments)) {
            throw self::invalidContext();
        }

        $current = self::savedValue($binding['read'], $segments);
        $file = self::file($current);
        $samePath = $segments === $claim['source'];
        $emptyReference = $current === null || $current === '' || $current === [] || $current === [self::LOCATOR => null];

        if(($samePath && $file !== $claim['file']) || (!$samePath && !$emptyReference)) {
            throw self::conflict();
        }

        $constraints = $claim['constraints'];
        $autosaving = defined('DOING_AUTOSAVE') && DOING_AUTOSAVE;
        if(($constraints['editable'] ?? true) === false || $autosaving) {
            return $current ?? [self::LOCATOR => null];
        }

        $grid = self::decodeGrid($value[self::PAYLOAD] ?? null, $constraints);
        if($file === null && self::isBlank($grid, $constraints['initialHeadings'] ?? null)) {
            return $current ?? [self::LOCATOR => null];
        }

        $gridName = end($segments);
        $labelParts = [$binding['label'], $gridName, ...array_slice($segments, 0, -1)];
        $label = $claim['filename'] === null || $claim['filename'] === '' ? implode('-', $labelParts) : $claim['filename'];
        $version = $samePath ? $claim['version'] : null;

        try {
            $store = self::store($claim['revisions'], $constraints['csvRows'] ?? null, $constraints['csvColumns'] ?? null);
            $file ??= $store->newFile($label);
            if($store->version($file) !== $version || array_key_exists($file, $writes)) {
                throw self::conflict();
            }
        } catch(RuntimeException $error) {
            throw self::storageError($error);
        }

        $writes[$file] = compact('store', 'grid', 'label', 'version');

        return [self::LOCATOR => $file];
    }

    /**
     * Decode and normalize the submitted matrix under the storage limits and field rules.
     *
     * @param mixed $payload JSON form value before validation.
     * @param array $constraints Trusted validation rules from the signed claim.
     *
     * @return array{columns: list<string|int>, rows: list<list<string|int>>, column_types?: list<string>}
     *         First displayed row, remaining rows, and any column types.
     * @throws ModelException If the payload, dimensions, cells, or column types are invalid.
     */
    private static function decodeGrid(mixed $payload, array $constraints): array
    {
        $limits = self::limits($constraints['csvRows'] ?? null, $constraints['csvColumns'] ?? null);
        if(!is_string($payload) || strlen($payload) > $limits['bytes']) {
            throw new ModelException(__('The Data Grid CSV submission is missing or exceeds the file size limit.', 'typerocket-domain'));
        }

        $grid = json_decode($payload, true, 8);
        if(!is_array($grid) ||
            array_diff_key($grid, ['columns' => true, 'rows' => true, 'column_types' => true]) ||
            !is_array($grid['columns'] ?? null) || !is_array($grid['rows'] ?? null)) {
            throw new ModelException(__('The Data Grid CSV submission has an invalid cell matrix.', 'typerocket-domain'));
        }

        if(count($grid['rows']) >= $limits['rows'] || count($grid['columns']) > $limits['columns']) {
            throw new ModelException(__('The Data Grid CSV submission exceeds the row or column limit.', 'typerocket-domain'));
        }

        foreach($grid['rows'] as $row) {
            if(is_array($row) && count($row) > $limits['columns']) {
                throw new ModelException(__('The Data Grid CSV submission exceeds the column limit.', 'typerocket-domain'));
            }
        }

        return DataGridValues::normalize($grid, $constraints['headerRow'] ?? true, $constraints);
    }

    /**
     * Test whether a new grid contains only empty cells and its initial headings.
     *
     * @param array{columns: list<string|int>, rows: list<list<string|int>>} $grid Normalized cell matrix.
     * @param list<string|int>|null $initialHeadings Initial headings to exclude when the first row matches.
     *
     * @return bool
     */
    private static function isBlank(array $grid, ?array $initialHeadings): bool
    {
        $rows = $grid['columns'] === $initialHeadings ? $grid['rows'] : [$grid['columns'], ...$grid['rows']];
        foreach($rows as $row) {
            foreach($row as $cell) {
                if($cell !== '') {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Read the top-level field once and follow its nested keys to the requested grid.
     *
     * @param callable(string): mixed $read Application callback for the top-level field value.
     * @param non-empty-list<string> $segments Concrete field path segments.
     *
     * @return mixed Saved value at the requested path, or null when a nested key is absent.
     */
    private static function savedValue(callable $read, array $segments): mixed
    {
        $value = $read(array_shift($segments));
        foreach($segments as $segment) {
            if(!is_array($value)) {
                return null;
            }

            $value = $value[$segment] ?? null;
        }

        return $value;
    }

    /**
     * Extract the private filename from a one-key locator.
     *
     * @param mixed $value Saved value at a grid's field path.
     *
     * @return string|null Private filename when the locator points at a file.
     */
    private static function file(mixed $value): ?string
    {
        if(is_array($value) && count($value) === 1 && is_string($value[self::LOCATOR] ?? null)) {
            return $value[self::LOCATOR];
        }

        return null;
    }

    /**
     * Identify a stored CSV locator, including a locator for a blank grid.
     *
     * @param array $value Saved field value.
     *
     * @return bool
     */
    private static function isReference(array $value): bool
    {
        return $value === [self::LOCATOR => null] || self::file($value) !== null;
    }

    /**
     * Keep omitted locators under submitted parents and preserve Repeater row removals.
     *
     * @param array $fields Fields to persist under the current parent.
     * @param array $saved Previously saved fields under the same parent.
     *
     * @return array Fields with omitted locators restored.
     */
    private static function preserveOmittedReferences(array $fields, array $saved): array
    {
        foreach($saved as $key => $value) {
            if(!is_array($value) || ReflectionReference::fromArrayElement($saved, $key) !== null) {
                continue;
            }

            if(!array_key_exists($key, $fields)) {
                // Keep a hidden grid in an existing row, but leave removed Repeater rows removed.
                if(self::isReference($value)) {
                    $fields[$key] = $value;
                }
            } elseif(is_array($fields[$key]) && !self::isReference($fields[$key]) && !self::isReference($value) &&
                ReflectionReference::fromArrayElement($fields, $key) === null) {
                $fields[$key] = self::preserveOmittedReferences($fields[$key], $value);
            }
        }

        return $fields;
    }

    /**
     * Split a dot-delimited field path and validate concrete keys or template placeholders.
     *
     * @param string $path Field path from the form or signed grant.
     *
     * @return non-empty-list<string> Path segments, including any Repeater template placeholders.
     * @throws ModelException If any segment has invalid syntax.
     */
    private static function segments(string $path): array
    {
        $segments = explode('.', $path);
        foreach($segments as $segment) {
            if(!self::validSegment($segment) && !preg_match('/\A\{\{ [^{}\[\]\x00-\x1f\x7f]+ \}\}\z/u', $segment)) {
                throw self::invalidContext();
            }
        }

        return $segments;
    }

    /**
     * Build the signed path pattern for a field and its possible Repeater copies.
     *
     * @param list<string> $segments Original key sequence, possibly containing template placeholders.
     *
     * @return list<string|null> Null entries accept generated Repeater row keys.
     */
    private static function pattern(array $segments): array
    {
        // Repeater templates use placeholders. Cloned saved groups replace generated numeric row keys.
        return array_map(static fn($segment) => preg_match('/\A[0-9]{9,}\z/', $segment) || str_starts_with($segment, '{{ ')
            ? null : $segment, $segments);
    }

    /**
     * Check that each path segment is a concrete field key.
     *
     * @param list<string> $segments Field path to check.
     *
     * @return bool
     */
    private static function validPath(array $segments): bool
    {
        foreach($segments as $segment) {
            if(!self::validSegment($segment)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Validate a concrete key for use in the dot-delimited path.
     *
     * @param string $segment Field, group, or Repeater row key.
     *
     * @return bool
     */
    private static function validSegment(string $segment): bool
    {
        return preg_match('/\A[^.{}\[\]\x00-\x1f\x7f]+\z/u', $segment) === 1;
    }

    /**
     * Match a submitted field path against the signed positions and Repeater slots.
     *
     * @param list<string|null> $pattern Signed pattern with null for Repeater slots.
     * @param list<string> $segments Concrete submitted field path.
     *
     * @return bool
     */
    private static function matches(array $pattern, array $segments): bool
    {
        if(count($pattern) !== count($segments) || !self::validPath($segments)) {
            return false;
        }

        foreach($pattern as $index => $part) {
            if($part !== $segments[$index] && ($part !== null || !preg_match('/\A[0-9]{9,}\z/', $segments[$index]))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Encode and sign a user-bound CSV token with an expiration.
     *
     * @param 'read'|'save' $purpose Operation the token authorizes.
     * @param array $data Trusted grant or claim payload.
     *
     * @return string URL-safe payload and signature.
     * @throws ModelException If the payload cannot be encoded.
     */
    private static function sign(string $purpose, array $data): string
    {
        $user = get_current_user_id();
        $expires = time() + DAY_IN_SECONDS;
        $json = wp_json_encode(compact('purpose', 'user', 'expires', 'data'));
        if($json === false) {
            throw self::invalidContext();
        }

        $payload = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');

        return $payload . '.' . hash_hmac('sha256', self::GRANT_NAMESPACE . $payload, wp_salt('nonce'));
    }

    /**
     * Validate a CSV token's signature, operation, expiration, and current user.
     *
     * @param 'read'|'save' $purpose Expected operation.
     * @param mixed $token Submitted grant or claim.
     *
     * @return array Authenticated token payload.
     * @throws ModelException If the token is invalid or expired.
     */
    private static function verify(string $purpose, mixed $token): array
    {
        if(!is_string($token)) {
            throw self::invalidContext();
        }

        [$payload, $signature] = array_pad(explode('.', $token, 2), 2, '');
        if(!hash_equals(hash_hmac('sha256', self::GRANT_NAMESPACE . $payload, wp_salt('nonce')), $signature)) {
            throw self::invalidContext();
        }

        $json = base64_decode(strtr($payload, '-_', '+/'), true);
        $decoded = $json === false ? null : json_decode($json, true);
        if(!is_array($decoded) || ($decoded['purpose'] ?? null) !== $purpose || ($decoded['user'] ?? null) !== get_current_user_id() ||
            ($decoded['expires'] ?? 0) < time() || !is_array($decoded['data'] ?? null)) {
            throw self::invalidContext();
        }

        return $decoded['data'];
    }

    /**
     * Identify a record within the registered context and current WordPress site.
     *
     * @param string $context Registered application context.
     * @param string|int $record Stable record key within the context.
     *
     * @return array{site: int, context: string, record: string} Scope carrying the record key as a string.
     */
    private static function scope(string $context, string|int $record): array
    {
        return ['site' => get_current_blog_id(), 'context' => $context, 'record' => (string) $record];
    }

    /**
     * Resolve the scope through the application's current access policy.
     *
     * @param array{site: int, context: string, record: string} $scope Scope being authorized.
     * @param 'read'|'write' $operation Access requested for the record.
     *
     * @return array{label: string, read: callable(string): mixed} Filename label and saved field reader.
     * @throws ModelException If the site, context, record, permissions, or resolver response is invalid.
     */
    private static function resolve(array $scope, string $operation): array
    {
        $resolver = self::$contexts[$scope['context']] ?? null;
        if($scope['site'] !== get_current_blog_id() || $scope['record'] === '' || $resolver === null) {
            throw self::invalidContext();
        }

        $binding = $resolver($scope['record'], $operation);
        if(!is_array($binding) || !is_string($binding['label'] ?? null) || !is_callable($binding['read'] ?? null)) {
            throw self::invalidContext();
        }

        return $binding;
    }

    /**
     * Build the error for an invalid or unauthorized CSV request.
     *
     * @return ModelException
     */
    private static function invalidContext(): ModelException
    {
        return new ModelException(__('The Data Grid CSV request is invalid. Reload the form and try again.', 'typerocket-domain'));
    }

    /**
     * Build the conflict error shown when a user must reload an outdated form.
     *
     * @param RuntimeException|null $previous Underlying storage conflict, if available.
     *
     * @return ModelException
     */
    private static function conflict(?RuntimeException $previous = null): ModelException
    {
        return new ModelException(__('The Data Grid CSV changed after this form was opened. Reload before saving.', 'typerocket-domain'), 409, $previous);
    }

    /**
     * Wrap a storage failure for the form while retaining the underlying cause.
     *
     * @param RuntimeException $previous Underlying storage failure.
     *
     * @return ModelException
     */
    private static function storageError(RuntimeException $previous): ModelException
    {
        return new ModelException(__('The Data Grid CSV could not be saved. Check the private storage configuration and try again.', 'typerocket-domain'), 0, $previous);
    }
}
