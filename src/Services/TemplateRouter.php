<?php
namespace TypeRocket\Services;

use TypeRocket\Core\Container;
use TypeRocket\Http\RouteTemplate;
use TypeRocket\Http\RouteTemplateCollection;

class TemplateRouter extends Service
{
    public const ALIAS = 'template.router';

    /** @var RouteTemplateCollection */
    public $routes;
    protected bool $loaded = false;

    /**
     * TemplateRouter constructor.
     *
     * @param RouteTemplateCollection $collection
     */
    public function __construct(RouteTemplateCollection $collection)
    {
        $this->routes = $collection;
        add_action('typerocket_after_routes', [$this, 'loadRoutes']);
    }

    /**
     * Init hooks after templates have been registered
     */
    public function loadRoutes()
    {
        $this->loaded = true;

        // A configuration may still list both the Core service and its old Pro alias.
        $router = static::getFromContainer();
        if($router instanceof self && $router !== $this) {
            $this->routes = $router->routes;
            return;
        }

        $this->routes->detectTemplateRoute();
    }

    /**
     * Add a route for a resource registered after the public routes file has loaded.
     *
     * @param string $slug WordPress template name without the .php extension.
     * @param callable|array|string $handler Controller action or callback.
     * @return RouteTemplate
     */
    public function addRoute(string $slug, $handler)
    {
        return $this->replaceResourceRoutes([], [$slug => $handler])[$slug];
    }

    /**
     * Synchronize a resource's routes without changing routes registered by other callers.
     *
     * @param array<string, RouteTemplate> $registered The routes previously added for this resource.
     * @param array<string, callable|array|string> $handlers The current handlers by template name.
     * @return array<string, RouteTemplate>
     */
    public function replaceResourceRoutes(array $registered, array $handlers): array
    {
        $removed = array_diff_key($registered, $handlers);
        foreach ($removed as $slug => $route) {
            $this->routes->removeRoute($route);
            unset($registered[$slug]);
        }

        $added = array_diff_key($handlers, $registered);
        foreach ($handlers as $slug => $handler) {
            if(isset($registered[$slug])) {
                $registered[$slug]->handler($handler);
            } else {
                $registered[$slug] = (new RouteTemplate())->on($slug, $handler);
            }
        }

        if($this->loaded && ($removed || $added)) {
            $this->routes->detectTemplateRoute();
        }

        return $registered;
    }

    /**
     * @return static|null
     */
    public static function getFromContainer()
    {
        return Container::resolve(static::ALIAS);
    }
}
