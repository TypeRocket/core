<?php
declare(strict_types=1);

namespace Http;

use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use TypeRocket\Core\Container;
use TypeRocket\Http\RouteTemplateCollection;
use TypeRocket\Register\PostType;
use TypeRocket\Register\Registry;
use TypeRocket\Services\TemplateRouter;
use WP_Query;

class PluginResourceTemplatesTest extends TestCase
{
    public function testEmptyArchiveUsesPluginTemplateAndAllowsRouterOverride(): void
    {
        $id = 'tr_plugin_archive';
        $staff = new PostType('Staff Member', 'Staff', ['rewrite' => false], $id);
        $originalQuery = $GLOBALS['wp_query'];
        $originalPost = $GLOBALS['post'] ?? null;
        $templateHook = $GLOBALS['wp_filter']['archive_template'] ?? null;
        $originalTemplateHook = $templateHook ? clone $templateHook : null;
        $list = new ReflectionProperty(Container::class, 'list');
        $alias = new ReflectionProperty(Container::class, 'alias');
        $originalList = $list->getValue();
        $originalAlias = $alias->getValue();
        $collection = new RouteTemplateCollection();
        $router = new TemplateRouter($collection);

        try {
            $staff->setTemplates(['archive' => __FILE__])->register();
            $GLOBALS['wp_query'] = new WP_Query(['post_type' => $id, 'post_status' => 'publish']);
            $GLOBALS['post'] = null;

            $this->assertTrue(is_post_type_archive($id));
            $this->assertSame(0, $GLOBALS['wp_query']->post_count);
            $this->assertSame(__FILE__, get_post_type_archive_template());

            Container::singleton(TemplateRouter::class, static fn () => $router, TemplateRouter::ALIAS);
            $router->loadRoutes();
            $staff->setTemplateRoutes(null, static fn () => 'Staff directory');

            $this->assertSame('route-template.php', basename(get_post_type_archive_template()));

            $staff->setTemplateRoutes();
            $this->assertSame(__FILE__, get_post_type_archive_template());
        } finally {
            $GLOBALS['wp_query'] = $originalQuery;
            $GLOBALS['post'] = $originalPost;
            remove_filter('archive_template_hierarchy', [$collection, 'blockTemplates']);
            remove_action('typerocket_after_routes', [$router, 'loadRoutes']);
            remove_filter('template_include', [$collection, 'rememberSelectedTemplate'], PHP_INT_MIN);
            remove_action('typerocket_include_route_template', [$collection, 'runFoundTemplate']);
            if ($originalTemplateHook) {
                $GLOBALS['wp_filter']['archive_template'] = $originalTemplateHook;
            } else {
                unset($GLOBALS['wp_filter']['archive_template']);
            }
            unregister_post_type($id);
            unset(Registry::$postTypes[$id]);
            $list->setValue(null, $originalList);
            $alias->setValue(null, $originalAlias);
        }
    }
}
