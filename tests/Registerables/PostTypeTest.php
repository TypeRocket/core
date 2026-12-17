<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use TypeRocket\Controllers\WPPostController;
use TypeRocket\Elements\Dashicons;
use TypeRocket\Elements\RegisteredIcons;
use TypeRocket\Extensions\TypeRocketUI;
use TypeRocket\Http\Request;
use TypeRocket\Http\Response;
use TypeRocket\Models\AuthUser;
use TypeRocket\Models\WPUser;
use TypeRocket\Register\PostType;
use TypeRocket\Register\Registry;
use \TypeRocket\Models\WPPost;

class CarModel extends WPPost
{
    public const POST_TYPE = 'car';
}

class CarPostTypeController extends WPPostController
{
    protected $modelClass = CarModel::class;

    public function create(Request $request, Response $response, AuthUser $user) {
        // Just to let me know that this has been called
        die('called');
    }

    public function onActionSave($type, CarModel $car, Request $request) {
        // Just to let me know that this has been called
        die('action');
    }
}

class PostTypeTest extends TestCase
{
    public function testPostTypeReg()
    {
        $pt = new PostType('Hat');
        $labels = $pt->getArguments()['labels'];

        $this->assertTrue($pt->getId() === 'hat');
        $this->assertTrue($pt->getMaxIdLength() === 20);
        $this->assertTrue($labels['name'] === 'Hats');
        $this->assertTrue($labels['view_items'] === 'View Hats');
    }

    public function testPostTypeAcceptsDashiconsFromTheBundledCatalog(): void
    {
        $icons = Dashicons::new();

        $this->assertContains('dashicons-plus-alt2', $icons->iconNames());
        $this->assertSame('\f543', $icons->icons()['dashicons-plus-alt2']);
        $this->assertSame('\f12b', $icons->icons()['dashicons-buddicons-bbpress-logo']);

        $postType = new PostType('Hat');
        $this->assertSame($postType, $postType->setIcon('plus-alt2'));
        $this->assertSame('dashicons-plus-alt2', $postType->getArgument('menu_icon'));
        $postType->setIcon('dashicons-book');
        $this->assertSame('dashicons-book', $postType->getArgument('menu_icon'));
    }

    public function testPostTypeIconUsesWordPressNamedSvgSupportWhenAvailable(): void
    {
        $postType = new PostType('Hat');
        $postType->setIcon('core-admin/pin');

        $expected = function_exists('wp_is_valid_icon_name') ? 'core-admin/pin' : 'dashicons-core-admin/pin';
        $this->assertSame($expected, $postType->getArgument('menu_icon'));
    }

    public function testRegisteredIconCatalogUsesWordPressCollectionLabels(): void
    {
        if (!function_exists('wp_is_valid_icon_name')) {
            $this->assertSame([], RegisteredIcons::all(true));
            return;
        }

        $collection = 'tr-test-icon-source';
        $name = $collection . '/sample';
        $this->assertTrue(wp_register_icon_collection($collection, ['label' => 'Example Plugin']));

        try {
            $this->assertTrue(wp_register_icon($name, [
                'label' => 'Example Icon',
                'content' => wp_get_icon('core-admin/pin'),
            ]));

            $icons = RegisteredIcons::all(true);
            $this->assertArrayHasKey('core-admin/pin', $icons);
            $this->assertArrayNotHasKey('core/plus', $icons);
            $this->assertArrayHasKey('core/plus', RegisteredIcons::all());
            $this->assertSame('Example Icon', $icons[$name]['label']);
            $this->assertSame('Example Plugin', $icons[$name]['source']);
            $this->assertSame($collection, $icons[$name]['collection']);
            $this->assertStringContainsString('aria-hidden="true"', $icons[$name]['preview']);
        } finally {
            wp_unregister_icon_collection($collection);
        }

        $this->assertArrayNotHasKey($name, RegisteredIcons::all(true));
    }

    public function testPostTypeSettingsPreserveSavedIconValues(): void
    {
        $settings = [
            ['singular' => 'SVG sample', 'plural' => 'SVG samples', 'post_type_id' => 'tr_svg_sample', 'icon' => 'core-admin/pin'],
            ['singular' => 'Legacy sample', 'plural' => 'Legacy samples', 'post_type_id' => 'tr_dash_sample', 'icon' => 'dashicons-book'],
        ];
        $registrations = Registry::$collection;
        $ui = new TypeRocketUI();
        $icons = [];
        $record = static function (PostType $type, string $id) use (&$icons): void {
            $icons[$id] = $type->getArgument('menu_icon');
        };
        add_action('typerocket_registered_ui_post_type', $record, 10, 2);

        try {
            $ui->registerPostTypes($settings);
            $this->assertSame('dashicons-book', $icons['tr_dash_sample']);
            $this->assertSame(function_exists('wp_is_valid_icon_name') ? 'core-admin/pin' : null, $icons['tr_svg_sample']);
        } finally {
            remove_action('typerocket_loaded', [$ui, 'setup']);
            remove_action('typerocket_registered_ui_post_type', $record);
            Registry::$collection = $registrations;
        }
    }

    public function testPostTypeRegModelResourceNull()
    {
        $pt = new PostType('Hat');
        $pt->register();

        $reg = Registry::getPostTypeResource('hat');
        $model = $reg['object']->getResource('model');

        $this->assertTrue($model === null);
    }

    public function testPostTypeRegModelResource()
    {
        $pt = new PostType('Hat');
        $pt->setModelClass(WPUser::class);
        $pt->register();

        $reg = Registry::getPostTypeResource('hat');
        $model = $reg['object']->getResource('model');

        $this->assertTrue($model === WPUser::class);
    }

    public function testPostTypeRegPlural()
    {
        $pt = new PostType('Hat', 'Pats');
        $labels = $pt->getArguments()['labels'];

        $this->assertTrue($pt->getId() === 'hat');
        $this->assertTrue($labels['name'] === 'Pats');
        $this->assertTrue($labels['view_items'] === 'View Pats');

    }

    public function testPostTypeRegPluralAsSettings()
    {
        $pt = new PostType('Hat', ['description' => 'a desc']);
        $desc = $pt->getArguments()['description'];

        $this->assertTrue($pt->getId() === 'hat');
        $this->assertTrue($desc === 'a desc');
    }

    public function testPostTypeRegWithId()
    {
        $pt = new PostType('Hat', 'Hats', null, 'happy');

        $this->assertTrue($pt->getId() === 'happy');
    }

    public function testPostTypeRegExisting()
    {
        $pt = new PostType('Art', 'Arts', null, 'post');

        $this->assertTrue($pt->getId() === 'post');
        $this->assertTrue($pt->getExisting() instanceof \WP_Post_Type);
    }

    public function testPostTypeRegHandler()
    {
        $pt = new PostType('Car', 'Cars', null, 'car');
        $pt->addToRegistry();
        $pt->setHandler(CarPostTypeController::class);

        $pt->register();


        $reg = Registry::getPostTypeResource('car');
        $this->assertTrue($pt->getId() === 'car');
        $this->assertTrue($reg['controller'] === CarPostTypeController::class);
    }
}
