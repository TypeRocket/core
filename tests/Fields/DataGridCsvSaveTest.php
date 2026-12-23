<?php
declare(strict_types=1);

namespace TypeRocket\tests\Fields;

use Closure;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use TypeRocket\Auth\Policy;
use TypeRocket\Core\Config;
use TypeRocket\Database\Connection;
use TypeRocket\Elements\BaseForm;
use TypeRocket\Exceptions\ModelException;
use TypeRocket\Http\DataGridCsvDownload;
use TypeRocket\Http\Request;
use TypeRocket\Models\AuthUser;
use TypeRocket\Models\Model;
use TypeRocket\Models\WPComment;
use TypeRocket\Models\WPOption;
use TypeRocket\Models\WPPost;
use TypeRocket\Models\WPTerm;
use TypeRocket\Models\WPUser;
use TypeRocket\Utility\DataGridCsv;
use TypeRocket\Utility\DataGridCsvContext;
use TypeRocket\Utility\File;

class DataGridCsvSaveTest extends TestCase
{
    private string $directory;
    private Config $config;
    private ReflectionProperty $configuration;
    private array $previousConfig;
    private int $previousUser;
    private array $posts = [];
    private array $catalog = ['showroom' => []];
    private bool $catalogAccessible = true;
    private bool $catalogWritable = true;
    private const POSTS = 'data-grid-csv-save-test-posts';
    private const CATALOG = 'data-grid-csv-save-test-catalog';
    private const NESTED_POST = 'plugin_nested_post';
    private const STANDALONE_POST = 'plugin_standalone_post';

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir() . '/typerocket-grid-save-' . wp_generate_uuid4();
        $this->config = Config::getFromContainer();
        $this->configuration = new ReflectionProperty(Config::class, 'config');
        $this->previousConfig = $this->configuration->getValue($this->config);
        $settings = $this->previousConfig;
        $settings['fields']['data_grid']['csv']['path'] = $this->directory;
        $this->configuration->setValue($this->config, $settings);

        $this->previousUser = get_current_user_id();
        $admins = get_users(['role' => 'administrator', 'fields' => 'ID', 'number' => 1]);
        wp_set_current_user((int) $admins[0]);

