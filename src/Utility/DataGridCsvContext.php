<?php
namespace TypeRocket\Utility;

use InvalidArgumentException;
use ReflectionClass;
use TypeRocket\Core\Container;
use TypeRocket\Core\Resolver;
use TypeRocket\Exceptions\ModelException;
use TypeRocket\Http\Auth;
use TypeRocket\Http\DataGridCsvDownload;
use TypeRocket\Http\Request;
use TypeRocket\Models\AuthUser;
use TypeRocket\Models\Model;
use TypeRocket\Models\WPComment;
use TypeRocket\Models\WPOption;
use TypeRocket\Models\WPPost;
use TypeRocket\Models\WPTerm;
use TypeRocket\Models\WPUser;

/**
 * Connect file-backed grids to WordPress and custom-table models.
 */
class DataGridCsvContext
{
    /** @var array<string, array<string, array{selector: string|null, roots: array<string, true>, capability: string}>> Contexts by resource type and name. */
    private static array $contexts = [];

    /**
     * Register a WordPress resource or custom-model context on typerocket_loaded.
     *
     * @param string $name Stable context name.
     * @param 'post'|'user'|'term'|'comment'|'option'|'model' $type Resource type.
     * @param array{fields: list<string>, post_type?: string, taxonomy?: string, capability?: string, model?: class-string<Model>} $settings
     *        Allowed top-level fields and the selector or capability for the chosen resource type.
     * @return void
     * @throws InvalidArgumentException If a context or field root is invalid or claimed twice.
     */
    public static function add(string $name, string $type, array $settings): void
    {
        $defaults = [
            'post' => 'edit_post',
            'user' => 'edit_user',
            'term' => 'edit_term',
            'comment' => 'edit_comment',
            'option' => 'manage_options',
            'model' => 'update',
        ];
        $fields = $settings['fields'] ?? null;
        if (!preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]*\z/', $name) || !isset($defaults[$type])
            || !is_array($fields) || !$fields || !array_is_list($fields)) {
            throw new InvalidArgumentException('A Data Grid CSV context needs a name, supported resource type, and list of fields.');
        }

        $selector = match ($type) {
            'post' => $settings['post_type'] ?? null,
            'term' => $settings['taxonomy'] ?? null,
            'model' => $settings['model'] ?? null,
            default => null,
        };
        if (($type !== 'post' && array_key_exists('post_type', $settings))
            || ($type !== 'term' && array_key_exists('taxonomy', $settings))
            || ($type !== 'model' && array_key_exists('model', $settings))) {
            throw new InvalidArgumentException('Choose the selector that matches the Data Grid CSV context type.');
        }
        if ($type === 'model') {
            if (!is_string($selector) || !is_subclass_of($selector, Model::class) || self::resourceType($selector) !== 'model') {
                throw new InvalidArgumentException('A Data Grid CSV model context needs a custom-table model class.');
            }
            $selector = (new ReflectionClass($selector))->getName();
        } elseif ($selector !== null && (!is_string($selector) || !preg_match('/\A[a-z0-9_-]+\z/', $selector))) {
            throw new InvalidArgumentException('A Data Grid CSV context needs a valid post type or taxonomy.');
        }
        $capability = $settings['capability'] ?? $defaults[$type];
        if (!is_string($capability) || $capability === '' || ($type !== 'option' && array_key_exists('capability', $settings))) {
            throw new InvalidArgumentException('Only an options Data Grid CSV context can specify a capability.');
        }

        $roots = [];
        foreach ($fields as $field) {
            if (!is_string($field) || !preg_match('/\A[^.{}\[\]\x00-\x1f\x7f]+\z/u', $field) || isset($roots[$field])) {
                throw new InvalidArgumentException('Each Data Grid CSV field root must be a unique top-level field key.');
            }
            $roots[$field] = true;
        }

        $definition = compact('selector', 'roots', 'capability');
        if ((self::$contexts[$type][$name] ?? null) !== $definition) {
            foreach (self::$contexts as $registeredType => $contexts) {
                if (isset($contexts[$name])) {
                    throw new InvalidArgumentException('A Data Grid CSV context name can only be registered once.');
                }
                if ($registeredType === $type) {
                    foreach ($contexts as $registered) {
                        if (($selector === null || $registered['selector'] === null || $selector === $registered['selector'])
                            && array_intersect_key($registered['roots'], $roots)) {
                            throw new InvalidArgumentException('Data Grid CSV contexts for the same records must use distinct field roots.');
                        }
                    }
                }
            }

            DataGridCsv::registerContext($name, static fn (string $record): ?array => self::resolve($name, $type, $definition, $record));
            self::$contexts[$type][$name] = $definition;
        }

