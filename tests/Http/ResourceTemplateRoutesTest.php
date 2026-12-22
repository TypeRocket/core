<?php
declare(strict_types=1);

namespace Http;

use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use TypeRocket\Controllers\TemplateController;
use TypeRocket\Core\Container;
use TypeRocket\Http\RouteTemplateCollection;
use TypeRocket\Http\Template;
use TypeRocket\Register\PostType;
use TypeRocket\Register\Registry;
use TypeRocket\Register\Taxonomy;
use TypeRocket\Services\TemplateRouter;
use TypeRocket\Utility\Helper;

class ResourceTemplateRoutesTest extends TestCase
{
    public static function registrationOrder(): array
    {
        return [
            'explicit before registration' => [false, false],
            'explicit after registration' => [true, false],
            'automatic before registration' => [false, true],
            'automatic after registration' => [true, true],
        ];
    }

    #[DataProvider('registrationOrder')]
    public function testRegistersPublicResourceRoutesAfterPublicRoutesLoad(bool $afterRegistration, bool $automatic): void
    {
        $list = new ReflectionProperty(Container::class, 'list');
        $alias = new ReflectionProperty(Container::class, 'alias');
        $originalList = $list->getValue();
        $originalAlias = $alias->getValue();
        $collection = new RouteTemplateCollection();
        $router = new TemplateRouter($collection);
        Container::singleton(TemplateRouter::class, static fn () => $router, TemplateRouter::ALIAS);

        $staff = $this->postType('tr_route_staff', ['has_archive' => 'team', 'rewrite' => false]);
        $noArchive = $this->postType('tr_route_no_arc', ['has_archive' => true, 'rewrite' => false], 'Routing Default Handler');
        $department = $this->taxonomy('tr_route_department', ['rewrite' => false]);
        $internal = $this->taxonomy('tr_route_internal', ['public' => false, 'rewrite' => false]);
        $missing = $this->taxonomy('tr_route_no_controller', ['rewrite' => false], 'Routing Missing Controller');
        $department->addPostType($staff);
        $internal->addPostType($staff);
        $missing->addPostType($staff);
        $handler = static fn () => 'Staff directory';
        $disableArchive = static fn ($args) => array_replace($args, ['has_archive' => false]);
        add_filter('register_tr_route_no_arc_post_type_args', $disableArchive);

        try {
            $manual = tr_route_template()->on('page-team', $handler);
            $this->assertSame('page-team.php', $manual->slug());
            $router->loadRoutes();

            $resources = [$staff, $noArchive, $department, $internal, $missing];
            if($afterRegistration) {
                foreach ($resources as $resource) {
                    $resource->register();
                }
            }

            $registeredStaff = get_post_type_object($staff->getId());
            $registeredDepartment = get_taxonomy($department->getId());
            if($automatic) {
                $staffController = $this->aliasController('staff_template', ResourceRoutingStaffController::class);
                $departmentController = $this->aliasController('department_template', ResourceRoutingDepartmentController::class);
                $staff->enableTemplateBypassRouting();
                $noArchive->setHandler(ResourceRoutingStaffController::class)->enableTemplateBypassRouting();
                $department->enableTemplateBypassRouting();
                $internal->enableTemplateBypassRouting();
                $missing->enableTemplateBypassRouting();
            } else {
                $staff->setTemplateRoutes($handler, $handler);
                $noArchive->setTemplateRoutes(null, $handler);
                $department->setTemplateRoute($handler);
                $internal->setTemplateRoute($handler);
            }

            if($afterRegistration) {
                $this->assertSame($registeredStaff, get_post_type_object($staff->getId()));
                $this->assertSame($registeredDepartment, get_taxonomy($department->getId()));
            } else {
                foreach ($resources as $resource) {
                    $resource->register();
                }
            }

            $this->assertSame('route-template.php', basename(get_query_template('page', ['page-team.php'])));
            $this->assertSame('route-template.php', basename(get_query_template('single', ['single-tr_route_staff.php'])));
            $this->assertSame('route-template.php', basename(get_query_template('archive', ['archive-tr_route_staff.php'])));
            $this->assertSame('route-template.php', basename(get_query_template('taxonomy', ['taxonomy-tr_route_department.php'])));
            $this->assertNotSame('route-template.php', basename(get_query_template('archive', ['archive-tr_route_no_arc.php'])));
            $this->assertNotSame('route-template.php', basename(get_query_template('taxonomy', ['taxonomy-tr_route_internal.php'])));
            $this->assertNotSame('route-template.php', basename(get_query_template('taxonomy', ['taxonomy-tr_route_no_controller.php'])));

            $postBindings = new ReflectionProperty(PostType::class, 'registeredTemplateRoutes');
            if($automatic) {
                $staffRoutes = $postBindings->getValue($staff);
                $this->assertSame([$staffController, 'single'], $staffRoutes['single-tr_route_staff']->handler());
                $this->assertSame([$staffController, 'archive'], $staffRoutes['archive-tr_route_staff']->handler());
                $noArchiveRoutes = $postBindings->getValue($noArchive);
                $this->assertSame([ResourceRoutingStaffController::class, 'single'], $noArchiveRoutes['single-tr_route_no_arc']->handler());

                $termRoutes = (new ReflectionProperty(Taxonomy::class, 'registeredTemplateRoutes'))->getValue($department);
                $this->assertSame([$departmentController, 'archive'], $termRoutes['taxonomy-tr_route_department']->handler());
                $staff->enableTemplateBypassRouting(['archive' => $handler]);
                $staffRoutes = $postBindings->getValue($staff);
                $this->assertSame($handler, $staffRoutes['archive-tr_route_staff']->handler());
                $this->assertSame([$staffController, 'single'], $staffRoutes['single-tr_route_staff']->handler());
                $staff->enableTemplateBypassRouting(['archive' => null]);
                $this->assertNotSame('route-template.php', basename(get_query_template('archive', ['archive-tr_route_staff.php'])));
            }

            $replacement = static fn () => 'Updated staff profile';
            $staff->setTemplateRoutes($replacement);
            $staffRoutes = $postBindings->getValue($staff);
            $this->assertSame($replacement, $staffRoutes['single-tr_route_staff']->handler());

            $department->setTemplateRoute(null);
            $this->assertNotSame('route-template.php', basename(get_query_template('archive', ['archive-tr_route_staff.php'])));
            $this->assertNotSame('route-template.php', basename(get_query_template('taxonomy', ['taxonomy-tr_route_department.php'])));
            $this->assertSame('route-template.php', basename(get_query_template('page', ['page-team.php'])));
        } finally {
            remove_filter('register_tr_route_no_arc_post_type_args', $disableArchive);
            foreach ([$department, $internal, $missing] as $taxonomy) {
                unregister_taxonomy($taxonomy->getId());
                unset(Registry::$taxonomies[$taxonomy->getId()]);
            }
            foreach ([$staff, $noArchive] as $postType) {
                unregister_post_type($postType->getId());
                unset(Registry::$postTypes[$postType->getId()]);
            }
            foreach (['page', 'single', 'archive', 'taxonomy'] as $type) {
                remove_filter($type . '_template_hierarchy', [$collection, 'blockTemplates']);
                remove_filter($type . '_template', [$collection, 'process']);
            }
            remove_filter('template_include', [$collection, 'rememberSelectedTemplate'], PHP_INT_MIN);
            remove_action('typerocket_include_route_template', [$collection, 'runFoundTemplate']);
            remove_action('typerocket_after_routes', [$router, 'loadRoutes']);
            $list->setValue(null, $originalList);
            $alias->setValue(null, $originalAlias);
        }
    }

