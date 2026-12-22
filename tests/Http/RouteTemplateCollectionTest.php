<?php
declare(strict_types=1);

namespace Http;

use PHPUnit\Framework\TestCase;
use TypeRocket\Http\RouteTemplate;
use TypeRocket\Http\RouteTemplateCollection;

class RouteTemplateCollectionTest extends TestCase
{
    private RouteTemplateCollection $routes;
    private RouteTemplate $route;

    protected function setUp(): void
    {
        $this->route = $this->makeRoute('single-demo_staff');
        $otherRoute = $this->makeRoute('single-demo_other');
        $otherRoute->expects($this->never())->method('respond');

        $this->routes = new RouteTemplateCollection();
        $this->routes->addRoute($this->route)->addRoute($otherRoute)->detectTemplateRoute();
    }

    private function makeRoute(string $slug): RouteTemplate
    {
        $route = $this->getMockBuilder(RouteTemplate::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['respond'])
            ->getMock();

        return $route->on($slug, static fn () => 'Profile');
    }

    protected function tearDown(): void
    {
        remove_filter('single_template_hierarchy', [$this->routes, 'blockTemplates']);
        remove_filter('single_template', [$this->routes, 'process']);
        remove_filter('template_include', [$this->routes, 'rememberSelectedTemplate'], PHP_INT_MIN);
        remove_action('typerocket_include_route_template', [$this->routes, 'runFoundTemplate']);
    }

    public function testDispatchesWhenWordPressSelectsTheRouteTemplate(): void
    {
        $this->route->expects($this->once())->method('respond');

        $template = get_query_template('single', ['single-demo_staff.php']);

        $this->assertSame('route-template.php', basename($template));
        $this->assertSame($template, apply_filters('template_include', $template));
        include $template;
    }

    public function testStaleMatchDoesNotDispatchAnUnrelatedTemplate(): void
    {
        $this->route->expects($this->never())->method('respond');

        get_query_template('single', ['single-demo_staff.php']);
        get_query_template('single', ['single-other.php']);

        $this->assertSame(__FILE__, apply_filters('template_include', __FILE__));
    }

    public function testRespectsAnotherPluginsTemplateSelection(): void
    {
        $this->route->expects($this->never())->method('respond');

        $override = static fn () => __FILE__;
        add_filter('template_include', $override, PHP_INT_MAX);

        try {
            $template = get_query_template('single', ['single-demo_staff.php']);

            $this->assertSame('route-template.php', basename($template));
            $this->assertSame(__FILE__, apply_filters('template_include', $template));
        } finally {
            remove_filter('template_include', $override, PHP_INT_MAX);
        }
    }

    public function testMatchesCandidatesAddedByLaterHierarchyFilters(): void
    {
        $this->route->expects($this->once())->method('respond');

        $addCandidate = static fn ($templates) => array_merge(['single-demo_staff.php'], $templates);
        add_filter('single_template_hierarchy', $addCandidate, 20);

        try {
            $template = get_query_template('single', ['single-unregistered.php']);
            $this->assertSame('route-template.php', basename($template));
            include apply_filters('template_include', $template);
        } finally {
            remove_filter('single_template_hierarchy', $addCandidate, 20);
        }
    }

    public function testNestedHierarchyLookupDoesNotReplaceTheOuterCandidates(): void
    {
        $this->route->expects($this->once())->method('respond');

        $inspectOtherTemplate = static function ($templates) {
            if($templates === ['single-demo_staff.php']) {
                get_query_template('single', ['single-demo_other.php']);
            }

            return $templates;
        };
        add_filter('single_template_hierarchy', $inspectOtherTemplate, 20);

        try {
            $template = get_query_template('single', ['single-demo_staff.php']);
            include apply_filters('template_include', $template);
        } finally {
            remove_filter('single_template_hierarchy', $inspectOtherTemplate, 20);
        }
    }

    public function testLateTemplateLookupDoesNotReplaceTheSelectedRoute(): void
    {
        $this->route->expects($this->once())->method('respond');

        $inspectOtherTemplate = static function ($template) {
            get_query_template('single', ['single-demo_other.php']);

            return $template;
        };
        add_filter('template_include', $inspectOtherTemplate, PHP_INT_MAX);

        try {
            $template = get_query_template('single', ['single-demo_staff.php']);
            include apply_filters('template_include', $template);
        } finally {
            remove_filter('template_include', $inspectOtherTemplate, PHP_INT_MAX);
        }
    }

    public function testForceModeStillMatchesTheOriginalCandidates(): void
    {
        $this->routes->forceRouteTemplates();
        $this->route->expects($this->once())->method('respond');

        $template = get_query_template('single', ['single-demo_staff.php']);

        $this->assertSame('route-template.php', basename($template));
        include apply_filters('template_include', $template);
    }

    public function testActiveErrorRouteLetsWordPressUseItsOwnTemplate(): void
    {
        $this->route->expects($this->never())->method('respond');
        $errorRoute = $this->makeRoute('404');
        $errorRoute->expects($this->once())->method('respond')->willReturnCallback(function () {
            $this->assertSame(__FILE__, apply_filters('404_template', __FILE__, '404', ['404.php']));
        });
        $this->routes->addRoute($errorRoute)->detectTemplateRoute();

        try {
            $template = get_query_template('404');
            $this->assertSame('route-template.php', basename($template));
            include apply_filters('template_include', $template);
        } finally {
            remove_filter('404_template_hierarchy', [$this->routes, 'blockTemplates']);
            remove_filter('404_template', [$this->routes, 'process']);
        }
    }
}