        add_filter('typerocket_model_provision_fields', [self::class, 'provisionFields'], 10, 2);
        if (has_action('admin_post_' . DataGridCsvDownload::ACTION) === false) {
            (new DataGridCsvDownload())->register();
        }
    }

    /**
     * Find a registered context for a field on a bound model.
     *
     * @param mixed $model Model supplied by the field's form.
     * @param string $path Full dot-delimited field path, including any Repeater keys.
     * @return array{string, string}|null Context name and record key, or null for an undeclared field.
     */
    public static function binding(mixed $model, string $path): ?array
    {
        if (!$model instanceof Model || !isset(self::$contexts[$type = self::resourceType($model::class)])) {
            return null;
        }

        $root = explode('.', $path, 2)[0];
        foreach (self::contextsFor($model, $type) as $name => $context) {
            if (isset($context['roots'][$root]) && self::writableFields($model, $type, [$root => true])) {
                $record = self::record($model, $type, $name);
                return $record === null ? null : [$name, $record];
            }
        }

        return null;
    }

    /**
     * Add CSV locators during the model's ordinary save.
     *
     * Only declared roots that survived model provisioning are eligible. Grids
     * submit a marker so a root with only CSV data passes the same model checks
     * as one containing ordinary fields.
     *
     * @param array $fields Provisioned model fields.
     * @param mixed $model Model being saved.
     * @return array Fields with locators at the submitted grid positions.
     * @throws ModelException If a submitted grid is invalid, inaccessible, or stale.
     */
    public static function provisionFields(array $fields, mixed $model): array
    {
        if (!$model instanceof Model || !isset(self::$contexts[$type = self::resourceType($model::class)])) {
            return $fields;
        }

        $contexts = self::contextsFor($model, $type);
        if (!$contexts) {
            return $fields;
        }

        $request = new Request();
        $transport = $request->getDataJson(DataGridCsv::PREFIX, []);
        $posted = $request->getFields();
        $posted = is_array($posted) ? $posted : [];
        $writes = [];
        foreach ($contexts as $name => $context) {
            $record = self::record($model, $type, $name);
            $ordinary = self::writableFields($model, $type, array_intersect_key($fields, $context['roots']));
            if ($record === null || !$ordinary || (!$transport && !array_intersect_key($posted, $ordinary))) {
                continue;
            }

            if (!is_array($transport)) {
                throw new ModelException(__('The Data Grid CSV request is invalid. Reload the form and try again.', 'typerocket-domain'));
            }
            $csv = array_intersect_key($transport, $ordinary);
            if ($type === 'model' && array_diff_key($csv, array_filter($ordinary, 'is_array'))) {
                throw new ModelException(__('A custom-table CSV grid must pass array data to the model before saving.', 'typerocket-domain'));
            }
            foreach ($ordinary as $key => $value) {
                if (is_array($value) && ($value[DataGridCsv::LOCATOR] ?? null) === '') {
                    unset($value[DataGridCsv::LOCATOR]);
                    $fields[$key] = $ordinary[$key] = $value;
                    if (!$value && !array_key_exists($key, $csv)) {
                        unset($fields[$key], $ordinary[$key]);
                    }
                }
            }

            if (!$csv && !array_intersect_key($posted, $ordinary)) {
                continue;
            }

            [$ordinary, $pending] = DataGridCsv::prepare($ordinary, $csv, $name, $record);
            if (array_intersect_key($writes, $pending)) {
                throw new ModelException(__('The same Data Grid CSV file was submitted more than once. Reload the form and try again.', 'typerocket-domain'));
            }
            $fields = array_replace($fields, $ordinary);
            $writes += $pending;
        }
        DataGridCsv::publish($writes);

        return $fields;
    }

    /**
     * Identify a TypeRocket model's WordPress or custom-table resource.
     *
     * @param class-string<Model> $model Model class.
     * @return string Resource type.
     */
    private static function resourceType(string $model): string
    {
        return match (true) {
            is_a($model, WPPost::class, true) => 'post',
            is_a($model, WPUser::class, true) => 'user',
            is_a($model, WPTerm::class, true) => 'term',
            is_a($model, WPComment::class, true) => 'comment',
            is_a($model, WPOption::class, true) => 'option',
            default => 'model',
        };
    }

    /**
     * Match registrations to the post type, taxonomy, or exact custom model class.
     *
     * @param Model $model Bound WordPress model.
     * @param string $type Native resource type.
     * @return array<string, array{selector: string|null, roots: array<string, true>, capability: string}> Matching context definitions.
     */
    private static function contextsFor(Model $model, string $type): array
    {
        $selector = match ($type) {
            'post' => $model->getPostType() ?? $model->getProperty('post_type'),
            'term' => $model->getTaxonomy() ?? $model->getProperty('taxonomy'),
            'model' => $model::class,
            default => null,
        };

        return array_filter(self::$contexts[$type], static fn (array $context): bool =>
            $context['selector'] === null || $context['selector'] === $selector);
    }

    /**
     * Use the context name for options and the model's ID for other records.
     *
     * @param Model $model Bound WordPress model.
     * @param string $type Resource type.
     * @param string $name Context name.
     * @return string|null Record key, or null for a model without an ID.
     */
    private static function record(Model $model, string $type, string $name): ?string
    {
        if ($model instanceof WPOption) {
            return $name;
        }
        $id = $model->getID();
        if ($type === 'model') {
            return (is_int($id) || is_string($id)) && (string) $id !== '' ? (string) $id : null;
        }
        return (is_int($id) || is_string($id)) && (int) $id > 0 && (string) (int) $id === (string) $id ? (string) $id : null;
    }

    /**
     * Apply the resource's metadata or custom-table field restrictions.
     *
     * @param Model $model Bound WordPress model.
     * @param string $type Resource type.
     * @param array $fields Declared fields from the normal form or provisioned data.
     * @return array Eligible values keyed by top-level field name.
     */
    private static function writableFields(Model $model, string $type, array $fields): array
    {
        if ($type === 'model') {
            unset($fields[$model->getIdColumn()]);
            return $fields;
        }
        $fields = $model->getFilteredMetaFields($fields);
        return $model instanceof WPUser ? $model->getWritableUserMetaFields($fields) : $fields;
    }

    /**
     * Authorize a record and provide its declared fields to the CSV workflow.
     *
     * @param string $name Context name and options record key.
     * @param string $type Native WordPress resource type.
     * @param array{selector: string|null, roots: array<string, true>, capability: string} $context Registered definition.
     * @param string $record Record key supplied by the editor or signed grant.
     * @return array{label: string, read: callable(string): mixed}|null Authorized binding or null when access is denied.
     */
    private static function resolve(string $name, string $type, array $context, string $record): ?array
    {
        if ($type === 'model') {
            return self::resolveModel($name, $context['selector'], $context['roots'], $record);
        }

        $id = (int) $record;
        if ($type === 'option') {
            if ($name !== $record || !current_user_can($context['capability'])) {
                return null;
            }
            $label = $name;
        } else {
            if ($id < 1 || (string) $id !== $record || !current_user_can($context['capability'], $id)) {
                return null;
            }

            $resource = match ($type) {
                'post' => get_post_type($id) ?: null,
                'term' => self::termTaxonomy($id, $context['selector']),
                'user' => get_user_by('id', $id) ? 'user' : null,
                'comment' => get_comment($id) ? 'comment' : null,
            };
            if ($resource === null || ($context['selector'] !== null && $context['selector'] !== $resource)) {
                return null;
            }
            $label = $resource . '-' . $id;
        }

        $roots = $context['roots'];
        if ($type === 'user') {
            $roots = self::writableFields((new WPUser())->wpUser($id, true), 'user', $roots);
        }
        if (!$roots) {
            return null;
        }

        return [
            'label' => $label,
            'read' => static function (string $key) use ($type, $id, $roots): mixed {
                if (!isset($roots[$key])) {
                    throw new ModelException(__('This field is outside its configured Data Grid CSV context.', 'typerocket-domain'));
                }

                return $type === 'option' ? get_option($key, null) : get_metadata($type, $id, $key, true);
            },
        ];
    }

    /**
     * Authorize a fresh custom-table row through its existing TypeRocket update policy.
     *
     * @param string $name Registered CSV context name.
     * @param class-string<Model> $class Custom-table model class.
     * @param array<string, true> $roots Allowed columns in the custom table.
     * @param string $record Persistent model ID from the editor or signed grant.
     * @return array{label: string, read: callable(string): mixed}|null Authorized row or null when access is denied.
     */
    private static function resolveModel(string $name, string $class, array $roots, string $record): ?array
    {
        if (!is_user_logged_in() || !Container::resolveAlias(Auth::ALIAS)) {
            return null;
        }
        $user = Container::resolveAlias(AuthUser::ALIAS);
        if (!$user instanceof AuthUser) {
            return null;
        }

        $model = Resolver::build($class)->disableCache()->findById($record);
        if (!$model instanceof Model || $model::class !== $class || self::record($model, 'model', $name) !== $record
            || !$model->can('update', $user)) {
            return null;
        }

        $roots = self::writableFields($model, 'model', $roots);
        return [
            'label' => $name . '-' . $record,
            'read' => static function (string $key) use ($model, $roots): mixed {
                if (!isset($roots[$key])) {
                    throw new ModelException(__('This field is outside its configured Data Grid CSV context.', 'typerocket-domain'));
                }

                return $model->getFieldValue($key);
            },
        ];
    }

    /**
     * Resolve a persisted term in the requested taxonomy, including categories.
     *
     * @param int $id WordPress term ID.
     * @param string|null $taxonomy Optional taxonomy restriction.
     * @return string|null Actual taxonomy, or null for a missing or ambiguous term.
     */
    private static function termTaxonomy(int $id, ?string $taxonomy): ?string
    {
        $term = get_term($id, $taxonomy ?? '');
        return $term instanceof \WP_Term ? $term->taxonomy : null;
    }
}