        DataGridCsv::registerContext(self::POSTS, static function (string $record, string $operation): ?array {
            $id = (int) $record;
            if(!get_post($id) || !current_user_can('edit_post', $id)) {
                return null;
            }

            return ['label' => 'post-' . $id, 'read' => static fn(string $key) => get_post_meta($id, $key, true)];
        });
        DataGridCsv::registerContext(self::CATALOG, function (string $record, string $operation): ?array {
            if(!$this->catalogAccessible || ($operation === 'write' && !$this->catalogWritable) ||
                !array_key_exists($record, $this->catalog)) {
                return null;
            }

            return ['label' => 'catalog-' . $record, 'read' => fn(string $key) => $this->catalog[$record][$key] ?? null];
        });
    }

    protected function tearDown(): void
    {
        foreach($this->posts as $id) {
            wp_delete_post($id, true);
        }
        wp_set_current_user($this->previousUser);
        $this->configuration->setValue($this->config, $this->previousConfig);
        if(is_dir($this->directory)) {
            File::new($this->directory)->removeRecursiveDirectory(null, true, dirname($this->directory));
        }

        parent::tearDown();
    }

    public function testNestedPostGridSavesAFileAndCloningCreatesAnIndependentLocator(): void
    {
        $post = $this->post();
        $group = '17000000000000';
        $firstRow = '17000000000001';
        $copiedRow = '17000000000002';
        $prefix = 'settings.groups.' . $group . '.entries.';
        $grid = ['columns' => ['Item', 'Price'], 'rows' => [['Folders', '2.5']], 'column_types' => ['text', 'money:USD']];
        $record = $post->getID();
        $template = $this->submission(self::POSTS, $record, $prefix . '{{ entries }}.inventory', $grid);

        $ordinary = ['settings' => ['groups' => [$group => ['entries' => [$firstRow => ['title' => 'Original']]]]]];
        $csv = ['settings' => ['groups' => [$group => ['entries' => [$firstRow => ['inventory' => $template]]]]]];
        $post->update(DataGridCsv::save($ordinary, $csv, self::POSTS, $record));

        $current = DataGridCsv::reference(self::POSTS, $record, $prefix . $firstRow . '.inventory');
        $original = $current[DataGridCsv::LOCATOR];
        $store = DataGridCsv::store();
        $this->assertSame([DataGridCsv::LOCATOR => $original], $current);
        $this->assertSame([['Folders', '2.50']], $store->load($original)['grid']['rows']);

        $submission = $this->submission(self::POSTS, $record, $prefix . $firstRow . '.inventory', $grid);
        $ordinary = ['settings' => ['groups' => [$group => ['entries' => [$firstRow => ['title' => 'Original moved']]]]]];
        $csv = ['settings' => ['groups' => [$group => ['entries' => [
            $copiedRow => ['inventory' => $submission],
            $firstRow => ['inventory' => $submission],
        ]]]]];
        $post->update(DataGridCsv::save($ordinary, $csv, self::POSTS, $record));

        $entries = get_post_meta($post->getID(), 'settings', true)['groups'][$group]['entries'];
        $copy = $entries[$copiedRow]['inventory'][DataGridCsv::LOCATOR];
        $this->assertNotSame($original, $copy);
        $this->assertSame(array_keys([$copiedRow => null, $firstRow => null]), array_keys($entries));
        $this->assertSame($current, $entries[$firstRow]['inventory']);
        $this->assertSame('Original moved', $entries[$firstRow]['title']);
        $this->assertSame($store->load($original)['grid'], $store->load($copy)['grid']);

        $ordinary = ['settings' => ['groups' => [$group => ['entries' => [
            $firstRow => ['title' => 'Grid omitted'],
        ]]]]];
        $post->update(DataGridCsv::save($ordinary, [], self::POSTS, $record));

        $entries = get_post_meta($post->getID(), 'settings', true)['groups'][$group]['entries'];
        $this->assertSame([$firstRow => ['title' => 'Grid omitted', 'inventory' => $current]], $entries);
    }

    public function testCopyingAMatrixPanelGivesItsNestedCsvANewFileAndKeepsTheOriginalReadable(): void
    {
        $post = $this->post();
        $record = $post->getID();
        $panel = 17000000000001;
        $copy = 17000000000002;
        $batch = 17000000000003;
        $path = "settings.panels.$panel.stock.batches.$batch.prices";
        $value = ['columns' => ['Code'], 'rows' => [['001']]];
        $branch = static fn(array $grid) => ['stock' => ['batches' => [$batch => ['prices' => $grid]]]];
        $initial = $this->submission(self::POSTS, $record, "settings.panels.$panel.stock.batches.{{ batches }}.prices", $value);
        $csv = ['settings' => ['panels' => [$panel => $branch($initial)]]];
        $post->update(DataGridCsv::save([], $csv, self::POSTS, $record));
        $original = DataGridCsv::reference(self::POSTS, $record, $path);

        $form = $this->submission(self::POSTS, $record, $path, $value);
        $edited = $form;
        $edited[DataGridCsv::PAYLOAD] = wp_json_encode(['rows' => [['002']]] + $value);
        $csv['settings']['panels'] = [$copy => $branch($edited), $panel => $branch($form)];
        $post->update(DataGridCsv::save([], $csv, self::POSTS, $record));

        $saved = DataGridCsv::reference(self::POSTS, $record, "settings.panels.$copy.stock.batches.$batch.prices");
        $this->assertSame($original, DataGridCsv::reference(self::POSTS, $record, $path));
        $this->assertNotSame($original[DataGridCsv::LOCATOR], $saved[DataGridCsv::LOCATOR]);
        $this->assertSame($value, DataGridCsv::store()->load($original[DataGridCsv::LOCATOR])['grid']);
        $this->assertSame([['002']], DataGridCsv::store()->load($saved[DataGridCsv::LOCATOR])['grid']['rows']);
    }

    public function testCsvTemplateCannotBeSubmittedUnderADifferentMatrixComponent(): void
    {
        $record = $this->post()->getID();
        $value = ['columns' => ['Code'], 'rows' => [['001']]];
        $grid = $this->submission(self::POSTS, $record, 'panels.17000000000001.stock.batches.{{ batches }}.prices', $value);
        $csv = ['panels' => [17000000000001 => ['other' => ['batches' => [17000000000002 => ['prices' => $grid]]]]]];

        $this->expectException(ModelException::class);
        DataGridCsv::save([], $csv, self::POSTS, $record);
    }

    public function testStalePostSubmissionPreservesAnExternalCsvEdit(): void
    {
        $post = $this->post();
        $record = $post->getID();
        $grid = ['columns' => ['Item'], 'rows' => [['Original']]];
        $csv = ['inventory' => $this->submission(self::POSTS, $record, 'inventory', $grid)];
        $post->update(DataGridCsv::save(['summary' => 'Original'], $csv, self::POSTS, $record));

        $store = DataGridCsv::store();
        $file = get_post_meta($post->getID(), 'inventory', true)[DataGridCsv::LOCATOR];
        $stale = ['inventory' => $this->submission(self::POSTS, $record, 'inventory', ['columns' => ['Item'], 'rows' => [['Stale']]])];
        file_put_contents($store->path($file), "Item\nExternal\n");

        try {
            $post->update(DataGridCsv::save(['summary' => 'Stale'], $stale, self::POSTS, $record));
            $this->fail('A stale form must not replace an externally edited CSV.');
        } catch(ModelException $error) {
            $this->assertSame(409, $error->getCode());
        }

        $this->assertSame([['External']], $store->load($file)['grid']['rows']);
        $this->assertSame('Original', get_post_meta($post->getID(), 'summary', true));
    }

    public function testAnAppRepositoryStoresOnlyTheLocatorAndAuthorizesFreshDownloads(): void
    {
        $csv = ['items' => $this->submission(self::CATALOG, 'showroom', 'items', ['columns' => ['Item'], 'rows' => [['App CSV']]])];
        [$saved, $writes] = DataGridCsv::prepare(['text' => 'Normal app value'], $csv, self::CATALOG, 'showroom');
        $file = $saved['items'][DataGridCsv::LOCATOR];
        $this->assertNull(DataGridCsv::store()->hash($file));
        DataGridCsv::publish($writes);
        $this->catalog['showroom'] = $saved;
        $this->assertSame(['text' => 'Normal app value', 'items' => [DataGridCsv::LOCATOR => $file]], $saved);
        $this->assertSame([['App CSV']], DataGridCsv::store()->load($file)['grid']['rows']);

        $grant = DataGridCsv::issueRead(self::CATALOG, 'showroom', 'items', $file);
        parse_str((string) parse_url(DataGridCsvDownload::url($grant), PHP_URL_QUERY), $download);
        $this->assertSame($file, DataGridCsv::openRead($download['grid'])['file']);

        foreach([['items' => [DataGridCsv::LOCATOR => $file]], ['items' => 'broken']] as $malformed) {
            try {
                DataGridCsv::prepare([], $malformed, self::CATALOG, 'showroom');
                $this->fail('CSV requests must have a valid field claim.');
            } catch(ModelException $error) {
                $this->assertStringContainsString('request is invalid', $error->getMessage());
            }
        }

        $this->catalogWritable = false;
        $readonly = DataGridCsv::issue(self::CATALOG, 'showroom', 'items', $saved['items'],
            DataGridCsv::store()->version($file), null, null, ['editable' => false]);
        $this->assertNotEmpty($readonly);
        try {
            DataGridCsv::prepare([], ['items' => [DataGridCsv::CLAIM => $readonly]], self::CATALOG, 'showroom');
            $this->fail('Read permission must not allow saving a grid.');
        } catch(ModelException $error) {
            $this->assertStringContainsString('request is invalid', $error->getMessage());
        }

        $this->catalogAccessible = false;
        $this->expectException(ModelException::class);
        DataGridCsv::openRead($grant);
    }

    public function testTypeOnlyEditMakesAnOpenFormStale(): void
    {
        $post = $this->post();
        $record = $post->getID();
        $grid = ['columns' => ['Quantity'], 'rows' => [['5']], 'column_types' => ['text']];
        $csv = ['inventory' => $this->submission(self::POSTS, $record, 'inventory', $grid)];
        $post->update(DataGridCsv::save([], $csv, self::POSTS, $record));

        $store = DataGridCsv::store();
        $file = get_post_meta($post->getID(), 'inventory', true)[DataGridCsv::LOCATOR];
        $originalHash = $store->hash($file);
        $stale = ['inventory' => $this->submission(self::POSTS, $record, 'inventory', $grid)];
        $grid['column_types'] = ['number'];
        $csv = ['inventory' => $this->submission(self::POSTS, $record, 'inventory', $grid)];
        $post->update(DataGridCsv::save([], $csv, self::POSTS, $record));

        $this->assertSame($originalHash, $store->hash($file));
        $this->assertSame(['number'], $store->load($file)['grid']['column_types']);
        $this->expectException(ModelException::class);
        $this->expectExceptionCode(409);
        $post->update(DataGridCsv::save([], $stale, self::POSTS, $record));
    }

    public function testSignedFieldLimitsCanOverrideCsvDimensionDefaults(): void
    {
        $settings = $this->configuration->getValue($this->config);
        unset($settings['fields']['data_grid']['csv']['max_rows'], $settings['fields']['data_grid']['csv']['max_columns']);
        $this->configuration->setValue($this->config, $settings);
        $this->assertSame(50, DataGridCsv::limits()['rows']);
        $this->assertSame(20, DataGridCsv::limits()['columns']);

        $columns = array_fill(0, 21, 'Heading');
        $rows = array_fill(0, 50, array_fill(0, 21, 'Value'));
        $grids = [
            ['columns' => ['Heading'], 'rows' => array_fill(0, 50, ['Value'])],
            ['columns' => $columns, 'rows' => [array_fill(0, 21, 'Value')]],
        ];
        foreach ($grids as $grid) {
            $csv = ['items' => $this->submission(self::CATALOG, 'showroom', 'items', $grid)];
            try {
                DataGridCsv::save([], $csv, self::CATALOG, 'showroom');
                $this->fail('The default dimensions must reject an oversized grid.');
            } catch (ModelException $error) {
                $this->assertStringContainsString('row or column limit', $error->getMessage());
            }
        }

        $grid = compact('columns', 'rows');
        $csv = ['items' => $this->submission(self::CATALOG, 'showroom', 'items', $grid, ['csvRows' => 51, 'csvColumns' => 21])];
        $this->catalog['showroom'] = DataGridCsv::save([], $csv, self::CATALOG, 'showroom');
        $file = $this->catalog['showroom']['items'][DataGridCsv::LOCATOR];
        $grant = DataGridCsv::issueRead(self::CATALOG, 'showroom', 'items', $file, null, 51, 21);
        $read = DataGridCsv::openRead($grant);
        $this->assertSame($grid, DataGridCsv::store($read['revisions'], $read['rows'], $read['columns'])->load($read['file'])['grid']);
    }

    public function testAnUnwiredPostSaveOnlyReceivesNormalFields(): void
    {
        $post = $this->post();
        $record = $post->getID();
        $grid = ['columns' => ['Item'], 'rows' => [['CSV only']]];
        $ordinary = ['summary' => 'Normal post field'];
        $csv = ['inventory' => $this->submission(self::POSTS, $record, 'inventory', $grid)];
        $previous = $_POST;
        try {
            $_POST = wp_slash(['tr' => $ordinary, DataGridCsv::PREFIX => $csv]);
            $request = new Request();
            $this->assertSame($ordinary, $request->getFields());
            $this->assertSame($csv, $request->getFields(null, null, DataGridCsv::PREFIX));
            $post->update($request->getFields());
        } finally {
            $_POST = $previous;
        }

        $this->assertSame('Normal post field', get_post_meta($record, 'summary', true));
        $this->assertFalse(metadata_exists('post', $record, 'inventory'));
    }

    public function testRegisteredPostContextsSaveNestedGridsThroughTheModel(): void
    {
        $restore = $this->preserveContextRegistration();
        $previous = $_POST;
        try {
            $downloadAction = 'admin_post_' . DataGridCsvDownload::ACTION;
            remove_all_actions($downloadAction);
            $this->assertFalse(has_action($downloadAction));
            $nested = ['post_type' => 'post', 'fields' => ['settings']];
            tr_data_grid_csv_context(self::NESTED_POST, 'post', $nested);
            tr_data_grid_csv_context(self::NESTED_POST, 'post', $nested);
            tr_data_grid_csv_context(self::STANDALONE_POST, 'post', ['post_type' => 'post', 'fields' => ['inventory']]);
            $this->assertTrue(has_action($downloadAction));

            $post = $this->post();
            $record = $post->getID();
            $group = '17000000000010';
            $entry = '17000000000011';
            $path = 'settings.groups.' . $group . '.entries.' . $entry . '.inventory';
            $grid = ['columns' => ['Item'], 'rows' => [['Folders']]];
            $submission = $this->submission(self::NESTED_POST, $record, $path, $grid);
            $ordinary = [
                'settings' => ['groups' => [$group => ['entries' => [$entry => ['title' => 'First']]]]],
                'outside' => 'Normal metadata',
            ];
            $csv = [
                'settings' => ['groups' => [$group => ['entries' => [$entry => ['inventory' => $submission]]]]],
                'outside' => $submission,
            ];

            $_POST = wp_slash(['tr' => $ordinary, DataGridCsv::PREFIX => $csv]);
            $post->update((new Request())->getFields());

            $saved = DataGridCsv::reference(self::NESTED_POST, $record, $path);
            $this->assertSame($grid, DataGridCsv::store()->load($saved[DataGridCsv::LOCATOR])['grid']);
            $this->assertSame('Normal metadata', get_post_meta($record, 'outside', true));

            // A normal update of a surviving row need not include its CSV controls.
            $ordinary['settings']['groups'][$group]['entries'][$entry]['title'] = 'Updated';
            $_POST = wp_slash(['tr' => $ordinary]);
            $post->update((new Request())->getFields());

            $entries = get_post_meta($record, 'settings', true)['groups'][$group]['entries'];
            $this->assertSame(['title' => 'Updated', 'inventory' => $saved], $entries[$entry]);
        } finally {
            $_POST = $previous;
            $restore();
        }
    }

    public function testRegisteredStandaloneGridUsesTheBoundPostAndHonorsModelGuards(): void
    {
        $restore = $this->preserveContextRegistration();
        $previous = $_POST;
        try {
            tr_data_grid_csv_context(self::STANDALONE_POST, 'post', ['post_type' => 'post', 'fields' => ['inventory']]);
            $post = $this->post();
            $record = $post->getID();
            $grid = ['columns' => ['Item'], 'rows' => [['Folders']]];
            [$ordinary, $csv] = $this->renderedSubmission($post, $grid);

            $_POST = wp_slash(['tr' => $ordinary]);
            $post->update((new Request())->getFields());
            $this->assertFalse(metadata_exists('post', $record, 'inventory'));

            $_POST = wp_slash(['tr' => $ordinary, DataGridCsv::PREFIX => $csv]);
            $post->update((new Request())->getFields());
            $saved = get_post_meta($record, 'inventory', true);
            $file = $saved[DataGridCsv::LOCATOR];
            $this->assertSame($grid, DataGridCsv::store()->load($file)['grid']);

            $grid['rows'] = [['Blocked']];
            $csv['inventory'] = $this->submission(self::STANDALONE_POST, $record, 'inventory', $grid);
            $post->appendGuardField('inventory');
            $_POST = wp_slash(['tr' => $ordinary, DataGridCsv::PREFIX => $csv]);
            $post->update((new Request())->getFields());

            $this->assertSame($saved, get_post_meta($record, 'inventory', true));
            $this->assertSame([['Folders']], DataGridCsv::store()->load($file)['grid']['rows']);
        } finally {
            $_POST = $previous;
            $restore();
        }
    }

    public function testRegisteredUserContextSavesThroughTheProfileModel(): void
    {
        $restore = $this->preserveContextRegistration();
        $previous = $_POST;
        $id = wp_insert_user([
            'user_login' => 'csv-user-' . wp_generate_uuid4(),
            'user_pass' => wp_generate_password(),
            'role' => 'subscriber',
        ]);
        $this->assertIsInt($id);

        try {
            tr_data_grid_csv_context('plugin_user', 'user', ['fields' => ['inventory', 'session_tokens']]);
            $user = (new WPUser())->wpUser($id, true);
            $this->assertNull(DataGridCsvContext::binding($user, 'session_tokens'));
            $grid = ['columns' => ['Item'], 'rows' => [['Profile CSV']]];
            [$ordinary, $csv] = $this->renderedSubmission($user, $grid);
            $_POST = wp_slash(['tr' => $ordinary, DataGridCsv::PREFIX => $csv]);
            $user->update((new Request())->getFields());

            $saved = DataGridCsv::reference('plugin_user', $id, 'inventory');
            $this->assertSame($saved, get_user_meta($id, 'inventory', true));
            $this->assertSame($grid, DataGridCsv::store()->load($saved[DataGridCsv::LOCATOR])['grid']);
        } finally {
            $_POST = $previous;
            $restore();
            wp_delete_user($id);
        }
    }

    public function testRegisteredCategoryContextSavesThroughTheTermModelAndScopesToItsTaxonomy(): void
    {
        $restore = $this->preserveContextRegistration();
        $previous = $_POST;
        $category = wp_insert_term('CSV category ' . wp_generate_uuid4(), 'category');
        $this->assertIsArray($category);
        $tag = null;

        try {
            tr_data_grid_csv_context('plugin_category', 'term', ['taxonomy' => 'category', 'fields' => ['inventory']]);
            $term = (new WPTerm('category'))->wpTerm($category['term_id'], true);
            $grid = ['columns' => ['Item'], 'rows' => [['Category CSV']]];
            [$ordinary, $csv] = $this->renderedSubmission($term, $grid);
            $_POST = wp_slash(['tr' => $ordinary, DataGridCsv::PREFIX => $csv]);
            $term->update((new Request())->getFields());

            $saved = DataGridCsv::reference('plugin_category', $category['term_id'], 'inventory');
            $this->assertSame($saved, get_term_meta($category['term_id'], 'inventory', true));
            $this->assertSame($grid, DataGridCsv::store()->load($saved[DataGridCsv::LOCATOR])['grid']);

            $tag = wp_insert_term('CSV tag ' . wp_generate_uuid4(), 'post_tag');
            $this->assertIsArray($tag);
            $this->expectException(ModelException::class);
            DataGridCsv::reference('plugin_category', $tag['term_id'], 'inventory');
        } finally {
            $_POST = $previous;
            $restore();
            wp_delete_term($category['term_id'], 'category');
            if (is_array($tag)) {
                wp_delete_term($tag['term_id'], 'post_tag');
            }
        }
    }

    public function testRegisteredOptionsContextUsesItsNameAsTheSharedRecordKey(): void
    {
        $restore = $this->preserveContextRegistration();
        $previous = $_POST;
        $key = 'csv_grid_' . bin2hex(random_bytes(8));

        try {
            tr_data_grid_csv_context('plugin_options', 'option', ['fields' => [$key]]);
            $options = new WPOption();
            $grid = ['columns' => ['Item'], 'rows' => [['Option CSV']]];
            [$ordinary, $csv] = $this->renderedSubmission($options, $grid, $key);
            $_POST = wp_slash(['tr' => $ordinary, DataGridCsv::PREFIX => $csv]);
            $options->update((new Request())->getFields());

            $saved = DataGridCsv::reference('plugin_options', 'plugin_options', $key);
            $this->assertSame($saved, get_option($key));
            $this->assertSame($grid, DataGridCsv::store()->load($saved[DataGridCsv::LOCATOR])['grid']);

            $this->expectException(ModelException::class);
            DataGridCsv::reference('plugin_options', 1, $key);
        } finally {
            $_POST = $previous;
            $restore();
            delete_option($key);
        }
    }

    public function testRegisteredCustomModelContextSavesTextBackedGridsAndRechecksItsPolicy(): void
    {
        $restore = $this->preserveContextRegistration();
        $previous = $_POST;
        $database = Connection::getFromContainer()->default();
        $table = 'tr_csv_' . bin2hex(random_bytes(8));
        DataGridCsvStockModel::$fixtureTable = $table;
        $policy = static fn (array $policies): array => $policies + [
            '\\' . DataGridCsvStockModel::class => DataGridCsvStockPolicy::class,
        ];

        try {
            $this->assertNotFalse($database->query($database->prepare(
                'CREATE TEMPORARY TABLE %i (record_key VARCHAR(64) PRIMARY KEY, stock TEXT, editable TINYINT NOT NULL)',
                $table
            )));
            add_filter('typerocket_auth_policies', $policy);
            tr_data_grid_csv_context('plugin_stock', 'model', ['model' => DataGridCsvStockModel::class, 'fields' => ['stock']]);

            $record = 'warehouse-east';
            $this->assertSame(1, $database->insert($table, ['record_key' => $record, 'editable' => 1]));
            $model = (new DataGridCsvStockModel())->findById($record);
            $this->assertInstanceOf(DataGridCsvStockModel::class, $model);
            $grid = ['columns' => ['Item'], 'rows' => [['Folders']]];
            [$ordinary, $csv] = $this->renderedSubmission($model, $grid, 'stock');
            $_POST = wp_slash(['tr' => $ordinary, DataGridCsv::PREFIX => $csv]);
            $this->assertTrue($model->save((new Request())->getFields()));

            $saved = DataGridCsv::reference('plugin_stock', $record, 'stock');
            $file = $saved[DataGridCsv::LOCATOR];
            $stored = $database->get_var($database->prepare('SELECT stock FROM %i WHERE record_key = %s', $table, $record));
            $this->assertSame(serialize([DataGridCsv::LOCATOR => $file]), $stored);
            $this->assertSame($grid, DataGridCsv::store()->load($file)['grid']);
            $grant = DataGridCsv::issueRead('plugin_stock', $record, 'stock', $file);
            $this->assertSame($file, DataGridCsv::openRead($grant)['file']);

            $grid['rows'] = [['Binders']];
            [$ordinary, $csv] = $this->renderedSubmission($model, $grid, 'stock');
            $_POST = wp_slash(['tr' => $ordinary, DataGridCsv::PREFIX => $csv]);
            $this->assertSame(0, $model->update((new Request())->getFields()));
            $this->assertSame($grid, DataGridCsv::store()->load($file)['grid']);

            $changedGrid = ['columns' => ['Item'], 'rows' => [['Blocked']]];
            [$ordinary, $csv] = $this->renderedSubmission($model, $changedGrid, 'stock');
            $this->assertSame(1, $database->update($table, ['editable' => 0], ['record_key' => $record]));
            $_POST = wp_slash(['tr' => $ordinary, DataGridCsv::PREFIX => $csv]);
            try {
                $model->update((new Request())->getFields());
                $this->fail('The custom model policy must be checked against the current row before saving.');
            } catch (ModelException) {
                $this->assertSame($grid, DataGridCsv::store()->load($file)['grid']);
            }

            $this->expectException(ModelException::class);
            DataGridCsv::openRead($grant);
        } finally {
            $_POST = $previous;
            remove_filter('typerocket_auth_policies', $policy);
            $restore();
            $database->query($database->prepare('DROP TEMPORARY TABLE IF EXISTS %i', $table));
        }
    }

    public function testRegisteredCommentContextSavesThroughTheCommentModel(): void
    {
        $restore = $this->preserveContextRegistration();
        $previous = $_POST;
        $id = wp_insert_comment(['comment_post_ID' => $this->post()->getID(), 'comment_content' => 'CSV context test']);
        $this->assertIsInt($id);

        try {
            tr_data_grid_csv_context('plugin_comment', 'comment', ['fields' => ['inventory']]);
            $comment = (new WPComment())->wpComment($id, true);
            $grid = ['columns' => ['Item'], 'rows' => [['Comment CSV']]];
            [$ordinary, $csv] = $this->renderedSubmission($comment, $grid);
            $_POST = wp_slash(['tr' => $ordinary, DataGridCsv::PREFIX => $csv]);
            $comment->update((new Request())->getFields());

            $saved = DataGridCsv::reference('plugin_comment', $id, 'inventory');
            $this->assertSame($saved, get_comment_meta($id, 'inventory', true));
            $this->assertSame($grid, DataGridCsv::store()->load($saved[DataGridCsv::LOCATOR])['grid']);
        } finally {
            $_POST = $previous;
            $restore();
            wp_delete_comment($id, true);
        }
    }

    public function testPluginCanSupplyThePrivateCsvStoragePath(): void
    {
        $settings = $this->configuration->getValue($this->config);
        unset($settings['fields']['data_grid']['csv']['path']);
        $this->configuration->setValue($this->config, $settings);

        $root = $this->directory . '/plugin';
        $path = static fn (): string => $root;
        add_filter('typerocket_data_grid_csv_path', $path);
        try {
            $store = DataGridCsv::store();
            $grid = ['columns' => ['Item'], 'rows' => [['Folders']]];
            $file = $store->save($grid, 'plugin')['file'];

            $this->assertSame(realpath($root) . '/site-' . get_current_blog_id() . '/' . $file, $store->path($file));
            $this->assertSame($grid, $store->load($file)['grid']);
        } finally {
            remove_filter('typerocket_data_grid_csv_path', $path);
        }
    }

    /**
     * Restore the existing context and hook registrations after a test.
     *
     * @return Closure(): void
     */
    private function preserveContextRegistration(): Closure
    {
        $bindings = new ReflectionProperty(DataGridCsvContext::class, 'contexts');
        $resolvers = new ReflectionProperty(DataGridCsv::class, 'contexts');
        $previousBindings = $bindings->getValue();
        $previousResolvers = $resolvers->getValue();
        $hooks = [];
        foreach (['typerocket_model_provision_fields', 'admin_post_' . DataGridCsvDownload::ACTION] as $hook) {
            $hooks[$hook] = isset($GLOBALS['wp_filter'][$hook]) ? clone $GLOBALS['wp_filter'][$hook] : null;
        }

        return static function () use ($bindings, $resolvers, $previousBindings, $previousResolvers, $hooks): void {
            $bindings->setValue(null, $previousBindings);
            $resolvers->setValue(null, $previousResolvers);
            foreach ($hooks as $hook => $previous) {
                if ($previous === null) {
                    unset($GLOBALS['wp_filter'][$hook]);
                } else {
                    $GLOBALS['wp_filter'][$hook] = $previous;
                }
            }
        };
    }

    /**
     * Collect the marker and signed claim from a grid bound to the model.
     *
     * @param Model $model Model that owns the grid field.
     * @param array $grid Cell values to submit in the request.
     * @param string $key Top-level field name.
     * @return array{array, array} Ordinary fields and separate CSV data.
     */
    private function renderedSubmission(Model $model, array $grid, string $key = 'inventory'): array
    {
        $field = (new BaseForm($model))->dataGrid($key)->storeAsCsv()->setColumns(['Item']);
        $html = new DOMDocument();
        $html->loadHTML($field->getString());
        $xpath = new DOMXPath($html);

        $claimName = DataGridCsv::PREFIX . '[' . $key . '][' . DataGridCsv::CLAIM . ']';
        $claim = $xpath->evaluate('string(//input[@name="' . $claimName . '"]/@value)');
        $this->assertNotSame('', $claim);
        $marker = $xpath->query('//input[@name="tr[' . $key . '][' . DataGridCsv::LOCATOR . ']"]');
        $this->assertSame(1, $marker->length);

        return [
            [$key => [DataGridCsv::LOCATOR => $marker->item(0)->getAttribute('value')]],
            [$key => [DataGridCsv::CLAIM => $claim, DataGridCsv::PAYLOAD => wp_json_encode($grid)]],
        ];
    }

    private function post(): WPPost
    {
        $id = wp_insert_post(['post_title' => 'Data Grid CSV Test']);
        $this->assertGreaterThan(0, $id);
        $this->posts[] = $id;

        return (new WPPost())->wpPost($id, true);
    }

    private function submission(string $context, string|int $record, string $path, array $grid, array $constraints = []): array
    {
        $reference = DataGridCsv::reference($context, $record, $path);
        $file = is_array($reference) ? ($reference[DataGridCsv::LOCATOR] ?? null) : null;
        $version = $file === null ? null : DataGridCsv::store()->version($file);

        return [
            DataGridCsv::CLAIM => DataGridCsv::issue($context, $record, $path, is_array($reference) ? $reference : null,
                $version, null, null, $constraints + ['headerRow' => true]),
            DataGridCsv::PAYLOAD => wp_json_encode($grid),
        ];
    }
}

class DataGridCsvStockModel extends Model
{
    public static string $fixtureTable;
    protected $idColumn = 'record_key';
    protected $fillable = ['stock'];

    protected function initTable($wpdb)
    {
        return static::$fixtureTable;
    }
}

class DataGridCsvStockPolicy extends Policy
{
    public function update(AuthUser $user, DataGridCsvStockModel $model): bool
    {
        return (int) $model->getProperty('editable') === 1;
    }
}