    public function testTemplateRoutesAreOptIn(): void
    {
        $staff = $this->postType('tr_route_disabled', ['rewrite' => false]);

        try {
            $staff->setTemplateRoutes(static fn () => 'Staff profile')->register();

            $this->assertTrue(post_type_exists($staff->getId()));
            $this->assertInstanceOf(Template::class, tr_template_router());
            $this->expectException(LogicException::class);
            tr_route_template();
        } finally {
            unregister_post_type($staff->getId());
            unset(Registry::$postTypes[$staff->getId()]);
        }
    }

    private function aliasController(string $resource, string $controller): string
    {
        $alias = Helper::controllerClass($resource, false);
        if(!class_exists($alias, false)) {
            class_alias($controller, $alias);
        }

        return $alias;
    }

    private function postType(string $id, array $settings, string $singular = 'Staff'): PostType
    {
        return new class ($singular, 'Staff Members', $settings, $id) extends PostType {
            public function attachHooks() {}
        };
    }

    private function taxonomy(string $id, array $settings, string $singular = 'Department'): Taxonomy
    {
        return new class ($singular, 'Departments', $settings, $id) extends Taxonomy {
            public function attachHooks() {}
        };
    }
}

class ResourceRoutingStaffController extends TemplateController
{
    public function single() {}

    public function archive() {}
}

class ResourceRoutingDepartmentController extends TemplateController
{
    public function archive() {}
}
